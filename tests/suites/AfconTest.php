<?php
/**
 * Phase 3: AFCON 2027 page data, visit-source (UTM) tracking and KPIs.
 * Test data only; example.test addresses.
 */
use App\Models\Database;
use App\Services\Afcon;
use App\Services\AfconKpi;
use App\Services\Attribution;

$db = Database::getInstance();
// Settings and add-on activities come from the migration (the CI snapshot
// is schema only). Running it here also proves it can run again.
foreach (\App\Helpers\SqlSplitter::statements((string)file_get_contents(__DIR__ . '/../../sql/2026_12_afcon.sql')) as $st) $db->exec($st);
$tg = bin2hex(random_bytes(3));

test('Migration defaults: no fixtures, no packages, capacity notice off, add-ons inactive and unpriced', function () use ($db) {
    assertSame(0, (int)$db->query("SELECT COUNT(*) FROM afcon_fixtures")->fetchColumn());
    assertSame([], Afcon::fixtures($db));
    assertSame([], Afcon::packages($db));
    assertSame('', Afcon::capacityNotice($db));
    assertSame(null, Afcon::reel($db));
    $acts = Afcon::activities($db, false);
    assertSame(5, count($acts));
    foreach ($acts as $a) {
        assertSame(0, (int)$a['is_active'], "{$a['name']} must start inactive");
        assertSame(0.0, (float)$a['price'], "{$a['name']} must start unpriced");
    }
    assertSame([], Afcon::activities($db), 'inactive add-ons are not shown');
});

test('Running the migration again creates no duplicate add-ons and keeps admin settings', function () use ($db) {
    Afcon::save($db, 'afcon_package_ids', '777');
    foreach (\App\Helpers\SqlSplitter::statements((string)file_get_contents(__DIR__ . '/../../sql/2026_12_afcon.sql')) as $st) $db->exec($st);
    assertSame(1, (int)$db->query("SELECT COUNT(*) FROM activities WHERE activity_key = 'yacht_cruise'")->fetchColumn());
    assertSame('777', Afcon::setting($db, 'afcon_package_ids'));
    Afcon::save($db, 'afcon_package_ids', '');
});

test('An existing activity with a matching name is reused, not duplicated', function () use ($db) {
    $n = (int)$db->query("SELECT COUNT(*) FROM activities WHERE name LIKE '%balloon%'")->fetchColumn();
    assertSame(1, $n);
});

test('Add-on prices honour price_unit; zero shows "Price on request"', function () {
    assertSame('Price on request', Afcon::priceLabel(['price' => 0, 'price_unit' => 'per_person']));
    assertSame('$599 per person', Afcon::priceLabel(['price' => 599, 'price_unit' => 'per_person']));
    assertSame('$300 per group', Afcon::priceLabel(['price' => 300, 'price_unit' => 'per_group']));
    assertSame('$45.50 per booking', Afcon::priceLabel(['price' => 45.5, 'price_unit' => 'flat']));
});

test('Linked packages: at most three, active only, in the admin\'s order', function () use ($db, $tg) {
    $ids = [];
    foreach (['A', 'B', 'C', 'D'] as $i => $n) {
        $db->prepare("INSERT INTO packages (slug, name, duration_days, price_1pax, accommodation_level, is_active) VALUES (?,?,5,?,'midrange',?)")
           ->execute(["af-$tg-$n", "AF $n $tg", 1000 + $i, $n === 'B' ? 0 : 1]);
        $ids[$n] = (int)$db->lastInsertId();
    }
    Afcon::save($db, 'afcon_package_ids', "{$ids['C']},{$ids['B']},{$ids['A']},{$ids['D']}");
    $names = array_column(Afcon::packages($db), 'name');
    assertSame(["AF C $tg", "AF A $tg"], $names, 'inactive B dropped, D is the fourth and ignored');
    Afcon::save($db, 'afcon_package_ids', '');
});

test('Capacity notice shows only when switched on AND written', function () use ($db) {
    Afcon::save($db, 'afcon_capacity_notice', 'Only 4 vehicles left for the final week.');
    assertSame('', Afcon::capacityNotice($db));
    Afcon::save($db, 'afcon_capacity_notice_on', '1');
    assertSame('Only 4 vehicles left for the final week.', Afcon::capacityNotice($db));
    Afcon::save($db, 'afcon_capacity_notice', '');
    assertSame('', Afcon::capacityNotice($db));
    Afcon::save($db, 'afcon_capacity_notice_on', '0');
});

test('Reel: a local video plays; https links open out; anything else is refused', function () {
    assertSame(['type' => 'video', 'src' => '/assets/video/afcon.mp4'], Afcon::parseReel('/assets/video/afcon.mp4'));
    assertSame('link', Afcon::parseReel('https://www.instagram.com/reel/abc/')['type'] ?? null);
    assertSame(null, Afcon::parseReel('/assets/../config/x.mp4'));
    assertSame(null, Afcon::parseReel('http://example.test/x'));
    assertSame(null, Afcon::parseReel('javascript:alert(1)'));
    assertSame(null, Afcon::parseReel('/assets/x.php'));
});

test('Host cities parse from "City|Country" lines', function () use ($db) {
    $c = Afcon::hostCities($db);
    assertTrue(count($c) >= 1);
    assertSame('Tanzania', $c[0]['country']);
});

test('UTM values are validated: safe ones kept (lower-cased), others dropped', function () {
    assertSame('instagram', Attribution::clean('Instagram'));
    assertSame('afcon2027_reel-1', Attribution::clean('afcon2027_reel-1'));
    assertSame(null, Attribution::clean('<script>alert(1)</script>'));
    assertSame(null, Attribution::clean("a'b"));
    assertSame(null, Attribution::clean(str_repeat('a', 101)));
    assertSame(null, Attribution::clean(['x']));
    assertSame('/afcon-2027.php', Attribution::cleanPath('/afcon-2027.php?utm_source=x'));
    assertSame('', Attribution::cleanPath('/a"><script>'));
    assertSame('l.instagram.com', Attribution::cleanHost('https://l.instagram.com/?u=x'));
});

test('Fixture ids from the browser are accepted only for an active fixture', function () use ($db) {
    $db->exec("INSERT INTO afcon_fixtures (match_date, home_team, away_team, city, is_active) VALUES ('2027-06-20', 'Team A', 'Team B', 'Dar es Salaam', 1)");
    $on = (int)$db->lastInsertId();
    $db->exec("INSERT INTO afcon_fixtures (match_date, city, is_active) VALUES ('2027-06-21', 'Arusha', 0)");
    $off = (int)$db->lastInsertId();
    assertSame($on, Attribution::fixtureId($db, (string)$on));
    assertSame(null, Attribution::fixtureId($db, $off));
    assertSame(null, Attribution::fixtureId($db, '1 OR 1=1'));
    assertSame(null, Attribution::fixtureId($db, ['x']));
    assertSame(1, count(Afcon::fixtures($db)));
    assertTrue(str_contains(Afcon::fixtureLabel(Afcon::fixture($db, $on)), 'Team A v Team B'));
    $db->exec("DELETE FROM afcon_fixtures");
});

test('Stamping a record stores the session source; only known tables', function () use ($db, $tg) {
    $db->prepare("INSERT INTO custom_safari_requests (full_name, email) VALUES ('Attr', ?)")->execute(["attr-$tg@example.test"]);
    $id = (int)$db->lastInsertId();
    $_SESSION['_szv_attr'] = ['utm_source' => 'tiktok', 'utm_medium' => 'social', 'utm_campaign' => 'afcon2027', 'utm_content' => null, 'utm_term' => null,
                              'landing_page' => '/afcon-2027.php', 'referrer_host' => 'tiktok.com', 'afcon' => true];
    Attribution::stamp($db, 'custom_safari_requests', $id);
    Attribution::stamp($db, 'admin_users', 1);   // refused silently
    unset($_SESSION['_szv_attr']);
    $r = $db->query("SELECT utm_source, utm_campaign, landing_page, afcon_interest, attribution_tracked FROM custom_safari_requests WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
    assertSame(['utm_source' => 'tiktok', 'utm_campaign' => 'afcon2027', 'landing_page' => '/afcon-2027.php', 'afcon_interest' => 1, 'attribution_tracked' => 1],
        ['utm_source' => $r['utm_source'], 'utm_campaign' => $r['utm_campaign'], 'landing_page' => $r['landing_page'], 'afcon_interest' => (int)$r['afcon_interest'], 'attribution_tracked' => (int)$r['attribution_tracked']]);
});

test('KPIs: legacy rows excluded; small bases show "not enough data" (null), never 0', function () use ($db, $tg) {
    $db->exec("DELETE FROM attribution_visits");
    $db->exec("UPDATE bookings SET attribution_tracked = 0");
    $db->exec("UPDATE custom_safari_requests SET attribution_tracked = 0");
    $day = date('Y-m-d');
    // A legacy request with no source: must not appear.
    $db->prepare("INSERT INTO custom_safari_requests (full_name, email, created_at) VALUES ('Legacy', ?, NOW())")->execute(["legacy-$tg@example.test"]);
    $empty = AfconKpi::report($db, $day, $day, 'all');
    assertFalse($empty['has_data']);
    assertSame(null, $empty['totals']['request_rate']);
    assertSame(null, $empty['totals']['median_response_hours']);
    assertTrue($empty['legacy_excluded'] >= 1);

    $iv = $db->prepare("INSERT INTO attribution_visits (kind, page, utm_source, utm_medium, utm_campaign) VALUES (?, '/afcon-2027.php', 'instagram', 'social', 'afcon2027')");
    for ($i = 0; $i < 12; $i++) $iv->execute(['landing']);
    for ($i = 0; $i < 10; $i++) $iv->execute(['afcon_view']);
    $cr = $db->prepare("INSERT INTO custom_safari_requests (full_name, email, utm_source, utm_medium, utm_campaign, afcon_interest, attribution_tracked, created_at, first_response_at)
                        VALUES ('K', ?, 'instagram', 'social', 'afcon2027', ?, 1, NOW() - INTERVAL 3 HOUR, NOW())");
    $cr->execute(["k1-$tg@example.test", 1]);
    $cr->execute(["k2-$tg@example.test", 1]);
    $cr->execute(["k3-$tg@example.test", 0]);
    $all = AfconKpi::report($db, $day, $day, 'all');
    $ig = array_values(array_filter($all['rows'], fn($r) => $r['source'] === 'instagram'))[0];
    assertSame(12, $ig['visits']);
    assertSame(3, $ig['requests']);
    assertSame(25.0, $ig['request_rate'], '3 per 12 visits');
    $af = AfconKpi::report($db, $day, $day, 'afcon');
    assertSame(2, $af['totals']['requests'], 'AFCON segment counts AFCON-interest requests only');
    assertSame(20.0, $af['totals']['request_rate'], '2 per 10 AFCON views');
    assertSame(null, $af['totals']['quote_rate'], 'two requests are too few for a quote rate');
    assertSame(null, $af['totals']['median_response_hours'], 'three responses are too few for a median');
    assertFalse((bool)array_filter($all['rows'], fn($r) => $r['source'] === '(direct)' && $r['requests'] > 0), 'legacy request not counted as direct');
});

test('KPI CSV cells cannot run spreadsheet formulas', function () {
    assertSame("'=HYPERLINK(\"x\")", AfconKpi::csvCell('=HYPERLINK("x")'));
    assertSame("'+1", AfconKpi::csvCell('+1'));
    assertSame('Not enough data', AfconKpi::csvCell(null));
    assertSame('instagram', AfconKpi::csvCell('instagram'));
});

test('The AFCON page makes no partnership claim and uses no tournament logo', function () {
    $src = (string)file_get_contents(__DIR__ . '/../../public/afcon-2027.php');
    assertTrue(str_contains($src, 'not affiliated with, endorsed by or a partner of CAF'));
    assertFalse((bool)preg_match('/official (partner|travel|tour)|caf[-_ ]?logo|<img/i', $src));
});
