<?php
/**
 * Phase 1 (approval gate). Runs against the CI database (schema snapshot +
 * tests/fixtures/ci_seed.sql). Creates its own users, package and quotes
 * with example.test addresses; sends nothing (MAIL_IMMEDIATE_SEND=off and
 * the queue is only inspected, never processed).
 */
use App\Mail\Mailer;
use App\Models\Database;
use App\Services\BookingIntake;
use App\Services\BookingReminderScheduler;
use App\Services\PlannerAssignment;
use App\Services\QuoteApproval;
use App\Services\QuoteConversion;

$db = Database::getInstance();
$ag = 'ag' . substr(bin2hex(random_bytes(3)), 0, 6);

/** Make an admin user; returns id. */
$mkUser = function (string $role, array $flags = []) use ($db, $ag): int {
    static $n = 0; $n++;
    $db->prepare("INSERT INTO admin_users (username, full_name, email, role, is_active, password_hash, is_planner, can_approve_quotes, created_at)
                  VALUES (?,?,?,?,1,'x',?,?,NOW())")
       ->execute(["{$ag}_{$role}{$n}", ucfirst($role) . " Tester{$n}", "{$ag}{$n}@example.test", $role,
                  (int)($flags['planner'] ?? 0), (int)($flags['approve'] ?? 0)]);
    return (int)$db->lastInsertId();
};
/** Make a quotation in a given state; returns id. */
$mkQuote = function (array $over = []) use ($db, $ag): int {
    static $n = 0; $n++;
    $row = array_merge([
        'quote_ref' => strtoupper("{$ag}Q{$n}"), 'client_name' => 'Quote Tester', 'client_email' => "{$ag}q{$n}@example.test",
        'adults' => 2, 'children' => 0, 'duration_days' => 3, 'start_date' => date('Y-m-d', strtotime('+120 days')),
        'accommodation_level' => 'midrange', 'line_items' => json_encode([['description' => 'Test line', 'amount' => 1000]]),
        'subtotal' => 1000, 'vat' => 0, 'grand_total' => 1000, 'deposit_amount' => 250, 'status' => 'draft',
        'approval_status' => 'draft', 'version' => 1, 'created_by' => null,
    ], $over);
    $cols = implode(',', array_keys($row));
    $db->prepare("INSERT INTO quotations ($cols, created_at) VALUES (" . rtrim(str_repeat('?,', count($row)), ',') . ", NOW())")
       ->execute(array_values($row));
    return (int)$db->lastInsertId();
};
$queued = function (string $template, string $to) use ($db): int {
    $s = $db->prepare("SELECT COUNT(*) FROM email_queue WHERE template = ? AND to_email = ?");
    $s->execute([$template, $to]);
    return (int)$s->fetchColumn();
};

// Fresh, predictable planner pool for this run.
$db->exec("UPDATE admin_users SET is_planner = 0");
$planner1  = $mkUser('staff', ['planner' => 1]);
$planner2  = $mkUser('staff', ['planner' => 1]);
$approver  = $mkUser('admin', ['approve' => 1]);
$approver2 = $mkUser('admin', ['approve' => 1]);
$staffNo   = $mkUser('staff');
$agent     = $mkUser('agent', ['planner' => 1, 'approve' => 1]); // flags must be ignored
$super     = $mkUser('superadmin');

$db->prepare("INSERT INTO packages (slug, name, duration_days, price_1pax, accommodation_level, is_active) VALUES (?,?,3,800,'midrange',1)")
   ->execute(["{$ag}-pkg", "Gate Test Package {$ag}"]);
$package = $db->query("SELECT * FROM packages WHERE id = " . (int)$db->lastInsertId())->fetch(\PDO::FETCH_ASSOC);

// The sequence below walks one quotation through its life; $state carries ids.
$state = [];

// ── Roles ────────────────────────────────────────────────────────

test('An agent can never approve or plan, whatever its flags say', function () use ($db, $agent) {
    $a = QuoteApproval::actor($db, $agent);
    assertFalse(QuoteApproval::canApprove($a));
    assertFalse(QuoteApproval::isPlanner($a));
});

test('A superadmin always approves; plain staff only with the flag', function () use ($db, $super, $staffNo, $approver) {
    assertTrue(QuoteApproval::canApprove(QuoteApproval::actor($db, $super)));
    assertFalse(QuoteApproval::canApprove(QuoteApproval::actor($db, $staffNo)));
    assertTrue(QuoteApproval::canApprove(QuoteApproval::actor($db, $approver)));
});

// ── Mailer gate ──────────────────────────────────────────────────

test('Mailer::queue refuses a quotation PDF of an unapproved quote, and queues nothing', function () use ($db, $mkQuote, $queued) {
    $qid = $mkQuote();
    $to  = "gate-q-$qid@example.test";
    $res = Mailer::queue('quotation_ready', ['to_email' => $to, 'client_name' => 'X'], null, null,
        [['doc' => 'quotation', 'quotation_id' => $qid, 'path' => '/nonexistent.pdf', 'name' => 'Q.pdf']]);
    assertSame(false, $res);
    assertTrue(str_contains((string)Mailer::lastRefusal(), 'not approved'), 'refusal reason: ' . Mailer::lastRefusal());
    assertSame(0, $queued('quotation_ready', $to));
});

test('Mailer::queue refuses a PDF that does not declare what it is', function () {
    $res = Mailer::queue('quotation_ready', ['to_email' => 'gate-undeclared@example.test'], null, null,
        [['path' => '/tmp/anything.pdf', 'name' => 'mystery.pdf']]);
    assertSame(false, $res);
    assertTrue(str_contains((string)Mailer::lastRefusal(), 'did not declare'));
});

test('Mailer::queue refuses a declared PDF that names no quotation', function () {
    assertSame(false, Mailer::queue('quotation_ready', ['to_email' => 'gate-noid@example.test'], null, null,
        [['doc' => 'quotation_itinerary', 'path' => '/x.pdf', 'name' => 'I.pdf']]));
});

test('Mailer::queueRaw is gated the same way', function () use ($mkQuote) {
    $qid = $mkQuote();
    assertSame(false, Mailer::queueRaw('gate-raw@example.test', 'X', 'S', '<p>b</p>',
        [['doc' => 'quotation', 'quotation_id' => $qid, 'path' => '/x.pdf', 'name' => 'Q.pdf']], 'manual'));
});

test('A voucher needs a confirmed booking', function () use ($db) {
    $ref = 'SZVTESTV' . strtoupper(bin2hex(random_bytes(2)));
    $db->prepare("INSERT INTO bookings (booking_ref, full_name, email, phone, travelers, travel_date, total_amount, deposit_amount, review_status, created_at)
                  VALUES (?, 'V', 'v@example.test', '', 2, '2027-07-01', 100, 25, 'sent', NOW())")->execute([$ref]);
    $att = [['doc' => 'voucher', 'booking_ref' => $ref, 'path' => '/x.pdf', 'name' => 'V.pdf']];
    assertTrue(QuoteApproval::attachmentRefusal($att, $db) !== null);
    $db->prepare("UPDATE bookings SET review_status='confirmed' WHERE booking_ref=?")->execute([$ref]);
    assertSame(null, QuoteApproval::attachmentRefusal($att, $db));
});

test('sendRow (the path an email_queue retry takes) re-checks the gate and marks the row failed', function () use ($db, $mkQuote) {
    $qid = $mkQuote();
    $db->prepare("INSERT INTO email_queue (to_email, to_name, subject, body, template, attachments, status, attempts, created_at)
                  VALUES ('gate-retry@example.test', 'X', 'S', 'b', 'quotation_ready', ?, 'pending', 0, NOW())")
       ->execute([json_encode([['doc' => 'quotation', 'quotation_id' => $qid, 'path' => '/x.pdf', 'name' => 'Q.pdf']])]);
    $id  = (int)$db->lastInsertId();
    $row = $db->query("SELECT * FROM email_queue WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
    assertSame(false, Mailer::sendRow($row, 1));
    $after = $db->query("SELECT status, last_error FROM email_queue WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
    assertSame('failed', $after['status']);
    assertTrue(str_starts_with((string)$after['last_error'], 'Blocked by approval gate'));
});

// ── Intake: request received, planner, draft ─────────────────────

test('A web booking creates a received booking + DRAFT quote, emails "Request received", never "Booking Confirmed"', function () use ($db, $package, $queued, &$state) {
    $email = 'intake-' . bin2hex(random_bytes(3)) . '@example.test';
    $r = BookingIntake::createFromPackage($db, $package, [
        'full_name' => 'Intake Tester', 'email' => $email, 'adults' => 2, 'children' => 0,
        'travel_date' => date('Y-m-d', strtotime('+150 days')), 'accommodation_level' => 'midrange',
    ], ['source' => 'web']);
    $b = $db->query("SELECT * FROM bookings WHERE booking_ref = " . $db->quote($r['booking_ref']))->fetch(\PDO::FETCH_ASSOC);
    $q = QuoteApproval::quote($db, (int)$r['quotation_id']);
    assertSame('received', $b['review_status']);
    assertSame('draft', $q['approval_status']);
    assertSame('draft', $q['status']);
    assertSame(1, $queued('booking_request_received', $email));
    assertSame(0, $queued('booking_confirmation', $email));
    assertFalse(QuoteApproval::bookingReleased($db, $b), 'payment must stay closed');
    $dep = $db->prepare("SELECT COUNT(*) FROM booking_reminders WHERE booking_ref = ? AND type = 'deposit_due'");
    $dep->execute([$r['booking_ref']]);
    assertSame(0, (int)$dep->fetchColumn(), 'no deposit clock before the quote is sent');
    assertTrue($b['review_due_at'] !== null, 'has a review deadline');
    assertTrue(in_array($r['planner_id'], [$state['p1'] ?? null, $state['p2'] ?? null], true) || $r['planner_id'] !== null, 'has a planner');
    $state['intake'] = $r + ['email' => $email];
});

test('Round robin alternates between planners', function () use ($db, $package, $planner1, $planner2) {
    $got = [];
    for ($i = 0; $i < 4; $i++) {
        $r = BookingIntake::createFromPackage($db, $package, [
            'full_name' => 'RR', 'email' => "rr$i-" . bin2hex(random_bytes(2)) . '@example.test', 'adults' => 1,
            'travel_date' => date('Y-m-d', strtotime('+200 days')),
        ]);
        $got[] = $r['planner_id'];
    }
    assertTrue(in_array($planner1, $got, true) && in_array($planner2, $got, true), 'both planners used: ' . json_encode($got));
    for ($i = 1; $i < 4; $i++) assertTrue($got[$i] !== $got[$i - 1], 'consecutive requests go to different planners: ' . json_encode($got));
});

test('With no planners the request stays unassigned and the admin is emailed', function () use ($db, $package, $planner1, $planner2, $queued) {
    $db->exec("UPDATE admin_users SET is_planner = 0 WHERE id IN ($planner1, $planner2)");
    try {
        $before = $queued('review_unassigned_admin', ADMIN_EMAIL);
        $r = BookingIntake::createFromPackage($db, $package, [
            'full_name' => 'Nobody', 'email' => 'np-' . bin2hex(random_bytes(2)) . '@example.test', 'adults' => 1,
            'travel_date' => date('Y-m-d', strtotime('+200 days')),
        ]);
        assertSame(null, $r['planner_id']);
        assertSame($before + 1, $queued('review_unassigned_admin', ADMIN_EMAIL));
    } finally {
        $db->exec("UPDATE admin_users SET is_planner = 1 WHERE id IN ($planner1, $planner2)");
    }
});

test('A package with no itinerary still gets a draft quote with one flat line', function () use ($db, $package) {
    $r = BookingIntake::createFromPackage($db, $package, [
        'full_name' => 'Flat', 'email' => 'flat-' . bin2hex(random_bytes(2)) . '@example.test', 'adults' => 2,
        'travel_date' => date('Y-m-d', strtotime('+200 days')),
    ]);
    $q = QuoteApproval::quote($db, (int)$r['quotation_id']);
    $lines = json_decode($q['line_items'], true);
    assertSame(1, count($lines));
    assertSame(1600.0, (float)$q['grand_total'], 'price_1pax × travellers, unchanged from before');
});

// ── Submit / approve / self-approval ─────────────────────────────

test('A planner submits; the same person cannot approve their own quote without a reason', function () use ($db, $planner1, $approver, &$state) {
    $qid = (int)$state['intake']['quotation_id'];
    // Make the approver also the preparer to exercise the self-approval rule.
    $res = QuoteApproval::submit($db, $qid, $approver);
    assertTrue($res['ok'], $res['message']);
    assertSame('awaiting_approval', QuoteApproval::quote($db, $qid)['approval_status']);
    $self = QuoteApproval::approve($db, $qid, $approver);
    assertFalse($self['ok'], 'self-approval without reason must fail');
    $short = QuoteApproval::approve($db, $qid, $approver, 'ok');
    assertFalse($short['ok'], 'a too-short reason must fail');
    $b = $db->query("SELECT review_status FROM bookings WHERE quotation_id = $qid")->fetchColumn();
    assertSame('awaiting_approval', $b);
});

test('Staff without approval rights cannot approve', function () use ($db, $staffNo, &$state) {
    $res = QuoteApproval::approve($db, (int)$state['intake']['quotation_id'], $staffNo);
    assertFalse($res['ok']);
});

test('Send back with notes, resubmit, then another approver approves', function () use ($db, $approver, $approver2, &$state) {
    $qid = (int)$state['intake']['quotation_id'];
    $rc = QuoteApproval::requestChanges($db, $qid, $approver2, 'Please check the Tarangire lodge rate.');
    assertTrue($rc['ok'], $rc['message']);
    assertSame('changes_needed', QuoteApproval::quote($db, $qid)['approval_status']);
    assertTrue(QuoteApproval::submit($db, $qid, $approver)['ok']);
    $ok = QuoteApproval::approve($db, $qid, $approver2);
    assertTrue($ok['ok'], $ok['message']);
    $q = QuoteApproval::quote($db, $qid);
    assertTrue(QuoteApproval::isReleased($q));
    assertSame($approver2, (int)$q['approved_by']);
    assertFalse(QuoteApproval::isSentToTraveller($q), 'approved is not yet sent');
});

test('Self-approval is allowed with a written reason, and recorded', function () use ($db, $mkQuote, $approver) {
    $qid = $mkQuote(['created_by' => $approver]);
    assertTrue(QuoteApproval::submit($db, $qid, $approver)['ok']);
    $res = QuoteApproval::approve($db, $qid, $approver, 'Only approver on duty this weekend');
    assertTrue($res['ok'], $res['message']);
    $q = QuoteApproval::quote($db, $qid);
    assertSame('Only approver on duty this weekend', $q['self_approval_reason']);
    $ev = $db->query("SELECT COUNT(*) FROM quotation_approval_events WHERE quotation_id = $qid AND action = 'self_approved'")->fetchColumn();
    assertSame(1, (int)$ev);
});

// ── Versioning ───────────────────────────────────────────────────

test('A material edit after approval bumps the version and returns the quote to draft', function () use ($db, $mkQuote, $approver, $approver2) {
    $qid = $mkQuote();
    QuoteApproval::submit($db, $qid, $approver);
    QuoteApproval::approve($db, $qid, $approver2);
    $before = QuoteApproval::quote($db, $qid);
    $db->exec("UPDATE quotations SET grand_total = 1200 WHERE id = $qid");
    assertTrue(QuoteApproval::recordEdit($db, $qid, $before, $approver));
    $q = QuoteApproval::quote($db, $qid);
    assertSame(2, (int)$q['version']);
    assertSame('draft', $q['approval_status']);
    assertFalse(QuoteApproval::isReleased($q));
    // An old-version PDF can no longer be attached.
    assertTrue(QuoteApproval::attachmentRefusal([['doc' => 'quotation', 'quotation_id' => $qid, 'version' => 1, 'path' => '/x.pdf', 'name' => 'q.pdf']], $db) !== null);
});

test('A non-material edit (phone number) does not bump the version', function () use ($db, $mkQuote, $approver, $approver2) {
    $qid = $mkQuote();
    QuoteApproval::submit($db, $qid, $approver);
    QuoteApproval::approve($db, $qid, $approver2);
    $before = QuoteApproval::quote($db, $qid);
    $db->exec("UPDATE quotations SET client_phone = '+255000' WHERE id = $qid");
    assertFalse(QuoteApproval::recordEdit($db, $qid, $before, $approver));
    assertTrue(QuoteApproval::isReleased(QuoteApproval::quote($db, $qid)));
});

// ── Payment before approval ──────────────────────────────────────

test('Money recorded before approval is kept, the booking is held, an admin is alerted', function () use ($db, $queued, &$state) {
    // A second intake booking, still in draft.
    $ref = $state['intake']['booking_ref'];
    $other = $db->query("SELECT b.booking_ref, b.email FROM bookings b JOIN quotations q ON q.id = b.quotation_id
                          WHERE q.approval_status = 'draft' AND b.review_status = 'received' ORDER BY b.id DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
    $db->prepare("UPDATE bookings SET amount_paid = 100, payment_status = 'deposit_paid' WHERE booking_ref = ?")->execute([$other['booking_ref']]);
    $alerts = $queued('payment_before_approval_admin', ADMIN_EMAIL);
    assertSame('held', QuoteApproval::markPaymentReceived($db, $other['booking_ref'], 'test'));
    assertSame($alerts + 1, $queued('payment_before_approval_admin', ADMIN_EMAIL));
    assertSame(0, $queued('booking_confirmation', $other['email']));
    $b = $db->prepare("SELECT review_status, amount_paid FROM bookings WHERE booking_ref = ?");
    $b->execute([$other['booking_ref']]);
    $row = $b->fetch(\PDO::FETCH_ASSOC);
    assertTrue($row['review_status'] !== 'confirmed');
    assertSame(100.0, (float)$row['amount_paid'], 'the payment is never dropped');
});

// ── Send ─────────────────────────────────────────────────────────

test('Sending an unapproved quote is refused', function () use ($db, $mkQuote, $approver) {
    $res = QuoteApproval::send($db, $mkQuote(), $approver);
    assertFalse($res['ok']);
});

test('Send emails the approved version once, sets valid_until, starts the deposit clock', function () use ($db, $approver2, $queued, &$state) {
    $qid = (int)$state['intake']['quotation_id'];
    $res = QuoteApproval::send($db, $qid, $approver2);
    assertTrue($res['ok'], $res['message']);
    $q = QuoteApproval::quote($db, $qid);
    assertTrue(QuoteApproval::isSentToTraveller($q));
    assertSame(date('Y-m-d', strtotime('+' . QUOTATION_VALIDITY_DAYS . ' days')), $q['valid_until']);
    assertTrue((bool)preg_match('/^[a-f0-9]{48}$/', $q['public_token']));
    assertSame(1, $queued('quotation_ready', $state['intake']['email']));
    $att = $db->prepare("SELECT attachments FROM email_queue WHERE template = 'quotation_ready' AND to_email = ?");
    $att->execute([$state['intake']['email']]);
    $files = array_column(json_decode((string)$att->fetchColumn(), true) ?: [], 'name');
    if (defined('PDF_STORAGE_DIR') && PDF_STORAGE_DIR) {
        // PDFs render only where the output dir is writable (tests point PDF_STORAGE_DIR at a temp dir).
        assertSame(2, count($files), 'quotation + itinerary attached: ' . json_encode($files));
        foreach ($files as $f) assertTrue(str_contains($f, '-v1'), "versioned file name: $f");
    }
    $again = QuoteApproval::send($db, $qid, $approver2);
    assertFalse($again['ok'], 'a double click cannot send twice');
    assertSame(1, $queued('quotation_ready', $state['intake']['email']));
    $b = $db->query("SELECT * FROM bookings WHERE quotation_id = $qid")->fetch(\PDO::FETCH_ASSOC);
    assertSame('sent', $b['review_status']);
    assertTrue(QuoteApproval::bookingReleased($db, $b));
    $dep = $db->prepare("SELECT COUNT(*) FROM booking_reminders WHERE booking_ref = ? AND type = 'deposit_due' AND status = 'pending'");
    $dep->execute([$b['booking_ref']]);
    assertSame(1, (int)$dep->fetchColumn());
    $state['token'] = $q['public_token'];
});

test('Reminders: deposit needs release, departure and win-back need a confirmed booking', function () use ($db, &$state) {
    $b = $db->query("SELECT * FROM bookings WHERE booking_ref = " . $db->quote($state['intake']['booking_ref']))->fetch(\PDO::FETCH_ASSOC);
    assertSame(null, BookingReminderScheduler::ineligibleReason($db, $b, 'deposit_due'));
    assertTrue(BookingReminderScheduler::ineligibleReason($db, $b, 'departure') !== null);
    assertTrue(BookingReminderScheduler::ineligibleReason($db, $b, 'win_back') !== null);
    $cancelled = $b; $cancelled['payment_status'] = 'cancelled';
    assertTrue(BookingReminderScheduler::ineligibleReason($db, $cancelled, 'deposit_due') !== null);
});

// ── Deposit → confirmed, exactly once ────────────────────────────

test('A deposit on a sent quote confirms the booking and sends "Booking Confirmed" once', function () use ($db, $queued, &$state) {
    $ref = $state['intake']['booking_ref'];
    $db->prepare("UPDATE bookings SET amount_paid = deposit_amount, payment_status = 'deposit_paid' WHERE booking_ref = ?")->execute([$ref]);
    assertSame('confirmed', QuoteApproval::markPaymentReceived($db, $ref, 'test'));
    assertSame('already_confirmed', QuoteApproval::markPaymentReceived($db, $ref, 'test'));
    assertSame(1, $queued('booking_confirmation', $state['intake']['email']));
    $b = $db->query("SELECT * FROM bookings WHERE booking_ref = " . $db->quote($ref))->fetch(\PDO::FETCH_ASSOC);
    assertSame('confirmed', $b['review_status']);
    assertSame(null, BookingReminderScheduler::ineligibleReason($db, $b, 'departure'));
});

// ── Conversion ───────────────────────────────────────────────────

test('Converting an unapproved quote is refused and creates nothing', function () use ($db, $mkQuote) {
    $qid = $mkQuote();
    $res = QuoteConversion::convert($db, $qid, ['source' => 'admin']);
    assertFalse($res['ok']);
    assertSame(0, (int)$db->query("SELECT COUNT(*) FROM bookings WHERE quotation_id = $qid")->fetchColumn());
});

test('A quote that already has a booking returns that booking, never a duplicate', function () use ($db, &$state) {
    $qid = (int)$state['intake']['quotation_id'];
    $res = QuoteConversion::convert($db, $qid, ['source' => 'traveller']);
    assertTrue($res['ok'], $res['message']);
    assertFalse($res['created']);
    assertSame($state['intake']['booking_ref'], $res['booking_ref']);
    assertSame(1, (int)$db->query("SELECT COUNT(*) FROM bookings WHERE quotation_id = $qid")->fetchColumn());
});

test('Traveller acceptance needs the quote sent; admin conversion of an approved quote creates one booking, idempotently', function () use ($db, $mkQuote, $approver, $approver2, $queued) {
    $qid = $mkQuote();
    QuoteApproval::submit($db, $qid, $approver);
    QuoteApproval::approve($db, $qid, $approver2);
    $t = QuoteConversion::convert($db, $qid, ['source' => 'traveller']);
    assertFalse($t['ok'], 'approved but not sent: the traveller cannot accept');
    $a = QuoteConversion::convert($db, $qid, ['source' => 'admin', 'actor_id' => $approver2]);
    assertTrue($a['ok'] && $a['created'], $a['message']);
    $b = QuoteConversion::convert($db, $qid, ['source' => 'admin']);
    assertFalse($b['created']);
    assertSame($a['booking_ref'], $b['booking_ref']);
    assertSame(1, (int)$db->query("SELECT COUNT(*) FROM bookings WHERE quotation_id = $qid")->fetchColumn());
    $email = QuoteApproval::quote($db, $qid)['client_email'];
    assertSame(0, $queued('booking_confirmation', $email), 'no "Booking Confirmed" before the deposit');
});

test('Concurrent-style double accept by the traveller still yields one booking', function () use ($db, $mkQuote, $approver, $approver2) {
    $qid = $mkQuote();
    QuoteApproval::submit($db, $qid, $approver);
    QuoteApproval::approve($db, $qid, $approver2);
    assertTrue(QuoteApproval::send($db, $qid, $approver2)['ok']);
    $r1 = QuoteConversion::convert($db, $qid, ['source' => 'traveller']);
    $r2 = QuoteConversion::convert($db, $qid, ['source' => 'traveller']);
    assertTrue($r1['created'] && !$r2['created']);
    assertSame($r1['booking_ref'], $r2['booking_ref']);
    $b = $db->query("SELECT review_status FROM bookings WHERE quotation_id = $qid")->fetchColumn();
    assertSame('sent', $b);
});

test('An expired quote cannot be accepted by the traveller', function () use ($db, $mkQuote, $approver, $approver2) {
    $qid = $mkQuote();
    QuoteApproval::submit($db, $qid, $approver);
    QuoteApproval::approve($db, $qid, $approver2);
    QuoteApproval::send($db, $qid, $approver2);
    $db->exec("UPDATE quotations SET valid_until = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id = $qid");
    $r = QuoteConversion::convert($db, $qid, ['source' => 'traveller']);
    assertFalse($r['ok']);
    assertTrue(str_contains($r['message'], 'expired'));
});

// ── Backfill (the migration's data step) ─────────────────────────

test('Backfill marks legacy sent quotes approved as "legacy", with no faked approver', function () use ($db, $mkQuote) {
    $qid = $mkQuote(['status' => 'sent', 'approval_status' => 'draft', 'approved_by' => null]);
    $sql = file_get_contents(__DIR__ . '/../../sql/2026_12_approval_gate.sql');
    foreach (\App\Helpers\SqlSplitter::statements($sql) as $st) {
        if (stripos($st, 'UPDATE quotations') === 0) $db->exec($st);
    }
    $q = QuoteApproval::quote($db, $qid);
    assertSame('approved', $q['approval_status']);
    assertSame(1, (int)$q['is_legacy_approval']);
    assertSame(null, $q['approved_by']);
    assertTrue(str_starts_with((string)$q['approval_notes'], 'legacy'));
    assertTrue(QuoteApproval::isSentToTraveller($q));
});

// ── Escalation cron ──────────────────────────────────────────────

test('The escalation cron alerts once for a request past its deadline', function () use ($db, $package, $queued) {
    $r = BookingIntake::createFromPackage($db, $package, [
        'full_name' => 'Late', 'email' => 'late-' . bin2hex(random_bytes(2)) . '@example.test', 'adults' => 1,
        'travel_date' => date('Y-m-d', strtotime('+200 days')),
    ]);
    $db->prepare("UPDATE bookings SET review_due_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE booking_ref = ?")->execute([$r['booking_ref']]);
    $before = $queued('review_overdue_admin', ADMIN_EMAIL);
    $php = escapeshellarg(PHP_BINARY);
    $cron = escapeshellarg(__DIR__ . '/../../api/cron/process_review_escalations.php');
    exec("$php -d variables_order=EGPCS $cron 2>&1", $out1, $code1);
    exec("$php -d variables_order=EGPCS $cron 2>&1", $out2, $code2);
    assertSame(0, $code1, implode("\n", $out1));
    assertSame($before + 1, $queued('review_overdue_admin', ADMIN_EMAIL), 'exactly one alert across two runs');
    assertSame('0 request(s) escalated.', trim(end($out2)));
    $e = $db->prepare("SELECT escalated_at FROM bookings WHERE booking_ref = ?");
    $e->execute([$r['booking_ref']]);
    assertTrue($e->fetchColumn() !== null);
});

// ── Routes call the gate (contract) ──────────────────────────────

test('Every traveller-facing route checks the gate', function () {
    $root = __DIR__ . '/../..';
    $must = [
        'api/quote_view.php'           => 'isSentToTraveller',
        'public/book.php'              => 'isSentToTraveller',
        'api/quote_accept.php'         => 'QuoteConversion::convert',
        'api/convert_quotation.php'    => 'QuoteConversion::convert',
        'api/track_lookup.php'         => 'bookingReleased',
        'api/track_booking_pdf.php'    => 'bookingReleased',
        'api/track_quotation_pdf.php'  => 'bookingReleased',
        'api/track_itinerary_pdf.php'  => 'bookingReleased',
        'api/check_booking.php'        => 'bookingReleased',
        'api/paypal_create_order.php'  => 'bookingReleased',
        'api/record_payment.php'       => 'markPaymentReceived',
        'admin/bookings.php'           => 'markPaymentReceived',
        'api/booking_email.php'        => 'bookingReleased',
        'api/quotation_email.php'      => 'QuoteApproval::send',
        'admin/quotations.php'         => 'isReleased',
        'views/confirmation.php'       => 'bookingReleased',
        'api/voucher_email.php'        => "'confirmed'",
        'api/cron/process_reminders.php' => 'ineligibleReason',
    ];
    foreach ($must as $file => $needle) {
        assertTrue(str_contains((string)file_get_contents("$root/$file"), $needle), "$file must call $needle");
    }
});

test('Customer-facing copy no longer promises instant confirmation or "pay within 48 hours"', function () {
    $root = __DIR__ . '/../..';
    foreach (['views/book.php', 'views/confirmation.php', 'api/quotation_pdf.php', 'api/booking_pdf.php'] as $f) {
        $s = (string)file_get_contents("$root/$f");
        assertFalse(str_contains($s, 'Instant confirmation'), "$f");
        assertFalse((bool)preg_match('/within 48 hours/i', $s), "$f");
    }
});

// ── Book Now: Request Quote (no booking) ─────────────────────────

test('Request Quote creates a quote request + DRAFT quote, with a planner and deadline, and NO booking', function () use ($db, $package, $queued) {
    $email = 'quote-' . bin2hex(random_bytes(3)) . '@example.test';
    $bookingsBefore = (int)$db->query("SELECT COUNT(*) FROM bookings")->fetchColumn();
    $r = BookingIntake::createQuoteRequest($db, $package, [
        'full_name' => 'Quote Tester', 'email' => $email, 'adults' => 2, 'children' => 1,
        'travel_date' => date('Y-m-d', strtotime('+120 days')), 'accommodation_level' => 'luxury',
        'special_request' => 'Vegetarian meals',
    ]);
    assertSame($bookingsBefore, (int)$db->query("SELECT COUNT(*) FROM bookings")->fetchColumn(), 'no booking is created');
    assertTrue((bool)preg_match('/^SZV-R\d{6}$/', $r['request_ref']));
    $c = $db->query("SELECT * FROM custom_safari_requests WHERE id = " . (int)$r['request_id'])->fetch(\PDO::FETCH_ASSOC);
    assertSame('package_quote', $c['request_type']);
    assertSame((int)$package['id'], (int)$c['base_package_id']);
    assertSame('luxury', $c['accommodation_standard']);
    assertSame('received', $c['review_status']);
    assertTrue($c['review_due_at'] !== null, 'has a review deadline');
    assertTrue($c['assigned_to'] !== null, 'has a planner');
    assertTrue(str_contains($c['message'], 'Vegetarian meals'));
    $q = QuoteApproval::quote($db, (int)$r['quotation_id']);
    assertSame((int)$r['request_id'], (int)$q['custom_request_id']);
    assertSame(null, $q['booking_ref']);
    assertSame('draft', $q['approval_status']);
    assertSame(3, (int)$q['adults'] + (int)$q['children']);
    assertFalse(QuoteApproval::isSentToTraveller($q), 'nothing reaches the traveller before approval');
    assertSame(1, $queued('custom_request_ack', $email));
    assertSame(0, $queued('booking_request_received', $email));
});

test('A browser-sent level outside the list falls back to the package level', function () use ($db, $package) {
    $r = BookingIntake::createQuoteRequest($db, $package, [
        'full_name' => 'Quote Level', 'email' => 'ql-' . bin2hex(random_bytes(3)) . '@example.test', 'adults' => 1,
        'accommodation_level' => 'platinum',
    ]);
    $lvl = $db->query("SELECT accommodation_standard FROM custom_safari_requests WHERE id = " . (int)$r['request_id'])->fetchColumn();
    assertSame('midrange', $lvl);
});
