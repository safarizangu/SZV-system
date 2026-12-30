<?php
/**
 * Custom Safari Request Handler v3
 * All exits via cs_respond() — no raw echo+exit
 */
ob_start();
header('Content-Type: application/json');

function cs_respond(array $d): void {
    ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode($d);
    exit;
}

require_once __DIR__ . '/../app/bootstrap.php';

use App\Models\CustomSafariRequest;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RateLimiter;
use App\Middleware\Honeypot;
use App\Helpers\Formatter;
use App\Mail\Mailer;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cs_respond(['success' => false, 'message' => 'Method not allowed.']);
}

// Platform Controls → Maintenance Mode (admin/settings.php)
if (MAINTENANCE_MODE) {
    cs_respond(['success' => false, 'message' => "We're temporarily updating our booking system. Please WhatsApp us directly, or try again shortly."]);
}

try {
    RateLimiter::enforceOrDie('custom_safari', 5, 3600);
} catch (\Exception $e) {
    cs_respond(['success' => false, 'message' => 'Too many requests. Please try again later.']);
}

CsrfMiddleware::validateOrDie();

// Honeypot — silently pretend success so a spam script has no signal to
// adapt against. Nothing is saved or emailed.
if (Honeypot::caught()) {
    cs_respond(['success' => true, 'message' => "Thank you! We've received your request and will send a personalised proposal within 24 hours."]);
}

// Collect & sanitize destinations (array of strings)
$rawDests = $_POST['destinations'] ?? [];
if (is_string($rawDests)) {
    $rawDests = array_filter(explode(',', $rawDests));
}
$destinations = array_map([Formatter::class, 'sanitize'], (array)$rawDests);

// Collect experiences
$rawExp = $_POST['experiences'] ?? [];
$experiences = array_map([Formatter::class, 'sanitize'], (array)$rawExp);

$data = [
    'full_name'              => Formatter::sanitize($_POST['full_name']              ?? ''),
    'email'                  => filter_var($_POST['email'] ?? '', FILTER_SANITIZE_EMAIL),
    'phone'                  => Formatter::sanitize($_POST['phone']                  ?? ''),
    'country'                => Formatter::sanitize($_POST['country']                ?? ''),
    'adults'                 => max(1, (int)($_POST['adults']                        ?? 1)),
    'children'               => max(0, (int)($_POST['children']                      ?? 0)),
    'infants'                => max(0, (int)($_POST['infants']                       ?? 0)),
    'rooms'                  => isset($_POST['rooms']) && $_POST['rooms'] !== '' ? max(1, (int)$_POST['rooms']) : null,
    'airport_pickup'         => !empty($_POST['airport_pickup']) ? 1 : 0,
    // Pre-existing bug, found while testing: 'Preferred Start Date' has
    // always been optional on the form (no required attribute), but an
    // empty string here fails to save at all — MySQL's strict mode
    // rejects '' for a DATE column. NULL is what "not specified" means.
    'start_date'             => Formatter::sanitize($_POST['start_date'] ?? '') ?: null,
    'duration_days'          => max(1, (int)($_POST['duration_days']                 ?? 5)),
    'flexible_dates'         => Formatter::sanitize($_POST['flexible_dates']         ?? 'Yes'),
    'destinations'           => $destinations,
    'accommodation_standard' => Formatter::sanitize($_POST['accommodation_standard'] ?? ''),
    'meal_plan'              => Formatter::sanitize($_POST['meal_plan']              ?? ''),
    'room_layout'            => Formatter::sanitize($_POST['room_layout']            ?? ''),
    'guide_language'         => Formatter::sanitize($_POST['guide_language']         ?? 'english'),
    'experiences'            => $experiences,
    'total_budget'           => Formatter::sanitize($_POST['total_budget']           ?? ''),
    'message'                => Formatter::sanitize($_POST['message']                ?? ''),
];

// Validate
if (empty($data['full_name'])) {
    cs_respond(['success' => false, 'message' => 'Please enter your full name.']);
}
if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
    cs_respond(['success' => false, 'message' => 'Please enter a valid email address.']);
}
if (empty($destinations)) {
    cs_respond(['success' => false, 'message' => 'Please select at least one destination.']);
}

// Save to DB
try {
    $model = new CustomSafariRequest();
    $id    = $model->create($data);
} catch (\Exception $e) {
    error_log('[SZV Custom] ' . $e->getMessage());
    cs_respond(['success' => false, 'message' => 'Could not save your request. Please email us at info@safarizanguven.com.']);
}

// Reference + planner + 24-hour review deadline (App\Services\PlannerAssignment).
$pdo = \App\Models\Database::getInstance();
$requestRef = 'SZV-R' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
try {
    $pdo->prepare("UPDATE custom_safari_requests SET request_ref = ? WHERE id = ?")->execute([$requestRef, $id]);
    $plannerId = \App\Services\PlannerAssignment::assign($pdo, 'custom_request', $id);
    \App\Services\BookingIntake::notifyTeam($pdo, 'custom_request', $requestRef, $data['full_name'], $plannerId);
} catch (\Throwable $e) {
    error_log('[SZV Custom assign] ' . $e->getMessage());
}
// Visit source (UTM, from the session).
\App\Services\Attribution::stamp($pdo, 'custom_safari_requests', (int)$id);
// "Start from a package": remember which one (active packages only).
$basePkg = (int)($_POST['base_package_id'] ?? 0);
if ($basePkg > 0) {
    try {
        $bp = $pdo->prepare("SELECT id FROM packages WHERE id = ? AND is_active = 1");
        $bp->execute([$basePkg]);
        if ($bp->fetchColumn()) $pdo->prepare("UPDATE custom_safari_requests SET base_package_id = ? WHERE id = ?")->execute([$basePkg, $id]);
    } catch (\Throwable $e) { error_log('[SZV Custom base package] ' . $e->getMessage()); }
}
// Level picker preferences (optional). Only lodges that are active, at
// the chosen level and in one of the chosen destinations are kept;
// anything else the browser sent is ignored.
try {
    if (\App\Services\LevelPicker::enabled($pdo) || (\App\Services\LevelPicker::previewAllowed() && !empty($_POST['level_preview']))) {
        $names = array_map(fn($d) => html_entity_decode((string)$d, ENT_QUOTES, 'UTF-8'), $destinations);
        $parkKeys = [];
        if ($names) {
            $in = implode(',', array_fill(0, count($names), '?'));
            $pk = $pdo->prepare("SELECT park_key FROM park_fees WHERE name IN ($in)");
            $pk->execute(array_values($names));
            $parkKeys = $pk->fetchAll(\PDO::FETCH_COLUMN);
        }
        $picks = [];
        foreach ((array)($_POST['lodge'] ?? []) as $k => $v) if (is_string($k) && in_array($k, $parkKeys, true)) $picks[$k] = (int)$v;
        $lp = \App\Services\LevelPicker::customOptions($pdo, $data['accommodation_standard'], $parkKeys, $picks);
        if ($parkKeys && isset(ACCOMMODATION_LEVELS[$data['accommodation_standard']])) {
            $pdo->prepare("UPDATE custom_safari_requests SET level_preferences = ? WHERE id = ?")
                ->execute([json_encode(\App\Services\LevelPicker::preferences($lp), JSON_UNESCAPED_UNICODE), $id]);
        }
    }
} catch (\Throwable $e) {
    error_log('[SZV Custom level prefs] ' . $e->getMessage());
}
$data['request_ref'] = $requestRef;

// Auto-queue acknowledgement + admin notification — through the branded
// template system (EmailTemplate::tpl_custom_request_ack/_admin), which
// already existed and was documented as used here, but this handler was
// building raw unstyled HTML strings directly into email_queue instead.
try {
    Mailer::queue('custom_request_ack', array_merge($data, [
        'to_email' => $data['email'],
        'to_name'  => $data['full_name'],
    ]));
    Mailer::queueAdmin('custom_request_admin', $data);
} catch (\Exception $e) {
    error_log('[SZV CustomEmail] ' . $e->getMessage());
    // Non-fatal
}

// Respond immediately — email sends via cron
cs_respond([
    'success'     => true,
    'request_ref' => $requestRef,
    'whatsapp'    => 'https://wa.me/' . WHATSAPP_NUMBER . '?text=' . rawurlencode("Hi Safari Zangu, I just sent custom safari request {$requestRef}."),
    'message'     => "Request received, {$data['full_name']}. Your reference is {$requestRef}. A safari planner will review it personally within " . \App\Services\PlannerAssignment::deadlineHours() . " hours and send you a proposal.",
]);
