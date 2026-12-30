<?php
/**
 * Level picker data for the booking form: lodges per stop, the matching
 * vehicle and how many are needed, the level's extras, and the price,
 * all computed on the server (App\Services\LevelPicker).
 *
 * GET package_id, level, travel_date, adults, children, lodge[sN]=id
 *
 * The response is App\Services\LevelPicker::publicView(): an allow-list.
 * Supplier rates, supplier ids, internal notes and room counts never
 * leave the server. Off (404) until the level_picker_enabled setting is
 * on, except for a signed-in admin previewing with preview=1. While the
 * picker is off it still answers in "price only" mode for the booking
 * form's price preview: the package's own level, no lodge or vehicle data.
 */
ob_start();
require_once __DIR__ . '/../app/bootstrap.php';

use App\Middleware\RateLimiter;
use App\Services\LevelPicker;

function lo_out(int $code, array $d): void {
    ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

$db = \App\Models\Database::getInstance();
$pickerOn = LevelPicker::enabled($db) || (LevelPicker::previewAllowed() && !empty($_GET['preview']));
if (!RateLimiter::check('level_options', 120, 3600)) {
    lo_out(429, ['success' => false, 'message' => 'Too many requests. Please try again later.']);
}

// Custom safari form: lodges per chosen destination, no price.
if (($_GET['mode'] ?? '') === 'custom') {
    if (!$pickerOn) lo_out(404, ['success' => false, 'message' => 'Not available.']);
    $cpicks = [];
    foreach ((array)($_GET['lodge'] ?? []) as $k => $v) if (is_string($k)) $cpicks[$k] = (int)$v;
    $o = LevelPicker::customOptions($db, (string)($_GET['level'] ?? ''), (array)($_GET['parks'] ?? []), $cpicks);
    $view = LevelPicker::publicView($o);
    unset($view['vehicle']);
    $view['price'] = ['total' => null, 'deposit' => null, 'partial' => true, 'label' => 'Price on request'];
    lo_out(200, ['success' => true] + $view);
}

$pid = (int)($_GET['package_id'] ?? 0);
$package = $pid ? (new \App\Models\Package())->findById($pid) : null;
if (!$package || empty($package['is_active'])) lo_out(404, ['success' => false, 'message' => 'Package not found.']);

$picks = [];
foreach ($pickerOn ? (array)($_GET['lodge'] ?? []) : [] as $k => $v) {
    if (is_string($k) && preg_match('/^s\d{1,2}$/', $k)) $picks[$k] = (int)$v;
}
$date = (string)($_GET['travel_date'] ?? '');

try {
    $o = LevelPicker::options($db, $package, $pickerOn ? (string)($_GET['level'] ?? '') : null, [
        'travel_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : null,
        'adults'      => min(30, max(1, (int)($_GET['adults'] ?? 2))),
        'children'    => min(20, max(0, (int)($_GET['children'] ?? 0))),
        'lodges'      => $picks,
    ]);
} catch (\Throwable $e) {
    error_log('[level_options] ' . $e->getMessage());
    lo_out(500, ['success' => false, 'message' => 'Could not load options.']);
}
$view = LevelPicker::publicView($o);
if (!$pickerOn) {
    $view = ['level' => $view['level'], 'level_label' => $view['level_label'], 'price' => $view['price'], 'final_note' => $view['final_note'], 'price_only' => true];
}
lo_out(200, ['success' => true] + $view);
