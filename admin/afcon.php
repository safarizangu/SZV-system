<?php
/**
 * AFCON 2027 page settings: reel, linked packages, add-ons, host cities,
 * capacity notice and the match fixtures. Admin/superadmin only.
 * Everything here is what the public page shows; nothing is invented.
 */
require_once __DIR__ . '/../app/bootstrap.php';

use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Services\Afcon;

AuthMiddleware::requireAdmin();
if (!AuthMiddleware::isAdminRole()) { header('Location: index.php'); exit; }

$db   = \App\Models\Database::getInstance();
$myId = (int)($_SESSION['admin_user_id'] ?? 0);
$e    = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$txt  = fn($v, int $max) => trim(mb_substr(strip_tags((string)$v), 0, $max));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CsrfMiddleware::validateOrDie();
    $action = (string)($_POST['action'] ?? '');
    $msg = '✗ Unknown action.';
    try {
        if ($action === 'save_settings') {
            $reel = trim((string)($_POST['reel_url'] ?? ''));
            if ($reel !== '' && !Afcon::parseReel($reel)) {
                $msg = '✗ Reel: use an https:// link, or a video file on this site such as /assets/video/afcon.mp4.';
            } else {
                $activePk = array_map('intval', $db->query("SELECT id FROM packages WHERE is_active = 1")->fetchAll(\PDO::FETCH_COLUMN));
                $pk = [];
                foreach ((array)($_POST['package'] ?? []) as $v) { $v = (int)$v; if ($v && in_array($v, $activePk, true) && !in_array($v, $pk, true)) $pk[] = $v; }
                $allAct = array_map('intval', $db->query("SELECT id FROM activities")->fetchAll(\PDO::FETCH_COLUMN));
                $act = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['activity'] ?? [])), fn($v) => in_array($v, $allAct, true))));
                $cities = implode("\n", array_slice(array_filter(array_map(fn($l) => $txt($l, 170), preg_split('/\R/', (string)($_POST['host_cities'] ?? '')))), 0, 12));
                $noticeText = $txt($_POST['capacity_notice'] ?? '', 300);
                $noticeOn = !empty($_POST['capacity_notice_on']) && $noticeText !== '' ? '1' : '0';
                Afcon::save($db, 'afcon_reel_url', $reel);
                Afcon::save($db, 'afcon_package_ids', implode(',', array_slice($pk, 0, 3)));
                Afcon::save($db, 'afcon_activity_ids', implode(',', $act));
                Afcon::save($db, 'afcon_host_cities', $cities);
                Afcon::save($db, 'afcon_capacity_notice', $noticeText);
                Afcon::save($db, 'afcon_capacity_notice_on', $noticeOn);
                \App\Services\ActivityLog::record('afcon_settings_saved', 'settings', null, ['packages' => $pk, 'activities' => $act, 'notice_on' => $noticeOn]);
                $msg = '✓ AFCON page settings saved.' . (!empty($_POST['capacity_notice_on']) && $noticeOn === '0' ? ' The capacity notice stays off until it has text.' : '');
            }
        } elseif ($action === 'add_fixture' || $action === 'update_fixture') {
            $date = (string)($_POST['match_date'] ?? '');
            $time = trim((string)($_POST['kickoff_time'] ?? ''));
            $city = $txt($_POST['city'] ?? '', 80);
            $d = \DateTime::createFromFormat('!Y-m-d', $date);
            if (!$d || $d->format('Y-m-d') !== $date || $date < Afcon::START || $date > Afcon::END) {
                $msg = '✗ Match date must be between 19 June and 17 July 2027.';
            } elseif ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                $msg = '✗ Kick-off time must look like 19:00 (or be left empty).';
            } elseif ($city === '') {
                $msg = '✗ City is required.';
            } else {
                $vals = [$date, $time ?: null, $txt($_POST['home_team'] ?? '', 80), $txt($_POST['away_team'] ?? '', 80),
                         $txt($_POST['stage'] ?? '', 60), $city, $txt($_POST['venue'] ?? '', 150)];
                if ($action === 'add_fixture') {
                    $db->prepare("INSERT INTO afcon_fixtures (match_date, kickoff_time, home_team, away_team, stage, city, venue, is_active, created_by) VALUES (?,?,?,?,?,?,?,1,?)")
                       ->execute(array_merge($vals, [$myId ?: null]));
                    \App\Services\ActivityLog::record('afcon_fixture_added', 'afcon_fixture', (int)$db->lastInsertId(), []);
                    $msg = '✓ Match added.';
                } else {
                    $fid = (int)($_POST['id'] ?? 0);
                    $db->prepare("UPDATE afcon_fixtures SET match_date=?, kickoff_time=?, home_team=?, away_team=?, stage=?, city=?, venue=? WHERE id=?")
                       ->execute(array_merge($vals, [$fid]));
                    \App\Services\ActivityLog::record('afcon_fixture_updated', 'afcon_fixture', $fid, []);
                    $msg = '✓ Match updated.';
                }
            }
        } elseif ($action === 'toggle_fixture') {
            $fid = (int)($_POST['id'] ?? 0);
            $db->prepare("UPDATE afcon_fixtures SET is_active = 1 - is_active WHERE id = ?")->execute([$fid]);
            \App\Services\ActivityLog::record('afcon_fixture_toggled', 'afcon_fixture', $fid, []);
            $msg = '✓ Match visibility changed.';
        } elseif ($action === 'delete_fixture') {
            $fid = (int)($_POST['id'] ?? 0);
            $u = $db->prepare("SELECT (SELECT COUNT(*) FROM bookings WHERE afcon_fixture_id = ?) + (SELECT COUNT(*) FROM custom_safari_requests WHERE afcon_fixture_id = ?)");
            $u->execute([$fid, $fid]);
            $used = (int)$u->fetchColumn();
            if ($used > 0) {
                $msg = "✗ $used booking(s) or request(s) chose this match: hide it instead of deleting it.";
            } else {
                $db->prepare("DELETE FROM afcon_fixtures WHERE id = ?")->execute([$fid]);
                \App\Services\ActivityLog::record('afcon_fixture_deleted', 'afcon_fixture', $fid, []);
                $msg = '✓ Match deleted.';
            }
        }
    } catch (\Throwable $ex) {
        error_log('[SZV admin/afcon] ' . $ex->getMessage());
        $msg = '✗ Could not save. Has the AFCON migration (sql/2026_12_afcon.sql) been run?';
    }
    header('Location: afcon.php?msg=' . rawurlencode($msg) . (isset($fid) && $action === 'update_fixture' && str_starts_with($msg, '✗') ? '&edit=' . (int)$fid : ''), true, 303);
    exit;
}

$reelUrl   = Afcon::setting($db, 'afcon_reel_url');
$pkIds     = array_map('intval', array_filter(explode(',', Afcon::setting($db, 'afcon_package_ids'))));
$actIds    = array_map('intval', array_filter(explode(',', Afcon::setting($db, 'afcon_activity_ids'))));
$cities    = Afcon::setting($db, 'afcon_host_cities');
$noticeOn  = Afcon::setting($db, 'afcon_capacity_notice_on') === '1';
$noticeTxt = Afcon::setting($db, 'afcon_capacity_notice');
$packages  = $db->query("SELECT id, name, duration_days, price_1pax FROM packages WHERE is_active = 1 ORDER BY sort_order, id")->fetchAll(\PDO::FETCH_ASSOC);
$activities = $db->query("SELECT id, name, price, price_unit, is_active FROM activities ORDER BY name")->fetchAll(\PDO::FETCH_ASSOC);
$fixtures  = Afcon::fixtures($db, false);
$editId    = (int)($_GET['edit'] ?? 0);
$edit      = null; foreach ($fixtures as $f) if ((int)$f['id'] === $editId) $edit = $f;

// What the public page is missing.
$gaps = [];
if (!$pkIds) $gaps[] = 'No package is linked: the page shows no packages or prices, only "Tell us your dates".';
if (!array_filter($fixtures, fn($f) => (int)$f['is_active'] === 1)) $gaps[] = 'No active matches: the match-day picker is hidden.';
foreach ($activities as $a) {
    if (!in_array((int)$a['id'], $actIds, true)) continue;
    if (!(int)$a['is_active']) $gaps[] = "Add-on \"{$a['name']}\" is inactive, so it is hidden. Price it and switch it on in Activities.";
    elseif ((float)$a['price'] <= 0) $gaps[] = "Add-on \"{$a['name']}\" has no price: it shows \"Price on request\".";
}
if ($cities !== '') $gaps[] = 'Host cities were seeded from public reporting: confirm or edit them below.';
if ($reelUrl === '') $gaps[] = 'No reel set: the reel section is hidden.';

$pageTitle = 'AFCON 2027';
ob_start();
?>
<?php if (!empty($_GET['msg'])): ?>
<div class="admin-alert <?= str_starts_with((string)$_GET['msg'], '✓') ? 'admin-alert--success' : 'admin-alert--error' ?>" role="status" style="margin-bottom:1rem"><?= $e(mb_substr((string)$_GET['msg'], 0, 200)) ?></div>
<?php endif; ?>

<div class="admin-card" style="margin-bottom:1.25rem">
  <div class="admin-card-header"><h3>AFCON 2027 page</h3></div>
  <div class="admin-card-body">
    <a class="admin-btn admin-btn--outline" href="<?= $e(BASE_PATH . '/' . Afcon::PAGE) ?>" target="_blank" rel="noopener">View the page</a>
    <a class="admin-btn admin-btn--outline" href="kpi_afcon.php">Visit-source KPIs</a>
    <?php if ($gaps): ?>
    <h4 style="font-size:.85rem;margin:1rem 0 .4rem">To do before promoting the page (<?= count($gaps) ?>)</h4>
    <ul style="font-size:.82rem;line-height:1.7;margin-left:1.1rem"><?php foreach ($gaps as $g): ?><li><?= $e($g) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
  </div>
</div>

<form method="post" class="admin-card" style="margin-bottom:1.25rem">
  <?= CsrfMiddleware::field() ?>
  <input type="hidden" name="action" value="save_settings">
  <div class="admin-card-header"><h3>Content</h3></div>
  <div class="admin-card-body" style="display:grid;gap:1rem">
    <div>
      <label class="admin-label" for="reel_url">Reel</label>
      <input class="admin-input" id="reel_url" name="reel_url" value="<?= $e($reelUrl) ?>" placeholder="https://www.instagram.com/reel/…  or  /assets/video/afcon.mp4">
      <p style="font-size:.72rem;margin-top:.3rem">A video file on this site plays on the page. Any other https link is shown as a "Watch our reel" button (other sites cannot be embedded under the site's security policy).</p>
    </div>
    <fieldset>
      <legend class="admin-label">Packages shown (up to three; no price is shown until one is linked)</legend>
      <?php for ($i = 0; $i < 3; $i++): ?>
      <label class="visually-hidden" for="pk<?= $i ?>">Package <?= $i + 1 ?></label>
      <select class="admin-input" id="pk<?= $i ?>" name="package[]" style="margin-bottom:.4rem">
        <option value="">(none)</option>
        <?php foreach ($packages as $p): ?>
        <option value="<?= (int)$p['id'] ?>" <?= ($pkIds[$i] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= $e($p['name']) ?> · <?= (int)$p['duration_days'] ?> days · <?= (float)$p['price_1pax'] > 0 ? 'from $' . number_format((float)$p['price_1pax']) : 'no price' ?></option>
        <?php endforeach; ?>
      </select>
      <?php endfor; ?>
    </fieldset>
    <fieldset>
      <legend class="admin-label">Add-ons offered (only active ones appear; price 0 shows "Price on request")</legend>
      <?php foreach ($activities as $a): ?>
      <label style="display:block;font-size:.82rem">
        <input type="checkbox" name="activity[]" value="<?= (int)$a['id'] ?>" <?= in_array((int)$a['id'], $actIds, true) ? 'checked' : '' ?>>
        <?= $e($a['name']) ?> · <?= $e(Afcon::priceLabel($a)) ?> · <?= (int)$a['is_active'] ? 'active' : '<strong>inactive</strong>' ?>
      </label>
      <?php endforeach; ?>
      <p style="font-size:.72rem;margin-top:.3rem">Prices and the on/off switch are edited in <a href="activities.php">Activities</a>.</p>
    </fieldset>
    <div>
      <label class="admin-label" for="host_cities">Host cities (one per line: City|Country)</label>
      <textarea class="admin-input" id="host_cities" name="host_cities" rows="5"><?= $e($cities) ?></textarea>
    </div>
    <div>
      <label class="admin-label" for="capacity_notice">Limited-capacity notice (only if true: shown word for word)</label>
      <input class="admin-input" id="capacity_notice" name="capacity_notice" maxlength="300" value="<?= $e($noticeTxt) ?>">
      <label style="display:block;font-size:.82rem;margin-top:.4rem"><input type="checkbox" name="capacity_notice_on" value="1" <?= $noticeOn ? 'checked' : '' ?>> I confirm this is accurate: show it on the page</label>
    </div>
    <div><button type="submit" class="admin-btn admin-btn--primary">Save</button></div>
  </div>
</form>

<div class="admin-card" style="margin-bottom:1.25rem">
  <div class="admin-card-header"><h3>Matches (<?= count($fixtures) ?>)</h3></div>
  <div class="admin-card-body">
    <?php if (!$fixtures): ?><p style="font-size:.85rem">No matches yet. The match-day picker stays hidden until one is added.</p><?php else: ?>
    <div class="admin-table-wrap"><table class="admin-table">
      <thead><tr><th scope="col">Date</th><th scope="col">Match</th><th scope="col">City · venue</th><th scope="col">Shown</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($fixtures as $f): ?>
      <tr>
        <td><?= $e($f['match_date']) ?><?= $f['kickoff_time'] ? ' ' . $e(substr($f['kickoff_time'], 0, 5)) : '' ?></td>
        <td><?= $e(trim(($f['home_team'] ?: 'TBC') . ' v ' . ($f['away_team'] ?: 'TBC'))) ?><?= $f['stage'] !== '' ? ' · ' . $e($f['stage']) : '' ?></td>
        <td><?= $e($f['city']) ?><?= $f['venue'] !== '' ? ' · ' . $e($f['venue']) : '' ?></td>
        <td><?= (int)$f['is_active'] ? 'Yes' : 'Hidden' ?></td>
        <td style="white-space:nowrap">
          <a class="admin-btn admin-btn--outline admin-btn--sm" href="afcon.php?edit=<?= (int)$f['id'] ?>#fixture-form">Edit</a>
          <form method="post" style="display:inline"><?= CsrfMiddleware::field() ?><input type="hidden" name="action" value="toggle_fixture"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="admin-btn admin-btn--outline admin-btn--sm" type="submit"><?= (int)$f['is_active'] ? 'Hide' : 'Show' ?></button></form>
          <form method="post" style="display:inline" onsubmit="return confirm('Delete this match?')"><?= CsrfMiddleware::field() ?><input type="hidden" name="action" value="delete_fixture"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="admin-btn admin-btn--outline admin-btn--sm" type="submit">Delete</button></form>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>

    <form method="post" id="fixture-form" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:.75rem;margin-top:1rem">
      <?= CsrfMiddleware::field() ?>
      <input type="hidden" name="action" value="<?= $edit ? 'update_fixture' : 'add_fixture' ?>">
      <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>
      <div><label class="admin-label" for="match_date">Date *</label><input class="admin-input" type="date" id="match_date" name="match_date" min="<?= Afcon::START ?>" max="<?= Afcon::END ?>" required value="<?= $e($edit['match_date'] ?? '') ?>"></div>
      <div><label class="admin-label" for="kickoff_time">Kick-off (local)</label><input class="admin-input" type="time" id="kickoff_time" name="kickoff_time" value="<?= $e(substr((string)($edit['kickoff_time'] ?? ''), 0, 5)) ?>"></div>
      <div><label class="admin-label" for="home_team">Team 1</label><input class="admin-input" id="home_team" name="home_team" maxlength="80" value="<?= $e($edit['home_team'] ?? '') ?>"></div>
      <div><label class="admin-label" for="away_team">Team 2</label><input class="admin-input" id="away_team" name="away_team" maxlength="80" value="<?= $e($edit['away_team'] ?? '') ?>"></div>
      <div><label class="admin-label" for="stage">Stage</label><input class="admin-input" id="stage" name="stage" maxlength="60" placeholder="Group A" value="<?= $e($edit['stage'] ?? '') ?>"></div>
      <div><label class="admin-label" for="city">City *</label><input class="admin-input" id="city" name="city" maxlength="80" required value="<?= $e($edit['city'] ?? '') ?>"></div>
      <div><label class="admin-label" for="venue">Venue</label><input class="admin-input" id="venue" name="venue" maxlength="150" value="<?= $e($edit['venue'] ?? '') ?>"></div>
      <div style="align-self:end"><button class="admin-btn admin-btn--primary" type="submit"><?= $edit ? 'Save match' : 'Add match' ?></button><?php if ($edit): ?> <a href="afcon.php" class="admin-btn admin-btn--outline">Cancel</a><?php endif; ?></div>
    </form>
    <p style="font-size:.72rem;margin-top:.5rem">Enter only confirmed fixtures from the official schedule.</p>
  </div>
</div>
<?php
$content = ob_get_clean();
require_once __DIR__ . '/../layouts/admin.php';
