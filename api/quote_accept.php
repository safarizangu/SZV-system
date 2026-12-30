<?php
/**
 * Traveller presses "Accept and pay deposit" on api/quote_view.php.
 * POST t=<public_token> + CSRF. The token is the only proof of ownership:
 * the quotation id is never read from the request.
 *
 * Converts through the shared, idempotent QuoteConversion (a second press,
 * or a press after the team already converted it, returns the same
 * booking), then sends the traveller to the payment page for it.
 */
require_once __DIR__ . '/../app/bootstrap.php';

use App\Middleware\CsrfMiddleware;
use App\Middleware\RateLimiter;

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$token = (string)($_POST['t'] ?? '');
// The message travels as a one-time session flash, never in the URL, so a
// link cannot put arbitrary text on the quotation page.
$back  = function (string $m) use ($token): string {
    $_SESSION['_qv_msg_' . $token] = mb_substr($m, 0, 200);
    return BASE_PATH . '/api/quote_view.php?t=' . $token;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !preg_match('/^[a-f0-9]{48}$/', $token)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Quotation not found.');
}
if (!CsrfMiddleware::verify((string)($_POST['_csrf'] ?? ''))) {
    header('Location: ' . $back('Your session expired. Please press the button again.'), true, 303);
    exit;
}
try {
    RateLimiter::enforceOrDie('quote_accept', 10, 3600);
} catch (\Exception $e) {
    http_response_code(429);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Too many requests. Please try again later.');
}

$db = \App\Models\Database::getInstance();
$s  = $db->prepare("SELECT id FROM quotations WHERE public_token = ? LIMIT 1");
$s->execute([$token]);
$qid = (int)($s->fetchColumn() ?: 0);
if (!$qid) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Quotation not found.');
}

$res = \App\Services\QuoteConversion::convert($db, $qid, ['source' => 'traveller']);
if (!$res['ok']) {
    \App\Services\ActivityLog::record('quote_accept_refused', 'quotation', $qid, ['reason' => $res['message']]);
    header('Location: ' . $back($res['message']), true, 303);
    exit;
}

// One-time reveal on the payment page, same as a direct booking.
if (!empty($res['tracking_password'])) {
    $_SESSION['_track_pwd_' . $res['booking_ref']] = $res['tracking_password'];
}
header('Location: ' . BASE_PATH . '/confirmation.php?qt=' . $token, true, 303);
exit;
