<?php
namespace App\Services;

use App\Mail\Mailer;

/**
 * One path for every package booking request (public site and agent
 * portal), so they all get the same gate:
 *
 *   booking (review_status 'received') + a DRAFT quotation the team must
 *   approve + a planner by round robin + "Request received" email with the
 *   estimate and the Track Booking login. No PDFs, no payment request, no
 *   "confirmed" until the quote is approved, sent and paid.
 *
 * Prices are computed here, server-side, from the package and its
 * itinerary; nothing priced is taken from the browser.
 */
class BookingIntake
{
    /**
     * @param array $in  full_name, email, phone, nationality, adults, children,
     *                   rooms, airport_pickup, travel_date, accommodation_level,
     *                   special_request, trip_extension, payment_method
     * @param array $opt source ('web'|'agent'), created_by (admin_users.id), price (pre-built LevelPicker price),
     *                   preferences (LevelPicker::preferences(), stored on the booking)
     * @return array{booking_ref:string,booking_id:int,quotation_id:int,tracking_password:string,total:float,deposit:float,estimate_partial:bool,planner_id:?int}
     */
    public static function createFromPackage(\PDO $db, array $package, array $in, array $opt = []): array
    {
        $adults   = max(1, (int)($in['adults'] ?? 1));
        $children = max(0, (int)($in['children'] ?? 0));
        $travelers = $adults + $children;
        $level = (string)($in['accommodation_level'] ?? '');
        if (!array_key_exists($level, ACCOMMODATION_LEVELS)) $level = $package['accommodation_level'] ?: 'midrange';

        $price = $opt['price'] ?? self::price($db, $package, $adults, $children, $in['travel_date'] ?? null, $in['nationality'] ?? null);

        $ownTx = !$db->inTransaction();
        if ($ownTx) $db->beginTransaction();
        try {
            $customerId = null;
            try {
                $customerId = (new \App\Models\Customer())->findOrCreateByEmail($in['email'], $in['full_name'], $in['phone'] ?? '', ($in['nationality'] ?? '') ?: null);
            } catch (\Throwable $e) { error_log('[BookingIntake Customer] ' . $e->getMessage()); }

            $ref = generateBookingRef();
            $db->prepare("
                INSERT INTO bookings
                    (booking_ref, customer_id, full_name, email, phone, country, travelers, adults, children,
                     rooms, airport_pickup, package_id, package_name, accommodation_level,
                     travel_date, special_request, trip_extension, total_amount, deposit_amount,
                     payment_status, review_status, payment_method, created_at)
                VALUES (?,?,?,?,?,?,?,?,?, ?,?,?,?,?, ?,?,?,?,?, 'pending','received',?, NOW())
            ")->execute([
                $ref, $customerId, $in['full_name'], $in['email'], $in['phone'] ?? '', ($in['nationality'] ?? '') ?: null,
                $travelers, $adults, $children,
                $in['rooms'] ?? null, !empty($in['airport_pickup']) ? 1 : 0,
                (int)$package['id'], $package['name'], $level,
                $in['travel_date'], $in['special_request'] ?? '', $in['trip_extension'] ?? null,
                $price['grand_total'], $price['deposit'],
                $in['payment_method'] ?? 'bank_transfer',
            ]);
            $bookingId = (int)$db->lastInsertId();

            // The draft the team will check and approve. Always created, even
            // for a package with no itinerary (one flat line), so there is
            // something to approve.
            $quotationId = self::insertDraftQuote($db, $package, $in, $price, $level, $customerId, $adults, $children,
                ['booking_ref' => $ref, 'created_by' => $opt['created_by'] ?? null]);
            $db->prepare("UPDATE bookings SET quotation_id = ?, itinerary_id = ? WHERE id = ?")
               ->execute([$quotationId, $price['itinerary_id'], $bookingId]);
            // Level picker: the traveller's lodges/vehicle go onto the draft
            // (so the planner's quotation opens pre-filled with them) and
            // onto the booking as a record of what was asked for.
            if (!empty($opt['preferences'])) {
                $db->prepare("UPDATE bookings SET level_preferences = ? WHERE id = ?")
                   ->execute([json_encode($opt['preferences'], JSON_UNESCAPED_UNICODE), $bookingId]);
            }
            QuoteApproval::event($db, $quotationId, 1, 'draft_created', $opt['created_by'] ?? null,
                ($opt['source'] ?? 'web') === 'agent' ? 'agent portal booking' : 'website booking');

            $trackingPassword = BookingTracking::issue($db, $ref);
            if ($ownTx) $db->commit();
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) $db->rollBack();
            throw $e;
        }

        LocationRegistry::touchCountry($db, ($in['nationality'] ?? '') ?: null);
        BookingReminderScheduler::schedule($db, $ref, $in['travel_date']);
        $plannerId = PlannerAssignment::assign($db, 'booking', $ref);
        self::notifyTeam($db, 'booking', $ref, $in['full_name'], $plannerId);

        $queued = Mailer::queue('booking_request_received', [
            'to_email'          => $in['email'],
            'to_name'           => $in['full_name'],
            'client_name'       => $in['full_name'],
            'booking_ref'       => $ref,
            'tracking_password' => $trackingPassword,
            'package_name'      => $package['name'],
            'travel_date'       => $in['travel_date'],
            'travelers'         => $travelers,
            'accommodation_level' => $level,
            'estimate_total'    => $price['grand_total'],
            'estimate_partial'  => !empty($price['partial']),
            'review_hours'      => PlannerAssignment::deadlineHours(),
        ]);
        if ($queued === false) error_log('[BookingIntake] request-received email not queued for ' . $ref);

        return [
            'booking_ref' => $ref, 'booking_id' => $bookingId, 'quotation_id' => $quotationId,
            'tracking_password' => $trackingPassword,
            'total' => $price['grand_total'], 'deposit' => $price['deposit'],
            'estimate_partial' => !empty($price['partial']), 'planner_id' => $plannerId,
        ];
    }

    /**
     * Request Quote (Book Now page): a quotation for a package with no
     * booking yet. Saved as a custom request of type 'package_quote' with
     * a draft, server-priced quotation linked to it, so it goes through the
     * same Review Queue, planner, 24-hour deadline and approval as any
     * booking. The traveller gets a reference, not a booking, a tracking
     * password or a payment step; accepting the approved quotation later
     * creates the booking (QuoteConversion).
     *
     * @return array{request_ref:string,request_id:int,quotation_id:int,total:float,estimate_partial:bool,planner_id:?int}
     */
    public static function createQuoteRequest(\PDO $db, array $package, array $in, array $opt = []): array
    {
        $adults   = max(1, (int)($in['adults'] ?? 1));
        $children = max(0, (int)($in['children'] ?? 0));
        $level = (string)($in['accommodation_level'] ?? '');
        if (!array_key_exists($level, ACCOMMODATION_LEVELS)) $level = $package['accommodation_level'] ?: 'midrange';
        $price = $opt['price'] ?? self::price($db, $package, $adults, $children, $in['travel_date'] ?? null, $in['nationality'] ?? null);

        $message = trim('Quote request for the package "' . $package['name'] . '".'
            . (!empty($in['trip_extension']) ? "\nTrip extension: " . $in['trip_extension'] : '')
            . (trim((string)($in['special_request'] ?? '')) !== '' ? "\n" . $in['special_request'] : ''));

        $ownTx = !$db->inTransaction();
        if ($ownTx) $db->beginTransaction();
        try {
            $id = (new \App\Models\CustomSafariRequest())->create([
                'full_name' => $in['full_name'], 'email' => $in['email'], 'phone' => $in['phone'] ?? '',
                'country' => ($in['nationality'] ?? '') ?: '', 'travelers' => $adults + $children,
                'adults' => $adults, 'children' => $children, 'rooms' => $in['rooms'] ?? null,
                'airport_pickup' => !empty($in['airport_pickup']) ? 1 : 0,
                'start_date' => ($in['travel_date'] ?? '') ?: null,
                'duration_days' => $price['duration_days'] ?: (int)($package['duration_days'] ?? 5),
                'destinations' => array_values(array_filter((array)($price['destinations'] ?? []))) ?: [$package['name']],
                'message' => $message, 'accommodation_standard' => $level, 'flexible_dates' => 'No',
            ]);
            $ref = 'SZV-R' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
            $db->prepare("UPDATE custom_safari_requests SET request_ref = ?, request_type = 'package_quote', base_package_id = ?, level_preferences = ? WHERE id = ?")
               ->execute([$ref, (int)$package['id'], !empty($opt['preferences']) ? json_encode($opt['preferences'], JSON_UNESCAPED_UNICODE) : null, $id]);
            $customerId = $db->query("SELECT customer_id FROM custom_safari_requests WHERE id = " . (int)$id)->fetchColumn() ?: null;

            $quotationId = self::insertDraftQuote($db, $package, $in, $price, $level, $customerId ? (int)$customerId : null, $adults, $children,
                ['custom_request_id' => $id, 'created_by' => $opt['created_by'] ?? null]);
            QuoteApproval::event($db, $quotationId, 1, 'draft_created', $opt['created_by'] ?? null, 'website quote request');
            if ($ownTx) $db->commit();
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) $db->rollBack();
            throw $e;
        }

        LocationRegistry::touchCountry($db, ($in['nationality'] ?? '') ?: null);
        $plannerId = PlannerAssignment::assign($db, 'custom_request', $id);
        self::notifyTeam($db, 'custom_request', $ref, $in['full_name'], $plannerId);
        $queued = Mailer::queue('custom_request_ack', [
            'to_email' => $in['email'], 'to_name' => $in['full_name'],
            'full_name' => $in['full_name'], 'client_name' => $in['full_name'], 'request_ref' => $ref,
        ]);
        if ($queued === false) error_log('[BookingIntake] quote-request email not queued for ' . $ref);

        return ['request_ref' => $ref, 'request_id' => (int)$id, 'quotation_id' => $quotationId,
                'total' => $price['grand_total'], 'estimate_partial' => !empty($price['partial']), 'planner_id' => $plannerId];
    }

    /** The draft quotation the team checks and approves (booking or quote request). */
    private static function insertDraftQuote(\PDO $db, array $package, array $in, array $price, string $level, ?int $customerId,
                                             int $adults, int $children, array $link): int
    {
        $travelers = $adults + $children;
        $quoteRef = 'SZV-Q' . strtoupper(bin2hex(random_bytes(4)));
        $db->prepare("
            INSERT INTO quotations
                (quote_ref, customer_id, package_id, package_name, itinerary_id, created_by,
                 client_name, client_email, client_phone, client_country,
                 adults, children, rooms, duration_days, start_date, destinations,
                 accommodation_level, line_items, subtotal, vat, grand_total,
                 per_person, deposit_amount, balance_due, status, approval_status, booking_ref, custom_request_id,
                 notes, created_at)
            VALUES (?,?,?,?,?,?, ?,?,?,?, ?,?,?,?,?,?, ?,?,?,?,?, ?,?,?, 'draft','draft', ?, ?, ?, NOW())
        ")->execute([
            $quoteRef, $customerId, (int)$package['id'], $package['name'], $price['itinerary_id'], $link['created_by'] ?? null,
            $in['full_name'], $in['email'], $in['phone'] ?? '', ($in['nationality'] ?? '') ?: null,
            $adults, $children, max(1, (int)($in['rooms'] ?? 1)), $price['duration_days'] ?: (int)($package['duration_days'] ?? 5),
            ($in['travel_date'] ?? '') ?: null, json_encode($price['destinations']),
            $level, json_encode($price['line_items']), $price['subtotal'], $price['vat'], $price['grand_total'],
            round($price['grand_total'] / max(1, $travelers), 2), $price['deposit'], round($price['grand_total'] - $price['deposit'], 2),
            $link['booking_ref'] ?? null, $link['custom_request_id'] ?? null,
            trim(($in['special_request'] ?? '') . (!empty($price['partial']) ? "\n[Estimate partial: " . implode('; ', $price['notes'] ?? []) . ']' : '')),
        ]);
        $id = (int)$db->lastInsertId();
        if (!empty($price['itinerary_days'])) {
            $db->prepare("UPDATE quotations SET itinerary = ? WHERE id = ?")
               ->execute([json_encode(array_values($price['itinerary_days']), JSON_UNESCAPED_UNICODE), $id]);
        }
        return $id;
    }

    /**
     * Server-side price for a package at its own level: the itinerary's
     * itemised quote when it has one (exactly as before), else the
     * package's "from" rate × travellers as a single line (exactly as
     * before, no VAT added). Phase 2's PackagePricing replaces this for
     * other levels.
     */
    public static function price(\PDO $db, array $package, int $adults, int $children, ?string $date, ?string $nationality): array
    {
        $travelers = $adults + $children;
        if (!empty($package['itinerary_id'])) {
            try {
                $st = $db->prepare("SELECT * FROM itineraries WHERE id = ? AND is_active = 1 LIMIT 1");
                $st->execute([(int)$package['itinerary_id']]);
                if ($itin = $st->fetch()) {
                    $cb = json_decode($package['cost_breakdown'] ?? '{}', true) ?: [];
                    $svc = [
                        'adult' => (float)($cb['service_charge_adult'] ?? $cb['service_charge_pax'] ?? 100),
                        'child' => (float)($cb['service_charge_child'] ?? $cb['service_charge_pax'] ?? 100),
                    ];
                    $built  = ItineraryQuoteBuilder::build($itin, $adults, $children, true, $date ?: null, $nationality ?: null, $svc);
                    $totals = ItineraryQuoteBuilder::totals($built['line_items']);
                    return [
                        'line_items' => $built['line_items'], 'subtotal' => $totals['subtotal'], 'vat' => $totals['vat'],
                        'grand_total' => $totals['grand_total'], 'deposit' => $totals['deposit'],
                        'itinerary_id' => (int)$itin['id'], 'duration_days' => count($built['day_titles']),
                        'destinations' => array_values(array_unique(array_filter(array_map(fn($d) => $d['location'] ?? '', $built['day_titles'])))),
                        'partial' => false, 'notes' => [],
                    ];
                }
            } catch (\Throwable $e) { error_log('[BookingIntake price] ' . $e->getMessage()); }
        }
        $pp = (float)($package['price_1pax'] ?? 0);
        $total = round($pp * $travelers, 2);
        return [
            'line_items' => [[
                'category' => 'other', 'description' => $package['name'] . ' (package rate per person)',
                'unit_price' => $pp, 'quantity_str' => $travelers . ' traveller' . ($travelers !== 1 ? 's' : ''), 'amount' => $total,
            ]],
            'subtotal' => $total, 'vat' => 0.0, 'grand_total' => $total,
            'deposit' => round($total * (DEPOSIT_PERCENT / 100), 2),
            'itinerary_id' => null, 'duration_days' => (int)($package['duration_days'] ?? 0), 'destinations' => [],
            'partial' => $pp <= 0, 'notes' => $pp <= 0 ? ['package has no rate on file'] : [],
        ];
    }

    /**
     * Starting points for "Customize a safari → Start from a package":
     * each active package with its length, level and the destinations
     * (park_fees keys) its itinerary visits. Only pre-fills the form; the
     * traveller edits everything and the planner prices the request.
     *
     * @return array<int,array{id:int,name:string,days:int,level:string,parks:string[]}>
     */
    public static function customStarts(\PDO $db): array
    {
        $parks = $db->query("SELECT park_key, name FROM park_fees WHERE is_active = 1")->fetchAll(\PDO::FETCH_ASSOC);
        $match = function (string $text) use ($parks): ?string {
            $t = strtolower(trim($text));
            if ($t === '') return null;
            foreach ($parks as $p) {
                $k = strtolower($p['park_key']);
                $n = strtolower(preg_replace('/\s+(National Park|Conservation Area|Game Reserve|Island)$/i', '', $p['name']));
                if ($t === $k || str_contains($t, $n) || str_contains($t, str_replace('_', ' ', $k))) return $p['park_key'];
            }
            return null;
        };
        $out = [];
        $rows = $db->query("SELECT p.id, p.name, p.duration_days, p.accommodation_level, i.days
                              FROM packages p LEFT JOIN itineraries i ON i.id = p.itinerary_id AND i.is_active = 1
                             WHERE p.is_active = 1 ORDER BY p.sort_order, p.id")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $days = json_decode((string)($r['days'] ?? ''), true);
            $days = is_array($days) ? array_values($days) : [];
            $keys = [];
            try {
                foreach (LevelPicker::stops($db, $days) as $s) if (($k = $match((string)$s['park_key'])) !== null) $keys[] = $k;
            } catch (\Throwable $e) { error_log('[BookingIntake customStarts] ' . $e->getMessage()); }
            foreach ($days as $d) {
                foreach (['park_fee_name', 'location'] as $f) {
                    if (is_array($d) && ($k = $match((string)($d[$f] ?? ''))) !== null) { $keys[] = $k; break; }
                }
            }
            $out[] = [
                'id'    => (int)$r['id'],
                'name'  => (string)$r['name'],
                'days'  => count($days) ?: (int)$r['duration_days'],
                'level' => LevelPicker::normaliseLevel($r['accommodation_level'] ?? null),
                'parks' => array_values(array_unique($keys)),
            ];
        }
        return $out;
    }

    /** Planner gets a heads-up; with nobody to assign, the admin is alerted. */
    public static function notifyTeam(\PDO $db, string $entity, string $ref, string $clientName, ?int $plannerId): void
    {
        try {
            $vars = ['entity' => $entity, 'ref' => $ref, 'client_name' => $clientName, 'review_hours' => PlannerAssignment::deadlineHours()];
            if ($plannerId && ($p = QuoteApproval::actor($db, $plannerId)) && filter_var($p['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                Mailer::queue('review_assigned', $vars + ['planner_name' => $p['full_name'] ?: $p['username']], $p['email'], $p['full_name'] ?: $p['username']);
            } elseif (!$plannerId) {
                Mailer::queueAdmin('review_unassigned_admin', $vars);
            }
        } catch (\Throwable $e) { error_log('[BookingIntake notify] ' . $e->getMessage()); }
    }
}
