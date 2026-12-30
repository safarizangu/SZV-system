<?php
namespace App\Services;

/**
 * AFCON 2027 page data. Every item is admin-supplied (admin/afcon.php):
 * nothing is shown that the team has not entered, and an empty item is
 * hidden rather than filled with a placeholder.
 */
class Afcon
{
    public const START = '2027-06-19';
    public const END   = '2027-07-17';
    public const PAGE  = 'afcon-2027.php';
    public const PRICE_UNITS = ['per_person' => 'per person', 'per_group' => 'per group', 'flat' => 'per booking'];

    public static function setting(\PDO $db, string $key): string
    {
        try {
            $s = $db->prepare("SELECT `value` FROM settings WHERE `key` = ?");
            $s->execute([$key]);
            return (string)($s->fetchColumn() ?: '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function save(\PDO $db, string $key, string $value): void
    {
        $db->prepare("INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")->execute([$key, $value]);
    }

    /** Active fixtures, by date. Empty until an admin adds them. */
    public static function fixtures(\PDO $db, bool $activeOnly = true): array
    {
        try {
            return $db->query("SELECT * FROM afcon_fixtures" . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY match_date, kickoff_time, id")->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function fixture(\PDO $db, mixed $id): ?array
    {
        $fid = Attribution::fixtureId($db, $id);
        if (!$fid) return null;
        $s = $db->prepare("SELECT * FROM afcon_fixtures WHERE id = ?");
        $s->execute([$fid]);
        return $s->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function fixtureLabel(array $f): string
    {
        $teams = trim($f['home_team']) !== '' || trim($f['away_team']) !== ''
            ? trim(($f['home_team'] ?: 'TBC') . ' v ' . ($f['away_team'] ?: 'TBC'))
            : 'Match';
        $parts = [date('D j M Y', strtotime($f['match_date'])), $teams];
        if (trim((string)$f['stage']) !== '') $parts[] = $f['stage'];
        $parts[] = $f['city'];
        return implode(' · ', $parts);
    }

    /** Up to three linked, active packages, in the admin's order. */
    public static function packages(\PDO $db): array
    {
        $ids = self::ids(self::setting($db, 'afcon_package_ids'), 3);
        if (!$ids) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = $db->prepare("SELECT id, slug, name, duration_days, short_description, hero_image, price_1pax, accommodation_level FROM packages WHERE is_active = 1 AND id IN ($in)");
        $s->execute($ids);
        $by = [];
        foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $p) $by[(int)$p['id']] = $p;
        return array_values(array_filter(array_map(fn($i) => $by[$i] ?? null, $ids)));
    }

    /** The chosen add-on activities that are active. */
    public static function activities(\PDO $db, bool $activeOnly = true): array
    {
        $ids = self::ids(self::setting($db, 'afcon_activity_ids'), 20);
        if (!$ids) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = $db->prepare("SELECT id, activity_key, name, description, price, price_unit, location, is_active FROM activities WHERE id IN ($in)" . ($activeOnly ? " AND is_active = 1" : ""));
        $s->execute($ids);
        $by = [];
        foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $a) $by[(int)$a['id']] = $a;
        return array_values(array_filter(array_map(fn($i) => $by[$i] ?? null, $ids)));
    }

    /** "$120 per person", or "Price on request" when no price is set. */
    public static function priceLabel(array $a): string
    {
        $p = (float)($a['price'] ?? 0);
        if ($p <= 0) return 'Price on request';
        $unit = self::PRICE_UNITS[$a['price_unit'] ?? ''] ?? 'per person';
        return '$' . number_format($p, $p == floor($p) ? 0 : 2) . ' ' . $unit;
    }

    /** [['city'=>..,'country'=>..], ...] from "City|Country" lines. */
    public static function hostCities(\PDO $db): array
    {
        $out = [];
        foreach (preg_split('/\R/', self::setting($db, 'afcon_host_cities')) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            [$city, $country] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
            if ($city !== '') $out[] = ['city' => mb_substr($city, 0, 80), 'country' => mb_substr($country, 0, 80)];
        }
        return array_slice($out, 0, 12);
    }

    /** The capacity notice, only when an admin has switched it on and written it. */
    public static function capacityNotice(\PDO $db): string
    {
        if (self::setting($db, 'afcon_capacity_notice_on') !== '1') return '';
        return trim(mb_substr(self::setting($db, 'afcon_capacity_notice'), 0, 300));
    }

    /**
     * The reel: ['type'=>'video','src'=>...] for a video file on this site,
     * ['type'=>'link','href'=>...] for an https link elsewhere (opened in a
     * new tab: the site's Content-Security-Policy does not allow embedding
     * other sites), or null.
     */
    public static function reel(\PDO $db): ?array
    {
        return self::parseReel(self::setting($db, 'afcon_reel_url'));
    }

    public static function parseReel(string $url): ?array
    {
        $url = trim($url);
        if ($url === '') return null;
        if (preg_match('#^/[A-Za-z0-9/_.\-]+\.(mp4|webm)$#', $url) && !str_contains($url, '..')) return ['type' => 'video', 'src' => $url];
        if (filter_var($url, FILTER_VALIDATE_URL) && str_starts_with(strtolower($url), 'https://') && strlen($url) <= 500) return ['type' => 'link', 'href' => $url];
        return null;
    }

    private static function ids(string $csv, int $max): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $csv)), fn($i) => $i > 0)));
        return array_slice($ids, 0, $max);
    }
}
