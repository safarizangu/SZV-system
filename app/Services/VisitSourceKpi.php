<?php
namespace App\Services;

/**
 * Visit-source KPIs for every UTM-tagged link (docs/social-links.md).
 *
 * Only bookings / requests created after the attribution release
 * (attribution_tracked = 1) are counted: older rows have no source and
 * would otherwise inflate "direct". A figure with too little data behind
 * it is returned as null and shown as "Not enough data", never as 0.
 */
class VisitSourceKpi
{
    /** Smallest denominator for a rate, and smallest sample for a median. */
    public const MIN_RATE_BASE = 10;
    public const MIN_MEDIAN_N  = 5;

    public static function report(\PDO $db, string $from, string $to): array
    {
        $from = self::date($from) ?? date('Y-m-d', strtotime('-29 days'));
        $to   = self::date($to) ?? date('Y-m-d');
        if ($from > $to) [$from, $to] = [$to, $from];
        $range = [$from . ' 00:00:00', $to . ' 23:59:59'];

        $rows = [];
        $key = fn($s, $m, $c) => $s . "\x1f" . $m . "\x1f" . $c;
        $blank = fn($s, $m, $c) => ['source' => $s, 'medium' => $m, 'campaign' => $c, 'visits' => 0,
                                    'bookings' => 0, 'quote_requests' => 0, 'custom_requests' => 0, 'requests' => 0,
                                    'quotes_sent' => 0, 'deposits_paid' => 0];

        $vs = $db->prepare("SELECT COALESCE(utm_source,'(direct)') src, COALESCE(utm_medium,'') med, COALESCE(utm_campaign,'') camp, COUNT(*) n
                              FROM attribution_visits WHERE created_at BETWEEN ? AND ? GROUP BY src, med, camp");
        $vs->execute($range);
        foreach ($vs->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $k = $key($r['src'], $r['med'], $r['camp']);
            $rows[$k] ??= $blank($r['src'], $r['med'], $r['camp']);
            $rows[$k]['visits'] += (int)$r['n'];
        }

        $req = $db->prepare("
            SELECT src, med, camp, kind, COUNT(*) n, SUM(sent) sent, SUM(paid) paid FROM (
                SELECT COALESCE(x.utm_source,'(direct)') src, COALESCE(x.utm_medium,'') med, COALESCE(x.utm_campaign,'') camp,
                       'bookings' kind,
                       (q.last_sent_version IS NOT NULL) sent, (x.payment_status IN ('deposit_paid','fully_paid')) paid
                  FROM bookings x LEFT JOIN quotations q ON q.id = x.quotation_id
                 WHERE x.attribution_tracked = 1 AND x.created_at BETWEEN ? AND ?
                UNION ALL
                SELECT COALESCE(x.utm_source,'(direct)'), COALESCE(x.utm_medium,''), COALESCE(x.utm_campaign,''),
                       IF(x.request_type = 'package_quote', 'quote_requests', 'custom_requests'),
                       EXISTS (SELECT 1 FROM quotations q WHERE q.custom_request_id = x.id AND q.last_sent_version IS NOT NULL),
                       EXISTS (SELECT 1 FROM quotations q JOIN bookings b ON b.id = q.booking_id
                                WHERE q.custom_request_id = x.id AND b.payment_status IN ('deposit_paid','fully_paid'))
                  FROM custom_safari_requests x
                 WHERE x.attribution_tracked = 1 AND x.created_at BETWEEN ? AND ?
            ) t GROUP BY src, med, camp, kind");
        $req->execute(array_merge($range, $range));
        foreach ($req->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $k = $key($r['src'], $r['med'], $r['camp']);
            $rows[$k] ??= $blank($r['src'], $r['med'], $r['camp']);
            $rows[$k][$r['kind']]      += (int)$r['n'];
            $rows[$k]['requests']      += (int)$r['n'];
            $rows[$k]['quotes_sent']   += (int)$r['sent'];
            $rows[$k]['deposits_paid'] += (int)$r['paid'];
        }
        uasort($rows, fn($a, $b) => [$b['requests'], $b['visits']] <=> [$a['requests'], $a['visits']]);

        $sum = fn($f) => array_sum(array_column($rows, $f));
        $totals = [];
        foreach (['visits', 'bookings', 'quote_requests', 'custom_requests', 'requests', 'quotes_sent', 'deposits_paid'] as $f) $totals[$f] = $sum($f);
        foreach ($rows as &$r) $r['request_rate'] = self::rate($r['requests'], $r['visits']);
        unset($r);

        $fr = $db->prepare("
            SELECT TIMESTAMPDIFF(MINUTE, x.created_at, x.first_response_at) m FROM bookings x
             WHERE x.attribution_tracked = 1 AND x.first_response_at IS NOT NULL AND x.created_at BETWEEN ? AND ?
            UNION ALL
            SELECT TIMESTAMPDIFF(MINUTE, x.created_at, x.first_response_at) FROM custom_safari_requests x
             WHERE x.attribution_tracked = 1 AND x.first_response_at IS NOT NULL AND x.created_at BETWEEN ? AND ?");
        $fr->execute(array_merge($range, $range));
        $mins = array_map('intval', $fr->fetchAll(\PDO::FETCH_COLUMN));

        $legacy = (int)$db->query("SELECT (SELECT COUNT(*) FROM bookings WHERE attribution_tracked = 0) + (SELECT COUNT(*) FROM custom_safari_requests WHERE attribution_tracked = 0)")->fetchColumn();

        return [
            'from' => $from, 'to' => $to,
            'rows' => array_values($rows),
            'totals' => $totals + [
                'request_rate'  => self::rate($totals['requests'], $totals['visits']),
                'quote_rate'    => self::rate($totals['quotes_sent'], $totals['requests']),
                'deposit_rate'  => self::rate($totals['deposits_paid'], $totals['quotes_sent']),
                'median_response_hours' => count($mins) >= self::MIN_MEDIAN_N ? round(self::median($mins) / 60, 1) : null,
            ],
            'legacy_excluded' => $legacy,
            'has_data' => $totals['visits'] + $totals['requests'] > 0,
        ];
    }

    /** Percentage, or null when the base is too small to mean anything. */
    public static function rate(int $num, int $den): ?float
    {
        return $den >= self::MIN_RATE_BASE ? round(100 * $num / $den, 1) : null;
    }

    public static function median(array $v): float
    {
        sort($v);
        $n = count($v);
        if (!$n) return 0.0;
        return $n % 2 ? (float)$v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }

    /** CSV cell safe from spreadsheet formula injection. */
    public static function csvCell(mixed $v): string
    {
        $s = $v === null ? 'Not enough data' : (string)$v;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) $s = "'" . $s;
        return $s;
    }

    private static function date(string $d): ?string
    {
        $o = \DateTime::createFromFormat('!Y-m-d', $d);
        return $o && $o->format('Y-m-d') === $d ? $d : null;
    }
}
