<?php
/**
 * Visit-source KPIs (AFCON page and UTM links): date filter, AFCON-only
 * segment, CSV export. Read-only. Not for agents (cross-team figures).
 */
require_once __DIR__ . '/../app/bootstrap.php';

use App\Middleware\AuthMiddleware;
use App\Services\AfconKpi;

AuthMiddleware::requireAdmin();
if (($_SESSION['admin_role'] ?? 'agent') === 'agent') { header('Location: index.php'); exit; }

$db = \App\Models\Database::getInstance();
$e  = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$from = (string)($_GET['from'] ?? date('Y-m-d', strtotime('-29 days')));
$to   = (string)($_GET['to'] ?? date('Y-m-d'));
$seg  = ($_GET['segment'] ?? 'afcon') === 'all' ? 'all' : 'afcon';

try {
    $rep = AfconKpi::report($db, $from, $to, $seg);
} catch (\Throwable $ex) {
    error_log('[SZV kpi_afcon] ' . $ex->getMessage());
    $rep = null;
}

$fmt  = fn($v, string $suffix = '') => $v === null ? 'Not enough data' : $v . $suffix;
$cnt  = fn(int $v) => $rep && $rep['has_data'] ? (string)$v : 'Not enough data';

if ($rep && ($_GET['export'] ?? '') === 'csv') {
    \App\Services\ActivityLog::record('kpi_afcon_export', 'report', null, ['from' => $rep['from'], 'to' => $rep['to'], 'segment' => $rep['segment']]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="szv-visit-sources-' . $rep['segment'] . '-' . $rep['from'] . '-to-' . $rep['to'] . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Source', 'Medium', 'Campaign', 'Visits', 'AFCON page views', 'Requests', 'Requests per 100 ' . ($seg === 'afcon' ? 'AFCON views' : 'visits'), 'Quotes sent', 'Deposits paid']);
    foreach ($rep['rows'] as $r) {
        fputcsv($out, array_map([AfconKpi::class, 'csvCell'], [$r['source'], $r['medium'], $r['campaign'], $r['visits'], $r['afcon_views'], $r['requests'], $r['request_rate'], $r['quotes_sent'], $r['deposits_paid']]));
    }
    $t = $rep['totals'];
    fputcsv($out, array_map([AfconKpi::class, 'csvCell'], ['TOTAL', '', '', $t['visits'], $t['afcon_views'], $t['requests'], $t['request_rate'], $t['quotes_sent'], $t['deposits_paid']]));
    fputcsv($out, []);
    fputcsv($out, ['Period', $rep['from'] . ' to ' . $rep['to']]);
    fputcsv($out, ['Older records without a source (excluded)', $rep['legacy_excluded']]);
    fclose($out);
    exit;
}

$pageTitle = 'Visit sources · AFCON 2027';
ob_start();
?>
<form method="get" class="admin-card" style="margin-bottom:1.25rem">
  <div class="admin-card-body" style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:flex-end">
    <div><label class="admin-label" for="from">From</label><input class="admin-input" type="date" id="from" name="from" value="<?= $e($rep['from'] ?? $from) ?>"></div>
    <div><label class="admin-label" for="to">To</label><input class="admin-input" type="date" id="to" name="to" value="<?= $e($rep['to'] ?? $to) ?>"></div>
    <div><label class="admin-label" for="segment">Visitors</label>
      <select class="admin-input" id="segment" name="segment">
        <option value="afcon" <?= $seg === 'afcon' ? 'selected' : '' ?>>AFCON page visitors</option>
        <option value="all" <?= $seg === 'all' ? 'selected' : '' ?>>All tracked visitors</option>
      </select></div>
    <button class="admin-btn admin-btn--primary" type="submit">Show</button>
    <?php if ($rep): ?>
    <a class="admin-btn admin-btn--outline" href="kpi_afcon.php?<?= $e(http_build_query(['from' => $rep['from'], 'to' => $rep['to'], 'segment' => $seg, 'export' => 'csv'])) ?>">Download CSV</a>
    <?php endif; ?>
  </div>
</form>

<?php if (!$rep): ?>
<div class="admin-alert admin-alert--error" role="status">Could not load the figures. Has the AFCON migration (sql/2026_12_afcon.sql) been run?</div>
<?php else: $t = $rep['totals']; ?>
<div class="admin-metrics" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:.75rem;margin-bottom:1.25rem">
  <?php foreach ([
      [$seg === 'afcon' ? 'AFCON page views' : 'Visits', $cnt($seg === 'afcon' ? $t['afcon_views'] : $t['visits'])],
      ['Requests', $cnt($t['requests'])],
      ['Requests per 100 ' . ($seg === 'afcon' ? 'views' : 'visits'), $fmt($t['request_rate'])],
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
    <div class="admin-table-wrap"><table class="admin-table">
      <thead><tr><th scope="col">Source</th><th scope="col">Medium</th><th scope="col">Campaign</th><th scope="col">Visits</th><th scope="col">AFCON views</th><th scope="col">Requests</th><th scope="col">Per 100</th><th scope="col">Quotes sent</th><th scope="col">Deposits</th></tr></thead>
      <tbody>
      <?php foreach ($rep['rows'] as $r): ?>
      <tr><td><?= $e($r['source']) ?></td><td><?= $e($r['medium']) ?></td><td><?= $e($r['campaign']) ?></td>
          <td><?= (int)$r['visits'] ?></td><td><?= (int)$r['afcon_views'] ?></td><td><?= (int)$r['requests'] ?></td>
          <td><?= $e($fmt($r['request_rate'])) ?></td><td><?= (int)$r['quotes_sent'] ?></td><td><?= (int)$r['deposits_paid'] ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <p style="font-size:.72rem;margin-top:.75rem;line-height:1.6">
      Counts only bookings and requests made after source tracking was switched on; <?= (int)$rep['legacy_excluded'] ?> older record(s) are excluded.
      Rates need at least <?= AfconKpi::MIN_RATE_BASE ?> in the base, and the median at least <?= AfconKpi::MIN_MEDIAN_N ?> responses, before they are shown.
      Visits are browser sessions (bots and signed-in staff are not counted). UTM links: docs/social-links.md.
    </p>
  </div>
</div>
<?php endif; ?>
<?php
$content = ob_get_clean();
require_once __DIR__ . '/../layouts/admin.php';
