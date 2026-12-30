<?php
/**
 * Review queue: every booking request and custom safari request that has
 * not yet been sent to the traveller, plus every quotation awaiting
 * approval, oldest first. Filters: all, assigned to me, awaiting my
 * approval. Planners start a review here; admins and approvers reassign.
 */
require_once __DIR__ . '/../app/bootstrap.php';

use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Services\PlannerAssignment;
use App\Services\QuoteApproval;

AuthMiddleware::requireAdmin();
if (AuthMiddleware::isAgentRole()) { header('Location: index.php'); exit; }

$db    = \App\Models\Database::getInstance();
$myId  = (int)($_SESSION['admin_user_id'] ?? 0);
$me    = QuoteApproval::actor($db, $myId);
$canApprove  = QuoteApproval::canApprove($me);
$canReassign = $me && (in_array($me['role'], ['admin', 'superadmin'], true) || $canApprove);

// ── Actions ─────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CsrfMiddleware::validateOrDie();
    $entity = (string)($_POST['entity'] ?? '');
    $key    = (string)($_POST['key'] ?? '');
    if (!isset(PlannerAssignment::ENTITIES[$entity]) || $key === '') {
        $res = ['ok' => false, 'message' => 'Unknown record.'];
    } else {
        $key = $entity === 'custom_request' ? (int)$key : strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $key));
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'start_review') {
            $res = QuoteApproval::startReview($db, $entity, $key, $myId);
        } elseif ($action === 'reassign') {
            $pid = (int)($_POST['planner_id'] ?? 0) ?: null;
            $res = PlannerAssignment::reassign($db, $entity, $key, $pid, $myId);
        } else {
            $res = ['ok' => false, 'message' => 'Unknown action.'];
        }
    }
    $qs = http_build_query(['f' => $_POST['f'] ?? 'all', 'msg' => ($res['ok'] ? '✓ ' : '✗ ') . $res['message']]);
    header('Location: review_queue.php?' . $qs, true, 303);
    exit;
}

$filter = in_array($_GET['f'] ?? '', ['all', 'mine', 'approve'], true) ? $_GET['f'] : 'all';
$open   = "('received','in_review','awaiting_approval','changes_needed')";

$rows = [];
if ($filter !== 'approve') {
    $mine = $filter === 'mine' ? ' AND b.assigned_to = ' . $myId : '';
    foreach ($db->query("
        SELECT 'booking' AS entity, b.booking_ref AS k, b.booking_ref AS ref, b.full_name AS client, b.package_name AS what,
               b.created_at, b.review_due_at, b.review_status, b.assigned_to, b.escalated_at,
               q.id AS quote_id, q.quote_ref, q.approval_status, q.version
          FROM bookings b LEFT JOIN quotations q ON q.id = b.quotation_id
         WHERE b.review_status IN $open AND b.payment_status <> 'cancelled' $mine")->fetchAll(\PDO::FETCH_ASSOC) as $r) $rows[] = $r;
    $mine = $filter === 'mine' ? ' AND c.assigned_to = ' . $myId : '';
    foreach ($db->query("
        SELECT 'custom_request' AS entity, c.id AS k, COALESCE(c.request_ref, CONCAT('#', c.id)) AS ref, c.full_name AS client,
               CASE WHEN c.request_type = 'package_quote' THEN CONCAT('Quote request · ', COALESCE(bp.name, 'package'))
                    WHEN bp.id IS NOT NULL THEN CONCAT('Custom safari (from ', bp.name, ')')
                    ELSE 'Custom safari' END AS what,
               c.request_type, c.created_at, c.review_due_at, c.review_status, c.assigned_to, c.escalated_at,
               q.id AS quote_id, q.quote_ref, q.approval_status, q.version
          FROM custom_safari_requests c
          LEFT JOIN packages bp ON bp.id = c.base_package_id
          LEFT JOIN quotations q ON q.id = (SELECT MAX(id) FROM quotations WHERE custom_request_id = c.id)
         WHERE c.review_status IN $open AND c.status NOT IN ('closed','converted') $mine")->fetchAll(\PDO::FETCH_ASSOC) as $r) $rows[] = $r;
}
if ($filter === 'approve' || $filter === 'all') {
    // Quotations waiting for an approver that are not already listed through
    // their booking or request above.
    $seen = array_filter(array_column($rows, 'quote_id'));
    foreach ($db->query("
        SELECT 'quotation' AS entity, q.id AS k, q.quote_ref AS ref, q.client_name AS client, q.package_name AS what,
               COALESCE(q.submitted_at, q.created_at) AS created_at, NULL AS review_due_at, 'awaiting_approval' AS review_status,
               q.prepared_by AS assigned_to, NULL AS escalated_at, q.id AS quote_id, q.quote_ref, q.approval_status, q.version
          FROM quotations q WHERE q.approval_status = 'awaiting_approval'")->fetchAll(\PDO::FETCH_ASSOC) as $r) {
        if ($filter === 'all' && in_array($r['quote_id'], $seen)) continue;
        $rows[] = $r;
    }
}
usort($rows, fn($a, $b) => strcmp((string)$a['created_at'], (string)$b['created_at']));

$names = [];
foreach ($db->query("SELECT id, COALESCE(NULLIF(full_name,''), username) AS n FROM admin_users")->fetchAll(\PDO::FETCH_ASSOC) as $u) $names[(int)$u['id']] = $u['n'];
$planners = PlannerAssignment::planners($db);
$counts = [
    'mine'    => (int)$db->query("SELECT (SELECT COUNT(*) FROM bookings WHERE assigned_to = $myId AND review_status IN $open AND payment_status <> 'cancelled')
                                       + (SELECT COUNT(*) FROM custom_safari_requests WHERE assigned_to = $myId AND review_status IN $open AND status NOT IN ('closed','converted'))")->fetchColumn(),
    'approve' => (int)$db->query("SELECT COUNT(*) FROM quotations WHERE approval_status = 'awaiting_approval'")->fetchColumn(),
];

$stageLabels = [
    'received' => ['Received', 'amber'], 'in_review' => ['In review', 'blue'],
    'awaiting_approval' => ['Awaiting approval', 'amber'], 'changes_needed' => ['Changes needed', 'red'],
];
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$pageTitle = 'Review Queue';
ob_start();
?>
<?php if (!empty($_GET['msg'])): ?>
<div class="admin-alert <?= str_starts_with((string)$_GET['msg'], '✓') ? 'admin-alert--success' : 'admin-alert--error' ?>" role="status" style="margin-bottom:1rem"><?= $e(mb_substr((string)$_GET['msg'], 0, 300)) ?></div>
<?php endif; ?>
<?php if (!$planners): ?>
<div class="admin-alert admin-alert--error" role="alert" style="margin-bottom:1rem">
  No active planners. New requests are left unassigned and the admin is emailed. Tick "Planner" on staff accounts in <a href="users.php">Users</a>.
</div>
<?php endif; ?>

<nav aria-label="Filter the queue" style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1rem">
  <a href="?f=all" class="admin-btn <?= $filter === 'all' ? 'admin-btn--primary' : 'admin-btn--outline' ?>" <?= $filter === 'all' ? 'aria-current="page"' : '' ?>>All open</a>
  <a href="?f=mine" class="admin-btn <?= $filter === 'mine' ? 'admin-btn--primary' : 'admin-btn--outline' ?>" <?= $filter === 'mine' ? 'aria-current="page"' : '' ?>>Assigned to me (<?= $counts['mine'] ?>)</a>
  <?php if ($canApprove): ?>
  <a href="?f=approve" class="admin-btn <?= $filter === 'approve' ? 'admin-btn--primary' : 'admin-btn--outline' ?>" <?= $filter === 'approve' ? 'aria-current="page"' : '' ?>>Awaiting my approval (<?= $counts['approve'] ?>)</a>
  <?php endif; ?>
</nav>

<div class="admin-card">
  <div class="admin-card-header"><h3>Oldest first · review deadline <?= PlannerAssignment::deadlineHours() ?> hours</h3></div>
  <div class="admin-table-wrap">
  <table class="admin-table">
    <thead><tr><th>Request</th><th>Client</th><th>Received</th><th>Due</th><th>Planner</th><th>Stage</th><th>Quotation</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
      $overdue = $r['review_due_at'] && strtotime($r['review_due_at']) < time();
      [$stLabel, $stBadge] = $stageLabels[$r['review_status']] ?? [$r['review_status'], 'gray'];
      $link = $r['entity'] === 'booking' ? 'bookings.php?view=' . rawurlencode($r['ref'])
            : ($r['entity'] === 'custom_request' ? 'custom_requests.php?search=' . rawurlencode($r['ref']) : 'quotation_new.php?id=' . (int)$r['k']);
    ?>
    <tr>
      <td><a href="<?= $e($link) ?>" style="font-weight:700"><?= $e($r['ref']) ?></a><br><span style="font-size:.7rem;color:var(--gray-500)"><?php if (($r['request_type'] ?? '') === 'package_quote'): ?><?= $e($r['what']) ?><?php else: ?><?= $e(['booking' => 'Booking', 'custom_request' => 'Custom request', 'quotation' => 'Quotation'][$r['entity']]) ?> · <?= $e($r['what']) ?><?php endif; ?></span></td>
      <td><?= $e($r['client']) ?></td>
      <td style="font-size:.78rem;white-space:nowrap"><?= $e(date('d M H:i', strtotime($r['created_at']))) ?></td>
      <td style="font-size:.78rem;white-space:nowrap<?= $overdue ? ';color:var(--red,#991b1b);font-weight:700' : '' ?>">
        <?= $r['review_due_at'] ? $e(date('d M H:i', strtotime($r['review_due_at']))) . ($overdue ? ' · overdue' : '') : '—' ?>
        <?= $r['escalated_at'] ? '<br><span style="font-size:.68rem">escalated</span>' : '' ?>
      </td>
      <td style="font-size:.8rem"><?= $r['assigned_to'] ? $e($names[(int)$r['assigned_to']] ?? '#' . (int)$r['assigned_to']) : '<em>Unassigned</em>' ?></td>
      <td><span class="badge-status badge-status--<?= $e($stBadge) ?>"><?= $e($stLabel) ?></span></td>
      <td style="font-size:.78rem">
        <?php if ($r['quote_id']): ?>
          <a href="quotation_new.php?id=<?= (int)$r['quote_id'] ?>"><?= $e($r['quote_ref']) ?></a> v<?= (int)$r['version'] ?><br><?= $e(str_replace('_', ' ', (string)$r['approval_status'])) ?>
        <?php elseif ($r['entity'] === 'custom_request'): ?>
          <a href="quotation_new.php?from_request=<?= (int)$r['k'] ?>">+ Create quotation</a>
        <?php else: ?>—<?php endif; ?>
      </td>
      <td style="white-space:nowrap">
        <?php if ($r['entity'] !== 'quotation' && $r['review_status'] === 'received'): ?>
        <form method="post" style="display:inline">
          <?= CsrfMiddleware::field() ?>
          <input type="hidden" name="action" value="start_review"><input type="hidden" name="f" value="<?= $e($filter) ?>">
          <input type="hidden" name="entity" value="<?= $e($r['entity']) ?>"><input type="hidden" name="key" value="<?= $e($r['k']) ?>">
          <button class="admin-btn admin-btn--outline" type="submit">Start review</button>
        </form>
        <?php endif; ?>
        <?php if ($r['entity'] !== 'quotation' && $canReassign && $planners): ?>
        <form method="post" style="display:inline-flex;gap:.25rem;align-items:center;margin-top:.25rem">
          <?= CsrfMiddleware::field() ?>
          <input type="hidden" name="action" value="reassign"><input type="hidden" name="f" value="<?= $e($filter) ?>">
          <input type="hidden" name="entity" value="<?= $e($r['entity']) ?>"><input type="hidden" name="key" value="<?= $e($r['k']) ?>">
          <label class="visually-hidden" for="rp-<?= $e($r['entity'] . $r['k']) ?>">Planner for <?= $e($r['ref']) ?></label>
          <select id="rp-<?= $e($r['entity'] . $r['k']) ?>" name="planner_id" class="admin-input" style="padding:.25rem;font-size:.75rem;width:auto">
            <option value="">Unassigned</option>
            <?php foreach ($planners as $p): ?>
            <option value="<?= (int)$p['id'] ?>" <?= (int)$r['assigned_to'] === (int)$p['id'] ? 'selected' : '' ?>><?= $e($p['full_name']) ?></option>
            <?php endforeach; ?>
          </select>
          <button class="admin-btn admin-btn--muted" type="submit">Assign</button>
        </form>
        <?php endif; ?>
        <?php if ($r['entity'] === 'quotation' || ($r['quote_id'] && $r['approval_status'] === 'awaiting_approval' && $canApprove)): ?>
        <a class="admin-btn admin-btn--primary" href="quotation_new.php?id=<?= (int)$r['quote_id'] ?>#ap-title">Review quote</a>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="8" class="admin-empty">Nothing waiting. Every request has been sent to its traveller.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</div>
<?php
$content = ob_get_clean();
require_once __DIR__ . '/../layouts/admin.php';
