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

$cmd = [PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', "127.0.0.1:$port", "$root/tests/http/router.php"];
$server = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root);
register_shutdown_function(function () use ($server) { proc_terminate($server); proc_close($server); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$jar = tempnam(sys_get_temp_dir(), 'szvjar');
function http(string $method, string $url, array $post = [], ?string $jar = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60]);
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
check('Accept without a valid CSRF token creates nothing', $r['code'] === 303 && $n === 0, "code {$r['code']}, bookings $n");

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

@unlink($jar);
echo "----------------------------------------\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
