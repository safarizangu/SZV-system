<?php
/**
 * Phase 2 (level picker). Builds its own lodges, vehicles, itinerary and
 * package (test data only, example.test addresses), so it does not depend
 * on real catalogue content.
 */
use App\Models\Database;
use App\Services\BookingIntake;
use App\Services\LevelPicker;
use App\Services\QuoteApproval;

$db  = Database::getInstance();
$tg  = substr(bin2hex(random_bytes(3)), 0, 6);

// Mapping seed (the snapshot carries schema only).
foreach (\App\Helpers\SqlSplitter::statements((string)file_get_contents(__DIR__ . '/../../sql/2026_12_level_picker.sql')) as $st) {
    if (stripos($st, 'INSERT IGNORE INTO level_vehicle_map') === 0) $db->exec($st);
}

$parkA = "lpa$tg"; $parkB = "lpb$tg"; $parkC = "lpc$tg";
foreach ([[$parkA, "Park A $tg"], [$parkB, "Park B $tg"], [$parkC, "Park C $tg"]] as [$k, $n]) {
    $db->prepare("INSERT INTO park_fees (park_key, name, country, adult_fee, child_fee, vehicle_fee, is_active) VALUES (?,?, 'Tanzania', 50, 15, 20, 1)")->execute([$k, $n]);
}
$db->prepare("INSERT INTO suppliers (name, category, is_active) VALUES (?, 'accommodation', 1)")->execute(["LP Supplier $tg"]);
$supId = (int)$db->lastInsertId();
$lodge = function (string $name, string $level, string $park, float $pp, ?int $rooms = null, int $rec = 0) use ($db, $supId): int {
    $db->prepare("INSERT INTO accommodations (name, level, location, park_key, supplier_id, rate_per_person, rate_per_room, single_supplement, child_rate,
                                               available_rooms, meal_plan, is_active, notes, is_recommended)
                  VALUES (?,?,?,?,?, ?, 0, 15, 20, ?, 'FB', 1, 'INTERNAL NOTE do not show', ?)")
       ->execute([$name, $level, ucfirst($park), $park, $supId, $pp, $rooms, $rec]);
    return (int)$db->lastInsertId();
};
$aMid   = $lodge("A Mid $tg", 'midrange', $parkA, 100);
$aLux   = $lodge("A Lux $tg", 'luxury', $parkA, 400, null, 1);
$aLux2  = $lodge("A Lux Two $tg", 'luxury', $parkA, 450);
$bMid   = $lodge("B Mid $tg", 'midrange', $parkB, 120);
$bLuxFull = $lodge("B Lux Full $tg", 'luxury', $parkB, 500, 1);   // 1 room: full once a booking holds it
$bLuxOpen = $lodge("B Lux Unknown $tg", 'luxury', $parkB, 520, null); // availability unknown: stays visible
$cMid   = $lodge("C Mid $tg", 'midrange', $parkC, 90);
// No luxury lodge in park C at all → "our team will propose".

$veh = function (string $name, string $level, int $cap, float $rate) use ($db): int {
    $db->prepare("INSERT INTO vehicles (vehicle_key, name, capacity, daily_rate, fuel_cost_day, driver_cost_day, level, is_active) VALUES (?,?,?,?,0,0,?,1)")
       ->execute([strtolower(str_replace(' ', '_', $name)), $name, $cap, $rate, $level]);
    return (int)$db->lastInsertId();
};
$vStd = $veh("Std Cruiser $tg", 'standard', 6, 150);
$vLux = $veh("Lux Cruiser $tg", 'luxury', 6, 300);

$day = fn(string $loc, int $accId, string $accName, float $rate, string $park) => [
    'location' => $loc, 'accommodation_id' => $accId, 'accommodation_name' => $accName, 'accommodation_rate' => $rate,
    'accommodation_rooms' => 1, 'vehicle_id' => $vStd, 'vehicle_name' => "Std Cruiser $tg", 'vehicle_rate' => 150,
    'park_fee_name' => $park, 'park_adult_fee' => 50,
];
$days = [
    $day('Park A', $aMid, "A Mid $tg", 100, "Park A $tg"),
    $day('Park A', $aMid, "A Mid $tg", 100, "Park A $tg"),
    $day('Park B', $bMid, "B Mid $tg", 120, "Park B $tg"),
    $day('Park C', $cMid, "C Mid $tg", 90, "Park C $tg"),
];
$db->prepare("INSERT INTO itineraries (name, slug, duration_days, accommodation_level, days, includes, excludes, is_active) VALUES (?,?,4,'midrange',?, '[]', '[]', 1)")
   ->execute(["LP Itin $tg", "lp-itin-$tg", json_encode($days)]);
$itinId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO packages (slug, name, duration_days, price_1pax, accommodation_level, itinerary_id, is_active) VALUES (?,?,4,999,'midrange',?,1)")
   ->execute(["lp-$tg", "LP Package $tg", $itinId]);
$pkg = $db->query("SELECT * FROM packages WHERE id = " . (int)$db->lastInsertId())->fetch(\PDO::FETCH_ASSOC);
$date = date('Y-m-d', strtotime('+90 days'));

test('Default level: price is exactly the existing package price (regression)', function () use ($db, $pkg, $date) {
    $before = BookingIntake::price($db, $pkg, 2, 1, $date, null);
    $o = LevelPicker::options($db, $pkg, 'midrange', ['travel_date' => $date, 'adults' => 2, 'children' => 1]);
    assertSame($before['grand_total'], $o['price']['grand_total']);
    assertSame(json_encode($before['line_items']), json_encode($o['price']['line_items']));
    assertFalse($o['price']['partial']);
});

test('Default level with no level sent falls back to the package level, unchanged', function () use ($db, $pkg, $date) {
    $o = LevelPicker::options($db, $pkg, null, ['travel_date' => $date]);
    assertSame('midrange', $o['level']);
    $o2 = LevelPicker::options($db, $pkg, 'platinum<script>', ['travel_date' => $date]);
    assertSame('midrange', $o2['level'], 'an unknown level is never trusted');
});

test('Stops group consecutive nights at the same lodge', function () use ($db, $pkg, $date) {
    $o = LevelPicker::options($db, $pkg, 'midrange', ['travel_date' => $date]);
    assertSame(3, count($o['stops']));
    assertSame(2, $o['stops'][0]['nights']);
});

test('Luxury: lodges swap per stop, the recommended lodge is preselected, the vehicle follows the mapping', function () use ($db, $pkg, $date, $aLux, $vLux) {
    $o = LevelPicker::options($db, $pkg, 'luxury', ['travel_date' => $date, 'adults' => 2]);
    assertSame($aLux, $o['stops'][0]['selected_id']);
    assertSame($aLux, $o['stops'][0]['recommended_id']);
    assertSame($vLux, (int)$o['vehicle']['id']);
    assertSame($aLux, (int)$o['days'][0]['accommodation_id']);
    assertSame(300.0, (float)$o['days'][0]['vehicle_rate']);
    $mid = LevelPicker::options($db, $pkg, 'midrange', ['travel_date' => $date, 'adults' => 2]);
    assertTrue($o['price']['grand_total'] > $mid['price']['grand_total'], 'luxury costs more than mid-range here');
});

test('A stop with no lodge at the level: "Our team will propose a lodge here", partial estimate', function () use ($db, $pkg, $date) {
    $o = LevelPicker::options($db, $pkg, 'luxury', ['travel_date' => $date]);
    $c = $o['stops'][2];
    assertTrue($c['missing']);
    assertTrue($o['price']['partial']);
    assertTrue((bool)array_filter($o['price']['notes'], fn($n) => str_contains($n, LevelPicker::PROPOSE_NOTE)));
    assertSame(0.0, (float)$o['days'][3]['accommodation_rate']);
});

test('A tampered lodge id (other park or other level) is ignored', function () use ($db, $pkg, $date, $bMid, $aLux, $aLux2) {
    $o = LevelPicker::options($db, $pkg, 'luxury', ['travel_date' => $date, 'lodges' => ['s0' => $bMid]]);
    assertSame($aLux, $o['stops'][0]['selected_id'], 'falls back to the recommendation');
    $ok = LevelPicker::options($db, $pkg, 'luxury', ['travel_date' => $date, 'lodges' => ['s0' => $aLux2]]);
    assertSame($aLux2, $ok['stops'][0]['selected_id'], 'a valid alternative is honoured');
});

test('Availability: a lodge known to be full is hidden; unknown (NULL rooms) stays visible', function () use ($db, $date, $itinId, $pkg, $bLuxFull, $bLuxOpen, $tg) {
    // A booking that holds the 1-room lodge on the night the stop needs it (day index 2).
    $held = json_encode([[], [], ['accommodation_name' => "B Lux Full $tg", 'accommodation_rooms' => 1]]);
    $db->prepare("INSERT INTO itineraries (name, slug, duration_days, days, includes, excludes, is_active) VALUES (?,?,3,?,'[]','[]',1)")
       ->execute(["Hold $tg", "hold-$tg", $held]);
    $hid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO bookings (booking_ref, full_name, email, phone, travelers, travel_date, itinerary_id, total_amount, deposit_amount, created_at)
                  VALUES (?, 'Hold', 'hold@example.test', '', 2, ?, ?, 1, 1, NOW())")->execute(['SZVHOLD' . strtoupper($tg), $date, $hid]);
    $o = LevelPicker::options($db, $pkg, 'luxury', ['travel_date' => $date, 'adults' => 2]);
    $ids = array_map(fn($l) => (int)$l['id'], $o['stops'][1]['lodges']);
    assertFalse(in_array($bLuxFull, $ids, true), 'full lodge hidden');
    assertTrue(in_array($bLuxOpen, $ids, true), 'unknown availability kept');
});

test('Availability is checked in one query for all lodges, not one per lodge', function () {
    $src = (string)file_get_contents(__DIR__ . '/../../app/Services/LevelPicker.php');
    assertTrue(str_contains($src, 'committedRoomsForMany('));
    assertFalse(str_contains($src, 'committedRoomsByDate('));
});

test('Seven travellers in six-seat vehicles need two vehicles, priced as two', function () use ($db, $pkg, $date, $tg) {
    $o = LevelPicker::options($db, $pkg, 'luxury', ['travel_date' => $date, 'adults' => 7]);
    assertSame(2, $o['vehicle']['vehicles_needed']);
    assertSame("2 × Lux Cruiser $tg", $o['days'][0]['vehicle_name']);
    assertSame(600.0, (float)$o['days'][0]['vehicle_rate']);
});

test('The public view is an allow-list: no supplier ids, rates, notes or room counts', function () use ($db, $pkg, $date) {
    $v = LevelPicker::publicView(LevelPicker::options($db, $pkg, 'luxury', ['travel_date' => $date, 'adults' => 2]));
    $json = json_encode($v);
    foreach (['supplier_id', 'rate_per_person', 'rate_per_room', 'rate_low', 'rate_high', 'single_supplement', 'child_rate', 'available_rooms', 'notes',
              'daily_rate', 'fuel_cost_day', 'driver_cost_day', 'is_recommended', 'line_items', 'days', 'images_json'] as $bad) {
        assertFalse(str_contains($json, '"' . $bad . '"'), "public view leaks key \"$bad\"");
    }
    assertFalse(str_contains($json, 'INTERNAL NOTE'), 'internal notes leak');
    assertFalse(str_contains($json, 'LP Supplier'), 'supplier name leaks');
    $allowedLodge = ['id', 'name', 'location', 'meal_plan', 'image'];
    foreach ($v['stops'] as $s) foreach ($s['lodges'] as $l) assertSame($allowedLodge, array_keys($l));
    assertSame(['name', 'capacity', 'level', 'vehicles_needed'], array_keys($v['vehicle']));
});

test('Extras are hidden from travellers until the team confirms the mapping', function () use ($db, $pkg, $date) {
    $v = LevelPicker::publicView(LevelPicker::options($db, $pkg, 'luxury', ['travel_date' => $date]));
    assertSame([], $v['extras']);
    assertTrue($v['awaiting_confirmation']);
    $db->exec("UPDATE level_vehicle_map SET status = 'confirmed' WHERE level = 'luxury'");
    try {
        $v2 = LevelPicker::publicView(LevelPicker::options($db, $pkg, 'luxury', ['travel_date' => $date]));
        assertSame(['Yacht'], $v2['extras']);
    } finally {
        $db->exec("UPDATE level_vehicle_map SET status = 'awaiting_confirmation' WHERE level = 'luxury'");
    }
});

test('A booking made with the picker stores the preferences and pre-fills the draft quotation', function () use ($db, $pkg, $date, $aLux) {
    $o = LevelPicker::options($db, $pkg, 'luxury', ['travel_date' => $date, 'adults' => 2]);
    $r = BookingIntake::createFromPackage($db, $pkg, [
        'full_name' => 'Picker', 'email' => 'picker-' . bin2hex(random_bytes(2)) . '@example.test', 'adults' => 2,
        'travel_date' => $date, 'accommodation_level' => 'luxury',
    ], ['price' => $o['price'], 'preferences' => LevelPicker::preferences($o)]);
    $q = QuoteApproval::quote($db, (int)$r['quotation_id']);
    assertSame('luxury', $q['accommodation_level']);
    assertSame('draft', $q['approval_status']);
    assertSame($aLux, (int)json_decode($q['itinerary'], true)[0]['accommodation_id']);
    assertSame(round($o['price']['grand_total'], 2), round((float)$q['grand_total'], 2));
    $p = json_decode((string)$db->query("SELECT level_preferences FROM bookings WHERE booking_ref = " . $db->quote($r['booking_ref']))->fetchColumn(), true);
    assertSame('luxury', $p['level']);
    assertTrue($p['estimate_partial']);
});

test('Custom-request picker: one stop per destination, unknown parks dropped, tampered lodge ignored', function () use ($db, $parkA, $parkC, $aLux, $bMid) {
    $o = LevelPicker::customOptions($db, 'luxury', [$parkA, $parkC, 'nope"; DROP'], [$parkA => $bMid]);
    assertSame(2, count($o['stops']), 'an unknown park key is dropped');
    assertSame(null, $o['stops'][0]['selected_id'], 'a lodge from another park is ignored');
    assertSame($aLux, $o['stops'][0]['recommended_id']);
    assertTrue($o['stops'][1]['missing']);
});

test('A package with no itinerary: its own level keeps the flat price, other levels are "Price on request"', function () use ($db, $tg) {
    $db->prepare("INSERT INTO packages (slug, name, duration_days, price_1pax, accommodation_level, is_active) VALUES (?,?,3,700,'midrange',1)")
       ->execute(["lp-flat-$tg", "LP Flat $tg"]);
    $flat = $db->query("SELECT * FROM packages WHERE id = " . (int)$db->lastInsertId())->fetch(\PDO::FETCH_ASSOC);
    $own = LevelPicker::options($db, $flat, 'midrange', ['adults' => 2]);
    assertSame(1400.0, (float)$own['price']['grand_total']);
    $lux = LevelPicker::publicView(LevelPicker::options($db, $flat, 'luxury', ['adults' => 2]));
    assertSame(null, $lux['price']['total']);
    assertSame('Price on request', $lux['price']['label']);
});

test('The picker is off by default', function () use ($db) {
    $db->exec("DELETE FROM settings WHERE `key` = 'level_picker_enabled'");
    assertFalse(LevelPicker::enabled($db));
    $db->exec("INSERT INTO settings (`key`, `value`) VALUES ('level_picker_enabled', '0')");
    assertFalse(LevelPicker::enabled($db));
});

test('"Start from a package" lists the package with its days, level and destinations', function () use ($db, $pkg, $parkA, $parkB, $parkC) {
    $starts = array_column(BookingIntake::customStarts($db), null, 'id');
    $s = $starts[(int)$pkg['id']] ?? null;
    assertTrue($s !== null);
    assertSame(4, $s['days']);
    assertSame('midrange', $s['level']);
    assertSame([$parkA, $parkB, $parkC], $s['parks']);
});
