<?php
/**
 * Convert an approved quotation into a booking (confirmed later, when the deposit arrives).
 * Called via POST from admin/quotations.php modal.
 */
ob_start();
header('Content-Type: application/json');

require_once __DIR__ . '/../app/bootstrap.php';
use App\Middleware\AuthMiddleware;

function qrespond(array $d): void {
    ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode($d);
    exit;
}

AuthMiddleware::requireAdmin();
if (\App\Services\OwnershipScope::isScoped() && !\App\Services\OwnershipScope::ownsQuotation(\App\Models\Database::getInstance(), (int)($_POST['quotation_id'] ?? 0), \App\Services\OwnershipScope::currentAgentId())) {
    \App\Services\AccessGuard::denyJson('quotation', (string)($_POST['quotation_id'] ?? ''), 'convert_to_booking');
}
use App\Middleware\CsrfMiddleware;
CsrfMiddleware::validateOrDie();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') qrespond(['success'=>false,'message'=>'Invalid method.']);

$id = (int)($_POST['quotation_id'] ?? 0);
if (!$id) qrespond(['success'=>false,'message'=>'Missing quotation ID.']);

try {
    $db = \App\Models\Database::getInstance();
    // One shared, idempotent conversion (also used by the traveller's
    // "Accept and pay deposit" button): requires the quotation to be
    // approved at its current version, never creates a second booking,
    // and sends no "Booking Confirmed" email (that waits for the deposit).
    $res = \App\Services\QuoteConversion::convert($db, $id, [
        'source'           => 'admin',
        'actor_id'         => (int)($_SESSION['admin_user_id'] ?? 0) ?: null,
        'travel_date'      => trim((string)($_POST['travel_date'] ?? '')) ?: null,
        'special_requests' => (string)($_POST['special_requests'] ?? ''),
        'payment_method'   => trim((string)($_POST['payment_method'] ?? 'bank_transfer')),
    ]);
    if (!$res['ok']) {
        \App\Services\ActivityLog::record('convert_blocked', 'quotation', $id, ['reason' => $res['message']]);
        qrespond(['success' => false, 'message' => $res['message']]);
    }
    $ref = $res['booking_ref'];
    qrespond([
        'success'     => true,
        'created'     => $res['created'],
        'booking_ref' => $ref,
        'booking_id'  => $res['booking_id'],
        'message'     => $res['message'],
        'track_url'   => BASE_PATH.'/track.php?ref='.urlencode($ref),
        'admin_url'   => BASE_PATH.'/admin/bookings.php?view='.urlencode($ref),
    ]);
} catch(\Exception $e) {
    error_log('[SZV Convert] '.$e->getMessage());
    qrespond(['success'=>false,'message'=>'An error occurred while converting this quotation. Please try again.']);
}
