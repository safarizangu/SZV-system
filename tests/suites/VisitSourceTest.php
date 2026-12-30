<?php
/**
 * Visit-source (UTM) tracking and KPIs. Test data only; example.test
 * addresses.
 */
use App\Models\Database;
use App\Services\VisitSourceKpi;
use App\Services\Attribution;

$db = Database::getInstance();
// Running the migration here also proves it can run again.
foreach (\App\Helpers\SqlSplitter::statements((string)file_get_contents(__DIR__ . '/../../sql/2026_12_visit_sources.sql')) as $st) $db->exec($st);
$tg = bin2hex(random_bytes(3));

test('The migration adds no AFCON tables or columns', function () use ($db) {
    $n = (int)$db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                           AND (table_name LIKE 'afcon%' OR column_name IN ('afcon_interest','afcon_fixture_id'))")->fetchColumn();
    assertSame(0, $n);
});

test('UTM values are validated: safe ones kept (lower-cased), others dropped', function () {
    assertSame('instagram', Attribution::clean('Instagram'));
    assertSame('booknow_reel-1', Attribution::clean('booknow_reel-1'));
    assertSame(null, Attribution::clean('<script>alert(1)</script>'));
    assertSame(null, Attribution::clean("a'b"));
    assertSame(null, Attribution::clean(str_repeat('a', 101)));
    assertSame(null, Attribution::clean(['x']));
    assertSame('/book.php', Attribution::cleanPath('/book.php?utm_source=x'));
    assertSame('', Attribution::cleanPath('/a"><script>'));
    assertSame('l.instagram.com', Attribution::cleanHost('https://l.instagram.com/?u=x'));
});

test('Stamping a record stores the session source; only known tables', function () use ($db, $tg) {
    $db->prepare("INSERT INTO custom_safari_requests (full_name, email) VALUES ('Attr', ?)")->execute(["attr-$tg@example.test"]);
    $id = (int)$db->lastInsertId();
    $_SESSION['_szv_attr'] = ['utm_source' => 'tiktok', 'utm_medium' => 'social', 'utm_campaign' => 'booknow', 'utm_content' => null, 'utm_term' => null,
                              'landing_page' => '/book.php', 'referrer_host' => 'tiktok.com'];
    Attribution::stamp($db, 'custom_safari_requests', $id);
    Attribution::stamp($db, 'admin_users', 1);   // refused silently
    unset($_SESSION['_szv_attr']);
    $r = $db->query("SELECT utm_source, utm_campaign, landing_page, attribution_tracked FROM custom_safari_requests WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
    assertSame(['utm_source' => 'tiktok', 'utm_campaign' => 'booknow', 'landing_page' => '/book.php', 'attribution_tracked' => 1],
        ['utm_source' => $r['utm_source'], 'utm_campaign' => $r['utm_campaign'], 'landing_page' => $r['landing_page'], 'attribution_tracked' => (int)$r['attribution_tracked']]);
});

test('KPIs: legacy rows excluded; requests split by kind; small bases show "not enough data" (null), never 0', function () use ($db, $tg) {
    $db->exec("DELETE FROM attribution_visits");
    $db->exec("UPDATE bookings SET attribution_tracked = 0");
    $db->exec("UPDATE custom_safari_requests SET attribution_tracked = 0");
    $day = (string)$db->query('SELECT CURDATE()')->fetchColumn(); // DB clock: PHP may run on another timezone
    $db->prepare("INSERT INTO custom_safari_requests (full_name, email, created_at) VALUES ('Legacy', ?, NOW())")->execute(["legacy-$tg@example.test"]);
    $empty = VisitSourceKpi::report($db, $day, $day);
    assertFalse($empty['has_data']);
    assertSame(null, $empty['totals']['request_rate']);
    assertSame(null, $empty['totals']['median_response_hours']);
    assertTrue($empty['legacy_excluded'] >= 1);

    $iv = $db->prepare("INSERT INTO attribution_visits (page, utm_source, utm_medium, utm_campaign) VALUES ('/book.php', 'instagram', 'social', 'booknow')");
    for ($i = 0; $i < 12; $i++) $iv->execute();
    $cr = $db->prepare("INSERT INTO custom_safari_requests (full_name, email, request_type, utm_source, utm_medium, utm_campaign, attribution_tracked, created_at, first_response_at)
                        VALUES ('K', ?, ?, 'instagram', 'social', 'booknow', 1, NOW(), NOW() + INTERVAL 3 HOUR)");
    $cr->execute(["k1-$tg@example.test", 'package_quote']);
    $cr->execute(["k2-$tg@example.test", 'package_quote']);
    $cr->execute(["k3-$tg@example.test", 'custom']);
    $all = VisitSourceKpi::report($db, $day, $day);
    $ig = array_values(array_filter($all['rows'], fn($r) => $r['source'] === 'instagram'))[0];
    assertSame(12, $ig['visits']);
    assertSame(3, $ig['requests']);
    assertSame(2, $ig['quote_requests']);
    assertSame(1, $ig['custom_requests']);
    assertSame(0, $ig['bookings']);
    assertSame(25.0, $ig['request_rate'], '3 per 12 visits');
    assertSame(null, $all['totals']['quote_rate'], 'three requests are too few for a quote rate');
    assertSame(null, $all['totals']['median_response_hours'], 'three responses are too few for a median');
    assertFalse((bool)array_filter($all['rows'], fn($r) => $r['source'] === '(direct)' && $r['requests'] > 0), 'legacy request not counted as direct');
});

test('KPI dates: bad input falls back, reversed range is swapped', function () use ($db) {
    $r = VisitSourceKpi::report($db, '2026-12-31', '2026-12-01');
    assertSame(['2026-12-01', '2026-12-31'], [$r['from'], $r['to']]);
    $r = VisitSourceKpi::report($db, "2026-01-01' OR 1=1", 'x');
    assertSame(date('Y-m-d'), $r['to']);
});

test('KPI CSV cells cannot run spreadsheet formulas', function () {
    assertSame("'=HYPERLINK(\"x\")", VisitSourceKpi::csvCell('=HYPERLINK("x")'));
    assertSame("'+1", VisitSourceKpi::csvCell('+1'));
    assertSame('Not enough data', VisitSourceKpi::csvCell(null));
    assertSame('instagram', VisitSourceKpi::csvCell('instagram'));
});

test('The old AFCON address forwards to Book Now and keeps only safe query strings', function () {
    $src = (string)file_get_contents(__DIR__ . '/../../public/afcon-2027.php');
    assertTrue(str_contains($src, "'/book.php'"));
    assertTrue(str_contains($src, '301'));
    assertFalse(str_contains($src, 'Afcon::'));
});
