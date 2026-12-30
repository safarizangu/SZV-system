<?php
/**
 * Approval panel for admin/quotation_new.php: status, version, who
 * prepared/approved it, the next actions this user may take, and the
 * approval history. Included only; never served on its own.
 *
 * Expects: $db, $q (quotation row), $id, $myId.
 */
if (!isset($q, $db, $id) || basename($_SERVER['SCRIPT_NAME'] ?? '') === basename(__FILE__)) { http_response_code(404); exit; }

use App\Services\QuoteApproval;

$apActor   = QuoteApproval::actor($db, (int)$myId);
$apActions = QuoteApproval::allowedActions($q, $apActor);
$apHistory = QuoteApproval::history($db, (int)$id);
$apNames   = [];
foreach (array_filter([(int)($q['prepared_by'] ?? 0), (int)($q['approved_by'] ?? 0)]) as $uid) {
    $u = QuoteApproval::actor($db, $uid);
    $apNames[$uid] = $u ? ($u['full_name'] ?: $u['username']) : '#' . $uid;
}
$apLabels = [
    'draft' => ['Draft', 'var(--text-muted, #6b6b63)'], 'awaiting_approval' => ['Awaiting approval', 'var(--warn-text, #92400e)'],
    'changes_needed' => ['Changes needed', 'var(--err-text, #991b1b)'], 'approved' => ['Approved', 'var(--ok-text, #166534)'],
];
[$apLabel, $apColor] = $apLabels[$q['approval_status']] ?? [$q['approval_status'], 'var(--gray-5, #48483e)'];
$apSent = QuoteApproval::isSentToTraveller($q);
$apIsSelf = (int)($q['prepared_by'] ?: $q['created_by']) === (int)$myId;
?>
<section class="admin-card" aria-labelledby="ap-title" style="margin-bottom:1.25rem;padding:1rem 1.25rem;border:1.5px solid var(--black,#0a0a0a)">
  <div style="display:flex;flex-wrap:wrap;gap:.75rem 1.5rem;align-items:baseline">
    <h2 id="ap-title" style="font-size:.72rem;letter-spacing:.14em;text-transform:uppercase;margin:0">Approval</h2>
    <span style="font-weight:700;color:<?= $apColor ?>"><?= htmlspecialchars($apLabel) ?><?= $apSent ? ' · sent' : '' ?></span>
    <span>Version <?= (int)$q['version'] ?></span>
    <?php if (!empty($q['prepared_by'])): ?><span>Prepared by <?= htmlspecialchars($apNames[(int)$q['prepared_by']] ?? '') ?></span><?php endif; ?>
    <?php if (!empty($q['approved_by'])): ?><span>Approved by <?= htmlspecialchars($apNames[(int)$q['approved_by']] ?? '') ?> <?= $q['approved_at'] ? 'on ' . date('d M Y H:i', strtotime($q['approved_at'])) : '' ?></span><?php endif; ?>
    <?php if (!empty($q['is_legacy_approval'])): ?><span style="color:var(--text-muted, #6b6b63)">Legacy: sent before the approval gate existed</span><?php endif; ?>
  </div>

  <?php if (!empty($q['approval_notes']) && $q['approval_status'] === 'changes_needed'): ?>
  <p style="margin:.75rem 0 0;padding:.6rem .8rem;background:var(--err-bg, #fef2f2);border-left:3px solid var(--err-text, #991b1b);font-size:.85rem">
    <strong>Changes requested:</strong> <?= nl2br(htmlspecialchars($q['approval_notes'])) ?>
  </p>
  <?php endif; ?>

  <?php if ($apActions): ?>
  <div style="display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.9rem;align-items:flex-start">
    <?php if (in_array('submit', $apActions, true)): ?>
    <form method="POST"><?= \App\Middleware\CsrfMiddleware::field() ?><input type="hidden" name="approval_action" value="submit">
      <button class="admin-btn admin-btn--primary" type="submit">Submit for approval</button></form>
    <?php endif; ?>

    <?php if (in_array('approve', $apActions, true)): ?>
    <form method="POST" style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:flex-start">
      <?= \App\Middleware\CsrfMiddleware::field() ?>
      <?php if ($apIsSelf && ($apActor['role'] ?? '') !== 'superadmin'): ?>
      <label style="font-size:.78rem;display:block;min-width:260px">You prepared this quote. Reason for approving it yourself (required):
        <textarea name="self_reason" class="admin-input" rows="2" minlength="10" required></textarea></label>
      <?php endif; ?>
      <button class="admin-btn admin-btn--success" type="submit" name="approval_action" value="approve_send">Approve and send to client</button>
      <button class="admin-btn admin-btn--outline" type="submit" name="approval_action" value="approve">Approve only</button>
    </form>
    <?php endif; ?>

    <?php if (in_array('request_changes', $apActions, true)): ?>
    <details><summary class="admin-btn admin-btn--outline" style="list-style:none;cursor:pointer">Send back with notes</summary>
      <form method="POST" style="margin-top:.5rem"><?= \App\Middleware\CsrfMiddleware::field() ?>
        <input type="hidden" name="approval_action" value="request_changes">
        <label for="ap-notes" style="font-size:.78rem">What needs to change?</label>
        <textarea id="ap-notes" name="notes" class="admin-input" rows="2" required></textarea>
        <button class="admin-btn admin-btn--danger" type="submit" style="margin-top:.4rem">Send back</button></form>
    </details>
    <?php endif; ?>

    <?php if (in_array('send', $apActions, true)): ?>
    <form method="POST"><?= \App\Middleware\CsrfMiddleware::field() ?><input type="hidden" name="approval_action" value="send">
      <button class="admin-btn admin-btn--success" type="submit">Send approved quote to client</button></form>
    <?php endif; ?>

    <?php if (in_array('reopen', $apActions, true)): ?>
    <details><summary class="admin-btn admin-btn--muted" style="list-style:none;cursor:pointer">Reopen as new version</summary>
      <form method="POST" style="margin-top:.5rem"><?= \App\Middleware\CsrfMiddleware::field() ?>
        <input type="hidden" name="approval_action" value="reopen">
        <label for="ap-reopen" style="font-size:.78rem">Why? (optional)</label>
        <textarea id="ap-reopen" name="notes" class="admin-input" rows="2"></textarea>
        <button class="admin-btn admin-btn--outline" type="submit" style="margin-top:.4rem">Reopen</button></form>
    </details>
    <?php endif; ?>
  </div>
  <?php elseif (!$apSent): ?>
  <p style="margin:.75rem 0 0;font-size:.82rem;color:var(--text-muted, #6b6b63)">
    <?= $q['approval_status'] === 'awaiting_approval' ? 'Waiting for an approver. You cannot approve this quotation.' : 'No actions available to you.' ?>
  </p>
  <?php endif; ?>

  <?php if ($apHistory): ?>
  <details style="margin-top:.9rem"><summary style="cursor:pointer;font-size:.78rem;font-weight:700">Approval history (<?= count($apHistory) ?>)</summary>
    <table class="admin-table" style="margin-top:.5rem;font-size:.78rem">
      <thead><tr><th>When</th><th>Version</th><th>Action</th><th>By</th><th>Notes</th></tr></thead>
      <tbody>
      <?php foreach ($apHistory as $ev): ?>
        <tr>
          <td><?= htmlspecialchars(date('d M Y H:i', strtotime($ev['created_at']))) ?></td>
          <td><?= (int)$ev['version'] ?></td>
          <td><?= htmlspecialchars(str_replace('_', ' ', $ev['action'])) ?></td>
          <td><?= htmlspecialchars($ev['actor_name'] ?? 'System') ?></td>
          <td><?= nl2br(htmlspecialchars((string)$ev['notes'])) ?><?php
            $docs = json_decode((string)$ev['documents'], true) ?: [];
            if ($docs) echo '<br><span style="color:var(--text-muted, #6b6b63)">Sent: ' . htmlspecialchars(implode(', ', array_column($docs, 'file'))) . '</span>';
          ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </details>
  <?php endif; ?>
</section>
