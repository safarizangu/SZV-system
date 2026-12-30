<?php
namespace App\Services;

/**
 * One place that answers "has this browser proved it owns booking X?" for
 * the public payment and confirmation routes. Three proofs are accepted:
 *
 *  - travel_date: weakest, only for the page shown straight after booking
 *    (rate-limited by its callers, as before);
 *  - the Track Booking password (BookingTracking::verify);
 *  - the quotation's public token: the 48-hex link the traveller received
 *    in the approved quotation email. It identifies exactly one booking,
 *    the one converted from that quotation.
 */
class BookingAccess
{
    public static function resolve(\PDO $db, string $ref, array $proof): ?array
    {
        $ref = strtoupper(trim($ref));
        if ($ref === '') return null;

        $token = (string)($proof['quote_token'] ?? '');
        if ($token !== '') {
            if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
            $s = $db->prepare("SELECT b.* FROM bookings b JOIN quotations q ON q.id = b.quotation_id
                                WHERE q.public_token = ? AND b.booking_ref = ? LIMIT 1");
            $s->execute([$token, $ref]);
            return $s->fetch(\PDO::FETCH_ASSOC) ?: null;
        }
        $password = (string)($proof['password'] ?? '');
        if ($password !== '') return BookingTracking::verify($db, $ref, $password) ?: null;

        $date = (string)($proof['travel_date'] ?? '');
        if ($date !== '') return (new \App\Models\Booking())->findByRefAndDate($ref, $date);
        return null;
    }

    /** The booking converted from the quotation behind this token, if any. */
    public static function byQuoteToken(\PDO $db, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
        $s = $db->prepare("SELECT b.* FROM bookings b JOIN quotations q ON q.id = b.quotation_id
                            WHERE q.public_token = ? ORDER BY b.id LIMIT 1");
        $s->execute([$token]);
        return $s->fetch(\PDO::FETCH_ASSOC) ?: null;
    }
}
