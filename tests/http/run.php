<?php
/**
 * HTTP smoke tests for the public approval-gate routes, through PHP's
 * built-in server (tests/http/router.php). Uses the same database and
 * mail settings as tests/run.php: run it against the CI/test database
 * only, never production. Sends no email (the queue is only inspected).
 *
 *   php -d variables_order=EGPCS tests/http/run.php
 */
require_once __DIR__ . '/../../app/bootstrap.php';

use App\Models\Database;
use App\Services\BookingIntake;
use App\Services\BookingTracking;
use App\Services\QuoteApproval;

$port = (int)(getenv('HTTP_TEST_PORT') ?: 8765);
$base = "http://127.0.0.1:$port/safari-zangu";
$root = dirname(__DIR__, 2);

// Fresh rate-limit folder per run, so repeated runs never trip the limits.
$rlDir = sys_get_temp_dir() . '/szv-http-rl-' . bin2hex(random_bytes(4));
putenv("RATE_LIMIT_DIR=$rlDir");
$cmd = [PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', "127.0.0.1:$port", "$root/tests/http/router.php"];
$server = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root);
register_shutdown_function(function () use ($server) { proc_terminate($server); proc_close($server); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$jar = tempnam(sys_get_temp_dir(), 'szvjar');
function http(string $method, string $url, array $post = [], ?string $jar = null, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60]);
    if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($jar) { curl_setopt($ch, CURLOPT_COOKIEJAR, $jar); curl_setopt($ch, CURLOPT_COOKIEFILE, $jar); }
    if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = substr($raw, 0, $hs);
    preg_match('/^Location:\s*(.+)$/mi', $headers, $m);
    return ['code' => $code, 'body' => substr($raw, $hs), 'location' => trim($m[1] ?? '')];
}

$passed = 0; $failed = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "  \033[32m✓\033[0m $name\n"; }
    else { $failed++; echo "  \033[31m✗\033[0m $name" . ($detail ? " — $detail" : '') . "\n"; }
}

// ── Fixtures ─────────────────────────────────────────────────────
$db = Database::getInstance();
$tag = bin2hex(random_bytes(3));
$db->prepare("INSERT INTO admin_users (username, full_name, email, role, is_active, password_hash, can_approve_quotes, created_at) VALUES (?, 'Http Approver', ?, 'admin', 1, 'x', 1, NOW())")
   ->execute(["http_appr_$tag", "appr-$tag@example.test"]);
$appr = (int)$db->lastInsertId();
$db->prepare("INSERT INTO admin_users (username, full_name, email, role, is_active, password_hash, can_approve_quotes, created_at) VALUES (?, 'Http Planner', ?, 'staff', 1, 'x', 0, NOW())")
   ->execute(["http_plan_$tag", "plan-$tag@example.test"]);
$plan = (int)$db->lastInsertId();
$db->prepare("INSERT INTO packages (slug, name, duration_days, price_1pax, accommodation_level, is_active) VALUES (?,?,3,900,'midrange',1)")
   ->execute(["http-$tag", "Http Test Package $tag"]);
$package = $db->query("SELECT * FROM packages WHERE id = " . (int)$db->lastInsertId())->fetch(\PDO::FETCH_ASSOC);
$mk = fn(string $who) => BookingIntake::createFromPackage($db, $package, [
    'full_name' => "Http $who", 'email' => "http-$who-$tag@example.test", 'adults' => 2,
    'travel_date' => date('Y-m-d', strtotime('+160 days')),
]);

$draft = $mk('draft');                       // never approved
$sent  = $mk('sent');                        // approved and sent
QuoteApproval::submit($db, $sent['quotation_id'], $plan);
QuoteApproval::approve($db, $sent['quotation_id'], $appr);
QuoteApproval::send($db, $sent['quotation_id'], $appr);
$sentQ = QuoteApproval::quote($db, $sent['quotation_id']);

// Admin-created quote (no booking yet), approved and sent, for the accept flow.
$db->prepare("INSERT INTO quotations (quote_ref, client_name, client_email, adults, children, duration_days, start_date, accommodation_level,
              line_items, subtotal, vat, grand_total, deposit_amount, status, approval_status, version, created_at)
              VALUES (?, 'Http Accept', ?, 2, 0, 3, ?, 'midrange', ?, 1500, 0, 1500, 375, 'draft', 'draft', 1, NOW())")
   ->execute(["HTTPQ$tag", "http-accept-$tag@example.test", date('Y-m-d', strtotime('+170 days')), json_encode([['description' => 'x', 'amount' => 1500]])]);
$acceptQid = (int)$db->lastInsertId();
QuoteApproval::submit($db, $acceptQid, $plan);
QuoteApproval::approve($db, $acceptQid, $appr);
QuoteApproval::send($db, $acceptQid, $appr);
$acceptQ = QuoteApproval::quote($db, $acceptQid);

// A sent quote that was then reopened: its old link must not show the new draft.
$reop = $mk('reopened');
QuoteApproval::submit($db, $reop['quotation_id'], $plan);
QuoteApproval::approve($db, $reop['quotation_id'], $appr);
QuoteApproval::send($db, $reop['quotation_id'], $appr);
QuoteApproval::reopen($db, $reop['quotation_id'], $appr, 'client asked for a different lodge');
$reopQ = QuoteApproval::quote($db, $reop['quotation_id']);

echo "HTTP approval gate\n";

// ── quote_view ───────────────────────────────────────────────────
$r = http('GET', "$base/api/quote_view.php?t={$reopQ['public_token']}");
check('Reopened quote link shows a holding page, not the draft', $r['code'] === 200 && str_contains($r['body'], 'being updated') && !str_contains($r['body'], 'Accept and pay deposit'), "code {$r['code']}");

$r = http('GET', "$base/api/quote_view.php?t={$acceptQ['public_token']}", [], $jar);
check('Sent quote link shows the quotation and the accept button', $r['code'] === 200 && str_contains($r['body'], 'Accept and pay deposit'), "code {$r['code']}");
preg_match('/name="_csrf" value="([a-f0-9]+)"/', $r['body'], $m);
$csrf = $m[1] ?? '';
check('Accept form carries a CSRF token', $csrf !== '');

// ── quote_accept ─────────────────────────────────────────────────
$r = http('POST', "$base/api/quote_accept.php", ['t' => $acceptQ['public_token'], '_csrf' => 'bad'], $jar);
$n = (int)$db->query("SELECT COUNT(*) FROM bookings WHERE quotation_id = $acceptQid")->fetchColumn();
$fake = http('GET', "$base/api/quote_view.php?t={$acceptQ['public_token']}&m=" . urlencode('Pay to account FAKE-123'), [], $jar);
check('Accept without a valid CSRF token creates nothing', $r['code'] === 303 && $n === 0, "code {$r['code']}, bookings $n");
check('…the page explains why, and a link cannot put its own text there', str_contains($fake['body'], 'session expired') && !str_contains($fake['body'], 'FAKE-123'));
$r = http('GET', "$base/api/quote_view.php?t={$acceptQ['public_token']}", [], $jar);
check('…and the explanation shows only once', !str_contains($r['body'], 'session expired'));

$r = http('POST', "$base/api/quote_accept.php", ['t' => $acceptQ['public_token'], '_csrf' => $csrf], $jar);
check('Accept redirects to the payment page by quote token', $r['code'] === 303 && str_contains($r['location'], 'confirmation.php?qt=' . $acceptQ['public_token']), $r['location']);
$r2 = http('POST', "$base/api/quote_accept.php", ['t' => $acceptQ['public_token'], '_csrf' => $csrf], $jar);
$n = (int)$db->query("SELECT COUNT(*) FROM bookings WHERE quotation_id = $acceptQid")->fetchColumn();
check('Pressing accept twice still makes exactly one booking', $n === 1 && $r2['code'] === 303, "bookings $n");

$r = http('GET', "$base/confirmation.php?qt={$acceptQ['public_token']}", [], $jar);
check('Payment page by quote token offers payment', $r['code'] === 200 && str_contains($r['body'], 'Pay Online') && str_contains($r['body'], 'Quotation<br><em>Accepted'), "code {$r['code']}");
check('Track password is shown once on that page', str_contains($r['body'], 'Your Track Booking Password'));
$r = http('GET', "$base/confirmation.php?qt={$acceptQ['public_token']}", [], $jar);
check('…and not again on reload', !str_contains($r['body'], 'Your Track Booking Password'));

// ── confirmation by ref + date, before approval ──────────────────
$bd = $db->query("SELECT * FROM bookings WHERE booking_ref = " . $db->quote($draft['booking_ref']))->fetch(\PDO::FETCH_ASSOC);
$r = http('GET', "$base/confirmation.php?ref={$bd['booking_ref']}&date={$bd['travel_date']}");
check('Before approval the page says "Request received" and offers no payment',
    $r['code'] === 200 && str_contains($r['body'], 'Request<br><em>Received') && !str_contains($r['body'], 'Pay Online')
    && !str_contains($r['body'], 'paypal-button-container') && !str_contains($r['body'], 'Bank Transfer'), "code {$r['code']}");
check('…and never says "Booking Confirmed"', !str_contains($r['body'], 'Booking<br><em>Confirmed'));

// ── track_lookup / PDFs / PayPal before approval ─────────────────
$pwd = BookingTracking::issue($db, $draft['booking_ref']);
$r = http('POST', "$base/api/track_lookup.php", ['ref' => $draft['booking_ref'], 'password' => $pwd]);
$j = json_decode($r['body'], true) ?: [];
check('Track lookup before approval: estimate, basics and stage only',
    ($j['success'] ?? false) && ($j['released'] ?? null) === false && !isset($j['total_amount']) && !isset($j['download_token'])
    && !isset($j['email']) && isset($j['stage_label']) && array_key_exists('itinerary', $j) && $j['itinerary'] === null, substr($r['body'], 0, 200));

$tok = BookingTracking::issueDownloadToken($draft['booking_ref']);
foreach (['track_quotation_pdf', 'track_itinerary_pdf', 'track_booking_pdf'] as $ep) {
    $r = http('GET', "$base/api/$ep.php?ref={$draft['booking_ref']}&token=$tok");
    check("$ep refuses an unapproved booking", $r['code'] === 403 && !str_starts_with($r['body'], '%PDF'), "code {$r['code']}");
}

$page = http('GET', "$base/track.php", [], $jar);
preg_match('/CSRF_TOKEN\s*=\s*"([a-f0-9]+)"/', $page['body'], $m);
$csrf2 = $m[1] ?? $csrf;
$r = http('POST', "$base/api/paypal_create_order.php", ['ref' => $draft['booking_ref'], 'password' => $pwd, '_csrf' => $csrf2], $jar);
$j = json_decode($r['body'], true) ?: [];
check('PayPal order creation is refused before approval', ($j['success'] ?? true) === false && str_contains($j['message'] ?? '', 'reviewed'), substr($r['body'], 0, 200));

// ── after send: released ─────────────────────────────────────────
$pwd2 = BookingTracking::issue($db, $sent['booking_ref']);
$r = http('POST', "$base/api/track_lookup.php", ['ref' => $sent['booking_ref'], 'password' => $pwd2]);
$j = json_decode($r['body'], true) ?: [];
check('Track lookup after send returns the full booking', ($j['released'] ?? null) === true && isset($j['total_amount'], $j['download_token']), substr($r['body'], 0, 200));

// ── book.php?quote= ──────────────────────────────────────────────
$draftQ = QuoteApproval::quote($db, $draft['quotation_id']);
$db->prepare("UPDATE quotations SET public_token = ? WHERE id = ?")->execute([bin2hex(random_bytes(24)), $draftQ['id']]);
$draftQ = QuoteApproval::quote($db, $draft['quotation_id']);
$r = http('GET', "$base/book.php?quote={$draftQ['public_token']}");
check('book.php does not pre-fill from an unapproved quote', $r['code'] === 200 && !str_contains($r['body'], 'Pre-filled from Quotation'), "code {$r['code']}");
$r = http('GET', "$base/book.php?quote={$sentQ['public_token']}");
check('book.php sends an already-booked quote to its own page instead of making a second booking', $r['code'] === 303 && str_contains($r['location'], 'quote_view.php'), "code {$r['code']} {$r['location']}");

// ── level picker (Phase 2) ───────────────────────────────────────
$db->exec("DELETE FROM settings WHERE `key` = 'level_picker_enabled'");
$db->exec("INSERT INTO settings (`key`, `value`) VALUES ('level_picker_enabled', '0')");
$r = http('GET', "$base/api/level_options.php?package_id={$package['id']}&level=luxury&adults=2&lodge[s0]=1");
$j = json_decode($r['body'], true) ?: [];
check('Level options with the picker off: price only, at the package level, browser level ignored',
    $r['code'] === 200 && ($j['price_only'] ?? false) === true && ($j['level'] ?? '') === 'midrange' && !isset($j['stops']), substr($r['body'], 0, 200));
$r = http('GET', "$base/api/level_options.php?mode=custom&level=luxury&parks[]=tarangire");
check('Custom-form lodge options are not served while the picker is off', $r['code'] === 404, "code {$r['code']}");
$r = http('GET', "$base/book.php?package={$package['slug']}");
check('Booking form shows no level cards while the picker is off', $r['code'] === 200 && !str_contains($r['body'], 'class="lp-card"'), "code {$r['code']}");

$db->exec("UPDATE settings SET `value` = '1' WHERE `key` = 'level_picker_enabled'");
$r = http('GET', "$base/api/level_options.php?package_id={$package['id']}&level=luxury&adults=2");
$j = json_decode($r['body'], true) ?: [];
$leak = preg_match('/"(supplier_id|rate_per_person|rate_per_room|single_supplement|child_rate|available_rooms|notes|daily_rate|fuel_cost_day|driver_cost_day|is_recommended|line_items|days)"/', $r['body']);
check('Level options with the picker on use the allow-list (no rates, suppliers, notes or room counts)',
    $r['code'] === 200 && ($j['level'] ?? '') === 'luxury' && isset($j['final_note']) && !$leak, substr($r['body'], 0, 200));
$r = http('GET', "$base/api/level_options.php?mode=custom&level=luxury&parks[]=tarangire&parks[]=" . urlencode('x"><script>'));
$j = json_decode($r['body'], true) ?: [];
check('Custom-form lodge options work when on, carry no price and drop an unknown park key',
    $r['code'] === 200 && is_array($j['price'] ?? null) && array_key_exists('total', $j['price']) && $j['price']['total'] === null
    && count($j['stops'] ?? []) === 1 && !str_contains($r['body'], '<script>'), substr($r['body'], 0, 200));
$r = http('GET', "$base/book.php?package={$package['slug']}");
check('Booking form shows the five level cards when the picker is on', substr_count($r['body'], 'class="lp-card"') === 5, "cards " . substr_count($r['body'], 'class="lp-card"'));
$r = http('GET', "$base/");
check('Custom form: destinations are listed again, Luxury is its own level, and the optional lodge step shows when on',
    $r['code'] === 200 && str_contains($r['body'], 'data-key="tarangire"') && str_contains($r['body'], 'id="cs-lp"')
    && (bool)preg_match('/id="cs-acc".*?value="luxury"/s', $r['body']), "code {$r['code']}");
// Real booking POST with the picker on: level validated server-side, preferences stored, tampered keys ignored.
$bookPost = function (string $who) use ($base, $jar, $package): array {
    $pg = http('GET', "$base/book.php?package={$package['slug']}", [], $jar);
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $pg['body'], $m);
    $r = http('POST', "$base/api/book.php", [
        '_csrf' => $m[1] ?? '', 'full_name' => "Http $who", 'email' => "http-$who-" . bin2hex(random_bytes(2)) . '@example.test',
        'phone' => '+255700000000', 'adults' => '2', 'children' => '0', 'package_id' => (string)$package['id'],
        'travel_date' => date('Y-m-d', strtotime('+120 days')), 'accommodation_level' => 'luxury',
        'lodge[s0]' => '999999', 'lodge[evil]' => '1', 'payment_method' => 'bank_transfer',
    ], $jar);
    return json_decode($r['body'], true) ?: ['raw' => substr($r['body'], 0, 200)];
};
$j = $bookPost('on');
$bk = $db->query("SELECT accommodation_level, level_preferences, total_amount FROM bookings WHERE booking_ref = " . $db->quote($j['booking_ref'] ?? '-'))->fetch(\PDO::FETCH_ASSOC) ?: [];
$pref = json_decode((string)($bk['level_preferences'] ?? ''), true) ?: [];
check('Booking POST with the picker on stores the validated level and the preferences',
    ($j['success'] ?? false) === true && ($bk['accommodation_level'] ?? '') === 'luxury' && ($pref['level'] ?? '') === 'luxury', json_encode($j));

$db->exec("UPDATE settings SET `value` = '0' WHERE `key` = 'level_picker_enabled'");
$j = $bookPost('off');
$bk = $db->query("SELECT accommodation_level, level_preferences, total_amount FROM bookings WHERE booking_ref = " . $db->quote($j['booking_ref'] ?? '-'))->fetch(\PDO::FETCH_ASSOC) ?: [];
check('Booking POST with the picker off ignores the browser level: package level and package price',
    ($j['success'] ?? false) === true && ($bk['accommodation_level'] ?? '') === 'midrange' && $bk['level_preferences'] === null
    && abs((float)$bk['total_amount'] - 1800.0) < 0.01, json_encode($j) . ' ' . json_encode($bk));
$r = http('GET', "$base/");
check('…and the lodge step is absent when off', $r['code'] === 200 && !str_contains($r['body'], 'id="cs-lp"'), "code {$r['code']}");

// ── Visit sources, Book Now (Request Quote / Request Booking), Customize ──
$db->exec("DELETE FROM attribution_visits");
$ua = ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) SZVHttpTest/1.0'];
$jarA = tempnam(sys_get_temp_dir(), 'szvjar');
$utmQ = 'utm_source=Instagram&utm_medium=social&utm_campaign=booknow&utm_content=' . urlencode('<script>');

$r = http('GET', "$base/afcon-2027.php?$utmQ", [], $jarA, $ua);
check('The retired AFCON address forwards (301) to Book Now with its tags', $r['code'] === 301
    && str_ends_with($r['location'], '/book.php?' . $utmQ), "code {$r['code']} → {$r['location']}");
check('Sitemap and footer no longer list an AFCON page',
    !str_contains((string)file_get_contents($root . '/sitemap.xml'), 'afcon') && !str_contains((string)file_get_contents($root . '/layouts/footer.php'), 'afcon'));
$v = $db->query("SELECT page, utm_source, utm_medium, utm_campaign, utm_content FROM attribution_visits ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
check('Landing is recorded once with validated UTM (bad values dropped)',
    count($v) === 1 && $v[0]['utm_source'] === 'instagram' && $v[0]['utm_campaign'] === 'booknow' && $v[0]['utm_content'] === null, json_encode($v));
http('GET', "$base/about.php", [], $jarA, $ua);
check('Further pages in the same visit add no rows', (int)$db->query("SELECT COUNT(*) FROM attribution_visits")->fetchColumn() === 1);
http('GET', "$base/book.php?utm_source=x", [], null, ['User-Agent: Googlebot/2.1']);
check('Bots are not counted', (int)$db->query("SELECT COUNT(*) FROM attribution_visits")->fetchColumn() === 1);

$pg = http('GET', "$base/book.php?package_id={$package['id']}", [], $jarA, $ua);
preg_match('/name="_csrf" value="([a-f0-9]+)"/', $pg['body'], $m);
$qPos = strpos($pg['body'], 'id="quote-submit"'); $bPos = strpos($pg['body'], 'id="booking-submit"');
check('Book Now shows Request Quote above Request Booking', $qPos !== false && $bPos !== false && $qPos < $bPos
    && str_contains($pg['body'], 'name="intent" value="quote"') && str_contains($pg['body'], 'name="intent" value="booking"'));
$bookingsBefore = (int)$db->query("SELECT COUNT(*) FROM bookings")->fetchColumn();
$qEmail = 'quote-' . bin2hex(random_bytes(2)) . '@example.test';
$r = http('POST', "$base/api/book.php", [
    '_csrf' => $m[1] ?? '', 'intent' => 'quote', 'full_name' => 'Quote Visitor', 'email' => $qEmail, 'phone' => '+255700000001',
    'adults' => '2', 'children' => '0', 'package_id' => (string)$package['id'], 'travel_date' => '2027-06-26',
    'utm_source' => 'evil', 'total_amount' => '1', 'payment_method' => 'bank_transfer',
], $jarA, $ua);
$j = json_decode($r['body'], true) ?: [];
$cr = $db->query("SELECT id, request_type, base_package_id, review_status, assigned_to, utm_source, utm_campaign, landing_page, attribution_tracked
                    FROM custom_safari_requests WHERE request_ref = " . $db->quote($j['request_ref'] ?? '-'))->fetch(\PDO::FETCH_ASSOC) ?: [];
check('Request Quote: a quote request with a reference, and NO booking, no track password, no redirect',
    !empty($j['success']) && ($cr['request_type'] ?? '') === 'package_quote' && (int)($cr['base_package_id'] ?? 0) === (int)$package['id']
    && ($cr['review_status'] ?? '') === 'received' && empty($j['redirect']) && empty($j['booking_ref'])
    && (int)$db->query("SELECT COUNT(*) FROM bookings")->fetchColumn() === $bookingsBefore, substr($r['body'], 0, 200));
check('…it carries the visit source from earlier pages (not from the form)',
    ($cr['utm_source'] ?? '') === 'instagram' && ($cr['utm_campaign'] ?? '') === 'booknow' && ($cr['landing_page'] ?? '') === '/afcon-2027.php' && (int)($cr['attribution_tracked'] ?? 0) === 1, json_encode($cr));
$dq = $db->query("SELECT approval_status, grand_total FROM quotations WHERE custom_request_id = " . (int)($cr['id'] ?? 0))->fetch(\PDO::FETCH_ASSOC) ?: [];
check('…with a draft quotation priced on the server (browser total ignored)',
    ($dq['approval_status'] ?? '') === 'draft' && (float)($dq['grand_total'] ?? 0) === 1800.0, json_encode($dq));

$pg = http('GET', "$base/book.php?package_id={$package['id']}", [], $jarA, $ua);
preg_match('/name="_csrf" value="([a-f0-9]+)"/', $pg['body'], $m);
$r = http('POST', "$base/api/book.php", [
    '_csrf' => $m[1] ?? '', 'intent' => 'booking', 'full_name' => 'Booking Visitor', 'email' => 'book-' . bin2hex(random_bytes(2)) . '@example.test', 'phone' => '+255700000002',
    'adults' => '2', 'package_id' => (string)$package['id'], 'travel_date' => '2027-06-27', 'payment_method' => 'bank_transfer',
], $jarA, $ua);
$j = json_decode($r['body'], true) ?: [];
$bk = $db->query("SELECT review_status, utm_source, attribution_tracked FROM bookings WHERE booking_ref = " . $db->quote($j['booking_ref'] ?? '-'))->fetch(\PDO::FETCH_ASSOC) ?: [];
check('Request Booking still creates a booking held for review, with its source',
    ($bk['review_status'] ?? '') === 'received' && ($bk['utm_source'] ?? '') === 'instagram' && (int)($bk['attribution_tracked'] ?? 0) === 1, json_encode($bk) . ' ' . substr($r['body'], 0, 150));

// Review Queue label (same expression as admin/review_queue.php).
$rq = $db->query("SELECT CASE WHEN c.request_type = 'package_quote' THEN CONCAT('Quote request · ', COALESCE(bp.name, 'package')) END w
                    FROM custom_safari_requests c LEFT JOIN packages bp ON bp.id = c.base_package_id WHERE c.id = " . (int)($cr['id'] ?? 0))->fetchColumn();
check('Review Queue label for the quote request names the package', $rq === 'Quote request · ' . $package['name'], (string)$rq);

// Customize: start from a package.
$home = http('GET', "$base/?from_package={$package['id']}", [], $jarA, $ua);
check('Custom form offers "Start from scratch" / "Start from a package", preselecting ?from_package',
    str_contains($home['body'], 'id="cs-start"') && (bool)preg_match('/value="package"\s+checked/', $home['body'])
    && (bool)preg_match('/<option value="' . $package['id'] . '"\s+selected/', $home['body']));
$home2 = http('GET', "$base/?from_package=999999", [], $jarA, $ua);
check('…an unknown package id starts from scratch', (bool)preg_match('/value="scratch"\s+checked/', $home2['body']));
preg_match('/name="_csrf" value="([a-f0-9]+)"/', $home['body'], $m);
$r = http('POST', "$base/api/custom_safari.php", [
    '_csrf' => $m[1] ?? '', 'full_name' => 'Custom Visitor', 'email' => 'cust-' . bin2hex(random_bytes(2)) . '@example.test',
    'adults' => '2', 'duration_days' => '6', 'destinations' => ['Serengeti National Park'], 'start_mode' => 'package',
    'base_package_id' => (string)$package['id'],
], $jarA, $ua);
$j = json_decode($r['body'], true) ?: [];
$c = $db->query("SELECT request_type, base_package_id, duration_days FROM custom_safari_requests WHERE email LIKE 'cust-%@example.test' ORDER BY id DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC) ?: [];
check('A custom request started from a package records the package and keeps the traveller\'s edits',
    !empty($j['success']) && ($c['request_type'] ?? '') === 'custom' && (int)($c['base_package_id'] ?? 0) === (int)$package['id'] && (int)($c['duration_days'] ?? 0) === 6,
    json_encode($c) . ' ' . substr($r['body'], 0, 150));

$rep = \App\Services\VisitSourceKpi::report($db, date('Y-m-d'), date('Y-m-d'));
$ig = array_values(array_filter($rep['rows'], fn($x) => $x['source'] === 'instagram'))[0] ?? [];
check('KPI report: Instagram visit, booking, quote request and custom request counted separately; rates wait for enough data',
    ($ig['visits'] ?? 0) === 1 && ($ig['bookings'] ?? 0) === 1 && ($ig['quote_requests'] ?? 0) === 1 && ($ig['custom_requests'] ?? 0) === 1
    && $rep['totals']['request_rate'] === null, json_encode($ig));
$r = http('GET', "$base/afcon-2027.php?a=%22%3E%0D%0AX:1", [], null, $ua);
check('The AFCON forward drops an odd query string rather than echo it into the header', $r['code'] === 301 && str_ends_with($r['location'], '/book.php'), $r['location']);
@unlink($jarA);

@unlink($jar);
foreach (glob("$rlDir/*.json") ?: [] as $f) @unlink($f);
@rmdir($rlDir);
echo "----------------------------------------\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
