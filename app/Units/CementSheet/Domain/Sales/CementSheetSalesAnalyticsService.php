<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of SalesAnalyticsService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Sales\SalesAnalyticsService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetSalesAnalyticsService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to SalesAnalyticsService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The Sales Data page, read from the sales feed's monthly summaries.
 *
 * Nothing here touches sales_order_lines: every figure comes from
 * sales_month_base or sales_month_dealer, which hold a few thousand rows
 * a year, so each breakdown is one indexed query and the page stays well
 * inside two seconds however many orders the feed has delivered.
 *
 * Every breakdown answers the same four questions in one pass, because
 * those are the comparisons the business asks for:
 *
 *   cur    the selected months
 *   ly     the same months last year            (seasonality)
 *   last3  the three months ending at the end month
 *   prev3  the three months before those        (momentum)
 */
final class CementSheetSalesAnalyticsService
{
    /** Does this unit have feed data at all? */
    public static function available(): bool
    {
        $stmt = Database::pdo()->prepare('SELECT 1 FROM sales_month_base WHERE sbu_id = ? LIMIT 1');

        try {
            $stmt->execute([Sbu::id()]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;   // 007/008 not run yet
        }
    }

    /** First and last month that hold data. */
    public static function span(): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT MIN(month_start) AS first_month, MAX(month_start) AS last_month,
                    MAX(refreshed_at) AS refreshed_at
             FROM sales_month_base WHERE sbu_id = ?'
        );
        $stmt->execute([Sbu::id()]);

        return $stmt->fetch() ?: [];
    }

    /* ============================================================
       PERIOD
    ============================================================ */

    private static function month(?string $ym, string $fallback): DateTimeImmutable
    {
        if ($ym !== null && preg_match('/^(\d{4})-(\d{2})/', $ym, $m) && (int)$m[2] >= 1 && (int)$m[2] <= 12) {
            return new DateTimeImmutable(sprintf('%04d-%02d-01', $m[1], $m[2]));
        }

        return new DateTimeImmutable($fallback);
    }

    /** All the windows one request compares, as Y-m-d month starts. */
    private static function windows(array $f): array
    {
        $span = self::span();
        $last = $span['last_month'] ?? date('Y-m-01');

        $to   = self::month($f['to'] ?? null, $last);
        $from = self::month($f['from'] ?? null, $to->format('Y-01-01'));

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $months = ((int)$to->format('Y') - (int)$from->format('Y')) * 12
                + (int)$to->format('n') - (int)$from->format('n') + 1;

        if ($months > 36) {
            $from   = $to->modify('-35 months');
            $months = 36;
        }

        $d = static fn(DateTimeImmutable $x): string => $x->format('Y-m-d');

        return [
            'from'       => $d($from),
            'to'         => $d($to),
            'months'     => $months,
            'ly_from'    => $d($from->modify('-12 months')),
            'ly_to'      => $d($to->modify('-12 months')),
            'prev_from'  => $d($from->modify("-{$months} months")),
            'prev_to'    => $d($from->modify('-1 month')),
            'last3_from' => $d($to->modify('-2 months')),
            'prev3_from' => $d($to->modify('-5 months')),
            'prev3_to'   => $d($to->modify('-3 months')),
            'trend_from' => $d($to->modify('-11 months')),
            'label'      => $from == $to ? $from->format('M Y') : $from->format('M Y') . ' – ' . $to->format('M Y'),
        ];
    }

    /** SELECT list computing cur/ly/prev/last3/prev3 of one value column. */
    private static function compareCols(string $col, array $w, array &$params, string $prefix = ''): string
    {
        $pairs = [
            'cur'   => [$w['from'], $w['to']],
            'ly'    => [$w['ly_from'], $w['ly_to']],
            'prev'  => [$w['prev_from'], $w['prev_to']],
            'last3' => [$w['last3_from'], $w['to']],
            'prev3' => [$w['prev3_from'], $w['prev3_to']],
        ];

        $sql = [];
        foreach ($pairs as $name => [$a, $b]) {
            $sql[] = "COALESCE(SUM(CASE WHEN m.month_start BETWEEN ? AND ? THEN m.$col END), 0) AS {$prefix}$name";
            array_push($params, $a, $b);
        }

        return implode(",\n", $sql);
    }

    /** Earliest month any window needs, so the scan stays bounded. */
    private static function scanFrom(array $w): string
    {
        return min($w['ly_from'], $w['prev_from'], $w['prev3_from'], $w['trend_from']);
    }

    /**
     * The bases a request is limited to, or null for all of them.
     *
     * Division, DSM and ASM filters are resolved to a plain list of base
     * ids once, in PHP, and passed as a literal IN list. A correlated
     * sub-select here turned the dealer drill-down from 0.1 s into 90 s.
     */
    private static ?array $scopeCache = null;

    private static function baseScope(array $f): ?array
    {
        /*
         * The unit is part of the key.
         *
         * The scope it caches is a list of base ids belonging to one
         * unit, but the key was built from the filters alone -- so the
         * same filters asked for a second unit were answered with the
         * first one's bases. Nothing in a page switches unit halfway
         * through, so it never showed; the weekly report walks all four
         * in one process, where it would have put one company's sales
         * under another company's name.
         */
        $key = json_encode([Sbu::idOrNull(), $f['division_id'] ?? null, $f['dsm_id'] ?? null,
                            $f['asm_id'] ?? null, $f['base_id'] ?? null]);

        if (isset(self::$scopeCache[$key])) {
            return self::$scopeCache[$key];
        }

        $pdo  = Database::pdo();
        $sbu  = Sbu::id();
        $sets = [];

        if (!empty($f['base_id']) && ctype_digit((string)$f['base_id'])) {
            $sets[] = [(int)$f['base_id']];
        }

        foreach (['asm_id', 'dsm_id'] as $col) {
            if (!empty($f[$col]) && ctype_digit((string)$f[$col])) {
                $stmt = $pdo->prepare("SELECT DISTINCT base_id FROM sales_month_base WHERE sbu_id = ? AND $col = ?");
                $stmt->execute([$sbu, (int)$f[$col]]);
                $sets[] = array_map('intval', array_column($stmt->fetchAll(), 'base_id'));
            }
        }

        if (!empty($f['division_id'])) {
            if ($f['division_id'] === 'unmapped') {
                $stmt = $pdo->prepare(
                    "SELECT DISTINCT b.base_id FROM sales_month_base b
                     LEFT JOIN sales_org o ON o.sbu_id = b.sbu_id AND o.level = 'BASE' AND o.ext_id = b.base_id
                     WHERE b.sbu_id = ? AND o.division_id IS NULL"
                );
                $stmt->execute([$sbu]);
            } else {
                $stmt = $pdo->prepare(
                    "SELECT ext_id AS base_id FROM sales_org WHERE sbu_id = ? AND level = 'BASE' AND division_id = ?"
                );
                $stmt->execute([$sbu, (int)$f['division_id']]);
            }
            $sets[] = array_map('intval', array_column($stmt->fetchAll(), 'base_id'));
        }

        if (!$sets) {
            return self::$scopeCache[$key] = null;
        }

        $ids = array_shift($sets);
        foreach ($sets as $set) {
            $ids = array_values(array_intersect($ids, $set));
        }

        return self::$scopeCache[$key] = $ids;
    }

    /** Filters shared by every breakdown, for alias m (either summary table). */
    private static function filters(array $f, array &$params, string $alias = 'm'): string
    {
        $sql = '';

        if (($f['team'] ?? '') !== '') {
            $sql .= " AND $alias.team = ?";
            $params[] = (string)$f['team'];
        }

        $scope = self::baseScope($f);

        if ($scope !== null) {
            $sql .= $scope ? " AND $alias.base_id IN (" . implode(',', $scope) . ')' : ' AND 1 = 0';
        }

        return $sql;
    }

    private static function growth(float $now, float $then): ?float
    {
        return $then > 0 ? round(($now - $then) / $then * 100, 1) : null;
    }

    /** Add growth figures and share to rows holding cur/ly/prev/last3/prev3. */
    private static function decorate(array $rows, ?float $total = null): array
    {
        $total ??= array_sum(array_map(static fn($r) => (float)$r['cur'], $rows));

        foreach ($rows as &$r) {
            foreach (['cur', 'ly', 'prev', 'last3', 'prev3'] as $k) {
                $r[$k] = (float)($r[$k] ?? 0);
            }

            $r['growth_ly']   = self::growth($r['cur'], $r['ly']);
            $r['growth_prev'] = self::growth($r['cur'], $r['prev']);
            $r['growth_3v3']  = self::growth($r['last3'], $r['prev3']);
            $r['share']       = $total > 0 ? round($r['cur'] / $total * 100, 1) : null;
        }

        return $rows;
    }

    /* ============================================================
       OVERVIEW
    ============================================================ */

    public static function overview(array $f): array
    {
        $pdo = Database::pdo();
        $sbu = Sbu::id();
        $w   = self::windows($f);

        /* ---- headline ---- */
        $params = [];
        $cols   = self::compareCols('order_value', $w, $params);
        $coll   = self::compareCols('collection', $w, $params, 'coll_');
        array_push($params, $w['from'], $w['to'], $sbu, self::scanFrom($w), $w['to']);
        $where  = self::filters($f, $params);

        $stmt = $pdo->prepare(
            "SELECT $cols, $coll,
                    COALESCE(SUM(CASE WHEN m.month_start BETWEEN ? AND ? THEN m.orders END), 0) AS orders
             FROM sales_month_base m
             WHERE m.sbu_id = ? AND m.month_start BETWEEN ? AND ? $where"
        );
        $stmt->execute($params);
        $kpi = self::decorate([$stmt->fetch() ?: []])[0];
        /* Outlets that ordered in the end month, counted once each. */
        $op = [$sbu, $w['to']];
        $scope = self::baseScope($f);
        $stmt = $pdo->prepare(
            'SELECT COUNT(DISTINCT m.retailer_id) FROM sales_month_outlet m
             WHERE m.sbu_id = ? AND m.month_start = ? AND m.retailer_id > 0'
            . ($scope !== null ? ($scope ? ' AND m.base_id IN (' . implode(',', $scope) . ')' : ' AND 1 = 0') : '')
        );
        $stmt->execute($op);
        $kpi['outlets_last_month'] = (int)$stmt->fetchColumn();
        $kpi['collection']      = (float)($kpi['coll_cur'] ?? 0);
        $kpi['collection_ly']   = (float)($kpi['coll_ly'] ?? 0);
        $kpi['growth_coll_ly']  = self::growth($kpi['collection'], $kpi['collection_ly']);

        /* ---- trend: 12 months ending at "to", with last year ---- */
        $params = [$sbu, (new DateTimeImmutable($w['trend_from']))->modify('-12 months')->format('Y-m-d'), $w['to']];
        $where  = self::filters($f, $params);
        $stmt = $pdo->prepare(
            "SELECT m.month_start, SUM(m.order_value) AS value, SUM(m.collection) AS collection
             FROM sales_month_base m
             WHERE m.sbu_id = ? AND m.month_start BETWEEN ? AND ? $where
             GROUP BY m.month_start"
        );
        $stmt->execute($params);
        $byMonth = [];
        foreach ($stmt->fetchAll() as $r) {
            $byMonth[$r['month_start']] = $r;
        }

        $trend  = [];
        $cursor = new DateTimeImmutable($w['trend_from']);
        for ($i = 0; $i < 12; $i++) {
            $k  = $cursor->format('Y-m-d');
            $ly = $cursor->modify('-12 months')->format('Y-m-d');
            $trend[] = [
                'month'      => $k,
                'label'      => $cursor->format('M y'),
                'value'      => (float)($byMonth[$k]['value'] ?? 0),
                'value_ly'   => isset($byMonth[$ly]) ? (float)$byMonth[$ly]['value'] : null,
                'collection' => (float)($byMonth[$k]['collection'] ?? 0),
                'in_range'   => $k >= $w['from'] && $k <= $w['to'],
            ];
            $cursor = $cursor->modify('+1 month');
        }

        return [
            'window'    => $w,
            'span'      => self::span(),
            'kpi'       => $kpi,
            'trend'     => $trend,
            'teams'     => self::byTeam($f, $w),
            'divisions' => self::byDivision($f, $w),
            'drill'     => self::drill($f, $w),
            'teams_list'=> self::teamList(),
        ];
    }

    private static function teamList(): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT DISTINCT team FROM sales_month_base WHERE sbu_id = ? AND team <> '' ORDER BY team"
        );
        $stmt->execute([Sbu::id()]);

        return array_column($stmt->fetchAll(), 'team');
    }

    private static function byTeam(array $f, array $w): array
    {
        $params = [];
        $cols   = self::compareCols('order_value', $w, $params);
        array_push($params, Sbu::id(), self::scanFrom($w), $w['to']);
        $where  = self::filters(array_merge($f, ['team' => '']), $params);

        $stmt = Database::pdo()->prepare(
            "SELECT NULLIF(m.team, '') AS team, $cols
             FROM sales_month_base m
             WHERE m.sbu_id = ? AND m.month_start BETWEEN ? AND ? $where
             GROUP BY m.team ORDER BY cur DESC"
        );
        $stmt->execute($params);

        return self::decorate($stmt->fetchAll());
    }

    /** Sales by marketing division, through the base mapping. */
    private static function byDivision(array $f, array $w): array
    {
        $params = [];
        $cols   = self::compareCols('order_value', $w, $params);
        array_push($params, Sbu::id(), self::scanFrom($w), $w['to']);
        $where  = self::filters(array_merge($f, ['division_id' => null]), $params);

        $stmt = Database::pdo()->prepare(
            "SELECT o.division_id, d.name AS division_name, d.sort_order, $cols
             FROM sales_month_base m
             LEFT JOIN sales_org o ON o.sbu_id = m.sbu_id AND o.level = 'BASE' AND o.ext_id = m.base_id
             LEFT JOIN divisions d ON d.id = o.division_id
             WHERE m.sbu_id = ? AND m.month_start BETWEEN ? AND ? $where
             GROUP BY o.division_id, d.name, d.sort_order
             ORDER BY d.sort_order IS NULL, cur DESC"
        );
        $stmt->execute($params);

        $rows = self::decorate($stmt->fetchAll());

        foreach ($rows as &$r) {
            $r['division_name'] ??= 'Not mapped to a division';
        }

        return $rows;
    }

    /**
     * One level of the hierarchy, filtered by the level above.
     *
     * DSM → ASM → Base → Dealer. Dealers come from their own summary.
     */
    private static function drill(array $f, array $w): array
    {
        $level = in_array($f['level'] ?? '', ['dsm', 'asm', 'base', 'dealer'], true)
            ? $f['level']
            : (!empty($f['base_id']) ? 'dealer' : (!empty($f['asm_id']) ? 'base' : (!empty($f['dsm_id']) ? 'asm' : 'dsm')));

        $pdo    = Database::pdo();
        $sbu    = Sbu::id();
        $params = [];

        if ($level === 'dealer') {
            $cols = self::compareCols('order_value', $w, $params);
            array_push($params, $sbu, self::scanFrom($w), $w['to']);

            $stmt = $pdo->prepare(
                "SELECT m.dealer_id AS id, COALESCE(dl.name, CONCAT('Dealer #', m.dealer_id)) AS name,
                        dl.dealer_code AS code, $cols
                 FROM sales_month_dealer m
                 LEFT JOIN sales_dealers dl ON dl.sbu_id = m.sbu_id AND dl.dealer_id = m.dealer_id
                 WHERE m.sbu_id = ? AND m.month_start BETWEEN ? AND ? " . self::dealerFilters($f, $params) . "
                 GROUP BY m.dealer_id, dl.name, dl.dealer_code
                 HAVING cur > 0 OR ly > 0
                 ORDER BY cur DESC LIMIT 200"
            );
            $stmt->execute($params);
        } else {
            $col   = $level . '_id';
            $orgLv = strtoupper($level);
            $cols  = self::compareCols('order_value', $w, $params);
            array_push($params, $sbu, self::scanFrom($w), $w['to']);
            $where = self::filters($f, $params);

            $stmt = $pdo->prepare(
                "SELECT m.$col AS id, COALESCE(o.name, CONCAT('$orgLv #', COALESCE(m.$col, '?'))) AS name,
                        o.code, $cols
                 FROM sales_month_base m
                 LEFT JOIN sales_org o ON o.sbu_id = m.sbu_id AND o.level = '$orgLv' AND o.ext_id = m.$col
                 WHERE m.sbu_id = ? AND m.month_start BETWEEN ? AND ? $where
                 GROUP BY m.$col, o.name, o.code
                 HAVING cur > 0 OR ly > 0
                 ORDER BY cur DESC LIMIT 500"
            );
            $stmt->execute($params);
        }

        return [
            'level' => $level,
            'path'  => self::path($f),
            'rows'  => self::decorate($stmt->fetchAll()),
        ];
    }

    private static function dealerFilters(array $f, array &$params): string
    {
        return self::filters($f, $params);
    }

    /** Names for the breadcrumb. */
    private static function path(array $f): array
    {
        $out = [];
        foreach (['dsm_id' => 'DSM', 'asm_id' => 'ASM', 'base_id' => 'BASE'] as $key => $lv) {
            if (!empty($f[$key]) && ctype_digit((string)$f[$key])) {
                $stmt = Database::pdo()->prepare(
                    'SELECT name FROM sales_org WHERE sbu_id = ? AND level = ? AND ext_id = ?'
                );
                $stmt->execute([Sbu::id(), $lv, (int)$f[$key]]);
                $out[] = ['key' => $key, 'id' => (int)$f[$key],
                          'name' => $stmt->fetchColumn() ?: $lv . ' #' . $f[$key]];
            }
        }

        return $out;
    }

    /* ============================================================
       BASE → DIVISION MAPPING
    ============================================================ */

    /**
     * Every base the feed has seen, with its mapping and a suggestion.
     *
     * A sales base and a marketing territory are different lists kept by
     * different teams. The mapping is what lets regional sales sit next to
     * regional marketing spend, the map and the seminar cohorts.
     */
    public static function bases(): array
    {
        $pdo = Database::pdo();
        $sbu = Sbu::id();

        $stmt = $pdo->prepare(
            "SELECT b.base_id,
                    COALESCE(o.name, CONCAT('Base #', b.base_id)) AS name, o.code,
                    MAX(b.asm_id) AS asm_id, MAX(b.dsm_id) AS dsm_id,
                    o.territory_id, o.division_id,
                    SUM(b.order_value) AS value_12m
             FROM sales_month_base b
             LEFT JOIN sales_org o ON o.sbu_id = b.sbu_id AND o.level = 'BASE' AND o.ext_id = b.base_id
             WHERE b.sbu_id = ? AND b.month_start >= DATE_FORMAT(CURDATE() - INTERVAL 12 MONTH, '%Y-%m-01')
             GROUP BY b.base_id, o.name, o.code, o.territory_id, o.division_id
             ORDER BY o.division_id IS NOT NULL, value_12m DESC"
        );
        $stmt->execute([$sbu]);
        $rows = $stmt->fetchAll();

        $names = static function (string $level) use ($pdo, $sbu): array {
            $s = $pdo->prepare('SELECT ext_id, name FROM sales_org WHERE sbu_id = ? AND level = ?');
            $s->execute([$sbu, $level]);
            return array_column($s->fetchAll(), 'name', 'ext_id');
        };
        $asm = $names('ASM');
        $dsm = $names('DSM');

        $stmt = $pdo->prepare(
            "SELECT t.id, t.name, t.division_id FROM territories t
             WHERE t.sbu_id = ? AND t.status = 'ACTIVE'"
        );
        $stmt->execute([$sbu]);
        $byKey = [];
        foreach ($stmt->fetchAll() as $t) {
            $byKey[compare_key((string)$t['name'])] ??= $t;
        }

        foreach ($rows as &$r) {
            $r['asm_name'] = $asm[$r['asm_id']] ?? null;
            $r['dsm_name'] = $dsm[$r['dsm_id']] ?? null;
            $r['suggested_territory_id'] = null;
            $r['suggested_division_id']  = null;

            if ($r['division_id'] === null && ($t = $byKey[compare_key((string)$r['name'])] ?? null)) {
                $r['suggested_territory_id'] = (int)$t['id'];
                $r['suggested_division_id']  = $t['division_id'] !== null ? (int)$t['division_id'] : null;
            }
        }

        return $rows;
    }

    public static function mapBase(int $baseId, ?int $territoryId, ?int $divisionId): void
    {
        $pdo = Database::pdo();
        $sbu = Sbu::id();

        if ($territoryId) {
            $stmt = $pdo->prepare('SELECT division_id FROM territories WHERE id = ? AND sbu_id = ?');
            $stmt->execute([$territoryId, $sbu]);
            $found = $stmt->fetch();

            if (!$found) {
                throw new InvalidArgumentException('Territory not found.');
            }

            $divisionId ??= $found['division_id'] !== null ? (int)$found['division_id'] : null;
        }

        if ($divisionId) {
            $stmt = $pdo->prepare('SELECT 1 FROM divisions WHERE id = ? AND sbu_id = ?');
            $stmt->execute([$divisionId, $sbu]);
            if (!$stmt->fetchColumn()) {
                throw new InvalidArgumentException('Division not found.');
            }
        }

        /* The base may not have arrived as master data yet; the mapping
           still has to stick. */
        $pdo->prepare(
            "INSERT INTO sales_org (sbu_id, level, ext_id, territory_id, division_id)
             VALUES (?, 'BASE', ?, ?, ?)
             ON DUPLICATE KEY UPDATE territory_id = VALUES(territory_id), division_id = VALUES(division_id)"
        )->execute([$sbu, $baseId, $territoryId, $divisionId]);

        Audit::log('SALES_BASE_MAP', 'sales_base', $baseId,
            ['territory_id' => $territoryId, 'division_id' => $divisionId]);
    }

    /** Apply every exact-name suggestion. @return int bases mapped */
    public static function autoMap(): int
    {
        $n = 0;

        foreach (self::bases() as $b) {
            if ($b['suggested_territory_id']) {
                self::mapBase((int)$b['base_id'], $b['suggested_territory_id'], $b['suggested_division_id']);
                $n++;
            }
        }

        return $n;
    }
}