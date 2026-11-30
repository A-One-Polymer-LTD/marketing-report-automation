<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of SummaryService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Reporting\SummaryService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetSummaryService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to SummaryService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The strip of figures across the top of a page.
 *
 * Three rules hold here, and each exists because a summary that breaks
 * one of them is worse than no summary at all:
 *
 * 1. It is built from the SAME filter clause as the list beneath it.
 *    CementSheetActivityService::filters() and CementSheetAssetService::filters() are called
 *    directly rather than re-implemented, so a region filter narrows the
 *    bars and the rows together, and unit and role scoping cannot be
 *    forgotten here either.
 *
 * 2. Every bar and every card carries the filter that reproduces it. A
 *    number you cannot get back to the rows behind is a number nobody
 *    can check.
 *
 * 3. Nothing is asserted that the data does not support. The insights
 *    are counted, not guessed, and each names the figure it rests on.
 *    "Budget and actual hold the same figure on 455 of 463 rows" is
 *    useful; "spend is on target" would be a claim about a register
 *    that has the budget number copied into both columns.
 */
final class CementSheetSummaryService
{
    /** How many bars a breakdown shows before the rest become "Other". */
    private const BARS = 8;

    /* ============================================================
       ACTIVITIES
    ============================================================ */

    public static function activities(array $f): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        $pdo = Database::pdo();

        $t = self::row($pdo,
            "SELECT
               COUNT(*)                                                AS records,
               COALESCE(SUM(a.planned_cost), 0)                        AS planned_cost,
               COALESCE(SUM(a.actual_cost), 0)                         AS actual_cost,
               COALESCE(SUM(a.actual_quantity), 0)                     AS quantity,
               SUM(a.status IN ('COMPLETED','INSTALLED','PUBLISHED'))  AS completed,
               SUM(a.executed_date IS NOT NULL)                        AS executed,
               SUM(a.is_late = 1)                                      AS late,
               SUM(a.executed_date IS NULL
                   AND a.status IN ('PLANNED','INITIATED','IN_PROGRESS','IN_DESIGN','SCHEDULED')
                   AND a.deadline IS NOT NULL
                   AND a.deadline < CURDATE())                         AS overdue,
               SUM(a.division_id IS NULL)                              AS no_region,
               SUM(a.title IS NULL OR a.title = '')                    AS no_title,
               SUM(a.planned_cost IS NOT NULL AND a.actual_cost IS NOT NULL
                   AND a.planned_cost = a.actual_cost)                 AS cost_identical,
               SUM(a.planned_cost IS NOT NULL
                   AND a.actual_cost IS NOT NULL)                      AS cost_comparable,
               SUM(a.status IN ('COMPLETED','INSTALLED','PUBLISHED')
                   AND a.actual_cost IS NULL)                          AS done_no_cost
             FROM activities a WHERE {$where}", $params);

        $records = (int)$t['records'];

        return [
            'entity'   => 'activity',
            'noun'     => 'activities',

            /* The bars can be read three ways. Counting records answers
               "how much work"; spend answers "how much money"; quantity
               answers "how much reach". They are different questions and
               the same breakdown answers all three. */
            'measures' => [
                ['key' => 'count', 'label' => 'Records',      'format' => 'count'],
                ['key' => 'value', 'label' => 'Actual spend', 'format' => 'money'],
                ['key' => 'qty',   'label' => 'Quantity',     'format' => 'count'],
            ],

            'cards'    => self::calm([
                self::card('Records', $records, 'count', 'neutral', '', []),

                self::card('Completed', (int)$t['completed'], 'count',
                    self::tone(self::pct((int)$t['completed'], $records), 75, 50),
                    self::share((int)$t['completed'], $records),
                    ['status' => 'COMPLETED']),

                self::card('Overdue now', (int)$t['overdue'], 'count',
                    (int)$t['overdue'] === 0 ? 'good' : ((int)$t['overdue'] > 20 ? 'bad' : 'warn'),
                    (int)$t['overdue'] === 0
                        ? 'nothing past its deadline'
                        : 'past deadline, nothing executed',
                    ['overdue' => 1]),

                self::card('Ran late', (int)$t['late'], 'count',
                    self::tone(100 - self::pct((int)$t['late'], (int)$t['executed']), 90, 75),
                    self::share((int)$t['late'], (int)$t['executed'], 'executed'),
                    ['late' => 1]),

                self::card('Planned spend', (float)$t['planned_cost'], 'money', 'neutral', '', []),

                self::card('Actual spend', (float)$t['actual_cost'], 'money', 'neutral',
                    self::variance((float)$t['planned_cost'], (float)$t['actual_cost']), []),
            ], $records),

            'groups'   => [
                self::group($pdo, 'By region', 'division_id',
                    "SELECT COALESCE(d.name,'No region') AS label, d.id AS filter_value,
                            COUNT(*) AS count,
                            COALESCE(SUM(a.actual_cost),0) AS value,
                            COALESCE(SUM(a.actual_quantity),0) AS qty
                     FROM activities a LEFT JOIN divisions d ON d.id = a.division_id
                     WHERE {$where} GROUP BY label, d.id", $params),

                self::group($pdo, 'By activity head', 'activity_type_id',
                    "SELECT COALESCE(t.name,'Unknown') AS label, t.id AS filter_value,
                            COUNT(*) AS count,
                            COALESCE(SUM(a.actual_cost),0) AS value,
                            COALESCE(SUM(a.actual_quantity),0) AS qty
                     FROM activities a LEFT JOIN activity_types t ON t.id = a.activity_type_id
                     WHERE {$where} GROUP BY label, t.id", $params),

                self::group($pdo, 'By status', 'status',
                    "SELECT a.status AS label, a.status AS filter_value,
                            COUNT(*) AS count,
                            COALESCE(SUM(a.actual_cost),0) AS value,
                            COALESCE(SUM(a.actual_quantity),0) AS qty
                     FROM activities a WHERE {$where} GROUP BY label", $params),

                self::group($pdo, 'By month', null,
                    "SELECT DATE_FORMAT(a.planned_date,'%b %Y') AS label,
                            NULL AS filter_value,
                            COUNT(*) AS count,
                            COALESCE(SUM(a.actual_cost),0) AS value,
                            COALESCE(SUM(a.actual_quantity),0) AS qty,
                            MIN(a.planned_date) AS sort_key
                     FROM activities a WHERE {$where} GROUP BY label", $params, true),
            ],

            'insights' => self::activityInsights($t, $records),
        ];
    }

    /**
     * What stands out, counted rather than guessed.
     *
     * Each names the figure behind it, because an observation a person
     * cannot verify is one they are being asked to take on trust.
     */
    private static function activityInsights(array $t, int $records): array
    {
        if ($records === 0) {
            return [];
        }

        $out = [];

        /* The one that matters most on this register: variance cannot
           mean anything while both columns hold the same number. */
        $comparable = (int)$t['cost_comparable'];
        $identical  = (int)$t['cost_identical'];

        if ($comparable > 0 && self::pct($identical, $comparable) >= 60) {
            $out[] = self::insight('bad',
                'Spend variance is not measurable here',
                sprintf(
                    'Budget and actual hold the same figure on %s of the %s rows that have '
                    . 'both. Any variance shown is near zero because of how the trackers are '
                    . 'filled in, not because spending matched the plan.',
                    number_format($identical), number_format($comparable)
                ), []);
        }

        if ((int)$t['no_region'] > 0) {
            $out[] = self::insight(
                self::pct((int)$t['no_region'], $records) >= 10 ? 'warn' : 'info',
                number_format((int)$t['no_region']) . ' records carry no region',
                'They count in the totals above but drop out of every region breakdown, '
                . 'so a regional report will not reconcile with the headline.', []);
        }

        if ((int)$t['done_no_cost'] > 0) {
            $out[] = self::insight('warn',
                number_format((int)$t['done_no_cost'])
                . ' completed records have no actual cost',
                'Spend on finished work is understated by whatever those rows should carry.',
                ['status' => 'COMPLETED']);
        }

        if ((int)$t['overdue'] > 0) {
            $out[] = self::insight((int)$t['overdue'] > 20 ? 'bad' : 'warn',
                number_format((int)$t['overdue']) . ' are overdue right now',
                'Past deadline with no execution date recorded.', ['overdue' => 1]);
        }

        if ((int)$t['no_title'] > 0 && self::pct((int)$t['no_title'], $records) >= 25) {
            $out[] = self::insight('info',
                self::pct((int)$t['no_title'], $records) . '% of records have no title',
                'The register falls back to the location or the head, so these rows are '
                . 'hard to find by typing what they are.', []);
        }

        return $out;
    }

    /* ============================================================
       ASSETS
    ============================================================ */

    public static function assets(array $f): array
    {
        [$where, $params] = CementSheetAssetService::filters($f);

        $pdo = Database::pdo();

        $t = self::row($pdo,
            "SELECT
               COUNT(*)                                      AS records,
               COALESCE(SUM(s.total_cost),0)                 AS total_cost,
               COALESCE(SUM(s.size_sqft),0)                  AS sqft,
               SUM(s.status = 'LIVE')                        AS live,
               SUM(s.expiry_date IS NOT NULL
                   AND s.expiry_date < CURDATE())            AS expired,
               SUM(s.expiry_date IS NOT NULL
                   AND s.expiry_date >= CURDATE()
                   AND s.expiry_date <= CURDATE() + INTERVAL 90 DAY) AS due_90,
               SUM(s.expiry_date IS NULL)                    AS no_expiry,
               SUM(s.expiry_is_derived = 1)                  AS derived,
               SUM(s.size_sqft IS NULL OR s.size_sqft = 0)   AS no_size
             FROM assets s WHERE {$where}", $params);

        $records = (int)$t['records'];

        return [
            'entity'   => 'asset',
            'noun'     => 'assets',
            'measures' => [
                ['key' => 'count', 'label' => 'Assets',      'format' => 'count'],
                ['key' => 'value', 'label' => 'Total cost',  'format' => 'money'],
                ['key' => 'qty',   'label' => 'Square feet', 'format' => 'count'],
            ],

            'cards'    => self::calm([
                self::card('Assets', $records, 'count', 'neutral', '', []),

                /* "Completed" is what the page calls a sign that is up (LIVE). */
                self::card('Completed', (int)$t['live'], 'count',
                    self::tone(self::pct((int)$t['live'], $records), 80, 50),
                    self::share((int)$t['live'], $records), ['status' => 'LIVE']),

                self::card('Expired', (int)$t['expired'], 'count',
                    (int)$t['expired'] === 0 ? 'good' : 'bad',
                    (int)$t['expired'] === 0
                        ? 'none past expiry'
                        : 'past expiry, still on the books',
                    ['status' => 'EXPIRED']),

                self::card('Due in 90 days', (int)$t['due_90'], 'count',
                    (int)$t['due_90'] > 0 ? 'warn' : 'good',
                    'inside the renewal window', ['expiring_days' => 90]),

                self::card('Total cost', (float)$t['total_cost'], 'money', 'neutral', '', []),

                self::card('Estimated expiry', (int)$t['derived'], 'count',
                    self::pct((int)$t['derived'], $records) >= 25 ? 'warn' : 'info',
                    self::share((int)$t['derived'], $records, 'derived, not recorded'),
                    ['derived_only' => 1]),
            ], $records),

            'groups'   => [
                self::group($pdo, 'By region', 'division_id',
                    "SELECT COALESCE(d.name,'No region') AS label, d.id AS filter_value,
                            COUNT(*) AS count, COALESCE(SUM(s.total_cost),0) AS value,
                            COALESCE(SUM(s.size_sqft),0) AS qty
                     FROM assets s LEFT JOIN divisions d ON d.id = s.division_id
                     WHERE {$where} GROUP BY label, d.id", $params),

                self::group($pdo, 'By asset type', 'asset_type_id',
                    "SELECT COALESCE(t.name,'Unknown') AS label, t.id AS filter_value,
                            COUNT(*) AS count, COALESCE(SUM(s.total_cost),0) AS value,
                            COALESCE(SUM(s.size_sqft),0) AS qty
                     FROM assets s LEFT JOIN asset_types t ON t.id = s.asset_type_id
                     WHERE {$where} GROUP BY label, t.id", $params),

                self::group($pdo, 'By renewal window', null,
                    "SELECT CASE
                              WHEN s.expiry_date IS NULL THEN 'No expiry recorded'
                              WHEN s.expiry_date < CURDATE() THEN 'Expired'
                              WHEN s.expiry_date <= CURDATE() + INTERVAL 30 DAY THEN 'Within 30 days'
                              WHEN s.expiry_date <= CURDATE() + INTERVAL 90 DAY THEN 'Within 90 days'
                              WHEN s.expiry_date <= CURDATE() + INTERVAL 180 DAY THEN 'Within 180 days'
                              ELSE 'Beyond 180 days' END AS label,
                            NULL AS filter_value,
                            COUNT(*) AS count, COALESCE(SUM(s.total_cost),0) AS value,
                            COALESCE(SUM(s.size_sqft),0) AS qty
                     FROM assets s WHERE {$where} GROUP BY label", $params),

                self::group($pdo, 'By status', 'status',
                    "SELECT CASE s.status WHEN 'REQUESTED' THEN 'Planned' WHEN 'LIVE' THEN 'Completed'
                                          WHEN 'IN_FABRICATION' THEN 'In fabrication' WHEN 'APPROVED' THEN 'Approved'
                                          WHEN 'RENEWED' THEN 'Renewed' WHEN 'EXPIRED' THEN 'Expired'
                                          WHEN 'REMOVED' THEN 'Removed' WHEN 'DAMAGED' THEN 'Damaged'
                                          ELSE s.status END AS label, s.status AS filter_value,
                            COUNT(*) AS count, COALESCE(SUM(s.total_cost),0) AS value,
                            COALESCE(SUM(s.size_sqft),0) AS qty
                     FROM assets s WHERE {$where} GROUP BY label, s.status", $params),
            ],

            'insights' => self::assetInsights($t, $records),
        ];
    }

    private static function assetInsights(array $t, int $records): array
    {
        if ($records === 0) {
            return [];
        }

        $out = [];

        if ((int)$t['expired'] > 0) {
            $out[] = self::insight('bad',
                number_format((int)$t['expired']) . ' assets are past their expiry date',
                'Still carried as current. Either they were renewed and nobody recorded it, '
                . 'or they should come off the estate.', ['status' => 'EXPIRED']);
        }

        if ((int)$t['no_expiry'] > 0) {
            $out[] = self::insight(
                self::pct((int)$t['no_expiry'], $records) >= 40 ? 'warn' : 'info',
                number_format((int)$t['no_expiry']) . ' have no expiry date at all',
                'They can never appear in a renewal window, so the renewal report is blind '
                . 'to them however close they are to lapsing.', []);
        }

        if ((int)$t['derived'] > 0 && self::pct((int)$t['derived'], $records) >= 25) {
            $out[] = self::insight('warn',
                self::pct((int)$t['derived'], $records) . '% of expiry dates are estimated',
                'Calculated from the type default rather than read off a contract, so those '
                . 'renewal dates are approximate.', ['derived_only' => 1]);
        }

        if ((int)$t['no_size'] > 0) {
            $out[] = self::insight('info',
                number_format((int)$t['no_size']) . ' have no size recorded',
                'Cost per square foot cannot be computed for those, so any comparison of '
                . 'value for money silently leaves them out.', []);
        }

        return $out;
    }

    /* ============================================================
       SHAPING
    ============================================================ */

    /**
     * An empty view is not a bad one.
     *
     * With no records at all every ratio is zero, which painted "Live"
     * and "Completed" red on a register that simply had nothing in it
     * yet. Nothing has gone wrong there, so nothing is coloured as
     * though it has.
     */
    private static function calm(array $cards, int $records): array
    {
        if ($records > 0) {
            return $cards;
        }

        foreach ($cards as &$card) {
            $card['tone'] = 'neutral';
            $card['note'] = '';
        }

        unset($card);

        return $cards;
    }

    private static function row(PDO $pdo, string $sql, array $params): array
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetch() ?: [];
    }

    /**
     * One breakdown, with the filter that reproduces each bar.
     *
     * $chronological sorts by date rather than by size, because a month
     * breakdown ordered by volume is unreadable.
     */
    private static function group(
        PDO $pdo,
        string $label,
        ?string $filterKey,
        string $sql,
        array $params,
        bool $chronological = false
    ): array {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $rows = array_map(static fn(array $r): array => [
            'label'        => (string)$r['label'],
            'count'        => (int)$r['count'],
            'value'        => (float)$r['value'],
            'qty'          => (float)($r['qty'] ?? 0),
            'filter_value' => $r['filter_value'] ?? null,
            'sort_key'     => $r['sort_key'] ?? null,
        ], $stmt->fetchAll());

        if ($chronological) {
            usort($rows, static fn(array $a, array $b): int
                => strcmp((string)$a['sort_key'], (string)$b['sort_key']));

            $rows = array_slice($rows, -12);
        } else {
            usort($rows, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);

            if (count($rows) > self::BARS) {
                $tail = array_slice($rows, self::BARS);
                $rows = array_slice($rows, 0, self::BARS);

                $rows[] = [
                    'label'        => 'Everything else (' . count($tail) . ')',
                    'count'        => array_sum(array_column($tail, 'count')),
                    'value'        => array_sum(array_column($tail, 'value')),
                    'qty'          => array_sum(array_column($tail, 'qty')),
                    'filter_value' => null,
                    'sort_key'     => null,
                ];
            }
        }

        $totals = [
            'count' => array_sum(array_column($rows, 'count')),
            'value' => array_sum(array_column($rows, 'value')),
            'qty'   => array_sum(array_column($rows, 'qty')),
        ];

        foreach ($rows as &$r) {
            unset($r['sort_key']);

            $r['share'] = $totals['count'] > 0
                ? round($r['count'] / $totals['count'] * 100, 1)
                : 0.0;
        }

        unset($r);

        return [
            'label'         => $label,
            'filter_key'    => $filterKey,
            'chronological' => $chronological,
            'totals'        => $totals,
            'items'         => array_values($rows),
        ];
    }

    /**
     * A headline figure.
     *
     * `filter` is what the list must be narrowed by to show the rows
     * behind it. An empty one means the card is a plain total with
     * nothing to drill into.
     */
    private static function card(
        string $label,
        float|int $value,
        string $format,
        string $tone,
        string $note,
        array $filter
    ): array {
        return [
            'label'  => $label,
            'value'  => $value,
            'format' => $format,
            'tone'   => $tone,
            'note'   => $note,
            'filter' => $filter,
        ];
    }

    private static function insight(
        string $tone,
        string $title,
        string $detail,
        array $filter
    ): array {
        return [
            'tone'   => $tone,
            'title'  => $title,
            'detail' => $detail,
            'filter' => $filter,
        ];
    }

    private static function pct(int $part, int $whole): int
    {
        return $whole > 0 ? (int)round($part / $whole * 100) : 0;
    }

    private static function share(int $part, int $whole, string $suffix = ''): string
    {
        if ($whole <= 0) {
            return '';
        }

        return self::pct($part, $whole) . '% of ' . number_format($whole)
            . ($suffix !== '' ? ' ' . $suffix : '');
    }

    /** Higher is better: good above $good, warn above $fair, else bad. */
    private static function tone(int $value, int $good, int $fair): string
    {
        if ($value >= $good) {
            return 'good';
        }

        return $value >= $fair ? 'warn' : 'bad';
    }

    /**
     * Spend against plan, named honestly.
     *
     * Most rows in this register carry the same figure in both columns,
     * which makes a variance of exactly zero the usual answer. Saying
     * "on plan" there would be a claim the data does not support, so it
     * says what it actually sees and points at the note that explains it.
     */
    private static function variance(float $planned, float $actual): string
    {
        if ($planned <= 0) {
            return 'no plan recorded';
        }

        $delta = $actual - $planned;

        if (abs($delta) < 0.005) {
            return 'identical to plan — see the note below';
        }

        return ($delta > 0 ? 'over plan by ' : 'under plan by ')
            . number_format(abs($delta) / $planned * 100, 1) . '%';
    }
}