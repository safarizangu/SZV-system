<?php
namespace App\Services;

/**
 * The accommodation level picker: for a package and a level, which lodge
 * goes at each overnight stop, which vehicle, how many vehicles, and the
 * price, all decided on the server.
 *
 * Pricing is ONE calculation: the package itinerary's days are copied,
 * the chosen lodge and vehicle are written into the copy, and the copy
 * goes through ItineraryQuoteBuilder::build() exactly like the default
 * package price. At the package's own level with no lodge changed the
 * days are not touched at all, so the default price cannot drift.
 *
 * Nothing the browser sends is trusted: the level must be one of
 * ACCOMMODATION_LEVELS, a lodge must be active, at that level and in the
 * stop's park, and the vehicle comes from the level→vehicle mapping.
 * Anything else is ignored and the stop falls back to the recommendation.
 */
class LevelPicker
{
    public const VEHICLE_LEVELS = ['standard' => 'Standard', 'comfort' => 'Comfort', 'luxury' => 'Luxury'];
    public const PROPOSE_NOTE   = 'Our team will propose a lodge here';
    public const FINAL_NOTE     = 'Final lodges are confirmed by our team, or similar if one is full.';

    // ── Settings and mapping ────────────────────────────────────────

    public static function enabled(\PDO $db): bool
    {
        try {
            $s = $db->prepare("SELECT `value` FROM settings WHERE `key` = 'level_picker_enabled' LIMIT 1");
            $s->execute();
            return (string)$s->fetchColumn() === '1';
        } catch (\Throwable $e) { return false; }
    }

    /** A signed-in non-agent admin may preview the picker while it is off. */
    public static function previewAllowed(): bool
    {
        return !empty($_SESSION['admin_authenticated']) && ($_SESSION['admin_role'] ?? 'agent') !== 'agent';
    }

    /** @return array<string,array{vehicle_levels:string[],extras:string[],status:string}> */
    public static function map(\PDO $db): array
    {
        $out = [];
        foreach (array_keys(ACCOMMODATION_LEVELS) as $lvl) $out[$lvl] = ['vehicle_levels' => [], 'extras' => [], 'status' => 'missing'];
        try {
            foreach ($db->query("SELECT * FROM level_vehicle_map")->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                if (!isset($out[$r['level']])) continue;
                $vl = array_values(array_filter(array_map('trim', explode(',', (string)$r['vehicle_levels'])),
                    fn($v) => isset(self::VEHICLE_LEVELS[$v])));
                $ex = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$r['extras']))));
                $out[$r['level']] = ['vehicle_levels' => $vl, 'extras' => $ex, 'status' => $r['status']];
            }
        } catch (\Throwable $e) { error_log('[LevelPicker map] ' . $e->getMessage()); }
        return $out;
    }

    public static function normaliseLevel(?string $level, ?string $fallback = 'midrange'): string
    {
        $level = strtolower(trim((string)$level));
        if (isset(ACCOMMODATION_LEVELS[$level])) return $level;
        $fallback = strtolower(trim((string)$fallback));
        return isset(ACCOMMODATION_LEVELS[$fallback]) ? $fallback : 'midrange';
    }

    // ── Stops ───────────────────────────────────────────────────────

    /**
     * Overnight stops of an itinerary: consecutive nights at the same lodge
     * form one stop. Its park is the lodge's park_key (or, failing that,
     * the day's park fee / location, normalised).
     *
     * @return array<int,array{key:string,label:string,park_key:string,day_indexes:int[],nights:int,original:?array}>
     */
    public static function stops(\PDO $db, array $days): array
    {
        $ids = []; $names = [];
        foreach ($days as $d) {
            if (!empty($d['accommodation_id'])) $ids[] = (int)$d['accommodation_id'];
            elseif (!empty($d['accommodation_name'])) $names[] = trim($d['accommodation_name']);
        }
        $lodges = self::lodgesByIdOrName($db, $ids, $names);

        $stops = [];
        $prevKey = null;
        foreach ($days as $i => $d) {
            $name = trim((string)($d['accommodation_name'] ?? ''));
            $id   = (int)($d['accommodation_id'] ?? 0);
            if ($name === '' && !$id) { $prevKey = null; continue; }
            $orig = $lodges['id'][$id] ?? $lodges['name'][strtolower($name)] ?? null;
            $park = $orig['park_key'] ?? null;
            if (!$park) $park = self::slug((string)($d['park_fee_name'] ?? $d['location'] ?? ''));
            $groupKey = $park . '|' . ($orig['id'] ?? strtolower($name));
            if ($groupKey === $prevKey) {
                $stops[count($stops) - 1]['day_indexes'][] = $i;
                $stops[count($stops) - 1]['nights']++;
                continue;
            }
            $stops[] = [
                'key'         => 's' . count($stops),
                'label'       => trim((string)($d['location'] ?? '')) ?: ($orig['location'] ?? '') ?: ucwords(str_replace('_', ' ', $park)),
                'park_key'    => $park,
                'day_indexes' => [$i],
                'nights'      => 1,
                'original'    => $orig ?: ['id' => $id ?: null, 'name' => $name, 'level' => null, 'park_key' => $park],
            ];
            $prevKey = $groupKey;
        }
        return $stops;
    }

    // ── Options + price ─────────────────────────────────────────────

    /**
     * Everything the picker shows, plus the server-side price.
     *
     * @param array{travel_date?:?string,adults?:int,children?:int,nationality?:?string,lodges?:array<string,int|string>} $ctx
     */
    public static function options(\PDO $db, array $package, ?string $level, array $ctx = []): array
    {
        $pkgLevel = self::normaliseLevel($package['accommodation_level'] ?? null);
        $level    = self::normaliseLevel($level, $pkgLevel);
        $adults   = max(1, (int)($ctx['adults'] ?? 2));
        $children = max(0, (int)($ctx['children'] ?? 0));
        $pax      = $adults + $children;
        $date     = (isset($ctx['travel_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$ctx['travel_date'])) ? $ctx['travel_date'] : null;
        $picked   = is_array($ctx['lodges'] ?? null) ? $ctx['lodges'] : [];
        $map      = self::map($db)[$level];

        $itin = null;
        if (!empty($package['itinerary_id'])) {
            $st = $db->prepare("SELECT * FROM itineraries WHERE id = ? AND is_active = 1 LIMIT 1");
            $st->execute([(int)$package['itinerary_id']]);
            $itin = $st->fetch(\PDO::FETCH_ASSOC) ?: null;
        }
        $days = $itin ? (json_decode($itin['days'] ?? '[]', true) ?: []) : [];
        $stops = $itin ? self::stops($db, $days) : [];

        // Candidates for every stop, in one query.
        $parks = array_values(array_unique(array_filter(array_column($stops, 'park_key'))));
        $cands = [];
        if ($parks) {
            $in = implode(',', array_fill(0, count($parks), '?'));
            $q = $db->prepare("SELECT id, name, level, location, park_key, meal_plan, images_json, available_rooms, is_recommended,
                                      rate_per_person, rate_per_room
                                 FROM accommodations
                                WHERE is_active = 1 AND level = ? AND park_key IN ($in)
                                ORDER BY is_recommended DESC, name");
            $q->execute(array_merge([$level], $parks));
            foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $l) $cands[$l['park_key']][] = $l;
        }

        // Availability: hide a lodge only when it is known to be full.
        $roomsNeeded = max(1, (int)ceil($adults / 2)); // adults pair up; children share
        $commit = [];
        if ($date && $cands) {
            $all = [];
            foreach ($cands as $list) foreach ($list as $l) $all[] = $l['name'];
            $end = date('Y-m-d', strtotime($date . ' +' . max(0, count($days) - 1) . ' days'));
            $commit = AccommodationAvailability::committedRoomsForMany($all, $date, $end);
        }

        $newDays  = $days;
        $notes    = [];
        $partial  = false;
        $changed  = false;
        $outStops = [];
        foreach ($stops as $stop) {
            $list = [];
            foreach ($cands[$stop['park_key']] ?? [] as $l) {
                if ($l['available_rooms'] !== null && $date) {
                    $peak = 0;
                    foreach ($stop['day_indexes'] as $di) {
                        $dt = date('Y-m-d', strtotime($date . " +$di days"));
                        $peak = max($peak, $commit[strtolower($l['name'])][$dt] ?? 0);
                    }
                    if ((int)$l['available_rooms'] - $peak < $roomsNeeded) continue; // known full
                }
                $list[] = $l;
            }
            $orig = $stop['original'];
            $origAtLevel = $orig && ($orig['level'] ?? null) === $level;

            // Recommended: the package's own lodge when it is at this level
            // (and not full), else the one an admin marked, else none.
            $rec = null;
            if ($origAtLevel) foreach ($list as $l) if ((int)$l['id'] === (int)$orig['id']) $rec = $l;
            if (!$rec) foreach ($list as $l) if ((int)$l['is_recommended'] === 1) { $rec = $l; break; }

            $sel = null;
            $want = (int)($picked[$stop['key']] ?? 0);
            if ($want) foreach ($list as $l) if ((int)$l['id'] === $want) $sel = $l;

            // At the package's own level, a stop nobody changed keeps the
            // package's lodge as is: the default price must not move.
            $keepOriginal = false;
            if ($level === $pkgLevel && (!$sel || (int)$sel['id'] === (int)($orig['id'] ?? 0)) && !empty($orig['name'])) {
                $keepOriginal = true;
                $sel = null;
                foreach ($list as $l) if ((int)$l['id'] === (int)($orig['id'] ?? 0)) $sel = $l;
                if (!$sel) {
                    $sel = ['id' => (int)($orig['id'] ?? 0), 'name' => $orig['name'], 'location' => $orig['location'] ?? '',
                            'meal_plan' => '', 'images_json' => null];
                    if ($sel['id']) array_unshift($list, $sel);
                }
                $rec = $rec ?: $sel;
            }
            if (!$sel) $sel = $rec ?: ($list[0] ?? null);
            if (!$sel) {
                // Nothing at this level here (or all known full): the team proposes one.
                $partial = true;
                $notes[] = $stop['label'] . ': ' . self::PROPOSE_NOTE;
                foreach ($stop['day_indexes'] as $di) {
                    $newDays[$di]['accommodation_id'] = null;
                    $newDays[$di]['accommodation_name'] = '';
                    $newDays[$di]['accommodation_rate'] = 0;
                }
                $changed = true;
            } elseif (!$keepOriginal) {
                $rate = (float)$sel['rate_per_person'] > 0 ? (float)$sel['rate_per_person'] : (float)$sel['rate_per_room'];
                if ($rate <= 0) { $partial = true; $notes[] = $sel['name'] . ': rate on request'; }
                foreach ($stop['day_indexes'] as $di) {
                    $newDays[$di]['accommodation_id'] = (int)$sel['id'];
                    $newDays[$di]['accommodation_name'] = $sel['name'];
                    $newDays[$di]['accommodation_rate'] = $rate;
                    $newDays[$di]['accommodation_rooms'] = max(1, (int)($newDays[$di]['accommodation_rooms'] ?? 1));
                }
                $changed = true;
            }
            $outStops[] = [
                'key' => $stop['key'], 'label' => $stop['label'], 'nights' => $stop['nights'],
                'lodges' => $list, 'selected_id' => $sel ? (int)$sel['id'] : null,
                'recommended_id' => $rec ? (int)$rec['id'] : null, 'missing' => !$sel,
            ];
        }

        // Vehicle.
        $vehicle = self::vehicleFor($db, $days, $level, $pkgLevel, $map['vehicle_levels'], $pax);
        if ($vehicle && !$vehicle['is_original']) {
            $rate = (float)$vehicle['daily_rate'] + (float)$vehicle['fuel_cost_day'] + (float)$vehicle['driver_cost_day'];
            if ($rate <= 0) { $partial = true; $notes[] = $vehicle['name'] . ': rate on request'; }
            $n = $vehicle['vehicles_needed'];
            foreach ($newDays as $di => $d) {
                if (trim((string)($d['vehicle_name'] ?? '')) === '' && empty($d['vehicle_id'])) continue;
                $newDays[$di]['vehicle_id'] = (int)$vehicle['id'];
                $newDays[$di]['vehicle_name'] = ($n > 1 ? $n . ' × ' : '') . $vehicle['name'];
                $newDays[$di]['vehicle_rate'] = round($rate * $n, 2);
            }
            $changed = true;
        } elseif (!$vehicle && $days) {
            $notes[] = 'Vehicle: our team will confirm';
        }

        $price = self::price($db, $package, $itin, $changed ? $newDays : null, $adults, $children, $date, $ctx['nationality'] ?? null, $level !== $pkgLevel);
        if ($partial) { $price['partial'] = true; $price['notes'] = array_merge($price['notes'], $notes); }

        return [
            'level' => $level, 'package_level' => $pkgLevel, 'map_status' => $map['status'],
            'extras' => $map['extras'], 'stops' => $outStops, 'vehicle' => $vehicle,
            'price' => $price, 'days' => $changed ? $newDays : $days,
            'selections' => array_column(array_map(fn($s) => ['k' => $s['key'], 'v' => $s['selected_id']], $outStops), 'v', 'k'),
        ];
    }

    /**
     * The custom-request version: no package, so one "stop" per chosen
     * destination (park_key), lodges at the level, and no price (a custom
     * trip is priced by the planner).
     *
     * @param string[] $parkKeys
     * @param array<string,int|string> $picks park_key => lodge id
     */
    public static function customOptions(\PDO $db, ?string $level, array $parkKeys, array $picks = []): array
    {
        $level = self::normaliseLevel($level);
        $map   = self::map($db)[$level];
        $parkKeys = array_values(array_unique(array_filter(array_map(fn($k) => preg_replace('/[^a-z0-9_]/', '', strtolower((string)$k)), $parkKeys))));
        $parkKeys = array_slice($parkKeys, 0, 12);
        $names = []; $cands = [];
        if ($parkKeys) {
            $in = implode(',', array_fill(0, count($parkKeys), '?'));
            $n = $db->prepare("SELECT park_key, name FROM park_fees WHERE park_key IN ($in)");
            $n->execute($parkKeys);
            foreach ($n->fetchAll(\PDO::FETCH_ASSOC) as $r) $names[$r['park_key']] = $r['name'];
            // Only destinations we actually know: an unknown key is dropped, not echoed back.
            $parkKeys = array_values(array_filter($parkKeys, fn($k) => isset($names[$k])));
        }
        if ($parkKeys) {
            $in = implode(',', array_fill(0, count($parkKeys), '?'));
            $q = $db->prepare("SELECT id, name, level, location, park_key, meal_plan, images_json, is_recommended
                                 FROM accommodations WHERE is_active = 1 AND level = ? AND park_key IN ($in)
                                ORDER BY is_recommended DESC, name");
            $q->execute(array_merge([$level], $parkKeys));
            foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $l) $cands[$l['park_key']][] = $l;
        }
        $stops = [];
        foreach ($parkKeys as $pk) {
            $list = $cands[$pk] ?? [];
            $rec = null; foreach ($list as $l) if ((int)$l['is_recommended'] === 1) { $rec = $l; break; }
            $sel = null; $want = (int)($picks[$pk] ?? 0);
            if ($want) foreach ($list as $l) if ((int)$l['id'] === $want) $sel = $l;
            $stops[] = ['key' => $pk, 'label' => $names[$pk], 'nights' => 0,
                        'lodges' => $list, 'selected_id' => $sel ? (int)$sel['id'] : null,
                        'recommended_id' => $rec ? (int)$rec['id'] : null, 'missing' => !$list];
        }
        return [
            'level' => $level, 'package_level' => $level, 'map_status' => $map['status'], 'extras' => $map['extras'],
            'stops' => $stops, 'vehicle' => null, 'days' => [], 'selections' => [],
            'price' => ['grand_total' => 0.0, 'deposit' => 0.0, 'partial' => true, 'notes' => ['custom trip: priced by the planner']],
        ];
    }

    /**
     * The price in BookingIntake::price()'s shape, so it can be handed to
     * BookingIntake::createFromPackage() unchanged. $days null = the
     * package's own itinerary, untouched (the default-level path).
     */
    public static function price(\PDO $db, array $package, ?array $itin, ?array $days, int $adults, int $children, ?string $date, ?string $nationality, bool $otherLevel): array
    {
        if (!$itin) {
            if (!$otherLevel) return BookingIntake::price($db, $package, $adults, $children, $date, $nationality);
            // A flat-rate package has no per-level data: price on request.
            return [
                'line_items' => [], 'subtotal' => 0.0, 'vat' => 0.0, 'grand_total' => 0.0, 'deposit' => 0.0,
                'itinerary_id' => null, 'duration_days' => (int)($package['duration_days'] ?? 0), 'destinations' => [],
                'partial' => true, 'notes' => ['This package has no itinerary to price at another level: price on request'],
            ];
        }
        if ($days === null) return BookingIntake::price($db, $package, $adults, $children, $date, $nationality);

        $cb  = json_decode($package['cost_breakdown'] ?? '{}', true) ?: [];
        $svc = [
            'adult' => (float)($cb['service_charge_adult'] ?? $cb['service_charge_pax'] ?? 100),
            'child' => (float)($cb['service_charge_child'] ?? $cb['service_charge_pax'] ?? 100),
        ];
        $copy = $itin; $copy['days'] = $days;
        $built  = ItineraryQuoteBuilder::build($copy, $adults, $children, true, $date, $nationality, $svc);
        $totals = ItineraryQuoteBuilder::totals($built['line_items']);
        return [
            'line_items' => $built['line_items'], 'subtotal' => $totals['subtotal'], 'vat' => $totals['vat'],
            'grand_total' => $totals['grand_total'], 'deposit' => $totals['deposit'],
            'itinerary_id' => (int)$itin['id'], 'duration_days' => count($built['day_titles']),
            'destinations' => array_values(array_unique(array_filter(array_map(fn($d) => $d['location'] ?? '', $built['day_titles'])))),
            'partial' => false, 'notes' => [], 'itinerary_days' => $days,
        ];
    }

    /** What the public endpoint may return. Nothing else leaves the server. */
    public static function publicView(array $o): array
    {
        $lodge = function (array $l) {
            $imgs = json_decode((string)($l['images_json'] ?? '[]'), true) ?: [];
            $img  = is_array($imgs) ? (string)($imgs[0]['url'] ?? $imgs[0] ?? '') : '';
            return [
                'id' => (int)$l['id'], 'name' => (string)$l['name'], 'location' => (string)($l['location'] ?? ''),
                'meal_plan' => (string)($l['meal_plan'] ?? ''),
                'image' => preg_match('#^(/|https?://)#', $img) ? $img : '',
            ];
        };
        return [
            'level'       => $o['level'],
            'level_label' => ACCOMMODATION_LEVELS[$o['level']],
            'awaiting_confirmation' => $o['map_status'] !== 'confirmed',
            // Extras are shown to travellers only once the team has confirmed
            // the mapping: an unconfirmed proposal must not read as a promise.
            'extras'      => $o['map_status'] === 'confirmed' ? array_values(array_map('strval', $o['extras'])) : [],
            'stops'       => array_map(fn($s) => [
                'key' => $s['key'], 'label' => (string)$s['label'], 'nights' => (int)$s['nights'],
                'lodges' => array_map($lodge, $s['lodges']),
                'selected_id' => $s['selected_id'], 'recommended_id' => $s['recommended_id'],
                'missing' => (bool)$s['missing'], 'note' => $s['missing'] ? self::PROPOSE_NOTE : '',
            ], $o['stops']),
            'vehicle'     => $o['vehicle'] ? [
                'name' => (string)$o['vehicle']['name'], 'capacity' => (int)$o['vehicle']['capacity'],
                'level' => self::VEHICLE_LEVELS[$o['vehicle']['level']] ?? (string)$o['vehicle']['level'],
                'vehicles_needed' => (int)$o['vehicle']['vehicles_needed'],
            ] : null,
            'price'       => [
                'total'   => $o['price']['grand_total'] > 0 ? round((float)$o['price']['grand_total'], 2) : null,
                'deposit' => $o['price']['grand_total'] > 0 ? round((float)$o['price']['deposit'], 2) : null,
                'partial' => (bool)$o['price']['partial'],
                'label'   => $o['price']['grand_total'] > 0 ? null : 'Price on request',
            ],
            'final_note'  => self::FINAL_NOTE,
        ];
    }

    /** Stored on the booking / request, and shown to the planner. */
    public static function preferences(array $o): array
    {
        return [
            'level' => $o['level'],
            'stops' => array_map(function ($s) {
                $name = null;
                foreach ($s['lodges'] as $l) if ((int)$l['id'] === (int)$s['selected_id']) $name = $l['name'];
                return ['stop' => $s['label'], 'nights' => $s['nights'], 'lodge_id' => $s['selected_id'], 'lodge' => $name, 'missing' => $s['missing']];
            }, $o['stops']),
            'vehicle' => $o['vehicle'] ? ['id' => (int)$o['vehicle']['id'], 'name' => $o['vehicle']['name'], 'vehicles_needed' => (int)$o['vehicle']['vehicles_needed']] : null,
            'estimate_partial' => (bool)$o['price']['partial'],
        ];
    }

    // ── Internals ───────────────────────────────────────────────────

    private static function vehicleFor(\PDO $db, array $days, string $level, string $pkgLevel, array $allowed, int $pax): ?array
    {
        $origId = 0; $origName = '';
        foreach ($days as $d) {
            if (!empty($d['vehicle_id'])) { $origId = (int)$d['vehicle_id']; break; }
            if (!empty($d['vehicle_name'])) { $origName = trim($d['vehicle_name']); break; }
        }
        $rows = $db->query("SELECT id, name, capacity, level, daily_rate, fuel_cost_day, driver_cost_day FROM vehicles WHERE is_active = 1")->fetchAll(\PDO::FETCH_ASSOC);
        $orig = null;
        foreach ($rows as $r) if (($origId && (int)$r['id'] === $origId) || (!$origId && $origName !== '' && strcasecmp($r['name'], $origName) === 0)) $orig = $r;

        $need = fn(array $v) => (int)$v['capacity'] > 0 ? (int)ceil($pax / (int)$v['capacity']) : 1;
        // At the package's own level the package's vehicle stays (default price unchanged).
        if ($orig && $level === $pkgLevel) return $orig + ['vehicles_needed' => $need($orig), 'is_original' => true];
        if ($orig && in_array($orig['level'], $allowed, true)) return $orig + ['vehicles_needed' => $need($orig), 'is_original' => true];

        $best = null;
        foreach ($allowed as $rank => $vl) {
            foreach ($rows as $r) {
                if ($r['level'] !== $vl) continue;
                $score = [$need($r), $rank, (int)$r['id']];
                if (!$best || $score < $best[0]) $best = [$score, $r];
            }
        }
        if (!$best) return $orig ? $orig + ['vehicles_needed' => $need($orig), 'is_original' => true] : null;
        return $best[1] + ['vehicles_needed' => $need($best[1]), 'is_original' => false];
    }

    private static function lodgesByIdOrName(\PDO $db, array $ids, array $names): array
    {
        $out = ['id' => [], 'name' => []];
        $ids = array_values(array_unique(array_filter($ids)));
        $names = array_values(array_unique(array_filter($names)));
        if (!$ids && !$names) return $out;
        $w = []; $p = [];
        if ($ids)   { $w[] = 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'; $p = array_merge($p, $ids); }
        if ($names) { $w[] = 'name IN (' . implode(',', array_fill(0, count($names), '?')) . ')'; $p = array_merge($p, $names); }
        $s = $db->prepare("SELECT id, name, level, location, park_key FROM accommodations WHERE " . implode(' OR ', $w));
        $s->execute($p);
        foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r) { $out['id'][(int)$r['id']] = $r; $out['name'][strtolower($r['name'])] = $r; }
        return $out;
    }

    private static function slug(string $s): string
    {
        $s = strtolower(trim($s));
        $s = preg_replace('/\b(national park|conservation area|game reserve|park fees?|entry)\b/', '', $s);
        return trim(preg_replace('/[^a-z0-9]+/', '_', $s), '_');
    }
}
