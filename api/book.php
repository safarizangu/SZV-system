<?php
/**
 * Safari Zangu Ventures — Booking Handler
 * ob_start() captures ALL output (warnings, notices, errors)
 * so only clean JSON ever reaches the browser.
 */
ob_start();                          // capture everything from this point
header('Content-Type: application/json');

require_once __DIR__ . '/../app/bootstrap.php';

use App\Middleware\CsrfMiddleware;
use App\Middleware\RateLimiter;
use App\Middleware\Honeypot;
use App\Validators\BookingValidator;
use App\Helpers\Formatter;
use App\Models\Database;

// ── Helper: send JSON and exit cleanly ────────────────────
function respond(array $payload): void {
    ob_end_clean();                  // discard any warnings/notices
    header('Content-Type: application/json');
    echo json_encode($payload);
    exit;
}

// ── Method check ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'message' => 'Method not allowed.']);
}

// Platform Controls → Maintenance Mode (admin/settings.php) — checked
// before the rate limiter so a maintenance window doesn't also burn
// through guests' request quota.
if (MAINTENANCE_MODE) {
    respond(['success' => false, 'message' => "We're temporarily updating our booking system. Please WhatsApp us directly and we'll confirm your booking by hand, or try again shortly."]);
}

// ── Security ──────────────────────────────────────────────
try {
    RateLimiter::enforceOrDie('booking', 5, 3600);
} catch (Exception $e) {
    respond(['success' => false, 'message' => 'Too many requests. Please wait and try again.']);
}

// API-3/SEC-6: payment_method was previously attacker-controlled input
// that skipped CSRF validation entirely when set to the literal string
// 'paypal_callback' — confirmed by grep that nothing in this codebase
// actually sends that value (there's no PayPal webhook/IPN endpoint;
// api/paypal_create_order.php and api/record_payment.php, the real
// PayPal flow, are separate endpoints with their own CSRF handling), so
// this was a dead branch that only ever weakened this public write
// endpoint. CSRF is now required unconditionally.
try {
    CsrfMiddleware::validateOrDie();
} catch (Exception $e) {
    respond(['success' => false, 'message' => 'Security token expired. Please refresh the page and try again.']);
}

// Honeypot — silently pretend success (no redirect field, so the
// frontend just shows the message) rather than tip off a spam script.
// Nothing is saved or emailed.
if (Honeypot::caught()) {
    respond(['success' => true, 'message' => 'Thanks! We’ll be in touch shortly to confirm your dates.']);
}

// ── Collect & sanitize ────────────────────────────────────
$adults   = max(1, (int)($_POST['adults']   ?? $_POST['travelers'] ?? 1));
$children = max(0, (int)($_POST['children'] ?? 0));
$travelers = $adults + $children;

$data = [
    'full_name'           => Formatter::sanitize($_POST['full_name']           ?? ''),
    'email'               => filter_var($_POST['email'] ?? '', FILTER_SANITIZE_EMAIL),
    'phone'               => Formatter::sanitize($_POST['phone']                ?? ''),
    'adults'              => $adults,
    'children'            => $children,
    'travelers'           => $travelers,
    'rooms'               => isset($_POST['rooms']) && $_POST['rooms'] !== '' ? max(1, (int)$_POST['rooms']) : null,
    'airport_pickup'      => !empty($_POST['airport_pickup']) ? 1 : 0,
    'package_id'          => (int)($_POST['package_id']                        ?? 0),
    'accommodation_level' => Formatter::sanitize($_POST['accommodation_level']  ?? 'midrange'),
    'travel_date'         => Formatter::sanitize($_POST['travel_date']          ?? ''),
    'special_request'     => Formatter::sanitize($_POST['special_request']      ?? ''),
    'nationality'          => Formatter::sanitize($_POST['nationality']          ?? ''),
    'payment_method'      => Formatter::sanitize($_POST['payment_method']       ?? 'bank_transfer'),
    'paypal_order_id'     => Formatter::sanitize($_POST['paypal_order_id']      ?? ''),
];

// ── Validate ──────────────────────────────────────────────
$validator = new BookingValidator();
if (!$validator->validate($data)) {
    respond(['success' => false, 'message' => $validator->firstError()]);
}

// ── Load package ──────────────────────────────────────────
// getPackageById() was called here but never existed anywhere in the
// codebase — every direct booking submission fatally errored on this
// line (after also fatally erroring one line earlier for the same
// reason: this whole file never required app/bootstrap.php either).
$package = (new \App\Models\Package())->findById($data['package_id']);
if (!$package) {
    respond(['success' => false, 'message' => 'Selected package not found.']);
}

// Trip extension — only trust a code that's actually one of THIS
// package's offered options (matches views/book.php's own dropdown,
// built from the same TripExtensions source). A stray/tampered value
// is dropped rather than saved as free text.
$extCode = Formatter::sanitize($_POST['trip_extension'] ?? '');
$data['trip_extension'] = $extCode !== ''
    ? \App\Helpers\TripExtensions::labelFor($package['slug'] ?? '', $extCode)
    : null;

// ── Create the request: booking + DRAFT quotation + planner ──────────
// App\Services\BookingIntake prices it server-side, saves the booking
// as 'received', creates a draft quotation for the team to approve,
// assigns a planner and sends "Request received" (estimate + Track
// Booking login, no PDFs). Nothing is confirmed and no payment is asked
// for until the quotation is approved and sent (App\Services\QuoteApproval).
$pdo = Database::getInstance();

// Level picker (Phase 2, behind the level_picker_enabled setting): the
// level and lodge ids the browser sent are only hints. LevelPicker
// re-validates every one (level in ACCOMMODATION_LEVELS; lodge active,
// at that level, in that stop's park; vehicle from the level mapping)
// and prices the result server-side through ItineraryQuoteBuilder.
$intakeOpt = ['source' => 'web'];
// Without the picker the price is the package's own, so the level stored
// is the package's own too, whatever the browser sent.
$pkgLevel = \App\Services\LevelPicker::normaliseLevel($package['accommodation_level'] ?? null);
$browserLevel = $data['accommodation_level'];
$data['accommodation_level'] = $pkgLevel;
if (\App\Services\LevelPicker::enabled($pdo) || (\App\Services\LevelPicker::previewAllowed() && !empty($_POST['level_preview']))) {
    $lodgePicks = [];
    foreach ((array)($_POST['lodge'] ?? []) as $k => $v) {
        if (is_string($k) && preg_match('/^s\d{1,2}$/', $k)) $lodgePicks[$k] = (int)$v;
    }
    try {
        $lp = \App\Services\LevelPicker::options($pdo, $package, $browserLevel, [
            'travel_date' => $data['travel_date'], 'adults' => $adults, 'children' => $children,
            'nationality' => $data['nationality'], 'lodges' => $lodgePicks,
        ]);
        $data['accommodation_level'] = $lp['level'];
        $intakeOpt['price']       = $lp['price'];
        $intakeOpt['preferences'] = \App\Services\LevelPicker::preferences($lp);
    } catch (\Throwable $e) {
        error_log('[SZV Booking level picker] ' . $e->getMessage());
    }
}

// Request Quote (no booking yet) or Request Booking: which button was pressed.
if (($_POST['intent'] ?? '') === 'quote') {
    try {
        $q = \App\Services\BookingIntake::createQuoteRequest($pdo, $package, $data, $intakeOpt);
    } catch (\Throwable $e) {
        error_log('[SZV Quote request] ' . $e->getMessage());
        respond(['success' => false, 'message' => 'Your request could not be saved. Please try again or WhatsApp us.']);
    }
    \App\Services\Attribution::stamp($pdo, 'custom_safari_requests', (int)$q['request_id']);
    respond([
        'success'          => true,
        'request_ref'      => $q['request_ref'],
        'estimate_total'   => $q['total'],
        'estimate_partial' => $q['estimate_partial'],
        'message'          => 'Quote request received. Your reference is ' . $q['request_ref'] . '. A safari planner will check it and email you a confirmed quotation within '
                              . \App\Services\PlannerAssignment::deadlineHours() . ' hours. Nothing is booked or payable until you accept it.',
    ]);
}

try {
    $result = \App\Services\BookingIntake::createFromPackage($pdo, $package, $data, $intakeOpt);
} catch (\Throwable $e) {
    error_log('[SZV Booking] ' . $e->getMessage());
    respond(['success' => false, 'message' => 'Your request could not be saved. Please try again or WhatsApp us.']);
}
$ref = $result['booking_ref'];
// Visit source (UTM, from the session, never from the form).
\App\Services\Attribution::stamp($pdo, 'bookings', (int)$result['booking_id']);

// One-time flash so confirmation.php (next page, same browser) can show
// the Track Booking password in case the email is delayed.
$_SESSION['_track_pwd_' . $ref] = $result['tracking_password'];
$_SESSION['_booking_ok_' . $ref] = true;

// ── Success response ──────────────────────────────────────
respond([
    'success'          => true,
    'booking_ref'      => $ref,
    'estimate_total'   => $result['total'],
    'estimate_partial' => $result['estimate_partial'],
    'message'          => 'Request received. Your reference is ' . $ref . '. A safari planner will review it personally within ' . \App\Services\PlannerAssignment::deadlineHours() . ' hours.',
    'redirect'         => SITE_URL . '/confirmation.php?ref=' . urlencode($ref)
                        . '&date=' . urlencode($data['travel_date']),
]);
