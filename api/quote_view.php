<?php
/**
 * Client-facing quotation view. Reached from the link in the quotation email.
 * URL: api/quote_view.php?t=<public_token>
 *
 * Access is by token only — no admin session, and the numeric quotation id is
 * never accepted from the request. Each view is recorded, and a quotation that
 * was just sent moves to 'viewed' automatically. Status never moves backward.
 */
require_once __DIR__ . '/../app/bootstrap.php';
use App\Middleware\RateLimiter;

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$token = $_GET['t'] ?? '';
if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Quotation not found.');
}

try {
    RateLimiter::enforceOrDie('quote_view', 120, 3600);
} catch (\Exception $e) {
    http_response_code(429);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Too many requests. Please try again later.');
}

$db = \App\Models\Database::getInstance();
$s  = $db->prepare("SELECT * FROM quotations WHERE public_token = ? LIMIT 1");
$s->execute([$token]);
$quote = $s->fetch(\PDO::FETCH_ASSOC);
if (!$quote) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Quotation not found.');
}

// Approval gate: the traveller sees only a version the team approved AND
// sent. If the quote was reopened for changes after it went out, the old
// link shows a holding message instead of the unapproved draft.
if (!\App\Services\QuoteApproval::isSentToTraveller($quote)) {
    \App\Services\ActivityLog::record('quote_view_blocked', 'quotation', (int)$quote['id'], ['approval_status' => $quote['approval_status']]);
    http_response_code(200);
    header('Content-Type: text/html; charset=UTF-8');
    $wa = 'https://wa.me/' . WHATSAPP_NUMBER . '?text=' . rawurlencode('Hi Safari Zangu, about quotation ' . $quote['quote_ref']);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
       . '<title>Quotation being updated | Safari Zangu Ventures</title>'
       . '<style>body{font-family:Jost,Arial,sans-serif;color:#0a0a0a;max-width:560px;margin:0 auto;padding:3rem 1.25rem;line-height:1.7}h1{font-family:"Playfair Display",Georgia,serif;font-weight:500}a{color:#0a0a0a}</style></head><body>'
       . '<h1>Your quotation is being updated</h1>'
       . '<p>Our team is revising quotation <strong>' . htmlspecialchars($quote['quote_ref']) . '</strong>. We will email you the updated version as soon as it has been checked. You do not need to do anything now.</p>'
       . '<p><a href="' . htmlspecialchars($wa) . '">Questions? WhatsApp us</a></p></body></html>';
    exit;
}

$db->prepare("UPDATE quotations
              SET view_count = view_count + 1,
                  first_viewed_at = COALESCE(first_viewed_at, NOW()),
                  last_viewed_at = NOW(),
                  status = IF(status = 'sent', 'viewed', status)
              WHERE id = ?")
   ->execute([(int)$quote['id']]);

// What the traveller can do next.
$booking  = \App\Services\BookingAccess::byQuoteToken($db, $token);
$expired  = !empty($quote['valid_until']) && $quote['valid_until'] < date('Y-m-d');
$closed   = in_array($quote['status'], ['declined', 'expired'], true);
$msg      = '';
if (isset($token) && is_string($token) && isset($_SESSION['_qv_msg_' . $token])) {
    $msg = (string)$_SESSION['_qv_msg_' . $token];
    unset($_SESSION['_qv_msg_' . $token]);
}

// Render the same document the client receives by email, via the trusted
// internal path (bypasses the admin-session check only for this include).
define('SZV_PDF_INTERNAL_RENDER', true);
$_GET['id'] = (string)(int)$quote['id'];
header('Content-Type: text/html; charset=UTF-8');
ob_start();
include __DIR__ . '/quotation_pdf.php';
$doc = ob_get_clean();

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$bar = '<div id="szv-accept" role="region" aria-label="Accept this quotation" style="position:sticky;bottom:0;left:0;right:0;background:#0a0a0a;color:#fff;padding:14px 16px;font-family:Jost,Arial,sans-serif;z-index:50">'
     . '<div style="max-width:900px;margin:0 auto;display:flex;flex-wrap:wrap;gap:10px 16px;align-items:center;justify-content:space-between">';
if ($msg !== '') {
    $bar .= '<p role="alert" style="flex-basis:100%;margin:0;font-size:13px">' . $h(mb_substr($msg, 0, 200)) . '</p>';
}
if ($booking) {
    $bar .= '<p style="margin:0;font-size:14px">Accepted. Booking reference <strong>' . $h($booking['booking_ref']) . '</strong>.</p>'
          . '<a href="' . $h(BASE_PATH . '/confirmation.php?qt=' . $token) . '" style="background:#fff;color:#0a0a0a;padding:10px 18px;font-weight:600;text-decoration:none;font-size:13px;letter-spacing:.06em;text-transform:uppercase">'
          . ($booking['payment_status'] === 'pending' ? 'Pay deposit' : 'View booking') . '</a>';
} elseif ($expired || $closed) {
    $bar .= '<p style="margin:0;font-size:14px">This quotation is no longer open' . ($expired ? ' (valid until ' . $h(date('j F Y', strtotime($quote['valid_until']))) . ')' : '') . '. Contact us for an updated one.</p>';
} else {
    $bar .= '<p style="margin:0;font-size:14px">Deposit to confirm: <strong>USD ' . number_format((float)$quote['deposit_amount'], 0) . '</strong>'
          . ' of USD ' . number_format((float)$quote['grand_total'], 0) . '. Final lodges are confirmed by our team, or similar if one is full.</p>'
          . '<form method="post" action="' . $h(BASE_PATH . '/api/quote_accept.php') . '" style="margin:0">'
          . '<input type="hidden" name="t" value="' . $h($token) . '">'
          . '<input type="hidden" name="_csrf" value="' . $h(\App\Middleware\CsrfMiddleware::token()) . '">'
          . '<button type="submit" style="background:#fff;color:#0a0a0a;border:0;padding:10px 18px;font-weight:600;font-size:13px;letter-spacing:.06em;text-transform:uppercase;cursor:pointer">Accept and pay deposit</button>'
          . '</form>';
}
$bar .= '</div></div>';

$pos = strripos($doc, '</body>');
echo $pos === false ? $doc . $bar : substr($doc, 0, $pos) . $bar . substr($doc, $pos);
