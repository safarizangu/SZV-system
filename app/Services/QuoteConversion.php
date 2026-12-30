<?php
namespace App\Services;

use App\Helpers\Formatter;
use App\Mail\Mailer;

/**
 * Turns an approved quotation into a booking. Shared by the admin
 * "Convert to booking" action and the traveller's "Accept and pay deposit"
 * button, so both follow the same rules:
 *
 *  - the quotation must be approved at its current version (and, for the
 *    traveller, actually sent to them at that version);
 *  - it is idempotent: the quote row is locked, and if a booking already
 *    exists for it (booking_ref set, or a booking row pointing at it) that
 *    booking is returned and nothing new is created;
 *  - no "Booking Confirmed" email: the booking is confirmed only when the
 *    deposit arrives (QuoteApproval::markPaymentReceived).
 */
class QuoteConversion
{
    /**
     * @param array{source?:string, actor_id?:?int, travel_date?:?string, special_requests?:string, payment_method?:string} $opt
     * @return array{ok:bool, message:string, created?:bool, booking_ref?:string, booking_id?:int, tracking_password?:?string}
     */
    public static function convert(\PDO $db, int $qid, array $opt = []): array
    {
        $source  = ($opt['source'] ?? 'admin') === 'traveller' ? 'traveller' : 'admin';
        $actorId = isset($opt['actor_id']) ? (int)$opt['actor_id'] : null;
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $q = QuoteApproval::quote($db, $qid, true);
            if (!$q) return self::fail($db, $own, 'Quotation not found.');

            // Already converted? Hand back the existing booking.
            $existing = self::existingBooking($db, $q);
            if ($existing) {
                if ($own) $db->commit();
                return ['ok' => true, 'created' => false, 'booking_ref' => $existing['booking_ref'],
                        'booking_id' => (int)$existing['id'], 'tracking_password' => null,
                        'message' => 'This quotation already has booking ' . $existing['booking_ref'] . '.'];
            }

            if (!QuoteApproval::isReleased($q)) {
                return self::fail($db, $own, 'This quotation is not approved at its current version, so it cannot become a booking.');
            }
            $sent = QuoteApproval::isSentToTraveller($q);
            if ($source === 'traveller') {
                if (!$sent) return self::fail($db, $own, 'This quotation is not available.');
                if (in_array($q['status'], ['declined', 'expired', 'converted'], true)) {
                    return self::fail($db, $own, 'This quotation is no longer open. Please contact us for an updated one.');
                }
                if (!empty($q['valid_until']) && $q['valid_until'] < date('Y-m-d')) {
                    return self::fail($db, $own, 'This quotation expired on ' . date('j F Y', strtotime($q['valid_until'])) . '. Please contact us for an updated one.');
                }
            } elseif (in_array($q['status'], ['declined', 'expired'], true)) {
                return self::fail($db, $own, 'A ' . $q['status'] . ' quotation cannot become a booking.');
            }

            $travelDate = $opt['travel_date'] ?? null;
            $travelDate = ($travelDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $travelDate)) ? $travelDate : ($q['start_date'] ?: null);
            if (!$travelDate) return self::fail($db, $own, 'A travel date is needed to create the booking.');

            $adults    = max(1, (int)($q['adults'] ?? 2));
            $children  = max(0, (int)($q['children'] ?? 0));
            $pkgId     = (int)($q['package_id'] ?? 0);
            if (!$pkgId && !empty($q['package_name'])) {
                $ps = $db->prepare("SELECT id FROM packages WHERE name = ? LIMIT 1");
                $ps->execute([$q['package_name']]);
                $pkgId = (int)($ps->fetchColumn() ?: 0);
            }
            $customerId = (int)($q['customer_id'] ?? 0) ?: null;
            if (!$customerId) {
                try {
                    $customerId = (new \App\Models\Customer())->findOrCreateByEmail(
                        $q['client_email'], $q['client_name'], $q['client_phone'] ?? null, $q['client_country'] ?? null);
                } catch (\Throwable $e) { error_log('[QuoteConversion customer] ' . $e->getMessage()); }
            }
            // The deposit the client was quoted, never a recomputed one.
            $deposit = (float)($q['deposit_amount'] ?? 0) > 0
                ? (float)$q['deposit_amount']
                : round((float)$q['grand_total'] * (DEPOSIT_PERCENT / 100), 2);
            $method = in_array($opt['payment_method'] ?? '', ['bank_transfer', 'paypal', 'cash', 'card', 'wise', 'mpesa'], true)
                ? $opt['payment_method'] : 'bank_transfer';

            // Planner: whoever prepared the quote, else whoever owns the request.
            $planner = (int)($q['prepared_by'] ?? 0) ?: null;
            if (!$planner && !empty($q['custom_request_id'])) {
                $cs = $db->prepare("SELECT assigned_to FROM custom_safari_requests WHERE id = ?");
                $cs->execute([(int)$q['custom_request_id']]);
                $planner = (int)($cs->fetchColumn() ?: 0) ?: null;
            }

            $ref = Formatter::generateRef();
            $db->prepare("INSERT INTO bookings
                    (booking_ref, quotation_id, customer_id, full_name, email, phone, country, travelers, adults, children,
                     package_id, itinerary_id, package_name, accommodation_level, travel_date, special_request,
                     total_amount, deposit_amount, payment_status, payment_method,
                     review_status, assigned_to, assigned_at, review_due_at, first_response_at, created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending',?,?,?,IF(? IS NULL, NULL, NOW()),DATE_ADD(NOW(), INTERVAL ? HOUR),NOW(),NOW())")
               ->execute([
                   $ref, $qid, $customerId, $q['client_name'], $q['client_email'], $q['client_phone'] ?? '',
                   $q['client_country'] ?? null, $adults + $children, $adults, $children,
                   $pkgId ?: null, (int)($q['itinerary_id'] ?? 0) ?: null, $q['package_name'] ?? '',
                   $q['accommodation_level'] ?: 'midrange', $travelDate,
                   Formatter::sanitize((string)($opt['special_requests'] ?? '')),
                   (float)$q['grand_total'], $deposit, $method,
                   $sent ? 'sent' : 'in_review', $planner, $planner, PlannerAssignment::deadlineHours(),
               ]);
            $bookingId = (int)$db->lastInsertId();

            $db->prepare("UPDATE quotations SET status = 'converted', booking_ref = ?, booking_id = ?,
                                 accepted_at = COALESCE(accepted_at, NOW()) WHERE id = ?")
               ->execute([$ref, $bookingId, $qid]);
            QuoteApproval::event($db, $qid, (int)$q['version'], $source === 'traveller' ? 'accepted_by_traveller' : 'converted', $actorId, 'booking ' . $ref);

            $password = BookingTracking::issue($db, $ref);
            if ($own) $db->commit();
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            error_log('[QuoteConversion] ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The booking could not be created. Nothing was changed.'];
        }

        // Side effects after commit.
        try {
            BookingReminderScheduler::schedule($db, $ref, $travelDate);
            if ($sent) BookingReminderScheduler::scheduleDeposit($db, $ref);
            if (!empty($q['lead_id'])) PipelineSync::advanceLead($db, (int)$q['lead_id'], 'booked');
            if (!empty($q['custom_request_id'])) PipelineSync::advanceCustomRequest($db, (int)$q['custom_request_id'], 'converted');
            ActivityLog::record('quotation_converted', 'quotation', $qid, ['booking_ref' => $ref, 'source' => $source]);

            Mailer::queue('quotation_accepted', [
                'to_email'          => $q['client_email'],
                'to_name'           => $q['client_name'],
                'client_name'       => $q['client_name'],
                'booking_ref'       => $ref,
                'quote_ref'         => $q['quote_ref'],
                'tracking_password' => $password,
                'package_name'      => $q['package_name'] ?? '',
                'travel_date'       => $travelDate,
                'total_amount'      => (float)$q['grand_total'],
                'deposit_amount'    => $deposit,
                'payment_open'      => $sent,
                'pay_url'           => $q['public_token']
                    ? rtrim(APP_URL, '/') . '/confirmation.php?qt=' . $q['public_token'] : null,
            ]);
        } catch (\Throwable $e) {
            error_log('[QuoteConversion after] ' . $e->getMessage());
        }

        return ['ok' => true, 'created' => true, 'booking_ref' => $ref, 'booking_id' => $bookingId,
                'tracking_password' => $password, 'message' => 'Booking ' . $ref . ' created.'];
    }

    private static function existingBooking(\PDO $db, array $q): ?array
    {
        $s = $db->prepare("SELECT id, booking_ref FROM bookings WHERE quotation_id = ? OR (booking_ref = ? AND ? <> '') ORDER BY id LIMIT 1");
        $s->execute([(int)$q['id'], (string)($q['booking_ref'] ?? ''), (string)($q['booking_ref'] ?? '')]);
        return $s->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    private static function fail(\PDO $db, bool $own, string $m): array
    {
        if ($own && $db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'message' => $m];
    }
}
