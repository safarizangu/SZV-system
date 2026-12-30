<?php
namespace App\Services;

/**
 * Where a visit came from (UTM parameters, referrer host, landing page),
 * kept in the visitor's session so it survives redirects and later pages,
 * and stamped onto the booking or custom request the visit produces.
 *
 * - Values are validated: letters, digits, space . _ - + only, 100 chars,
 *   lower-cased. Anything else is dropped, never stored.
 * - A new set of UTM parameters replaces the old one (last campaign
 *   touch wins); a visit without UTM keeps what the session already has.
 * - attribution_visits gets one 'landing' row per session and one
 *   'afcon_view' row per session that opens the AFCON page. No IP or user
 *   agent is stored. Bots and signed-in admins are not counted.
 * - Only bookings / requests created after this release carry
 *   attribution_tracked = 1; the KPI page counts only those.
 */
class Attribution
{
    public const KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];
    private const SESSION = '_szv_attr';
    private const TABLES  = ['bookings', 'custom_safari_requests'];

    public static function clean(mixed $v): ?string
    {
        if (!is_string($v)) return null;
        $v = strtolower(trim($v));
        if ($v === '' || strlen($v) > 100 || !preg_match('/^[a-z0-9 ._+\-]+$/', $v)) return null;
        return $v;
    }

    /** Path of this request, without query string, validated; '' if odd. */
    public static function cleanPath(?string $uri): string
    {
        $p = (string)parse_url((string)$uri, PHP_URL_PATH);
        if (defined('BASE_PATH') && BASE_PATH !== '' && str_starts_with($p, BASE_PATH)) $p = substr($p, strlen(BASE_PATH));
        $p = $p === '' ? '/' : $p;
        return (strlen($p) <= 190 && preg_match('#^/[A-Za-z0-9/_.\-]*$#', $p)) ? $p : '';
    }

    public static function cleanHost(?string $url): ?string
    {
        $h = strtolower((string)parse_url((string)$url, PHP_URL_HOST));
        if ($h === '' || strlen($h) > 190 || !preg_match('/^[a-z0-9.\-]+$/', $h)) return null;
        $own = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $own = preg_replace('/:\d+$/', '', $own);
        return ($own !== '' && ($h === $own || $h === 'www.' . $own || 'www.' . $h === $own)) ? null : $h;
    }

    public static function isBot(): bool
    {
        $ua = strtolower((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        return $ua === '' || (bool)preg_match('/bot|crawl|spider|slurp|facebookexternalhit|preview|curl|wget|python|headless/', $ua);
    }

    /**
     * Called once per public page request, after the session starts and
     * before any output. Safe to call on any request: it only acts on GET
     * requests for public pages.
     */
    public static function capture(?\PDO $db = null): void
    {
        if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) return;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
        $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        if (!str_contains($script, '/public/')) return;

        $utm = [];
        foreach (self::KEYS as $k) if (($c = self::clean($_GET[$k] ?? null)) !== null) $utm[$k] = $c;
        $path = self::cleanPath($_SERVER['REQUEST_URI'] ?? '/');
        $isAfcon = str_contains($path, 'afcon-2027');

        $prev = $_SESSION[self::SESSION] ?? null;
        $prevUtm = $prev ? array_filter(array_intersect_key($prev, array_flip(self::KEYS)), fn($v) => $v !== null) : [];
        $cur = $prev;
        if (!$prev || ($utm && $prevUtm != $utm)) {
            $cur = array_merge(array_fill_keys(self::KEYS, null), $utm, [
                'landing_page'   => $path,
                'referrer_host'  => self::cleanHost($_SERVER['HTTP_REFERER'] ?? null),
                'afcon'          => !empty($prev['afcon']) || $isAfcon,
                'logged_landing' => false,
                'logged_afcon'   => !empty($prev['logged_afcon']),
            ]);
        }
        if ($isAfcon) $cur['afcon'] = true;
        $_SESSION[self::SESSION] = $cur;

        if (self::isBot() || !empty($_SESSION['admin_authenticated'])) return;
        $log = [];
        if (empty($cur['logged_landing'])) $log[] = ['landing', (string)$cur['landing_page']];
        if ($isAfcon && empty($cur['logged_afcon'])) $log[] = ['afcon_view', $path];
        if (!$log) return;
        // A script that never keeps its cookie starts a new session on every
        // request: cap the rows one IP address can add.
        if (!\App\Middleware\RateLimiter::check('attribution_visit', 60, 3600)) return;
        try {
            $db ??= \App\Models\Database::getInstance();
            $ins = $db->prepare("INSERT INTO attribution_visits (kind, page, utm_source, utm_medium, utm_campaign, utm_content, utm_term, referrer_host)
                                 VALUES (?,?,?,?,?,?,?,?)");
            foreach ($log as [$kind, $page]) {
                $ins->execute([$kind, $page ?: '/', $cur['utm_source'], $cur['utm_medium'], $cur['utm_campaign'], $cur['utm_content'], $cur['utm_term'], $cur['referrer_host']]);
                $_SESSION[self::SESSION][$kind === 'landing' ? 'logged_landing' : 'logged_afcon'] = true;
            }
        } catch (\Throwable $e) {
            error_log('[SZV Attribution] ' . $e->getMessage());   // never break a page for tracking
        }
    }

    /** What this session knows, for storing on a new record. */
    public static function current(): array
    {
        $c = $_SESSION[self::SESSION] ?? [];
        $out = [];
        foreach (self::KEYS as $k) $out[$k] = self::clean($c[$k] ?? null);
        $out['landing_page']  = isset($c['landing_page']) ? (self::cleanPath($c['landing_page']) ?: null) : null;
        $out['referrer_host'] = isset($c['referrer_host']) && preg_match('/^[a-z0-9.\-]{1,190}$/', (string)$c['referrer_host']) ? $c['referrer_host'] : null;
        $out['afcon_interest'] = !empty($c['afcon']) ? 1 : 0;
        return $out;
    }

    /**
     * Stamp a just-created booking / custom request with this session's
     * source and (optionally) a validated AFCON fixture id.
     */
    public static function stamp(\PDO $db, string $table, int $id, ?int $fixtureId = null): void
    {
        if (!in_array($table, self::TABLES, true) || $id <= 0) return;
        $a = self::current();
        if ($fixtureId) $a['afcon_interest'] = 1;
        try {
            $db->prepare("UPDATE `$table` SET utm_source = ?, utm_medium = ?, utm_campaign = ?, utm_content = ?, utm_term = ?,
                                 landing_page = ?, referrer_host = ?, afcon_interest = ?, afcon_fixture_id = ?, attribution_tracked = 1
                           WHERE id = ?")
               ->execute([$a['utm_source'], $a['utm_medium'], $a['utm_campaign'], $a['utm_content'], $a['utm_term'],
                          $a['landing_page'], $a['referrer_host'], $a['afcon_interest'], $fixtureId ?: null, $id]);
        } catch (\Throwable $e) {
            error_log('[SZV Attribution stamp] ' . $e->getMessage());
        }
    }

    /** An active fixture id from user input, or null. */
    public static function fixtureId(\PDO $db, mixed $raw): ?int
    {
        $id = is_int($raw) ? $raw : ((is_string($raw) && preg_match('/^\d{1,9}$/', $raw)) ? (int)$raw : 0);
        if ($id <= 0) return null;
        try {
            $s = $db->prepare("SELECT id FROM afcon_fixtures WHERE id = ? AND is_active = 1");
            $s->execute([$id]);
            return $s->fetchColumn() ? $id : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
