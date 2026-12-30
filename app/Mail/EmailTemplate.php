<?php
namespace App\Mail;

/**
 * Safari Zangu Ventures — Email Template Engine
 *
 * Usage:
 *   $html = EmailTemplate::render('booking_confirmation', [
 *       'client_name'  => 'John Smith',
 *       'booking_ref'  => 'SZV-ABC123',
 *       'package_name' => 'Classic Safari',
 *       ...
 *   ]);
 *
 * Templates available:
 *   booking_confirmation       — php/book.php, php/convert_quotation.php
 *   booking_reminder_deposit   — php/process_reminders.php
 *   booking_reminder_balance   — php/process_reminders.php
 *   booking_reminder_departure — php/process_reminders.php
 *   booking_reminder_posttrip  — php/process_reminders.php
 *   booking_reminder_winback   — php/process_reminders.php
 *   quotation_sent             — php/quotation_email.php
 *   quotation_accepted         — admin/quotations.php (on accept)
 *   quotation_expired          — cron/scheduled job
 *   contact_acknowledgement    — php/contact.php (to guest)
 *   contact_admin_notification — php/contact.php (to admin)
 *   custom_request_ack         — php/custom_safari.php (to guest)
 *   custom_request_admin       — php/custom_safari.php (to admin)
 *   lead_converted             — app/Services/PipelineSync.php (to agent)
 *   commission_approved        — admin/commissions.php (to agent)
 *   commission_paid            — admin/commissions.php (to agent)
 */
class EmailTemplate
{
    // ── Brand constants ───────────────────────────────────────
    private const BRAND_NAME    = 'Safari Zangu Ventures';
    private const WA_NUMBER     = '255663430934';
    private const SITE_URL      = 'https://safarizanguven.com';
    private const LOGO_URL      = 'https://safarizanguven.com/assets/images/logo.jpeg';
    private const CONTACT_EMAIL = 'info@safarizanguven.com';
    private const CONTACT_PHONE = '+255 663 430 934';

    /**
     * Render a named template with given variables.
     * Returns ['html'=>string, 'text'=>string, 'subject'=>string]
     */
    public static function render(string $template, array $vars = []): array
    {
        // ── Check DB for custom override first ────────────────
        // If admin saved a custom template in email_templates table, use it.
        // Placeholders like {client_name} are replaced with $vars values.
        try {
            $db   = \App\Models\Database::getInstance();
            $stmt = $db->prepare(
                "SELECT subject, body_html FROM email_templates WHERE template_key=? AND is_custom=1 LIMIT 1"
            );
            $stmt->execute([$template]);
            $row = $stmt->fetch();
            if ($row && !empty($row['body_html'])) {
                $subject = $row['subject'];
                $body    = $row['body_html'];
                // Replace {placeholder} with $vars values
                foreach ($vars as $k => $v) {
                    if (is_scalar($v)) {
                        $body    = str_replace('{' . $k . '}', (string)$v, $body);
                        $subject = str_replace('{' . $k . '}', (string)$v, $subject);
                    }
                }
                return [
                    'html'    => self::wrap(ucwords(str_replace('_',' ',$template)), $body, ''),
                    'text'    => strip_tags($body),
                    'subject' => $subject,
                ];
            }
        } catch (\Exception $e) {
            // DB unavailable or table missing — fall through to PHP template
            error_log('[EmailTemplate] DB check failed: ' . $e->getMessage());
        }

        // ── Fall back to PHP class template ───────────────────
        $method = 'tpl_' . $template;
        if (!method_exists(self::class, $method)) {
            throw new \InvalidArgumentException("Unknown email template: {$template}");
        }
        $result = self::$method($vars);
        return [
            'html'    => self::wrap($result['title'], $result['html'], $result['preview'] ?? ''),
            'text'    => $result['text'] ?? strip_tags($result['html']),
            'subject' => $result['subject'],
        ];
    }

    // ══════════════════════════════════════════════════════════
    // MASTER LAYOUT WRAPPER
    // ══════════════════════════════════════════════════════════
    private static function wrap(string $title, string $body, string $preview = ''): string
    {
        $year     = date('Y');
        $brand    = self::BRAND_NAME;
        $logo     = self::LOGO_URL;
        $email    = self::CONTACT_EMAIL;
        $phone    = self::CONTACT_PHONE;

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="color-scheme" content="light">
  <title>{$title}</title>
  <!--[if mso]><style>td,th,div,p,a,h1,h2,h3,h4,h5,h6{font-family:'Times New Roman',Times,serif!important}</style><![endif]-->
</head>
<body style="margin:0;padding:0;background:#f3f3f1;font-family:'Times New Roman',Times,'Liberation Serif',serif;color:#0a0a0a;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%">

<!-- Preview text (hidden) -->
<div style="display:none;max-height:0;overflow:hidden;color:#f3f3f1;font-size:1px">{$preview}&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;</div>

<table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation">
<tr><td align="center" style="padding:24px 16px">
<table width="620" cellpadding="0" cellspacing="0" border="0" style="max-width:620px;width:100%">

  <!-- HEADER — abbreviation mark only, no tagline or URL clutter -->
  <tr><td style="background:#0a0a0a;padding:26px 40px;text-align:center">
    <span style="font-family:'Times New Roman',Times,serif;font-size:30px;font-weight:700;color:#ffffff;letter-spacing:.32em">SZV</span>
  </td></tr>

  <!-- BODY -->
  <tr><td style="background:#ffffff;padding:40px">
    {$body}
  </td></tr>

  <!-- FOOTER -->
  <tr><td style="background:#f7f7f5;border-top:1px solid #e5e7eb;padding:32px 40px;text-align:center">
    <img src="{$logo}" width="80" height="80" alt="{$brand}" style="display:block;width:80px;height:80px;margin:0 auto 16px;border-radius:50%">
    <p style="margin:0 0 8px;font-size:12px;color:#0a0a0a;line-height:1.8">
      {$brand} &middot; Njiro Road, Arusha, Tanzania<br>
      <a href="tel:{$phone}" style="color:#0a0a0a;text-decoration:none">{$phone}</a>
      &middot;
      <a href="mailto:{$email}" style="color:#0a0a0a;text-decoration:none">{$email}</a>
    </p>
    <p style="margin:0;font-size:11px;color:#0a0a0a">
      &copy; {$year} {$brand} Ltd. All rights reserved.
    </p>
    <p style="margin:8px 0 0;font-size:10px;color:#0a0a0a">
      You received this email because of a booking or enquiry with Safari Zangu Ventures.
    </p>
  </td></tr>

</table>
</td></tr>
</table>
</body>
</html>
HTML;
    }

    // ── Shared sub-components ─────────────────────────────────

    private static function sectionTitle(string $title): string {
        return '<div style="font-size:9px;font-weight:700;letter-spacing:.2em;text-transform:uppercase;color:#0a0a0a;border-bottom:1px solid #e5e7eb;padding-bottom:8px;margin:28px 0 16px">'
             . htmlspecialchars($title) . '</div>';
    }

    private static function refBox(string $ref, string $subtitle = ''): string {
        return '<div style="background:#f7f7f5;border-left:4px solid #0a0a0a;padding:16px 20px;margin:20px 0">'
             . '<div style="font-size:10px;font-weight:700;letter-spacing:.18em;text-transform:uppercase;color:#0a0a0a;margin-bottom:6px">Reference</div>'
             . '<div style="font-family:\'Times New Roman\',Times,serif;font-size:24px;font-weight:700;letter-spacing:.04em;color:#0a0a0a">' . htmlspecialchars($ref) . '</div>'
             . ($subtitle ? '<div style="font-size:12px;color:#0a0a0a;margin-top:4px">' . htmlspecialchars($subtitle) . '</div>' : '')
             . '</div>';
    }

    /** Booking ID + Track Booking password, side by side — see refBox() above for the single-value version. */
    private static function credentialBox(string $ref, string $password): string {
        return '<table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:20px 0"><tr>'
             . '<td width="50%" style="background:#f7f7f5;border-left:4px solid #0a0a0a;padding:16px 18px">'
             . '<div style="font-size:9px;font-weight:700;letter-spacing:.16em;text-transform:uppercase;color:#0a0a0a;margin-bottom:6px">Booking ID</div>'
             . '<div style="font-family:\'Times New Roman\',Times,serif;font-size:19px;font-weight:700;letter-spacing:.03em;color:#0a0a0a">' . htmlspecialchars($ref) . '</div>'
             . '</td>'
             . '<td width="16"></td>'
             . '<td width="50%" style="background:#f7f7f5;border-left:4px solid #0a0a0a;padding:16px 18px">'
             . '<div style="font-size:9px;font-weight:700;letter-spacing:.16em;text-transform:uppercase;color:#0a0a0a;margin-bottom:6px">Track Booking Password</div>'
             . '<div style="font-family:\'Courier New\',monospace;font-size:19px;font-weight:700;letter-spacing:.06em;color:#0a0a0a">' . htmlspecialchars($password) . '</div>'
             . '</td>'
             . '</tr></table>';
    }

    private static function tableRow(string $label, string $value): string {
        return '<tr>'
             . '<td style="padding:7px 0;color:#0a0a0a;font-size:13px;width:38%;vertical-align:top">' . htmlspecialchars($label) . '</td>'
             . '<td style="padding:7px 0;font-size:13px;font-weight:600;color:#0a0a0a">' . $value . '</td>'
             . '</tr>';
    }

    private static function totalBox(float $grand, float $deposit, float $balance, string $currency = 'USD'): string {
        $depositPct = $grand > 0 ? round($deposit / $grand * 100) : 0;
        $balancePct = 100 - $depositPct;
        // Table, not flexbox — Outlook desktop (Word rendering engine) has
        // no flexbox support and would stack these instead of aligning
        // them side by side.
        return '<div style="margin-top:20px">'
             . '<table width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#0a0a0a"><tr>'
             . '<td style="padding:14px 20px;color:#ffffff;font-size:14px;font-weight:600">Grand Total</td>'
             . '<td align="right" style="padding:14px 20px;color:#ffffff;font-family:\'Times New Roman\',Times,serif;font-size:18px">' . $currency . ' $' . number_format($grand, 0) . '</td>'
             . '</tr></table>'
             . '<div style="background:#f0fdf4;border:1px solid #bbf7d0;padding:14px 20px;margin-top:1px">'
             . '<div style="font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#0a0a0a;margin-bottom:6px">Payment Schedule</div>'
             . '<div style="font-size:13px;color:#0a0a0a;margin-bottom:4px"><strong>Deposit (' . $depositPct . '%): $' . number_format($deposit, 0) . '</strong> — due to confirm your booking</div>'
             . '<div style="font-size:13px;color:#0a0a0a"><strong>Balance (' . $balancePct . '%): $' . number_format($balance, 0) . '</strong> — due 45 days before departure</div>'
             . '</div></div>';
    }

    private static function ctaButton(string $text, string $url, string $color = '#0a0a0a'): string {
        return '<a href="' . htmlspecialchars($url) . '" '
             . 'style="display:inline-block;background:' . $color . ';color:#ffffff;padding:13px 28px;'
             . 'font-weight:700;text-decoration:none;font-size:12px;letter-spacing:.1em;text-transform:uppercase;margin:4px 4px 4px 0">'
             . htmlspecialchars($text) . '</a>';
    }

    private static function waButton(string $text = 'Chat on WhatsApp', string $message = ''): string {
        $wa  = self::WA_NUMBER;
        $url = 'https://wa.me/' . $wa . ($message ? '?text=' . rawurlencode($message) : '');
        return self::ctaButton($text, $url, '#25D366');
    }

    private static function divider(): string {
        return '<hr style="border:none;border-top:1px solid #f3f4f6;margin:28px 0">';
    }

    public static function paymentBox(): string {
        $bank = defined('BANK_NAME') ? BANK_NAME : 'Your Bank';
        $acc  = defined('BANK_ACCOUNT_NAME') ? BANK_ACCOUNT_NAME : 'Safari Zangu Ventures';
        $no   = defined('BANK_ACCOUNT_NO')   ? BANK_ACCOUNT_NO   : 'Contact us for details';
        $sw   = defined('BANK_SWIFT')        ? BANK_SWIFT        : '';
        $pp   = defined('PAYPAL_EMAIL')      ? PAYPAL_EMAIL      : 'Contact us';

        return '<div style="margin:20px 0">'
             . '<div style="font-size:9px;font-weight:700;letter-spacing:.2em;text-transform:uppercase;color:#0a0a0a;border-bottom:1px solid #e5e7eb;padding-bottom:8px;margin-bottom:14px">Payment Methods</div>'
             . '<table width="100%" cellpadding="0" cellspacing="0" border="0"><tr valign="top">'
             . '<td style="width:50%;padding-right:12px">'
             . '<div style="border:1px solid #e5e7eb;padding:14px 16px">'
             . '<div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;margin-bottom:8px;color:#0a0a0a">Bank Transfer</div>'
             . '<div style="font-size:12px;line-height:1.9;color:#0a0a0a">'
             . 'Bank: <strong>' . htmlspecialchars($bank) . '</strong><br>'
             . 'Account: <strong>' . htmlspecialchars($acc) . '</strong><br>'
             . 'Number: <strong>' . htmlspecialchars($no) . '</strong>'
             . ($sw ? '<br>SWIFT: <strong>' . htmlspecialchars($sw) . '</strong>' : '')
             . '</div></div></td>'
             . '<td style="width:50%;padding-left:12px">'
             . '<div style="border:1px solid #e5e7eb;padding:14px 16px">'
             . '<div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;margin-bottom:8px;color:#0a0a0a">PayPal</div>'
             . '<div style="font-size:12px;line-height:1.9;color:#0a0a0a">PayPal: <strong>' . htmlspecialchars($pp) . '</strong></div>'
             . '</div></td>'
             . '</tr></table>'
             . '<p style="font-size:12px;color:#0a0a0a;margin:12px 0 0;line-height:1.7">Please include your reference number in the payment description.</p>'
             . '</div>';
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: booking_confirmation
    // Used by: php/book.php, php/convert_quotation.php
    // Sent to: guest
    // ══════════════════════════════════════════════════════════
    private static function tpl_booking_confirmation(array $v): array
    {
        // Sent once, by QuoteApproval::markPaymentReceived(), when the
        // deposit for an approved and sent quotation has been received.
        $name      = htmlspecialchars($v['client_name'] ?? $v['full_name'] ?? 'Guest');
        $ref       = $v['booking_ref'] ?? '';
        $package   = htmlspecialchars($v['package_name'] ?? 'Tanzania Safari');
        $date      = !empty($v['travel_date']) ? date('d F Y', strtotime($v['travel_date'])) : 'To be confirmed';
        $travelers = (int)($v['travelers'] ?? 1);
        $accLevel  = htmlspecialchars(ACCOMMODATION_LEVELS[$v['accommodation_level'] ?? ''] ?? ucwords(str_replace('_', ' ', (string)($v['accommodation_level'] ?? ''))));
        $total     = (float)($v['total_amount'] ?? 0);
        $paid      = (float)($v['amount_paid'] ?? 0);
        $balance   = max(0, round($total - $paid, 2));
        $trackUrl  = self::SITE_URL . '/track.php?ref=' . urlencode($ref);

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          We have received your payment, and your safari is <strong>confirmed</strong>. Thank you for choosing Safari Zangu Ventures.
        </p>
        " . self::refBox($ref, $package) . "
        " . self::sectionTitle('Your Confirmed Safari') . "
        <table width='100%' cellpadding='0' cellspacing='0' border='0' style='border-collapse:collapse'>
          " . self::tableRow('Package', '<strong>' . $package . '</strong>') . "
          " . self::tableRow('Accommodation', $accLevel) . "
          " . self::tableRow('Travelers', $travelers . ' person' . ($travelers !== 1 ? 's' : '')) . "
          " . self::tableRow('Travel Date', '<strong>' . $date . '</strong>') . "
          " . self::tableRow('Total', 'USD $' . number_format($total, 0)) . "
          " . self::tableRow('Received', 'USD $' . number_format($paid, 0)) . "
          " . self::tableRow('Balance', 'USD $' . number_format($balance, 0) . ($balance > 0 ? ' — due 45 days before departure' : '')) . "
        </table>
        <div style='text-align:center;margin:24px 0'>
          " . self::ctaButton('Track My Booking →', $trackUrl) . "
          " . self::waButton('WhatsApp Us', 'Hi Safari Zangu, about my confirmed booking ' . $ref) . "
        </div>";

        return [
            'subject' => 'Booking Confirmed — ' . $ref . ' | Safari Zangu Ventures',
            'title'   => 'Booking Confirmed',
            'preview' => 'Your deposit has been received and safari ' . $ref . ' is confirmed.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nWe have received your payment and booking {$ref} is confirmed.\nPackage: {$package}\nTravel date: {$date}\nReceived: USD \$" . number_format($paid, 0) . "\nBalance: USD \$" . number_format($balance, 0) . "\n\nTrack your booking: {$trackUrl}\n\nSafari Zangu Ventures · " . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: booking_request_received
    // Used by: App\Services\BookingIntake (public and agent bookings)
    // Sent to: guest, the moment they submit. No PDFs, no payment request:
    // the quotation follows once a planner has reviewed it and the team
    // has approved it.
    // ══════════════════════════════════════════════════════════
    private static function tpl_booking_request_received(array $v): array
    {
        $name     = htmlspecialchars($v['client_name'] ?? 'Guest');
        $ref      = $v['booking_ref'] ?? '';
        $password = $v['tracking_password'] ?? '';
        $package  = htmlspecialchars($v['package_name'] ?? 'Tanzania Safari');
        $date     = !empty($v['travel_date']) ? date('d F Y', strtotime($v['travel_date'])) : 'To be confirmed';
        $travelers = (int)($v['travelers'] ?? 1);
        $accLevel = htmlspecialchars(ACCOMMODATION_LEVELS[$v['accommodation_level'] ?? ''] ?? '');
        $estimate = (float)($v['estimate_total'] ?? 0);
        $partial  = !empty($v['estimate_partial']);
        $hours    = (int)($v['review_hours'] ?? 24);
        $trackUrl = self::SITE_URL . '/track.php?ref=' . urlencode($ref);

        $estimateRow = $estimate > 0
            ? 'USD $' . number_format($estimate, 0) . ' <span style="font-weight:400">(estimate' . ($partial ? ', partial' : '') . ', not a final price)</span>'
            : 'Price on request';

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Thank you. We have received your safari request. A safari planner will check lodges, vehicles and rates for your dates personally, and send your quotation and day-by-day itinerary within <strong>{$hours} hours</strong>. Nothing is booked or charged yet.
        </p>
        " . ($password ? self::credentialBox($ref, $password) : self::refBox($ref)) . "
        " . self::sectionTitle('Your Request') . "
        <table width='100%' cellpadding='0' cellspacing='0' border='0' style='border-collapse:collapse'>
          " . self::tableRow('Package', '<strong>' . $package . '</strong>') . "
          " . ($accLevel ? self::tableRow('Accommodation', $accLevel) : '') . "
          " . self::tableRow('Travelers', $travelers . ' person' . ($travelers !== 1 ? 's' : '')) . "
          " . self::tableRow('Travel Date', $date) . "
          " . self::tableRow('Estimate', $estimateRow) . "
        </table>
        <p style='font-size:13px;line-height:1.75;color:#0a0a0a;margin:20px 0 0'>
          You can follow your request on the Track Booking page with the Booking ID and password above. Keep this email: the password is shown only once.
        </p>
        <div style='text-align:center;margin:20px 0'>
          " . self::ctaButton('Track My Request →', $trackUrl) . "
          " . self::waButton('Continue on WhatsApp', 'Hi Safari Zangu, about my safari request ' . $ref) . "
        </div>";

        return [
            'subject' => 'Request Received — ' . $ref . ' | Safari Zangu Ventures',
            'title'   => 'Request Received',
            'preview' => 'We have your safari request ' . $ref . '. A planner will send your quotation within ' . $hours . ' hours.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nWe have received your safari request. A safari planner will review it personally and send your quotation within {$hours} hours. Nothing is booked or charged yet.\n\nBooking ID: {$ref}\n" . ($password ? "Track Booking Password: {$password}\n" : '') . "Package: {$package}\nTravel date: {$date}\nEstimate: " . ($estimate > 0 ? 'USD $' . number_format($estimate, 0) . ' (estimate, not a final price)' : 'Price on request') . "\n\nTrack: {$trackUrl}\n\nSafari Zangu Ventures · " . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: quotation_ready
    // Used by: App\Services\QuoteApproval::send(), after approval only
    // Sent to: guest, with the approved Quotation + Itinerary PDFs
    // ══════════════════════════════════════════════════════════
    private static function tpl_quotation_ready(array $v): array
    {
        $name    = htmlspecialchars($v['client_name'] ?? 'Guest');
        $ref     = $v['quote_ref'] ?? '';
        $total   = (float)($v['grand_total'] ?? 0);
        $deposit = (float)($v['deposit_amount'] ?? 0);
        $valid   = !empty($v['valid_until']) ? date('d F Y', strtotime($v['valid_until'])) : '';
        $url     = (string)($v['accept_url'] ?? '');
        $pdfs    = !empty($v['has_pdfs']);

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Your safari quotation is ready. Our team has checked it for your dates" . ($pdfs ? ", and the quotation and day-by-day itinerary are attached as PDFs" : '') . ".
        </p>
        " . self::refBox($ref, $valid ? 'Valid until ' . $valid : '') . "
        <table width='100%' cellpadding='0' cellspacing='0' border='0' style='border-collapse:collapse'>
          " . self::tableRow('Total', '<strong>USD $' . number_format($total, 0) . '</strong>') . "
          " . self::tableRow('Deposit to confirm', 'USD $' . number_format($deposit, 0)) . "
        </table>
        <p style='font-size:13px;line-height:1.75;color:#0a0a0a;margin:20px 0 0'>
          View your quotation online, and when you are happy, accept it and pay the deposit to confirm your dates. Final lodges are confirmed by our team, or similar if one is full.
        </p>
        <div style='text-align:center;margin:20px 0'>
          " . ($url ? self::ctaButton('View, Accept and Pay Deposit →', $url) : '') . "
          " . self::waButton('Questions? WhatsApp Us', 'Hi Safari Zangu, about quotation ' . $ref) . "
        </div>";

        return [
            'subject' => 'Your Safari Quotation ' . $ref . ' | Safari Zangu Ventures',
            'title'   => 'Your Quotation',
            'preview' => 'Your safari quotation ' . $ref . ' is ready to view and accept.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nYour safari quotation {$ref} is ready.\nTotal: USD \$" . number_format($total, 0) . "\nDeposit to confirm: USD \$" . number_format($deposit, 0) . ($valid ? "\nValid until: {$valid}" : '') . "\n\nView, accept and pay the deposit: {$url}\n\nSafari Zangu Ventures · " . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEAM TEMPLATES: review_assigned, review_unassigned_admin,
    // review_overdue_admin, payment_before_approval_admin
    // ══════════════════════════════════════════════════════════
    private static function teamUrl(array $v): string
    {
        return self::SITE_URL . '/admin/review_queue.php';
    }

    private static function tpl_review_assigned(array $v): array
    {
        $who  = htmlspecialchars($v['planner_name'] ?? 'there');
        $ref  = htmlspecialchars($v['ref'] ?? '');
        $cli  = htmlspecialchars($v['client_name'] ?? '');
        $kind = ($v['entity'] ?? '') === 'custom_request' ? 'custom safari request' : 'booking request';
        $h    = (int)($v['review_hours'] ?? 24);
        $html = "<p style='font-size:14px'>Hi {$who},</p><p style='font-size:14px;line-height:1.7'>You have been assigned a new {$kind}, <strong>{$ref}</strong>, from {$cli}. Please review it within {$h} hours.</p>"
              . "<div style='margin:20px 0'>" . self::ctaButton('Open the review queue', self::teamUrl($v)) . "</div>";
        return ['subject' => "New {$kind} {$ref} assigned to you", 'title' => 'New Request Assigned', 'html' => $html];
    }

    private static function tpl_review_unassigned_admin(array $v): array
    {
        $ref = htmlspecialchars($v['ref'] ?? '');
        $html = "<p style='font-size:14px;line-height:1.7'>Request <strong>{$ref}</strong> from " . htmlspecialchars($v['client_name'] ?? '') . " could not be assigned: no active planners are set up. Mark at least one team member as a planner in Users, then assign it from the review queue.</p>"
              . "<div style='margin:20px 0'>" . self::ctaButton('Open the review queue', self::teamUrl($v)) . "</div>";
        return ['subject' => "Unassigned request {$ref}: no planners set up", 'title' => 'Request Not Assigned', 'html' => $html];
    }

    private static function tpl_review_overdue_admin(array $v): array
    {
        $rows = '';
        foreach (($v['items'] ?? []) as $it) {
            $rows .= self::tableRow((string)$it['ref'], htmlspecialchars((string)$it['client_name']) . ' — ' . htmlspecialchars((string)$it['planner']) . ' — due ' . htmlspecialchars((string)$it['due']));
        }
        $n = count($v['items'] ?? []);
        $html = "<p style='font-size:14px;line-height:1.7'>{$n} request" . ($n !== 1 ? 's have' : ' has') . " passed the review deadline without a first review:</p>"
              . "<table width='100%' cellpadding='0' cellspacing='0' border='0'>{$rows}</table>"
              . "<div style='margin:20px 0'>" . self::ctaButton('Open the review queue', self::teamUrl($v)) . "</div>";
        return ['subject' => "{$n} request" . ($n !== 1 ? 's' : '') . ' overdue for review', 'title' => 'Overdue Reviews', 'html' => $html];
    }

    private static function tpl_payment_before_approval_admin(array $v): array
    {
        $ref = htmlspecialchars($v['booking_ref'] ?? '');
        $html = "<p style='font-size:14px;line-height:1.7'>A payment of <strong>USD $" . number_format((float)($v['amount_paid'] ?? 0), 2) . "</strong> was recorded on booking <strong>{$ref}</strong> (" . htmlspecialchars($v['client_name'] ?? '') . ", via " . htmlspecialchars($v['source'] ?? '') . "), but its quotation has not been approved and sent yet. The payment is saved. The booking will confirm automatically once its quotation is approved and sent.</p>"
              . "<div style='margin:20px 0'>" . self::ctaButton('Open the review queue', self::teamUrl($v)) . "</div>";
        return ['subject' => "Payment received before approval: {$ref}", 'title' => 'Payment Before Approval', 'html' => $html];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: booking_reminder_deposit
    // Used by: php/process_reminders.php (type='deposit_due')
    // Sent to: guest, 48 hours after booking
    // ══════════════════════════════════════════════════════════
    private static function tpl_booking_reminder_deposit(array $v): array
    {
        $name    = htmlspecialchars($v['client_name']  ?? 'Guest');
        $ref     = $v['booking_ref']  ?? '';
        $package = htmlspecialchars($v['package_name'] ?? 'Tanzania Safari');
        $deposit = (float)($v['deposit_amount'] ?? 0);
        $waMsg   = 'Hi Safari Zangu, I\'m contacting you about my deposit for booking ' . $ref;

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          This is a friendly reminder that your deposit payment of <strong>USD \$" . number_format($deposit, 0) . "</strong> is due to confirm your safari dates for booking <strong>{$ref}</strong>.
        </p>

        <div style='background:#fef3e2;border:1px solid #fcd34d;padding:18px 20px;margin:20px 0'>
          <div style='font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#0a0a0a;margin-bottom:6px'>Action Required</div>
          <div style='font-size:14px;font-weight:700;color:#0a0a0a'>Deposit of USD \$" . number_format($deposit, 0) . " due now</div>
          <div style='font-size:12px;color:#0a0a0a;margin-top:4px'>Your dates are not confirmed until the deposit is received.</div>
        </div>

        " . self::refBox($ref, $package) . "
        " . self::paymentBox() . "
        " . self::divider() . "
        <div style='text-align:center;margin:20px 0'>
          " . self::waButton('Confirm Payment on WhatsApp', $waMsg) . "
        </div>";

        return [
            'subject' => 'Deposit Due — ' . $ref . ' | Safari Zangu Ventures',
            'title'   => 'Deposit Reminder',
            'preview' => 'Your deposit is due to secure your safari dates.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nYour deposit of USD \$" . number_format($deposit, 0) . " is due for booking {$ref} ({$package}).\n\nPlease arrange payment to confirm your dates.\n\nWhatsApp: " . self::CONTACT_PHONE . "\nEmail: " . self::CONTACT_EMAIL,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: booking_reminder_balance
    // Used by: php/process_reminders.php (type='balance_due')
    // Sent to: guest, 45 days before travel
    // ══════════════════════════════════════════════════════════
    private static function tpl_booking_reminder_balance(array $v): array
    {
        $name    = htmlspecialchars($v['client_name']  ?? 'Guest');
        $ref     = $v['booking_ref']  ?? '';
        $package = htmlspecialchars($v['package_name'] ?? 'Tanzania Safari');
        $date    = !empty($v['travel_date']) ? date('d F Y', strtotime($v['travel_date'])) : '';
        $balance = (float)($v['balance_due'] ?? 0);
        $waMsg   = 'Hi Safari Zangu, I\'m contacting about my balance payment for booking ' . $ref;

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Your safari is 45 days away — how exciting! This is a reminder that your balance payment is now due to finalise your booking.
        </p>

        <div style='background:#fef3e2;border:1px solid #fcd34d;padding:18px 20px;margin:20px 0'>
          <div style='font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#0a0a0a;margin-bottom:6px'>Balance Due</div>
          <div style='font-size:14px;font-weight:700;color:#0a0a0a'>USD \$" . number_format($balance, 0) . "</div>
          <div style='font-size:12px;color:#0a0a0a;margin-top:4px'>Travel date: <strong>{$date}</strong></div>
        </div>

        " . self::refBox($ref, $package) . "
        " . self::paymentBox() . "
        " . self::divider() . "
        <div style='text-align:center;margin:20px 0'>
          " . self::waButton('Contact Us on WhatsApp', $waMsg) . "
        </div>";

        return [
            'subject' => 'Balance Due — ' . $ref . ' | Safari Zangu Ventures',
            'title'   => 'Balance Payment Reminder',
            'preview' => 'Your safari is 45 days away — your balance payment is now due.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nYour balance of USD \$" . number_format($balance, 0) . " is due for booking {$ref}.\nTravel date: {$date}\n\nSafari Zangu Ventures · " . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: booking_reminder_departure
    // Used by: php/process_reminders.php (type='departure')
    // Sent to: guest, 7 days before travel
    // ══════════════════════════════════════════════════════════
    private static function tpl_booking_reminder_departure(array $v): array
    {
        $name    = htmlspecialchars($v['client_name']  ?? 'Guest');
        $ref     = $v['booking_ref']  ?? '';
        $package = htmlspecialchars($v['package_name'] ?? 'Tanzania Safari');
        $date    = !empty($v['travel_date']) ? date('d F Y', strtotime($v['travel_date'])) : '';

        $checklist = [
            'Valid passport (6+ months validity from travel date)',
            'Tanzania entry visa — USD 50, available on arrival or e-visa online',
            'Yellow fever vaccination certificate (required for entry)',
            'Travel insurance with emergency medical evacuation cover',
            'Safari-appropriate clothing (neutral colours — khaki, olive, beige)',
            'Binoculars and camera with spare batteries/memory cards',
            'Insect repellent (DEET 30%+) and SPF 50 sunscreen',
            'Any prescription medications in original packaging',
            'USD cash for tips (guide USD 20–30/day, lodge staff USD 5–10/day)',
        ];

        $checklistHtml = '';
        foreach ($checklist as $item) {
            $checklistHtml .= '<tr><td style="padding:7px 0;font-size:13px;color:#0a0a0a;border-bottom:1px solid #f3f4f6">&#10003;&nbsp; ' . htmlspecialchars($item) . '</td></tr>';
        }

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Your Tanzania safari begins in <strong>7 days</strong> — we can't wait to welcome you to Africa! Here's everything you need to know before you travel.
        </p>

        <div style='background:#0a0a0a;color:#ffffff;padding:18px 20px;margin-bottom:20px'>
          <div style='font-size:11px;font-weight:700;letter-spacing:.15em;text-transform:uppercase;color:rgba(255,255,255,.5);margin-bottom:4px'>Your departure</div>
          <div style='font-family:\"Times New Roman\",Times,serif;font-size:20px'>{$date}</div>
          <div style='font-size:12px;color:rgba(255,255,255,.5);margin-top:2px'>{$ref} &middot; {$package}</div>
        </div>

        " . self::sectionTitle('Pre-Departure Checklist') . "
        <table width='100%' cellpadding='0' cellspacing='0' border='0'>
          {$checklistHtml}
        </table>

        " . self::divider() . "

        " . self::sectionTitle('On Arrival in Arusha') . "
        <p style='font-size:13px;line-height:1.75;color:#0a0a0a;margin:0 0 12px'>
          Your Safari Zangu guide will meet you at <strong>Kilimanjaro International Airport (JRO)</strong>. Look for a board with your name or our logo. WhatsApp us when you land if you have any trouble.
        </p>
        <div style='text-align:center;margin:20px 0'>
          " . self::waButton('WhatsApp Your Guide', 'Hi Safari Zangu, I\'m arriving soon for booking ' . $ref) . "
        </div>";

        return [
            'subject' => 'Your Safari Departs in 7 Days — ' . $ref . ' | Safari Zangu Ventures',
            'title'   => 'Departure Reminder',
            'preview' => 'Your Tanzania safari is 7 days away. Here\'s your pre-departure checklist.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nYour safari ({$ref}) departs in 7 days on {$date}.\n\nPre-departure checklist:\n- Valid passport (6+ months)\n- Tanzania visa (USD 50 on arrival)\n- Yellow fever certificate\n- Travel insurance\n- Neutral safari clothing\n- Binoculars, camera\n- Insect repellent + sunscreen\n- Medications\n- USD cash for tips\n\nWhatsApp us: " . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: booking_reminder_posttrip
    // Used by: php/process_reminders.php (type='post_trip')
    // Sent to: guest, 3 days after return
    // ══════════════════════════════════════════════════════════
    private static function tpl_booking_reminder_posttrip(array $v): array
    {
        $name    = htmlspecialchars($v['client_name']  ?? 'Guest');
        $ref     = $v['booking_ref']  ?? '';
        $package = htmlspecialchars($v['package_name'] ?? 'Tanzania Safari');

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          We hope you're home safely and still dreaming of the Serengeti sunsets. It was a privilege to host your Tanzania safari ({$ref}) and we'd love to hear how it went.
        </p>

        " . self::sectionTitle('Share Your Experience') . "
        <p style='font-size:13px;line-height:1.75;color:#0a0a0a;margin:0 0 16px'>
          Your feedback helps us improve and lets future travellers know what to expect. Even a few words make a big difference.
        </p>

        <div style='text-align:center;margin-bottom:16px'>
          " . self::ctaButton('Leave Quick Feedback for Us', self::SITE_URL . '/review.php?ref=' . urlencode($ref)) . "
        </div>
        <p style='font-size:11px;color:#0a0a0a;text-align:center;margin:0 0 20px'>Takes under 2 minutes — or use one of the public review sites below.</p>

        <table width='100%' cellpadding='0' cellspacing='0' border='0'><tr valign='top'>
          <td style='width:50%;padding-right:8px'>
            <div style='border:1px solid #e5e7eb;padding:16px;text-align:center'>
              <div style='font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;margin-bottom:8px'>Google Review</div>
              <a href='https://g.page/safari-zangu-ventures/review' style='display:inline-block;background:#4285F4;color:#fff;padding:8px 16px;font-size:11px;font-weight:700;text-decoration:none;letter-spacing:.06em;text-transform:uppercase'>Leave Review →</a>
            </div>
          </td>
          <td style='width:50%;padding-left:8px'>
            <div style='border:1px solid #e5e7eb;padding:16px;text-align:center'>
              <div style='font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;margin-bottom:8px'>TripAdvisor</div>
              <a href='https://www.tripadvisor.com/Attraction_Review-safari-zangu' style='display:inline-block;background:#34E0A1;color:#0a0a0a;padding:8px 16px;font-size:11px;font-weight:700;text-decoration:none;letter-spacing:.06em;text-transform:uppercase'>Leave Review →</a>
            </div>
          </td>
        </tr></table>

        " . self::divider() . "

        <div style='background:#f7f7f5;border:1px solid #e5e7eb;padding:20px;margin-top:8px'>
          <div style='font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;margin-bottom:8px'>Plan Your Next Adventure</div>
          <p style='font-size:13px;line-height:1.75;color:#0a0a0a;margin:0 0 12px'>
            Most of our guests return within 3 years — Tanzania only reveals a little of itself on the first visit. Ask us about our loyalty discount for returning clients.
          </p>
          " . self::ctaButton('Explore Our Packages', self::SITE_URL . '/packages.php') . "
          " . self::waButton('Chat About Next Trip', 'Hi Safari Zangu, I\'d like to plan another safari. My last booking was ' . $ref) . "
        </div>";

        return [
            'subject' => 'How Was Your Safari? — ' . $ref . ' | Safari Zangu Ventures',
            'title'   => 'Post-Trip Feedback',
            'preview' => 'We hope you\'re home safely! We\'d love to hear about your Tanzania safari experience.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nWe hope you're home safely after your Tanzania safari ({$ref})!\n\nWe'd love your feedback. Please leave a Google or TripAdvisor review — it takes 2 minutes and helps future travellers enormously.\n\nThank you for travelling with Safari Zangu Ventures. We hope to see you again.\n\n" . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: booking_reminder_winback
    // Used by: api/cron/process_reminders.php (type='win_back')
    // Sent to: guest, 6 months after their last trip — only if the
    // cron's own repeat-booking check confirms they haven't already
    // booked again (see process_reminders.php for that check).
    // ══════════════════════════════════════════════════════════
    private static function tpl_booking_reminder_winback(array $v): array
    {
        $name    = htmlspecialchars($v['client_name']  ?? 'Guest');
        $ref     = $v['booking_ref']  ?? '';
        $package = htmlspecialchars($v['package_name'] ?? 'Tanzania Safari');

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          It's been a while since your {$package} with us ({$ref}) — we hope Tanzania has stayed with you as much as it's stayed with us. Returning guests hold a special place with Safari Zangu, and we'd love to help you plan the next trip.
        </p>

        " . self::sectionTitle('Returning Guest Benefits') . "
        <p style='font-size:13px;line-height:1.75;color:#0a0a0a;margin:0 0 16px'>
          As someone who's already travelled with us, you're eligible for returning-guest pricing on your next booking — reply to this email or get in touch and we'll talk you through it.
        </p>

        " . self::ctaButton('Explore New Itineraries', self::SITE_URL . '/packages.php') . "
        " . self::waButton('Chat About My Next Trip', 'Hi Safari Zangu, I travelled with you before (' . $ref . ') and I\'d like to plan another safari.') . "

        " . self::divider() . "
        <p style='font-size:12px;color:#0a0a0a;margin-top:8px'>
          If you'd rather not hear about future trips, just reply and let us know — we'll only ever reach out about this once.
        </p>";

        return [
            'subject' => "We'd Love to Welcome You Back — Safari Zangu Ventures",
            'title'   => 'Welcome Back',
            'preview' => 'It\'s been a while — returning-guest pricing is waiting whenever you\'re ready for your next safari.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nIt's been a while since your {$package} with us ({$ref}). As a returning guest, you're eligible for returning-guest pricing on your next booking — reply to this email or get in touch and we'll talk you through it.\n\nExplore itineraries: " . self::SITE_URL . "/packages.php\n\n" . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: quotation_sent
    // Used by: php/quotation_email.php
    // Sent to: guest (prospective client)
    // ══════════════════════════════════════════════════════════
    private static function tpl_quotation_sent(array $v): array
    {
        $name      = htmlspecialchars($v['client_name']  ?? 'Guest');
        $ref       = $v['quote_ref']     ?? '';
        $package   = htmlspecialchars($v['package_name'] ?? 'Tanzania Safari');
        $grand     = (float)($v['grand_total']   ?? 0);
        $deposit   = (float)($v['deposit_amount']?? round($grand * 0.3, 2));
        $balance   = (float)($v['balance_due']   ?? round($grand - $deposit, 2));
        $perPerson = (float)($v['per_person']    ?? 0);
        $valid     = !empty($v['valid_until']) ? date('d F Y', strtotime($v['valid_until'])) : date('d F Y', strtotime('+14 days'));
        $adults    = (int)($v['adults']    ?? 2);
        $children  = (int)($v['children'] ?? 0);
        $duration  = (int)($v['duration_days'] ?? 5);
        $startDate = !empty($v['start_date']) ? date('d F Y', strtotime($v['start_date'])) : 'Flexible';
        $accLevel  = ucwords(str_replace(['_','-'], ' ', $v['accommodation_level'] ?? 'Mid-Range'));
        $notes     = $v['notes'] ?? '';
        $lineItems = $v['line_items'] ?? [];

        // Build destinations string
        $dests = $v['destinations'] ?? [];
        if (is_string($dests)) $dests = json_decode($dests, true) ?: [$dests];
        $destStr = !empty($dests) ? implode(' → ', $dests) : 'Tanzania';

        // Line items table
        $liHtml = '';
        if (!empty($lineItems)) {
            foreach ($lineItems as $item) {
                $liHtml .= '<tr>'
                  . '<td style="padding:8px 12px;border-bottom:1px solid #f3f4f6;font-size:13px">' . htmlspecialchars($item['description'] ?? $item['desc'] ?? '') . '</td>'
                  . '<td style="padding:8px 12px;border-bottom:1px solid #f3f4f6;font-size:12px;color:#0a0a0a;text-align:center">' . htmlspecialchars($item['quantity_str'] ?? $item['qty'] ?? '1') . '</td>'
                  . '<td style="padding:8px 12px;border-bottom:1px solid #f3f4f6;font-size:13px;font-weight:600;text-align:right">$' . number_format((float)($item['amount'] ?? 0), 0) . '</td>'
                  . '</tr>';
            }
        }

        $waMsg  = 'Hi Safari Zangu, I\'d like to accept quotation ' . $ref . '.';
        $mailto = self::CONTACT_EMAIL;

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Thank you for your enquiry with Safari Zangu Ventures. Please find your personalised safari quotation below, carefully prepared based on your requirements.
        </p>

        " . self::refBox($ref, 'Valid until ' . $valid) . "

        " . self::sectionTitle('Safari Overview') . "
        <table width='100%' cellpadding='0' cellspacing='0' border='0' style='border-collapse:collapse'>
          " . self::tableRow('Destination',    $destStr) . "
          " . self::tableRow('Duration',       $duration . ' days / ' . max(0, $duration - 1) . ' nights') . "
          " . self::tableRow('Start Date',     $startDate) . "
          " . self::tableRow('Travelers',      $adults . ' adult' . ($adults !== 1 ? 's' : '') . ($children > 0 ? ' + ' . $children . ' child' . ($children !== 1 ? 'ren' : '') : '')) . "
          " . self::tableRow('Accommodation',  $accLevel) . "
        </table>

        " . (!empty($liHtml) ? self::sectionTitle('Cost Breakdown') . "
        <table width='100%' cellpadding='0' cellspacing='0' border='0'>
          <thead>
            <tr style='border-bottom:2px solid #0a0a0a'>
              <th style='padding:8px 12px;text-align:left;font-size:9px;letter-spacing:.15em;text-transform:uppercase;color:#0a0a0a'>Description</th>
              <th style='padding:8px 12px;text-align:center;font-size:9px;letter-spacing:.15em;text-transform:uppercase;color:#0a0a0a'>Quantity</th>
              <th style='padding:8px 12px;text-align:right;font-size:9px;letter-spacing:.15em;text-transform:uppercase;color:#0a0a0a'>Amount</th>
            </tr>
          </thead>
          <tbody>{$liHtml}</tbody>
        </table>" : '') . "

        " . self::totalBox($grand, $deposit, $balance) . "

        " . ($perPerson > 0 ? "<p style='font-size:13px;color:#0a0a0a;text-align:right;margin:4px 0 20px'>USD \$" . number_format($perPerson, 0) . " per person</p>" : '') . "

        " . self::paymentBox() . "

        " . (!empty($notes) ? self::sectionTitle('Notes & Inclusions') . "
        <div style='border:1px solid #e5e7eb;padding:16px;background:#f9f9f8;font-size:13px;line-height:1.8;white-space:pre-wrap'>" . htmlspecialchars($notes) . "</div>" : '') . "

        " . self::divider() . "

        <p style='font-size:13px;line-height:1.75;color:#0a0a0a;margin:0 0 16px;text-align:center'>
          <strong>Ready to confirm your safari?</strong> Reply to accept or WhatsApp us directly.
        </p>
        <div style='text-align:center;margin:20px 0'>
          " . self::waButton('Accept on WhatsApp', $waMsg) . "
          " . self::ctaButton('Reply by Email', 'mailto:' . $mailto . '?subject=' . rawurlencode('Re: Quotation ' . $ref)) . "
        </div>

        <p style='font-size:11px;color:#0a0a0a;text-align:center;margin:16px 0 0'>
          This quotation is valid until <strong>{$valid}</strong> and subject to availability.
        </p>";

        return [
            'subject' => 'Your Safari Quotation ' . $ref . ' — Safari Zangu Ventures',
            'title'   => 'Safari Quotation',
            'preview' => 'Your personalised Tanzania safari quotation is ready. Grand total: USD $' . number_format($grand, 0) . '.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nYour safari quotation {$ref} is ready.\n\nPackage: {$package}\nDuration: {$duration} days / " . max(0, $duration - 1) . " nights\nGrand Total: USD \$" . number_format($grand, 0) . "\nPer Person: USD \$" . number_format($perPerson, 0) . "\nValid Until: {$valid}\n\nWhatsApp us to confirm: " . self::CONTACT_PHONE . "\n\nSafari Zangu Ventures",
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: quotation_accepted
    // Used by: admin/quotations.php when status changed to 'accepted'
    // Sent to: guest
    // ══════════════════════════════════════════════════════════
    private static function tpl_quotation_accepted(array $v): array
    {
        $name    = htmlspecialchars($v['client_name'] ?? 'Guest');
        $ref     = $v['quote_ref'] ?? '';
        $bref    = (string)($v['booking_ref'] ?? '');
        $pwd     = (string)($v['tracking_password'] ?? '');
        $deposit = (float)($v['deposit_amount'] ?? 0);
        $payUrl  = (string)($v['pay_url'] ?? '');
        $open    = !array_key_exists('payment_open', $v) || !empty($v['payment_open']);
        $waMsg   = 'Hi Safari Zangu, about ' . ($bref ?: 'quotation ' . $ref);

        $next = $open
            ? "Pay the deposit of USD \$" . number_format($deposit, 0) . " to confirm your booking"
            : "Our team will send your payment details once your quotation is finalised";
        $nextSub = $open
            ? 'Your booking is confirmed when the deposit is received. We email you as soon as it is.'
            : 'You do not need to pay anything yet.';

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Thank you for accepting quotation <strong>" . htmlspecialchars($ref) . "</strong>." . ($bref ? " Your booking reference is below." : '') . "
        </p>
        <div style='background:#f7f7f5;border-left:4px solid #0a0a0a;padding:18px 20px;margin:20px 0'>
          <div style='font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#0a0a0a;margin-bottom:6px'>Next Step</div>
          <div style='font-size:14px;font-weight:700;color:#0a0a0a'>{$next}</div>
          <div style='font-size:12px;color:#0a0a0a;margin-top:4px'>{$nextSub}</div>
        </div>
        " . ($bref && $pwd ? self::credentialBox($bref, $pwd) : self::refBox($bref ?: $ref)) . "
        " . ($open ? self::paymentBox() : '') . "
        " . self::divider() . "
        <div style='text-align:center;margin:20px 0'>
          " . ($open && $payUrl ? self::ctaButton('Pay Deposit Online →', $payUrl) : '') . "
          " . self::waButton('Questions? WhatsApp Us', $waMsg) . "
        </div>";

        return [
            'subject' => 'Quotation Accepted: Next Steps | Safari Zangu Ventures',
            'title'   => 'Quotation Accepted',
            'preview' => 'Thank you for accepting quotation ' . $ref . '.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nThank you for accepting quotation {$ref}." . ($bref ? "\nBooking reference: {$bref}" : '') . ($pwd ? "\nTrack Booking password: {$pwd}" : '')
                       . "\n\n" . ($open ? "Pay the deposit of USD \$" . number_format($deposit, 0) . " to confirm your booking." . ($payUrl ? "\nPay online: {$payUrl}" : '') : 'You do not need to pay anything yet.')
                       . "\n\nSafari Zangu Ventures · " . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: quotation_expired
    // Used by: scheduled cron / admin manual action
    // Sent to: guest
    // ══════════════════════════════════════════════════════════
    private static function tpl_quotation_expired(array $v): array
    {
        $name = htmlspecialchars($v['client_name'] ?? 'Guest');
        $ref  = $v['quote_ref'] ?? '';

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Your safari quotation <strong>{$ref}</strong> has expired. Prices and availability change with the seasons, but we'd love to prepare a fresh proposal for you.
        </p>

        <div style='background:#f7f7f5;border:1px solid #e5e7eb;padding:20px;text-align:center'>
          <p style='font-size:13px;color:#0a0a0a;margin:0 0 16px'>Ready to re-enquire? We'll have a new quotation ready within 24 hours.</p>
          " . self::ctaButton('Request New Quotation', self::SITE_URL . '/contact.php') . "
          " . self::waButton('WhatsApp Us Now', 'Hi Safari Zangu, my quotation ' . $ref . ' has expired. Could you prepare a new one?') . "
        </div>";

        return [
            'subject' => 'Your Quotation Has Expired — Safari Zangu Ventures',
            'title'   => 'Quotation Expired',
            'preview' => 'Your quotation ' . $ref . ' has expired. Request a fresh proposal.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nYour quotation {$ref} has expired. Request a new one at " . self::SITE_URL . "/contact.php or WhatsApp " . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: contact_acknowledgement
    // Used by: php/contact.php (auto-reply to guest)
    // Sent to: guest
    // ══════════════════════════════════════════════════════════
    private static function tpl_contact_acknowledgement(array $v): array
    {
        $name    = htmlspecialchars($v['client_name'] ?? $v['name'] ?? 'Guest');
        $subject = htmlspecialchars($v['subject'] ?? 'your enquiry');

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Thank you for contacting Safari Zangu Ventures. We've received your message about <em>\"{$subject}\"</em> and will respond within <strong>24 hours</strong>.
        </p>

        <div style='background:#f7f7f5;border:1px solid #e5e7eb;padding:20px;margin:20px 0'>
          <div style='font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;margin-bottom:12px'>While You Wait</div>
          <p style='font-size:13px;line-height:1.75;color:#0a0a0a;margin:0 0 12px'>
            For a faster response, WhatsApp us directly — our team is available 7 days a week during East Africa business hours (GMT+3).
          </p>
          " . self::waButton('WhatsApp Us Now', 'Hi Safari Zangu, I sent an enquiry and wanted to follow up.') . "
        </div>

        " . self::divider() . "

        <div style='text-align:center;margin:20px 0'>
          " . self::ctaButton('Browse Our Packages', self::SITE_URL . '/packages.php') . "
        </div>

        <p style='font-size:12px;color:#0a0a0a;line-height:1.7;margin:20px 0 0'>
          This is an automated confirmation of your message. Please do not reply to this email — use the WhatsApp link above or email us at <a href='mailto:" . self::CONTACT_EMAIL . "' style='color:#0a0a0a'>" . self::CONTACT_EMAIL . "</a>.
        </p>";

        return [
            'subject' => 'We\'ve Received Your Message — Safari Zangu Ventures',
            'title'   => 'Message Received',
            'preview' => 'Thank you for contacting Safari Zangu Ventures. We\'ll respond within 24 hours.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nThank you for contacting Safari Zangu Ventures. We've received your message and will respond within 24 hours.\n\nFor faster response, WhatsApp us: " . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: contact_admin_notification
    // Used by: php/contact.php (notify admin of new message)
    // Sent to: admin
    // ══════════════════════════════════════════════════════════
    private static function tpl_contact_admin_notification(array $v): array
    {
        $name    = htmlspecialchars($v['client_name'] ?? $v['name'] ?? '');
        $email   = htmlspecialchars($v['client_email'] ?? $v['email'] ?? '');
        $phone   = htmlspecialchars($v['phone'] ?? '');
        $subject = htmlspecialchars($v['subject'] ?? 'General Enquiry');
        $message = nl2br(htmlspecialchars($v['message'] ?? ''));
        $adminUrl = (defined('APP_URL') ? APP_URL : 'https://www.safarizanguven.com') . '/admin/contact_messages.php';

        $html = "
        <p style='font-size:14px;margin:0 0 16px;font-weight:600'>New Contact Form Submission</p>

        " . self::sectionTitle('Contact Details') . "
        <table width='100%' cellpadding='0' cellspacing='0' border='0' style='border-collapse:collapse'>
          " . self::tableRow('Name',    $name) . "
          " . self::tableRow('Email',   '<a href=\"mailto:' . $email . '\" style=\"color:#0a0a0a\">' . $email . '</a>') . "
          " . self::tableRow('Phone',   $phone ?: '—') . "
          " . self::tableRow('Subject', $subject) . "
        </table>

        " . self::sectionTitle('Message') . "
        <div style='border:1px solid #e5e7eb;padding:16px;background:#f9f9f8;font-size:13px;line-height:1.8'>{$message}</div>

        " . self::divider() . "
        <div style='text-align:center;margin:16px 0'>
          " . self::ctaButton('View in Admin →', $adminUrl) . "
          <a href='mailto:{$email}?subject=" . rawurlencode('Re: ' . strip_tags($subject)) . "' style='display:inline-block;background:#f3f4f6;color:#0a0a0a;padding:13px 28px;font-weight:700;text-decoration:none;font-size:12px;letter-spacing:.1em;text-transform:uppercase;margin:4px'>Reply by Email</a>
        </div>";

        return [
            'subject' => '[Contact] ' . strip_tags($subject) . ' — ' . strip_tags($name),
            'title'   => 'New Contact Message',
            'preview' => 'New message from ' . strip_tags($name) . ': ' . strip_tags($subject),
            'html'    => $html,
            'text'    => "New contact from {$name} ({$email})\nSubject: {$subject}\n\n" . strip_tags($v['message'] ?? ''),
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: custom_request_ack
    // Used by: php/custom_safari.php (auto-reply to guest)
    // Sent to: guest
    // ══════════════════════════════════════════════════════════
    private static function tpl_custom_request_ack(array $v): array
    {
        $name = htmlspecialchars($v['client_name'] ?? $v['full_name'] ?? 'Guest');

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Dear {$name},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Thank you for reaching out to Safari Zangu Ventures with your custom safari request. Our specialist team is reviewing your requirements and will prepare a personalised itinerary proposal within <strong>24 hours</strong>.
        </p>
        " . (!empty($v['request_ref']) ? self::refBox((string)$v['request_ref'], 'Quote this reference on WhatsApp or email') : '') . "

        <div style='background:#0a0a0a;color:#ffffff;padding:24px;margin:20px 0'>
          <div style='font-size:11px;font-weight:700;letter-spacing:.2em;text-transform:uppercase;color:rgba(255,255,255,.4);margin-bottom:12px'>What Happens Next</div>
          <table width='100%' cellpadding='0' cellspacing='0' border='0'>
            <tr>
              <td style='width:32px;vertical-align:top;padding-top:2px'>
                <div style='background:rgba(255,255,255,.15);width:24px;height:24px;text-align:center;line-height:24px;font-size:11px;font-weight:700'>1</div>
              </td>
              <td style='padding:0 0 12px 12px;font-size:13px;color:rgba(255,255,255,.75);line-height:1.6'>We review your requirements and check availability with our partner lodges.</td>
            </tr>
            <tr>
              <td style='width:32px;vertical-align:top;padding-top:2px'>
                <div style='background:rgba(255,255,255,.15);width:24px;height:24px;text-align:center;line-height:24px;font-size:11px;font-weight:700'>2</div>
              </td>
              <td style='padding:0 0 12px 12px;font-size:13px;color:rgba(255,255,255,.75);line-height:1.6'>We prepare a detailed day-by-day itinerary tailored to your group.</td>
            </tr>
            <tr>
              <td style='width:32px;vertical-align:top;padding-top:2px'>
                <div style='background:rgba(255,255,255,.15);width:24px;height:24px;text-align:center;line-height:24px;font-size:11px;font-weight:700'>3</div>
              </td>
              <td style='padding:0 0 0 12px;font-size:13px;color:rgba(255,255,255,.75);line-height:1.6'>You receive a full quotation within 24 hours — with options to refine it.</td>
            </tr>
          </table>
        </div>

        " . self::divider() . "
        <p style='font-size:13px;line-height:1.75;color:#0a0a0a;margin:0 0 12px;text-align:center'>
          In a hurry? WhatsApp us and we'll respond immediately.
        </p>
        <div style='text-align:center;margin:16px 0'>
          " . self::waButton('Continue on WhatsApp', 'Hi Safari Zangu, I just submitted custom safari request ' . ($v['request_ref'] ?? '') . '.') . "
        </div>";

        return [
            'subject' => 'Custom Safari Request Received — Safari Zangu Ventures',
            'title'   => 'Custom Request Received',
            'preview' => 'We\'ve received your custom safari request and will send a personalised proposal within 24 hours.',
            'html'    => $html,
            'text'    => "Dear {$name},\n\nThank you for your custom safari request. We'll prepare a personalised proposal within 24 hours.\n\nFor faster response, WhatsApp us: " . self::CONTACT_PHONE,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: custom_request_admin
    // Used by: php/custom_safari.php (notify admin)
    // Sent to: admin
    // ══════════════════════════════════════════════════════════
    private static function tpl_custom_request_admin(array $v): array
    {
        $name      = htmlspecialchars($v['full_name']   ?? '');
        $email     = htmlspecialchars($v['email']        ?? '');
        $phone     = htmlspecialchars($v['phone']        ?? '');
        $country   = htmlspecialchars($v['country']      ?? '');
        $adults    = (int)($v['adults']    ?? 0);
        $children  = (int)($v['children'] ?? 0);
        $duration  = htmlspecialchars($v['duration_days'] ?? '');
        $startDate = !empty($v['start_date']) ? date('d F Y', strtotime($v['start_date'])) : '—';
        $budget    = htmlspecialchars($v['total_budget'] ?? '');
        $dests     = $v['destinations'] ?? '';
        if (is_array($dests)) $dests = implode(', ', $dests);
        $dests     = htmlspecialchars($dests);
        $message   = nl2br(htmlspecialchars($v['message'] ?? ''));
        $adminUrl  = (defined('APP_URL') ? APP_URL : 'https://www.safarizanguven.com') . '/admin/custom_requests.php';
        $quoteUrl  = (defined('APP_URL') ? APP_URL : 'https://www.safarizanguven.com') . '/admin/quotation_new.php';

        $html = "
        <p style='font-size:14px;margin:0 0 16px;font-weight:600'>New Custom Safari Request</p>

        " . self::sectionTitle('Client Details') . "
        <table width='100%' cellpadding='0' cellspacing='0' border='0' style='border-collapse:collapse'>
          " . self::tableRow('Name',       $name) . "
          " . self::tableRow('Email',      '<a href=\"mailto:' . $email . '\" style=\"color:#0a0a0a\">' . $email . '</a>') . "
          " . self::tableRow('Phone',      $phone ?: '—') . "
          " . self::tableRow('Country',    $country ?: '—') . "
        </table>

        " . self::sectionTitle('Safari Requirements') . "
        <table width='100%' cellpadding='0' cellspacing='0' border='0' style='border-collapse:collapse'>
          " . self::tableRow('Destinations', $dests ?: '—') . "
          " . self::tableRow('Group Size',   ($adults ? $adults . ' adults' : '—') . ($children ? ' + ' . $children . ' children' : '')) . "
          " . self::tableRow('Duration',     $duration ? $duration . ' days' : '—') . "
          " . self::tableRow('Start Date',   $startDate) . "
          " . self::tableRow('Budget',       $budget ?: '—') . "
        </table>

        " . (!empty($message) ? self::sectionTitle('Message') . "
        <div style='border:1px solid #e5e7eb;padding:16px;background:#f9f9f8;font-size:13px;line-height:1.8'>{$message}</div>" : '') . "

        " . self::divider() . "
        <div style='text-align:center;margin:16px 0'>
          " . self::ctaButton('View Request →', $adminUrl) . "
          " . self::ctaButton('Create Quotation →', $quoteUrl) . "
        </div>";

        return [
            'subject' => '[Custom Safari] ' . strip_tags($name) . ' — ' . strip_tags($country),
            'title'   => 'New Custom Safari Request',
            'preview' => 'New custom safari request from ' . strip_tags($name) . ' (' . strip_tags($country) . ').',
            'html'    => $html,
            'text'    => "New custom safari request from {$name} ({$email})\nCountry: {$country}\nDestinations: {$dests}\nGroup: " . ($adults ? $adults . ' adults' : '') . "\nBudget: {$budget}\n\n" . strip_tags($v['message'] ?? ''),
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: lead_converted
    // Used by: app/Services/PipelineSync.php (when a lead transitions to 'booked')
    // Sent to: agent
    // ══════════════════════════════════════════════════════════
    private static function tpl_lead_converted(array $v): array
    {
        $agentName   = htmlspecialchars($v['agent_name']   ?? 'Agent');
        $clientName  = htmlspecialchars($v['client_name']  ?? '');
        $package     = htmlspecialchars($v['package_name'] ?? 'Tanzania Safari');
        $bookingVal  = (float)($v['booking_value']    ?? 0);
        $commRate    = (float)($v['commission_rate']   ?? 10);
        $commAmount  = (float)($v['commission_amount'] ?? round($bookingVal * $commRate / 100, 2));
        $adminUrl    = (defined('APP_URL') ? APP_URL : 'https://www.safarizanguven.com') . '/admin/leads.php';

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Hi {$agentName},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Great news — your lead <strong>{$clientName}</strong> has been converted to a confirmed booking!
        </p>

        <div style='background:#0a0a0a;color:#ffffff;padding:24px;margin:20px 0'>
          <div style='font-size:11px;font-weight:700;letter-spacing:.2em;text-transform:uppercase;color:rgba(255,255,255,.4);margin-bottom:12px'>Booking Summary</div>
          <table width='100%' cellpadding='0' cellspacing='0' border='0'>
            <tr><td style='color:rgba(255,255,255,.5);font-size:13px;padding:5px 0;width:40%'>Client</td><td style='color:#fff;font-size:13px;font-weight:600'>{$clientName}</td></tr>
            <tr><td style='color:rgba(255,255,255,.5);font-size:13px;padding:5px 0'>Package</td><td style='color:#fff;font-size:13px;font-weight:600'>{$package}</td></tr>
            <tr><td style='color:rgba(255,255,255,.5);font-size:13px;padding:5px 0'>Booking Value</td><td style='color:#fff;font-size:13px;font-weight:600'>USD \$" . number_format($bookingVal, 0) . "</td></tr>
            <tr><td style='color:rgba(255,255,255,.5);font-size:13px;padding:5px 0'>Commission ({$commRate}%)</td><td style='font-family:\"Times New Roman\",Times,serif;font-size:18px;color:#4ade80;font-weight:500'>USD \$" . number_format($commAmount, 0) . "</td></tr>
          </table>
        </div>

        <p style='font-size:13px;line-height:1.75;color:#0a0a0a;margin:0 0 16px'>
          Your commission will be reviewed and approved by the admin team. You'll receive another notification when it's approved and when payment is made.
        </p>
        <div style='text-align:center;margin:16px 0'>
          " . self::ctaButton('View My Leads →', $adminUrl) . "
        </div>";

        return [
            'subject' => 'Lead Converted — Commission USD $' . number_format($commAmount, 0) . ' | Safari Zangu Ventures',
            'title'   => 'Lead Converted to Booking',
            'preview' => "Your lead {$clientName} has been converted. Your commission is USD \$" . number_format($commAmount, 0) . '.',
            'html'    => $html,
            'text'    => "Hi {$agentName},\n\nYour lead {$clientName} has been converted to a booking!\n\nPackage: {$package}\nBooking Value: USD \$" . number_format($bookingVal, 0) . "\nYour Commission ({$commRate}%): USD \$" . number_format($commAmount, 0) . "\n\nLog in to view: " . self::SITE_URL . '/admin/leads.php',
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: commission_approved
    // Used by: admin/commissions.php (when status → approved)
    // Sent to: agent
    // ══════════════════════════════════════════════════════════
    private static function tpl_commission_approved(array $v): array
    {
        $agentName  = htmlspecialchars($v['agent_name']    ?? 'Agent');
        $clientName = htmlspecialchars($v['client_name']   ?? '');
        $amount     = (float)($v['commission_amount'] ?? 0);

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Hi {$agentName},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Your commission for <strong>{$clientName}</strong> has been approved. Payment will be processed shortly.
        </p>

        <div style='background:#f0fdf4;border:1px solid #bbf7d0;padding:24px;text-align:center;margin:20px 0'>
          <div style='font-size:11px;font-weight:700;letter-spacing:.18em;text-transform:uppercase;color:#0a0a0a;margin-bottom:8px'>Commission Approved</div>
          <div style='font-family:\"Times New Roman\",Times,serif;font-size:32px;font-weight:500;color:#0a0a0a'>USD \$" . number_format($amount, 2) . "</div>
        </div>

        <p style='font-size:13px;color:#0a0a0a;line-height:1.75;margin:0'>
          Please ensure your bank details on file are up to date. Contact the admin team if you have any questions about payment timing.
        </p>";

        return [
            'subject' => 'Commission Approved — USD $' . number_format($amount, 2) . ' | Safari Zangu Ventures',
            'title'   => 'Commission Approved',
            'preview' => "Your commission of USD \$" . number_format($amount, 2) . ' has been approved.',
            'html'    => $html,
            'text'    => "Hi {$agentName},\n\nYour commission of USD \$" . number_format($amount, 2) . " for {$clientName} has been approved. Payment will be processed shortly.",
        ];
    }

    // ══════════════════════════════════════════════════════════
    // TEMPLATE: commission_paid
    // Used by: admin/commissions.php (when status → paid)
    // Sent to: agent
    // ══════════════════════════════════════════════════════════
    private static function tpl_commission_paid(array $v): array
    {
        $agentName  = htmlspecialchars($v['agent_name']    ?? 'Agent');
        $clientName = htmlspecialchars($v['client_name']   ?? '');
        $amount     = (float)($v['commission_amount'] ?? 0);
        $paidDate   = date('d F Y');

        $html = "
        <p style='font-size:15px;margin:0 0 8px'>Hi {$agentName},</p>
        <p style='font-size:14px;line-height:1.8;color:#0a0a0a;margin:0 0 20px'>
          Your commission payment for <strong>{$clientName}</strong> has been processed. Please allow 1–3 business days for the transfer to appear in your account.
        </p>

        <div style='background:#0a0a0a;color:#ffffff;padding:24px;text-align:center;margin:20px 0'>
          <div style='font-size:11px;font-weight:700;letter-spacing:.18em;text-transform:uppercase;color:rgba(255,255,255,.4);margin-bottom:8px'>Payment Sent</div>
          <div style='font-family:\"Times New Roman\",Times,serif;font-size:32px;font-weight:500'>USD \$" . number_format($amount, 2) . "</div>
          <div style='font-size:12px;color:rgba(255,255,255,.4);margin-top:6px'>{$paidDate}</div>
        </div>

        <p style='font-size:13px;color:#0a0a0a;line-height:1.75;margin:0 0 12px'>
          Thank you for bringing this client to Safari Zangu Ventures. Keep bringing in great leads — we look forward to working with you on many more safaris.
        </p>
        " . self::waButton('Contact the Admin Team', 'Hi Safari Zangu admin team, I have a question about my commission payment.') . "";

        return [
            'subject' => 'Commission Payment Sent — USD $' . number_format($amount, 2) . ' | Safari Zangu Ventures',
            'title'   => 'Commission Paid',
            'preview' => "Your commission of USD \$" . number_format($amount, 2) . ' has been sent. Allow 1-3 business days.',
            'html'    => $html,
            'text'    => "Hi {$agentName},\n\nYour commission of USD \$" . number_format($amount, 2) . " for {$clientName} has been paid ({$paidDate}). Allow 1-3 business days.\n\nThank you for your work!",
        ];
    }
}
