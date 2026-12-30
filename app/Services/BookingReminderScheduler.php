<?php
namespace App\Services;

/**
 * Schedules the 5 standard reminder emails for a new booking.
 * Was previously duplicated verbatim in api/book.php and
 * api/convert_quotation.php — extracted so both booking paths
 * schedule reminders identically.
 */
class BookingReminderScheduler
{
    public static function schedule(\PDO $pdo, string $ref, string $travelDate): void
    {
        try {
            $travel   = new \DateTime($travelDate);
            $now      = new \DateTime();
            $daysAway = (int)$now->diff($travel)->days;
            $reminders = [];

            // Deposit due is NOT scheduled here any more: nobody owes a
            // deposit until the team has approved and sent the quotation.
            // QuoteApproval::send() calls scheduleDeposit() at that moment.
            // process_reminders.php also re-checks eligibility at send time.

            // Balance due — 45 days before travel (only if far enough away)
            if ($daysAway > 50) {
                $balanceDue = (clone $travel)->modify('-45 days');
                $reminders[] = [
                    'type'    => 'balance_due',
                    'send_at' => $balanceDue->format('Y-m-d 09:00:00'),
                    'subject' => "Balance Due — Booking $ref | Safari Zangu Ventures",
                ];
            }

            // Departure reminder — 7 days before travel
            if ($daysAway > 10) {
                $departure = (clone $travel)->modify('-7 days');
                $reminders[] = [
                    'type'    => 'departure',
                    'send_at' => $departure->format('Y-m-d 09:00:00'),
                    'subject' => "Your Safari Departs in 7 Days — $ref",
                ];
            }

            // Post-trip feedback — 3 days after travel
            $postTrip = (clone $travel)->modify('+3 days');
            $reminders[] = [
                'type'    => 'post_trip',
                'send_at' => $postTrip->format('Y-m-d 10:00:00'),
                'subject' => "How Was Your Safari? — $ref",
            ];

            // Win-back — 6 months after travel. The cron that sends this
            // (api/cron/process_reminders.php) checks at send time whether
            // this customer has booked again since, and skips it without
            // sending if they have — scheduling it now is safe regardless
            // of what happens between now and then.
            $winBack = (clone $travel)->modify('+180 days');
            $reminders[] = [
                'type'    => 'win_back',
                'send_at' => $winBack->format('Y-m-d 10:00:00'),
                'subject' => "We'd Love to Welcome You Back — Safari Zangu Ventures",
            ];

            $stmt = $pdo->prepare("
                INSERT INTO booking_reminders (booking_ref, type, send_at, subject)
                VALUES (?, ?, ?, ?)
            ");
            foreach ($reminders as $r) {
                $stmt->execute([$ref, $r['type'], $r['send_at'], $r['subject']]);
            }
        } catch (\Exception $e) {
            error_log('[SZV Reminders] Failed to schedule for ' . $ref . ': ' . $e->getMessage());
            // Non-fatal — booking still created
        }
    }

    /** Deposit reminder 48 hours from now: called when an approved quote is sent. Replaces any pending one. */
    public static function scheduleDeposit(\PDO $pdo, string $ref): void
    {
        try {
            self::cancelPending($pdo, $ref, ['deposit_due']);
            $pdo->prepare("INSERT INTO booking_reminders (booking_ref, type, send_at, subject) VALUES (?, 'deposit_due', DATE_ADD(NOW(), INTERVAL 48 HOUR), ?)")
                ->execute([$ref, "Deposit Due — Booking $ref | Safari Zangu Ventures"]);
        } catch (\Exception $e) {
            error_log('[SZV Reminders] Failed to schedule deposit for ' . $ref . ': ' . $e->getMessage());
        }
    }

    /** @param string[] $types */
    public static function cancelPending(\PDO $pdo, string $ref, array $types): void
    {
        if (!$types) return;
        $in = implode(',', array_fill(0, count($types), '?'));
        $pdo->prepare("UPDATE booking_reminders SET status = 'cancelled' WHERE booking_ref = ? AND status = 'pending' AND type IN ($in)")
            ->execute(array_merge([$ref], $types));
    }

    /**
     * Checked by api/cron/process_reminders.php just before each send.
     * Deposit and balance reminders need the approved quote to have been
     * sent; departure, feedback and win-back go to confirmed bookings only.
     * Returns null when it may go, else why not.
     */
    public static function ineligibleReason(\PDO $pdo, array $booking, string $type): ?string
    {
        if (($booking['payment_status'] ?? '') === 'cancelled') return 'booking cancelled';
        $released = \App\Services\QuoteApproval::bookingReleased($pdo, $booking);
        return match ($type) {
            'deposit_due' => !$released ? 'quotation not approved and sent'
                           : (in_array($booking['payment_status'], ['deposit_paid', 'fully_paid'], true) ? 'deposit already received' : null),
            'balance_due' => !$released ? 'quotation not approved and sent'
                           : ($booking['payment_status'] === 'fully_paid' ? 'already fully paid' : null),
            'departure', 'post_trip', 'win_back' => ($booking['review_status'] ?? '') !== 'confirmed' ? 'booking not confirmed' : null,
            default => null,
        };
    }
}
