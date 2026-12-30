<?php
/**
 * Review escalation: once a booking request or custom safari request has
 * passed its review deadline (review_due_at, REVIEW_DEADLINE_HOURS after it
 * arrived) and has still not been sent to the traveller, alert the manager
 * (ADMIN_EMAIL) ONCE. escalated_at records that, so a request is never
 * escalated twice.
 *
 * Cron (Hostinger Control Panel → Cron Jobs): run every 15 minutes —
 *   0,15,30,45 * * * * php8.3 /home/u662187129/domains/safarizanguven.com/public_html/api/cron/process_review_escalations.php
 */
require_once __DIR__ . '/../../app/bootstrap.php';

use App\Mail\Mailer;

$isCli      = php_sapi_name() === 'cli';
$cronSecret = defined('CRON_SECRET') ? CRON_SECRET : '';
$hasKey     = $cronSecret !== '' && isset($_GET['key']) && hash_equals($cronSecret, $_GET['key']);
if (!$isCli && !$hasKey) { http_response_code(403); exit('Forbidden'); }

$db = \App\Models\Database::getInstance();
$open = "('received','in_review','awaiting_approval','changes_needed')";

$items = [];
try {
    $db->beginTransaction();
    $sources = [
        ['entity' => 'booking', 'sql' =>
            "SELECT b.id, b.booking_ref AS ref, b.full_name AS client_name, b.review_due_at, b.assigned_to
               FROM bookings b
              WHERE b.review_status IN $open AND b.payment_status <> 'cancelled'
                AND b.review_due_at IS NOT NULL AND b.review_due_at <= NOW() AND b.escalated_at IS NULL
              ORDER BY b.review_due_at LIMIT 200 FOR UPDATE SKIP LOCKED",
         'mark' => "UPDATE bookings SET escalated_at = NOW() WHERE id = ? AND escalated_at IS NULL"],
        ['entity' => 'custom_request', 'sql' =>
            "SELECT c.id, COALESCE(c.request_ref, CONCAT('#', c.id)) AS ref, c.full_name AS client_name, c.review_due_at, c.assigned_to
               FROM custom_safari_requests c
              WHERE c.review_status IN $open AND c.status NOT IN ('closed','converted')
                AND c.review_due_at IS NOT NULL AND c.review_due_at <= NOW() AND c.escalated_at IS NULL
              ORDER BY c.review_due_at LIMIT 200 FOR UPDATE SKIP LOCKED",
         'mark' => "UPDATE custom_safari_requests SET escalated_at = NOW() WHERE id = ? AND escalated_at IS NULL"],
    ];
    $names = [];
    foreach ($db->query("SELECT id, COALESCE(NULLIF(full_name,''), username) AS n FROM admin_users")->fetchAll(\PDO::FETCH_ASSOC) as $p) {
        $names[(int)$p['id']] = $p['n'];
    }
    foreach ($sources as $src) {
        foreach ($db->query($src['sql'])->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $mark = $db->prepare($src['mark']);
            $mark->execute([(int)$r['id']]);
            if ($mark->rowCount() === 0) continue;
            $planner = $r['assigned_to'] ? ($names[(int)$r['assigned_to']] ?? ('user #' . (int)$r['assigned_to'])) : 'unassigned';
            $items[] = ['entity' => $src['entity'], 'id' => (int)$r['id'], 'ref' => $r['ref'],
                        'client_name' => $r['client_name'], 'planner' => $planner,
                        'due' => date('d M Y H:i', strtotime($r['review_due_at']))];
        }
    }
    if ($items) {
        $queued = Mailer::queueAdmin('review_overdue_admin', ['items' => $items]);
        if ($queued === false) {
            // Not escalated after all: try again on the next run.
            $db->rollBack();
            error_log('[review_escalations] could not queue the alert; nothing marked');
            echo "Alert could not be queued.\n";
            exit(1);
        }
    }
    $db->commit();
} catch (\Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('[review_escalations] ' . $e->getMessage());
    echo "Error.\n";
    exit(1);
}

foreach ($items as $it) {
    \App\Services\ActivityLog::record('review_escalated', $it['entity'], $it['id'], ['ref' => $it['ref']]);
}
echo count($items) . " request(s) escalated.\n";
