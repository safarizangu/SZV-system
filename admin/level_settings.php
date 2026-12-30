<?php
/**
 * Level picker settings: on/off, the level → vehicle/extras mapping,
 * data gaps that make the picker show "Our team will propose a lodge
 * here" or a partial estimate, and preview links. Admin/superadmin only.
 */
require_once __DIR__ . '/../app/bootstrap.php';

use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Services\LevelPicker;

AuthMiddleware::requireAdmin();
if (!AuthMiddleware::isAdminRole()) { header('Location: index.php'); exit; }

$db   = \App\Models\Database::getInstance();
$myId = (int)($_SESSION['admin_user_id'] ?? 0);
$e    = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CsrfMiddleware::validateOrDie();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'toggle') {
        $on = !empty($_POST['enabled']) ? '1' : '0';
        $db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('level_picker_enabled', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")->execute([$on]);
        \App\Services\ActivityLog::record('level_picker_toggle', 'settings', null, ['enabled' => $on]);
        $msg = $on === '1' ? '✓ The level picker is now ON for travellers.' : '✓ The level picker is now off.';
    } elseif ($action === 'save_map') {
        $up = $db->prepare("INSERT INTO level_vehicle_map (level, vehicle_levels, extras, status, updated_by) VALUES (?,?,?,?,?)
                            ON DUPLICATE KEY UPDATE vehicle_levels = VALUES(vehicle_levels), extras = VALUES(extras), status = VALUES(status), updated_by = VALUES(updated_by)");
        foreach (array_keys(ACCOMMODATION_LEVELS) as $lvl) {
            $vls = array_values(array_intersect(array_keys(LevelPicker::VEHICLE_LEVELS), (array)($_POST['vehicle'][$lvl] ?? [])));
            $extras = trim(mb_substr(strip_tags((string)($_POST['extras'][$lvl] ?? '')), 0, 1000));
            $status = ($_POST['status'][$lvl] ?? '') === 'confirmed' ? 'confirmed' : 'awaiting_confirmation';
            $up->execute([$lvl, implode(',', $vls ?: ['standard']), $extras, $status, $myId ?: null]);
        }
        \App\Services\ActivityLog::record('level_map_saved', 'settings', null, []);
        $msg = '✓ Mapping saved.';
    } else {
        $msg = '✗ Unknown action.';
    }
    header('Location: level_settings.php?msg=' . rawurlencode($msg), true, 303);
    exit;
}

$enabled = LevelPicker::enabled($db);
$map = LevelPicker::map($db);

// ── Data gaps ───────────────────────────────────────────────────
$gaps = [];
foreach ($map as $lvl => $m) {
    if ($m['status'] !== 'confirmed') $gaps[] = ['Mapping', ACCOMMODATION_LEVELS[$lvl] . ': vehicle and extras mapping is awaiting team confirmation (extras are hidden from travellers until confirmed).'];
}
$vehByLevel = [];
foreach ($db->query("SELECT level, COUNT(*) n, SUM(daily_rate + COALESCE(fuel_cost_day,0) + COALESCE(driver_cost_day,0) <= 0) no_rate, SUM(COALESCE(capacity,0) <= 0) no_cap FROM vehicles WHERE is_active = 1 GROUP BY level")->fetchAll(\PDO::FETCH_ASSOC) as $r) $vehByLevel[$r['level']] = $r;
foreach (LevelPicker::VEHICLE_LEVELS as $vl => $label) {
    if (empty($vehByLevel[$vl])) $gaps[] = ['Vehicles', "No active $label vehicle: levels mapped to it fall back to the package vehicle or \"our team will confirm\"."];
    else {
        if ((int)$vehByLevel[$vl]['no_rate'] > 0) $gaps[] = ['Vehicles', (int)$vehByLevel[$vl]['no_rate'] . " active $label vehicle(s) have no daily rate: estimates using them are partial."];
        if ((int)$vehByLevel[$vl]['no_cap'] > 0) $gaps[] = ['Vehicles', (int)$vehByLevel[$vl]['no_cap'] . " active $label vehicle(s) have no capacity: the number of vehicles needed cannot be worked out."];
    }
}
$noRate = $db->query("SELECT name FROM accommodations WHERE is_active = 1 AND COALESCE(rate_per_person,0) <= 0 AND COALESCE(rate_per_room,0) <= 0 ORDER BY name LIMIT 50")->fetchAll(\PDO::FETCH_COLUMN);
if ($noRate) $gaps[] = ['Lodges', count($noRate) . ' active lodge(s) have no rate (shown as "rate on request"): ' . implode(', ', array_slice($noRate, 0, 12)) . (count($noRate) > 12 ? '…' : '')];
$noPark = (int)$db->query("SELECT COUNT(*) FROM accommodations WHERE is_active = 1 AND (park_key IS NULL OR park_key = '')")->fetchColumn();
if ($noPark) $gaps[] = ['Lodges', "$noPark active lodge(s) have no park: they never appear in the picker."];
// Park × level with no lodge, for parks that have at least one lodge.
$have = [];
foreach ($db->query("SELECT park_key, level FROM accommodations WHERE is_active = 1 AND park_key <> '' GROUP BY park_key, level")->fetchAll(\PDO::FETCH_ASSOC) as $r) $have[$r['park_key']][$r['level']] = true;
foreach ($have as $pk => $lv) {
    $missing = array_diff(array_keys(ACCOMMODATION_LEVELS), array_keys($lv));
    if ($missing) $gaps[] = ['Lodges', ucwords(str_replace('_', ' ', $pk)) . ': no lodge at ' . implode(', ', array_map(fn($l) => ACCOMMODATION_LEVELS[$l], $missing)) . ' ("Our team will propose a lodge here").'];
}
$flat = $db->query("SELECT name FROM packages WHERE is_active = 1 AND (itinerary_id IS NULL OR itinerary_id = 0)")->fetchAll(\PDO::FETCH_COLUMN);
if ($flat) $gaps[] = ['Packages', count($flat) . ' active package(s) have no itinerary, so other levels show "Price on request": ' . implode(', ', array_slice($flat, 0, 8))];
$noRec = (int)$db->query("SELECT COUNT(*) FROM accommodations WHERE is_active = 1 AND is_recommended = 1")->fetchColumn();
if (!$noRec) $gaps[] = ['Lodges', 'No lodge is marked "recommended". Until one is, only a package\'s own lodge is shown as Recommended.'];

$pageTitle = 'Level Picker';
ob_start();
?>
<?php if (!empty($_GET['msg'])): ?>
<div class="admin-alert <?= str_starts_with((string)$_GET['msg'], '✓') ? 'admin-alert--success' : 'admin-alert--error' ?>" role="status" style="margin-bottom:1rem"><?= $e(mb_substr((string)$_GET['msg'], 0, 200)) ?></div>
<?php endif; ?>

<div class="admin-card" style="margin-bottom:1.25rem">
  <div class="admin-card-header"><h3>Level picker for travellers</h3></div>
  <div class="admin-card-body">
    <p style="font-size:.85rem;margin-bottom:.75rem">Status: <strong><?= $enabled ? 'ON: travellers see the picker' : 'Off: travellers see the package\'s own level only' ?></strong></p>
    <form method="post" style="display:inline">
      <?= CsrfMiddleware::field() ?>
      <input type="hidden" name="action" value="toggle">
      <input type="hidden" name="enabled" value="<?= $enabled ? '' : '1' ?>">
      <button type="submit" class="admin-btn <?= $enabled ? 'admin-btn--outline' : 'admin-btn--primary' ?>"><?= $enabled ? 'Turn off' : 'Turn on' ?></button>
    </form>
    <a class="admin-btn admin-btn--outline" href="<?= $e(BASE_PATH) ?>/book.php?level_preview=1" target="_blank" rel="noopener">Preview booking form</a>
    <a class="admin-btn admin-btn--outline" href="<?= $e(BASE_PATH) ?>/?level_preview=1#custom-safari-form" target="_blank" rel="noopener">Preview custom form</a>
    <p style="font-size:.72rem;color:var(--gray-500);margin-top:.6rem">Previews work only while you are signed in here; travellers never see a preview.</p>
  </div>
</div>

<div class="admin-card" style="margin-bottom:1.25rem">
  <div class="admin-card-header"><h3>Data gaps (<?= count($gaps) ?>)</h3></div>
  <div class="admin-card-body">
    <?php if (!$gaps): ?><p style="font-size:.85rem">None found.</p><?php else: ?>
    <ul style="font-size:.82rem;line-height:1.7;margin-left:1.1rem">
      <?php foreach ($gaps as [$k, $t]): ?><li><strong><?= $e($k) ?>:</strong> <?= $e($t) ?></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>
</div>

<div class="admin-card">
  <div class="admin-card-header"><h3>Level → vehicle and extras</h3></div>
  <div class="admin-card-body">
    <p style="font-size:.78rem;margin-bottom:.75rem">Seeded from the project brief's proposal. Rows stay "awaiting team confirmation" until you confirm them. Extras are shown to travellers only on confirmed rows.</p>
    <form method="post">
      <?= CsrfMiddleware::field() ?>
      <input type="hidden" name="action" value="save_map">
      <div class="admin-table-wrap">
      <table class="admin-table">
        <thead><tr><th>Level</th><th>Vehicles</th><th>Extras (one per line)</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach (ACCOMMODATION_LEVELS as $lvl => $label): $m = $map[$lvl]; ?>
        <tr>
          <th scope="row" style="font-size:.85rem"><?= $e($label) ?></th>
          <td>
            <fieldset style="border:0;padding:0;margin:0"><legend class="visually-hidden">Vehicles for <?= $e($label) ?></legend>
            <?php foreach (LevelPicker::VEHICLE_LEVELS as $vl => $vlabel): ?>
            <label style="display:block;font-size:.8rem"><input type="checkbox" name="vehicle[<?= $e($lvl) ?>][]" value="<?= $e($vl) ?>" <?= in_array($vl, $m['vehicle_levels'], true) ? 'checked' : '' ?>> <?= $e($vlabel) ?></label>
            <?php endforeach; ?>
            </fieldset>
          </td>
          <td><label class="visually-hidden" for="ex-<?= $e($lvl) ?>">Extras for <?= $e($label) ?></label>
            <textarea id="ex-<?= $e($lvl) ?>" name="extras[<?= $e($lvl) ?>]" class="admin-input" rows="3" style="min-width:200px"><?= $e(implode("\n", $m['extras'])) ?></textarea></td>
          <td><label class="visually-hidden" for="st-<?= $e($lvl) ?>">Status for <?= $e($label) ?></label>
            <select id="st-<?= $e($lvl) ?>" name="status[<?= $e($lvl) ?>]" class="admin-input">
              <option value="awaiting_confirmation" <?= $m['status'] !== 'confirmed' ? 'selected' : '' ?>>Awaiting team confirmation</option>
              <option value="confirmed" <?= $m['status'] === 'confirmed' ? 'selected' : '' ?>>Confirmed</option>
            </select></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <button type="submit" class="admin-btn admin-btn--primary" style="margin-top:.75rem">Save mapping</button>
    </form>
  </div>
</div>
<?php
$content = ob_get_clean();
require_once __DIR__ . '/../layouts/admin.php';
