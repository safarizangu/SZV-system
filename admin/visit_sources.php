<?php
/**
 * Visit sources (UTM links): visits, bookings, quote requests, custom
 * requests, quotes sent and deposits by source, with a date filter and CSV
 * export. Read-only. Not for agents (cross-team figures).
 */
require_once __DIR__ . '/../app/bootstrap.php';

use App\Middleware\AuthMiddleware;
use App\Services\VisitSourceKpi;

AuthMiddleware::requireAdmin();
if (($_SESSION['admin_role'] ?? 'agent') === 'agent') { header('Location: index.php'); exit; }

$db = \App\Models\Database::getInstance();
$e  = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$from = (string)($_GET['from'] ?? date('Y-m-d', strtotime('-29 days')));
$to   = (string)($_GET['to'] ?? date('Y-m-d'));

try {
    $rep = VisitSourceKpi::report($db, $from, $to);
} catch (\Throwable $ex) {
    error_log('[SZV visit_sources] ' . $ex->getMessage());
    $rep = null;
}

$fmt = fn($v, string $suffix = '') => $v === null ? 'Not enough data' : $v . $suffix;
$cnt = fn(int $v) => $rep && $rep['has_data'] ? (string)$v : 'Not enough data';
$cols = ['Source', 'Medium', 'Campaign', 'Visits', 'Bookings', 'Quote requests', 'Custom requests', 'Requests per 100 visits', 'Quotes sent', 'Deposits paid'];
$line = fn($r) => [$r['source'], $r['medium'], $r['campaign'], $r['visits'], $r['bookings'], $r['quote_requests'], $r['custom_requests'], $r['request_rate'], $r['quotes_sent'], $r['deposits_paid']];

if ($rep && ($_GET['export'] ?? '') === 'csv') {
    \App\Services\ActivityLog::record('visit_sources_export', 'report', null, ['from' => $rep['from'], 'to' => $rep['to']]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="szv-visit-sources-' . $rep['from'] . '-to-' . $rep['to'] . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, $cols);
    foreach ($rep['rows'] as $r) fputcsv($out, array_map([VisitSourceKpi::class, 'csvCell'], $line($r)));
    $t = $rep['totals'];
    fputcsv($out, array_map([VisitSourceKpi::class, 'csvCell'], ['TOTAL', '', '', $t['visits'], $t['bookings'], $t['quote_requests'], $t['custom_requests'], $t['request_rate'], $t['quotes_sent'], $t['deposits_paid']]));
    fputcsv($out, []);
    fputcsv($out, ['Period', $rep['from'] . ' to ' . $rep['to']]);
    fputcsv($out, ['Older records without a source (excluded)', $rep['legacy_excluded']]);
    fclose($out);
    exit;
}

$pageTitle = 'Visit Sources';
ob_start();
?>
<form method="get" class="admin-card" style="margin-bottom:1.25rem">
  <div class="admin-card-body" style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:flex-end">
    <div><label class="admin-label" for="from">From</label><input class="admin-input" type="date" id="from" name="from" value="<?= $e($rep['from'] ?? $from) ?>"></div>
    <div><label class="admin-label" for="to">To</label><input class="admin-input" type="date" id="to" name="to" value="<?= $e($rep['to'] ?? $to) ?>"></div>
    <button class="admin-btn admin-btn--primary" type="submit">Show</button>
    <?php if ($rep): ?>
    <a class="admin-btn admin-btn--outline" href="visit_sources.php?<?= $e(http_build_query(['from' => $rep['from'], 'to' => $rep['to'], 'export' => 'csv'])) ?>">Download CSV</a>
    <?php endif; ?>
  </div>
</form>

<?php if (!$rep): ?>
<div class="admin-alert admin-alert--error" role="status">Could not load the figures. Has sql/2026_12_visit_sources.sql been run?</div>
<?php else: $t = $rep['totals']; ?>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:.75rem;margin-bottom:1.25rem">
  <?php foreach ([
      ['Visits', $cnt($t['visits'])],
      ['Bookings', $cnt($t['bookings'])],
      ['Quote requests', $cnt($t['quote_requests'])],
      ['Custom requests', $cnt($t['custom_requests'])],
      ['Requests per 100 visits', $fmt($t['request_rate'])],
      ['Quotes sent', $cnt($t['quotes_sent']) . ($t['quote_rate'] !== null ? " ({$t['quote_rate']}%)" : '')],
      ['Deposits paid', $cnt($t['deposits_paid']) . ($t['deposit_rate'] !== null ? " ({$t['deposit_rate']}% of sent)" : '')],
      ['Median first response', $fmt($t['median_response_hours'], ' h')],
  ] as [$label, $val]): ?>
  <div class="admin-card"><div class="admin-card-body"><div style="font-size:.72rem;text-transform:uppercase;letter-spacing:.08em"><?= $e($label) ?></div><div style="font-size:1.25rem;font-weight:600;margin-top:.3rem"><?= $e($val) ?></div></div></div>
  <?php endforeach; ?>
</div>

<div class="admin-card">
  <div class="admin-card-header"><h3>By source · <?= $e($rep['from']) ?> to <?= $e($rep['to']) ?></h3></div>
  <div class="admin-card-body">
    <?php if (!$rep['rows']): ?>
    <p style="font-size:.85rem">Not enough data for this period yet.</p>
    <?php else: ?>
    <div class="admin-table-wrap" style="overflow-x:auto"><table class="admin-table">
      <thead><tr><?php foreach (['Source', 'Medium', 'Campaign', 'Visits', 'Bookings', 'Quotes', 'Custom', 'Per 100', 'Quotes sent', 'Deposits'] as $h): ?><th scope="col"><?= $e($h) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($rep['rows'] as $r): ?>
      <tr><td><?= $e($r['source']) ?></td><td><?= $e($r['medium']) ?></td><td><?= $e($r['campaign']) ?></td>
          <td><?= (int)$r['visits'] ?></td><td><?= (int)$r['bookings'] ?></td><td><?= (int)$r['quote_requests'] ?></td><td><?= (int)$r['custom_requests'] ?></td>
          <td><?= $e($fmt($r['request_rate'])) ?></td><td><?= (int)$r['quotes_sent'] ?></td><td><?= (int)$r['deposits_paid'] ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <p style="font-size:.72rem;margin-top:.75rem;line-height:1.6">
      Counts only bookings and requests made after source tracking was switched on; <?= (int)$rep['legacy_excluded'] ?> older record(s) are excluded.
      Rates need at least <?= VisitSourceKpi::MIN_RATE_BASE ?> in the base, and the median at least <?= VisitSourceKpi::MIN_MEDIAN_N ?> responses, before they are shown.
      Visits are browser sessions (bots and signed-in staff are not counted). Tagged links: docs/social-links.md.
    </p>
  </div>
</div>
<?php endif; ?>
<?php
$content = ob_get_clean();
require_once __DIR__ . '/../layouts/admin.php';
