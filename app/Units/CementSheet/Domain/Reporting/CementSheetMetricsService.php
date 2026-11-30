<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of MetricsService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Reporting\MetricsService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetMetricsService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to MetricsService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The semantic layer. "Late" is defined once, here, and every screen
 * that says "late" reads it from this file.
 *
 * Note what completion is measured against: plan_targets, not a count
 * of planned rows. Retail seminars show 15 of 80 (18.75%) even though
 * only 31 retail rows exist — counting rows would give 48%, a different
 * and far less useful number.
 */
final class CementSheetMetricsService
{
    /* ============================================================
       TIME

       The register is not a single-year system. Targets are stored per
       year in plan_targets and facts carry real dates, so every report
       here takes a period rather than assuming "now".

       Bangladesh's financial year runs July to June, but a marketing
       plan may well run January to December. Rather than guess, the
       start month is configuration: FISCAL_YEAR_START_MONTH in .env,
       defaulting to January. Change it there and every year boundary in
       the system moves together.
    ============================================================ */

    /* Widest span the trend will draw month by month. Five years is
       more than any review looks at, and past it a single mistyped
       date stops being able to stretch the chart. */
    private const SPAN_CAP = 60;

    public static function fiscalStartMonth(): int
    {
        $month = Env::int('FISCAL_YEAR_START_MONTH', 1);

        return ($month >= 1 && $month <= 12) ? $month : 1;
    }

    /**
     * The calendar dates a given plan year covers.
     *
     * With a January start, year 2026 is simply 2026. With a July start,
     * year 2026 runs 2025-07-01 to 2026-06-30 — the year it ENDS in,
     * which is the convention everyone means by "FY26".
     *
     * @return array{0:string,1:string,2:string} from, to, label
     */
    public static function yearBounds(int $year): array
    {
        $start = self::fiscalStartMonth();

        if ($start === 1) {
            return ["$year-01-01", "$year-12-31", (string)$year];
        }

        $from = (new DateTimeImmutable(sprintf('%d-%02d-01', $year - 1, $start)));
        $to   = $from->add(new DateInterval('P1Y'))->sub(new DateInterval('P1D'));

        return [
            $from->format('Y-m-d'),
            $to->format('Y-m-d'),
            'FY' . substr((string)$year, 2) . ' (' . $from->format('M Y') . ' – ' . $to->format('M Y') . ')',
        ];
    }

    /** Which plan year a given date falls in. */
    public static function yearOf(string $date): int
    {
        $d     = new DateTimeImmutable($date);
        $start = self::fiscalStartMonth();

        if ($start === 1) {
            return (int)$d->format('Y');
        }

        return (int)$d->format('n') >= $start
            ? (int)$d->format('Y') + 1
            : (int)$d->format('Y');
    }

    /**
     * Every year the register can actually report on — years that have
     * activity, plus years that have targets loaded. Drives the year
     * picker, so the UI never offers an empty year or hides a real one.
     */
    public static function availableYears(): array
    {
        $pdo = Database::pdo();

        /*
         * Only years that hold something.
         *
         * This used to take MIN and MAX and fill in every year
         * between them. One activity mistyped as 2029 -- a single
         * two-digit year read wrongly on import -- therefore put
         * 2027, 2028 and 2029 in the picker, and because the list is
         * sorted newest first the dashboard opened on 2029 and showed
         * an empty page. Three of the four years offered had no data
         * in them at all.
         *
         * Counting per year costs nothing extra and cannot invent a
         * year, so a stray date shows up as one year with one record
         * rather than as a silent run of empty ones.
         */
        $yearStmt = $pdo->prepare(
            'SELECT planned_date AS d, COUNT(*) AS n
             FROM activities
             WHERE deleted_at IS NULL AND sbu_id = ? AND ' . CementSheetProductLine::sql() . '
               AND planned_date IS NOT NULL
             GROUP BY d'
        );
        $yearStmt->execute([Sbu::id()]);

        $years  = [];
        $counts = [];

        foreach ($yearStmt->fetchAll() as $row) {
            $year = self::yearOf((string)$row['d']);

            $years[$year]  = true;
            $counts[$year] = ($counts[$year] ?? 0) + (int)$row['n'];
        }

        $planYears = $pdo->prepare('SELECT DISTINCT plan_year FROM plan_targets WHERE sbu_id = ?');
        $planYears->execute([Sbu::id()]);

        foreach ($planYears->fetchAll() as $row) {
            $years[(int)$row['plan_year']] = true;
        }

        /* The current year is always offerable, even on an empty register. */
        $years[self::yearOf(date('Y-m-d'))] = true;

        $list = array_keys($years);
        rsort($list);

        $out = array_map(fn(int $y): array => [
            'year'   => $y,
            'label'  => self::yearBounds($y)[2],
            'from'   => self::yearBounds($y)[0],
            'to'     => self::yearBounds($y)[1],
            /* So the picker can open on a year that has something in
               it, and mark the ones that do not. */
            'records' => $counts[$y] ?? 0,
        ], $list);

        /*
         * "All years", offered first.
         *
         * Every figure on the dashboard is filtered to one year's
         * planned dates, and there was no way to ask for the whole
         * register. A sheet that straddles a year boundary -- and a
         * content calendar planned in one year and published in the
         * next routinely does -- therefore showed a total smaller
         * than what was uploaded, with nothing on screen to say a
         * year filter was the reason. Reconciling an upload against
         * the register meant opening each year in turn and adding
         * them up by hand.
         *
         * Year 0 is not a real year, so nothing that looks up a
         * specific plan year can collide with it, and yearOf() never
         * returns it -- the dashboard still opens on the current
         * year rather than on everything.
         *
         * The bounds are the register's own first and last planned
         * date, widened by a year at each end so a row added later
         * today is still inside them. A fixed 2000-2100 span would
         * work too, but it would put dates in the activity-page link
         * this system will never hold.
         */
        if ($list !== []) {
            $span = $pdo->prepare(
                'SELECT MIN(planned_date) AS lo, MAX(planned_date) AS hi
                   FROM activities
                  WHERE sbu_id = ? AND deleted_at IS NULL AND ' . CementSheetProductLine::sql()
            );
            $span->execute([Sbu::id()]);
            $bounds = $span->fetch() ?: [];

            $lo = $bounds['lo'] ?? null;
            $hi = $bounds['hi'] ?? null;

            if ($lo !== null && $hi !== null) {
                array_unshift($out, [
                    'year'    => 0,
                    'label'   => 'All years (' . substr((string)$lo, 0, 4)
                                 . ' – ' . substr((string)$hi, 0, 4) . ')',
                    /* Whole calendar years. A year either side looked
                       harmless but it is what the trend pads against,
                       and it would have added twelve empty bars at
                       each end of the chart. */
                    'from'    => min((int)substr((string)$lo, 0, 4), (int)date('Y')) . '-01-01',
                    'to'      => max((int)substr((string)$hi, 0, 4), (int)date('Y')) . '-12-31',
                    'records' => array_sum($counts),
                ]);
            }
        }

        return $out;
    }


    /* ============================================================
       OVERVIEW
    ============================================================ */

    public static function overview(array $f = []): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = Database::pdo()->prepare(
            "SELECT
               COUNT(*)                                              AS total,
               SUM(" . CementSheetActivityService::doneSql('a') . ")                   AS completed,
               SUM(a.status IN ('PLANNED','INITIATED','IN_PROGRESS','IN_DESIGN','SCHEDULED'))            AS open,
               /* The single figure called open read as ambiguous on the
                  dashboard (existing? planned? not executed?). The same
                  rows, split into the words people actually use. */
               SUM(a.status IN ('PLANNED','SCHEDULED','APPROVED'))                AS not_started,
               SUM(a.status IN ('INITIATED','IN_PROGRESS','IN_DESIGN'))           AS in_progress,
               SUM(a.status IN ('ON_HOLD','BLOCKED'))                             AS on_hold,
               SUM(a.status = 'CANCELLED')                                        AS cancelled,
               /*
                * Overdue falls back to the planned date.
                *
                * a.deadline is generated from lateness_basis, and a
                * DUE basis with no due date generates NULL. On the
                * FY26 register that was 364 of 467 rows, so this
                * clause counted 0 overdue while 238 activities sat
                * past their planned date with nothing executed --
                * the dashboard's single most misleading figure.
                *
                * ImportService no longer creates those rows, and 004
                * repairs the ones it already made. COALESCE stays
                * because a row can still be edited into that state by
                * hand, and a report that reads 0 is worse than one
                * that reads an approximation.
                */
               SUM(" . CementSheetActivityService::overdueSql('a') . ")                 AS overdue,
               SUM(a.is_late = 1)                                    AS late,
               /* Only rows that actually ran late. Averaging the
                  negatives in with them returned an average lateness
                  of -80.9 days, which is early, on a KPI card. */
               ROUND(AVG(CASE WHEN a.days_late > 0 THEN a.days_late END), 1) AS avg_days_late,
               COALESCE(SUM(a.planned_cost), 0)                      AS planned_cost,
               COALESCE(SUM(a.actual_cost), 0)                       AS actual_cost,
               COALESCE(SUM(a.actual_cost) - SUM(a.planned_cost), 0) AS cost_variance,
               COALESCE(SUM(a.planned_quantity), 0)                  AS planned_quantity,
               COALESCE(SUM(a.actual_quantity), 0)                   AS actual_quantity,
               COALESCE(SUM(a.boost_amount), 0)                      AS boost_spend,
               /* Elapsed days from plan to execution. A row executed
                  ahead of plan is 0 days of work, not -195. */
               ROUND(AVG(GREATEST(a.turnaround_days, 0)), 1)         AS avg_turnaround
             FROM activities a
             WHERE $where"
        );

        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];

        $row['execution_rate'] = (int)$row['total'] > 0
            ? round(((int)$row['completed'] / (int)$row['total']) * 100, 1)
            : 0.0;

        $row['budget_utilisation'] = (float)$row['planned_cost'] > 0
            ? round(((float)$row['actual_cost'] / (float)$row['planned_cost']) * 100, 1)
            : null;

        return $row;
    }

    /* ============================================================
       PLAN vs EXECUTED

       The only honest completion number. Targets come from
       plan_targets, which is not derivable from any other table.
    ============================================================ */

    /**
     * The only honest completion number.
     *
     * Targets come from plan_targets, which is not derivable from any
     * other table: retail seminars reading 15 of 80 is a different and
     * far more useful fact than 15 of the 31 rows that happen to exist.
     *
     * The period comes from the plan year rather than YEAR(date), so a
     * July-to-June plan is not split across two reports.
     */
    public static function planVsExecuted(int $year, array $f = []): array
    {
        [$from, $to] = self::yearBounds($year);

        $scope = Auth::divisionScope();

        $division = $scope !== null
            ? $scope
            : (!empty($f['division_id']) ? (int)$f['division_id'] : null);

        /* Targets: this plan year, this division or the national row. */
        $targetParams = [$year];
        $targetFilter = '';

        if ($division !== null) {
            $targetFilter = ' AND (p.division_id = ? OR p.division_id IS NULL)';
            $targetParams[] = $division;
        }

        /* Facts: the calendar dates that plan year covers. */
        $factParams = [$from, $to];
        $factFilter = '';

        if ($division !== null) {
            $factFilter = ' AND a.division_id = ?';
            $factParams[] = $division;
        }

        $sql = "SELECT
                  t.code       AS workstream_code,
                  t.name       AS workstream_name,
                  tg.metric,
                  tg.target_value,
                  COALESCE(act.executed_count, 0)    AS executed_count,
                  COALESCE(act.executed_quantity, 0) AS executed_quantity,
                  COALESCE(act.executed_budget, 0)   AS executed_budget
                FROM activity_types t
                JOIN (
                  SELECT p.workstream_code, p.metric, SUM(p.target_value) AS target_value
                  FROM plan_targets p
                  WHERE p.plan_year = ? AND " . Sbu::sql('p') . ' AND ' . CementSheetProductLine::sql('p') . " $targetFilter
                  GROUP BY p.workstream_code, p.metric
                ) tg ON tg.workstream_code = t.code
                LEFT JOIN (
                  SELECT a.activity_type_id,
                         SUM(a.status IN ('COMPLETED','INSTALLED','PUBLISHED'))         AS executed_count,
                         COALESCE(SUM(a.actual_quantity), 0) AS executed_quantity,
                         COALESCE(SUM(a.actual_cost), 0)     AS executed_budget
                  FROM activities a
                  WHERE a.deleted_at IS NULL
                    AND " . Sbu::sql('a') . ' AND ' . CementSheetProductLine::sql('a') . "
                    AND a.planned_date BETWEEN ? AND ?
                    $factFilter
                  GROUP BY a.activity_type_id
                ) act ON act.activity_type_id = t.id
                ORDER BY t.sort_order";

        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute(array_merge($targetParams, $factParams));

        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $achieved = match ($row['metric']) {
                'COUNT'    => (float)$row['executed_count'],
                'QUANTITY' => (float)$row['executed_quantity'],
                'BUDGET'   => (float)$row['executed_budget'],
                default    => 0.0,
            };

            $row['achieved']    = $achieved;
            $row['achievement'] = (float)$row['target_value'] > 0
                ? round(($achieved / (float)$row['target_value']) * 100, 1)
                : null;
        }

        return $rows;
    }

    /**
     * Year against year, for the same workstream. This is what "track
     * all along" actually needs: not a bigger window, but the ability to
     * put two periods side by side.
     */
    public static function yearOnYear(array $f = []): array
    {
        $scope  = Auth::divisionScope();
        $params = [];
        $filter = '';

        if ($scope !== null) {
            $filter   = ' AND a.division_id = ?';
            $params[] = $scope;
        } elseif (!empty($f['division_id'])) {
            $filter   = ' AND a.division_id = ?';
            $params[] = (int)$f['division_id'];
        }

        $start = self::fiscalStartMonth();

        /* Shift the date back by (start - 1) months so a July-to-June
           plan groups into one label instead of two. */
        $shift = $start === 1 ? '' : sprintf('- INTERVAL %d MONTH', $start - 1);

        $stmt = Database::pdo()->prepare(
            "SELECT YEAR(a.planned_date $shift)
                     + " . ($start === 1 ? '0' : '1') . "   AS plan_year,
                    COUNT(*)                                AS planned_count,
                    SUM(a.status IN ('COMPLETED','INSTALLED','PUBLISHED'))             AS executed_count,
                    SUM(a.is_late = 1)                      AS late_count,
                    COALESCE(SUM(a.planned_cost), 0)        AS planned_cost,
                    COALESCE(SUM(a.actual_cost), 0)         AS actual_cost,
                    COALESCE(SUM(a.actual_quantity), 0)     AS actual_quantity
             FROM activities a
             WHERE a.deleted_at IS NULL AND " . Sbu::sql('a') . ' AND ' . CementSheetProductLine::sql('a') . " $filter
             GROUP BY plan_year
             ORDER BY plan_year"
        );

        $stmt->execute($params);

        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $row['label'] = self::yearBounds((int)$row['plan_year'])[2];
            $row['execution_rate'] = (int)$row['planned_count'] > 0
                ? round(((int)$row['executed_count'] / (int)$row['planned_count']) * 100, 1)
                : 0.0;
        }

        return $rows;
    }

    /* ============================================================
       BY DIVISION  —  feeds the map and the region strip
    ============================================================ */

    public static function byDivision(array $f = []): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        /*
         * Activities with no division belong here too.
         *
         * This query drives the region strip and the map, and it was built
         * FROM divisions: every row had to hang off a division, so anything
         * with a NULL division_id could never appear. Not every activity is
         * regional -- Digital Content and Digital Media Buying are national
         * by nature and carry no division at all -- so the strip quietly
         * reported less than the dashboard beside it: 881 of 974 on A1
         * Polymer, and 998 of 1,603 on Cement Sheet, where 605 digital
         * activities simply were not on the chart.
         *
         * They now get their own row. The parts add up to the total, so a
         * reader can reconcile the strip against the headline instead of
         * wondering where the rest went. It sorts last and is marked with a
         * null id, so the map can skip it while the list still shows it.
         */
        $sql = "SELECT d.id, d.code, d.name, d.is_national, 0 AS unassigned, d.sort_order AS ord,
                       COUNT(a.id)                                AS total,
                       SUM(a.status IN ('COMPLETED','INSTALLED','PUBLISHED'))                AS completed,
                       SUM(a.is_late = 1)                         AS late,
                       COALESCE(SUM(a.planned_cost), 0)           AS planned_cost,
                       COALESCE(SUM(a.actual_cost), 0)            AS actual_cost
                FROM divisions d
                LEFT JOIN activities a ON a.division_id = d.id AND $where
                WHERE d.status = 'ACTIVE' AND " . Sbu::sql('d') . "
                GROUP BY d.id, d.code, d.name, d.is_national, d.sort_order

                UNION ALL

                SELECT NULL AS id, NULL AS code, 'No division' AS name, 0 AS is_national, 1 AS unassigned,
                       999999 AS ord,
                       COUNT(a.id)                                AS total,
                       SUM(a.status IN ('COMPLETED','INSTALLED','PUBLISHED'))                AS completed,
                       SUM(a.is_late = 1)                         AS late,
                       COALESCE(SUM(a.planned_cost), 0)           AS planned_cost,
                       COALESCE(SUM(a.actual_cost), 0)            AS actual_cost
                FROM activities a
                WHERE $where AND a.division_id IS NULL

                ORDER BY ord";

        $stmt = Database::pdo()->prepare($sql);
        /* The filter appears twice, so its bindings do too. */
        $stmt->execute(array_merge($params, $params));

        $rows = $stmt->fetchAll();

        /* An empty "No division" row is noise; drop it when nothing is there. */
        return array_values(array_filter($rows, static fn(array $r): bool =>
            empty($r['unassigned']) || (int)$r['total'] > 0));
    }

    /* ============================================================
       BUDGET BY HEAD (activity type)
    ============================================================ */

    public static function budgetByType(array $f = []): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = Database::pdo()->prepare(
            "SELECT t.id, t.code, t.name, t.category,
                    COUNT(a.id)                                            AS records,
                    COALESCE(SUM(a.planned_cost), 0)                       AS planned_cost,
                    COALESCE(SUM(a.actual_cost), 0)                        AS actual_cost,
                    COALESCE(SUM(a.actual_cost) - SUM(a.planned_cost), 0)  AS variance,
                    ROUND(AVG(a.cost_per_unit), 2)                         AS avg_cost_per_unit
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id
             WHERE $where
             GROUP BY t.id, t.code, t.name, t.category
             ORDER BY actual_cost DESC"
        );

        $stmt->execute($params);

        return $stmt->fetchAll();
    }


    /* ============================================================
       BUDGET HEADS
       "Specify the different budget heads, i.e. how much budget is
       allocated to media, POSM etc."
    ============================================================ */

    public static function budgetByHead(array $f = []): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = Database::pdo()->prepare(
            "SELECT COALESCE(t.budget_head,'Other')                   AS budget_head,
                    COUNT(a.id)                                       AS records,
                    COALESCE(SUM(a.planned_cost), 0)                  AS planned_cost,
                    COALESCE(SUM(a.actual_cost), 0)                   AS actual_cost,
                    COALESCE(SUM(a.actual_cost)-SUM(a.planned_cost),0) AS variance,
                    COALESCE(SUM(a.boost_amount), 0)                  AS boost_spend
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id
             WHERE $where
             GROUP BY COALESCE(t.budget_head,'Other')
             ORDER BY actual_cost DESC"
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /* ============================================================
       OOH BY AUDIENCE
       "Billboards are for public, shop signs are for retailers or
       dealers. Understand how much we spend at channel level and
       then for public viewing."
    ============================================================ */

    public static function oohSplit(): array
    {
        $scope  = Auth::divisionScope();
        $params = [];
        $filter = '';

        if ($scope !== null) {
            $filter   = ' AND s.division_id = ?';
            $params[] = $scope;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT t.ooh_group, t.audience,
                    COUNT(s.id)                              AS assets,
                    COALESCE(SUM(s.fabrication_cost), 0)     AS fabrication_cost,
                    COALESCE(SUM(s.rental_amount), 0)        AS rental_amount,
                    COALESCE(SUM(s.total_cost), 0)           AS total_cost,
                    COALESCE(SUM(s.size_sqft), 0)            AS total_sqft,

                    /* Per-square-foot maths counts ONLY the assets that
                       have a size. Dividing every asset's cost by the
                       few recorded sizes invents a rate that is wrong by
                       whatever proportion is missing — and it reads as
                       precise, which makes it worse than no figure. */
                    SUM(s.size_sqft > 0)                     AS sized_assets,
                    COALESCE(SUM(CASE WHEN s.size_sqft > 0
                                      THEN s.total_cost END), 0) AS sized_cost,
                    ROUND(AVG(s.cost_per_sqft), 2)           AS avg_cost_per_sqft
             FROM assets s
             JOIN asset_types t ON t.id = s.asset_type_id
             WHERE s.deleted_at IS NULL AND " . Sbu::sql('s') . ' AND ' . CementSheetProductLine::sql('s') . " $filter
             GROUP BY t.ooh_group, t.audience
             ORDER BY total_cost DESC"
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /* ============================================================
       MONTHLY TREND
    ============================================================ */

    public static function trend(array $f = []): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = Database::pdo()->prepare(
            "SELECT DATE_FORMAT(a.planned_date, '%Y-%m')     AS month,
                    COUNT(*)                                 AS planned_count,
                    SUM(a.status IN ('COMPLETED','INSTALLED','PUBLISHED'))              AS executed_count,
                    SUM(a.is_late = 1)                       AS late_count,
                    COALESCE(SUM(a.planned_cost), 0)         AS planned_cost,
                    COALESCE(SUM(a.actual_cost), 0)          AS actual_cost
             FROM activities a
             WHERE $where
             GROUP BY DATE_FORMAT(a.planned_date, '%Y-%m')
             ORDER BY month"
        );

        $stmt->execute($params);

        return self::padMonths($stmt->fetchAll(), $f);
    }

    /**
     * Give the trend every month of the years it covers, not only the
     * ones that happen to hold a row.
     *
     * GROUP BY returns months that exist. A register with nothing
     * planned after September therefore drew a chart that stopped at
     * September, which reads as "the year ends here" rather than
     * "October to December are empty" -- and those are different
     * facts. The months with no work are the ones worth seeing.
     *
     * The span comes from the filter's own from/to, so a single year
     * gives January to December and a multi-year view gives every
     * month between. A window wider than SPAN_CAP months is left
     * unpadded at the edges and filled only between the first and
     * last month that hold something: one mistyped year should not
     * turn the chart into a decade of empty bars.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private static function padMonths(array $rows, array $f): array
    {
        if ($rows === []) {
            /* Nothing at all is not the same as a year of zeroes, and
               the dashboard says so in words rather than drawing an
               empty grid. */
            return [];
        }

        $months = array_column($rows, 'month');
        $first  = (string)min($months);
        $last   = (string)max($months);

        $fromYear = !empty($f['from']) ? (int)substr((string)$f['from'], 0, 4) : (int)substr($first, 0, 4);
        $toYear   = !empty($f['to'])   ? (int)substr((string)$f['to'], 0, 4)   : (int)substr($last, 0, 4);

        $lo = sprintf('%04d-01', $fromYear);
        $hi = sprintf('%04d-12', $toYear);

        if (($toYear - $fromYear + 1) * 12 > self::SPAN_CAP) {
            $lo = $first;
            $hi = $last;
        }

        $byMonth = [];

        foreach ($rows as $r) {
            $byMonth[(string)$r['month']] = $r;
        }

        $out    = [];
        $cursor = new DateTimeImmutable($lo . '-01');
        $end    = new DateTimeImmutable($hi . '-01');

        while ($cursor <= $end) {
            $key = $cursor->format('Y-m');

            $out[] = $byMonth[$key] ?? [
                'month'         => $key,
                'planned_count'  => 0,
                'executed_count' => 0,
                'late_count'     => 0,
                'planned_cost'   => 0,
                'actual_cost'    => 0,
            ];

            $cursor = $cursor->add(new DateInterval('P1M'));
        }

        return $out;
    }

    /* ============================================================
       CALENDAR  —  planned and executed on the same view.
       The gap between the two is the entire point of the screen.
    ============================================================ */

    /**
     * Which months actually hold something.
     *
     * A calendar opened on an empty month looks broken, and the person
     * looking at it has no way to know whether the data is missing or
     * simply somewhere else. This is what lets the page say "nothing in
     * September — August has 24" instead of showing an empty grid.
     */
    public static function activeMonths(array $f = []): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = Database::pdo()->prepare(
            "SELECT month, SUM(planned) AS planned, SUM(executed) AS executed
             FROM (
               SELECT DATE_FORMAT(a.planned_date, '%Y-%m') AS month, 1 AS planned, 0 AS executed
               FROM activities a WHERE $where AND a.planned_date IS NOT NULL
               UNION ALL
               /* An execution counts only when it fell on a different
                  day from the plan — the same rule the grid draws by.
                  Counting same-day work twice made the strip say 7
                  above a month showing six chips. */
               SELECT DATE_FORMAT(a.executed_date, '%Y-%m'), 0, 1
               FROM activities a WHERE $where AND a.executed_date IS NOT NULL
                 AND a.executed_date <> a.planned_date
             ) x
             GROUP BY month
             ORDER BY month"
        );

        /* The subquery uses the same filter twice, so the bound values
           have to be supplied twice as well. */
        $stmt->execute(array_merge($params, $params));

        return $stmt->fetchAll();
    }

    /**
     * The month grid.
     *
     * An activity can appear twice, and that is the point of the view:
     * once on the day it was planned for, once on the day it actually
     * happened. The gap between the two chips is the thing worth
     * looking at.
     *
     * Two things the earlier version got wrong:
     *
     *   - it filtered on planned_date alone, so work planned in August
     *     and executed in September was invisible in September;
     *   - it filed every row under its planned date, so changing an
     *     execution date moved nothing and the calendar looked stuck.
     */
    public static function calendar(string $month, array $f = []): array
    {
        $start = Validator::date($month . '-01', 'Month');
        $end   = (new DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');

        /* The date filters are applied here, not through filters(),
           because that one only knows about planned_date. */
        unset($f['from'], $f['to']);

        [$where, $params] = CementSheetActivityService::filters($f);

        $where .= ' AND ((a.planned_date BETWEEN ? AND ?)
                      OR (a.executed_date BETWEEN ? AND ?))';

        array_push($params, $start, $end, $start, $end);

        $stmt = Database::pdo()->prepare(
            "SELECT a.id, a.activity_code, a.title, a.planned_date, a.executed_date,
                    a.due_date, a.status, a.days_late, a.is_late, a.actual_cost,
                    t.name AS type_name, t.category AS type_category,
                    d.code AS division_code, d.name AS division_name
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id
             LEFT JOIN divisions d ON d.id = a.division_id
             WHERE $where
             ORDER BY a.planned_date, t.sort_order, a.id"
        );

        $stmt->execute($params);

        $days    = [];
        $planned = $executed = 0;

        foreach ($stmt->fetchAll() as $row) {
            $p = $row['planned_date'];
            $e = $row['executed_date'];

            if ($p >= $start && $p <= $end) {
                $days[$p][] = $row + ['marker' => 'PLANNED'];
                $planned++;
            }

            /* Only a second chip when the dates actually differ. Work
               done on the day it was planned is one event, and drawing
               it twice would invent a slip that never happened. */
            if ($e && $e !== $p && $e >= $start && $e <= $end) {
                $days[$e][] = $row + ['marker' => 'EXECUTED'];
                $executed++;
            }
        }

        ksort($days);

        return [
            'month'    => substr($start, 0, 7),
            'days'     => $days,
            'planned'  => $planned,
            'executed' => $executed,
        ];
    }


    /* ============================================================
       ASSET SUMMARY
    ============================================================ */

    public static function assetSummary(): array
    {
        $scope  = Auth::divisionScope();
        $params = [];
        $filter = '';

        if ($scope !== null) {
            $filter   = ' AND s.division_id = ?';
            $params[] = $scope;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT COUNT(*)                                AS total,
                    SUM(s.status = 'LIVE')                  AS live,
                    SUM(s.expiry_is_derived = 1)            AS expiry_guessed,
                    SUM(s.expiry_date IS NULL)              AS expiry_unknown,
                    COALESCE(SUM(s.fabrication_cost), 0)    AS fabrication_cost,
                    COALESCE(SUM(s.rental_amount), 0)       AS rental_amount
             FROM assets s
             WHERE s.deleted_at IS NULL AND " . Sbu::sql('s') . ' AND ' . CementSheetProductLine::sql('s') . " $filter"
        );

        $stmt->execute($params);

        return [
            'summary'  => $stmt->fetch() ?: [],
            'pipeline' => CementSheetAssetService::expiryPipeline(),
        ];
    }

    /* ============================================================
       ELEMENTS  —  what the money actually bought, one level below
       the head: which sign, which POSM item, which brand.

       The Workstreams cards stop at the head ("POSM & OOH", "Digital
       Content"). Cement Sheet's digital content is two brands and A1
       Polymer's visibility is shop signs, billboards and a dozen POSM
       products, and none of that could be seen without opening the
       registers. This is that level.
    ============================================================ */

    /**
     * Digital content and media buying are returned apart ('digital',
     * 'media'): a post and the money paid to a channel are different
     * things and are never added up as one line.
     *
     * @return array{assets:array,visibility:array,digital:array,media:array,trade:array}
     */
    public static function elements(array $f = []): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);
        $pdo = Database::pdo();

        /* Standing signs and other registered assets, by type. Not
           limited to the period: a sign put up last year is still up. */
        $scope  = Auth::divisionScope();
        $aWhere = 's.deleted_at IS NULL AND ' . Sbu::sql('s') . ' AND ' . CementSheetProductLine::sql('s');
        $aParam = [];
        $div    = $scope ?? (int)($f['division_id'] ?? 0);
        if ($div) {
            $aWhere  .= ' AND s.division_id = ?';
            $aParam[] = $div;
        }

        $stmt = $pdo->prepare(
            "SELECT at.id, at.name AS element,
                    COUNT(*)                              AS records,
                    SUM(s.status = 'LIVE')                AS live,
                    COALESCE(SUM(s.fabrication_cost), 0)  AS fabrication_cost,
                    COALESCE(SUM(s.rental_amount), 0)     AS rental_amount,
                    COALESCE(SUM(s.size_sqft), 0)         AS size_sqft
             FROM assets s
             JOIN asset_types at ON at.id = s.asset_type_id
             WHERE $aWhere
             GROUP BY at.id, at.name
             ORDER BY records DESC"
        );
        $stmt->execute($aParam);
        $assets = $stmt->fetchAll();

        /* Visibility work in the register (production, distribution,
           installs), by head and then by the element the row names:
           the segment, the content type or the title -- whichever the
           sheet filled in. */
        $stmt = $pdo->prepare(
            "SELECT t.id AS type_id, t.name AS head,
                    COALESCE(NULLIF(TRIM(a.segment), ''), NULLIF(TRIM(a.content_type), ''),
                             NULLIF(TRIM(a.title), ''), '(item not stated)') AS element,
                    COUNT(*)                              AS records,
                    COALESCE(SUM(a.actual_quantity), 0)   AS quantity,
                    COALESCE(SUM(a.planned_cost), 0)      AS planned_cost,
                    COALESCE(SUM(a.actual_cost), 0)       AS actual_cost
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id
             WHERE $where AND t.category = 'VISIBILITY'
             GROUP BY t.id, t.name, element
             /* A row with no cost, no plan and no quantity says nothing
                about what was bought -- left out, not shown as Tk 0. */
             HAVING actual_cost > 0 OR planned_cost > 0
                 OR SUM(COALESCE(a.actual_quantity, a.planned_quantity, 0)) > 0
             ORDER BY t.name, actual_cost DESC, records DESC"
        );
        $stmt->execute($params);
        $visibility = $stmt->fetchAll();

        /* Digital content (posts) and media buying (paid buys), each by
           head and brand / campaign -- two lists, never one. */
        $byBrand = static function (string $category) use ($pdo, $where, $params): array {
            $stmt = $pdo->prepare(
                "SELECT t.id AS type_id, t.name AS head,
                        COALESCE(NULLIF(TRIM(a.campaign), ''), '(no brand named)') AS element,
                        COUNT(*)                              AS records,
                        COALESCE(SUM(a.planned_cost), 0)      AS planned_cost,
                        COALESCE(SUM(a.actual_cost), 0)       AS actual_cost,
                        COALESCE(SUM(a.boost_amount), 0)      AS boost_spend
                 FROM activities a
                 JOIN activity_types t ON t.id = a.activity_type_id
                 WHERE $where AND t.category = ?
                 GROUP BY t.id, t.name, element
                 HAVING actual_cost > 0 OR planned_cost > 0 OR boost_spend > 0 OR records > 0
                 ORDER BY t.name, actual_cost DESC, records DESC"
            );
            $stmt->execute(array_merge($params, [$category]));

            return $stmt->fetchAll();
        };
        $digital = $byBrand('DIGITAL');
        $media   = $byBrand('MEDIA');

        /* Everything else that costs money and is not a programme: gifts,
           conferences, travel, printing. A1 Polymer's Tk 1.5 crore of
           gifts lives only here (no stock is kept for it), as does Cement
           Sheet's Tk 7.8 crore of conferences. The item is the title;
           the segment says who it was for. */
        $stmt = $pdo->prepare(
            "SELECT t.id AS type_id, t.name AS head,
                    (t.code LIKE 'GIFT%' OR LOWER(t.name) LIKE '%gift%'
                     OR LOWER(COALESCE(t.budget_head, '')) LIKE '%gift%') AS is_gift,
                    COALESCE(NULLIF(TRIM(a.title), ''), NULLIF(TRIM(a.segment), ''), '(item not stated)') AS element,
                    COUNT(*)                              AS records,
                    COALESCE(SUM(a.actual_quantity), 0)   AS quantity,
                    COALESCE(SUM(a.planned_cost), 0)      AS planned_cost,
                    COALESCE(SUM(a.actual_cost), 0)       AS actual_cost
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id
             WHERE $where AND t.category IN ('TRADE', 'OTHER')
             GROUP BY t.id, t.name, is_gift, element
             HAVING actual_cost > 0 OR planned_cost > 0
                 OR SUM(COALESCE(a.actual_quantity, a.planned_quantity, 0)) > 0
             ORDER BY t.name, actual_cost DESC, records DESC"
        );
        $stmt->execute($params);
        $trade = $stmt->fetchAll();

        return ['assets' => $assets, 'visibility' => $visibility,
                'digital' => $digital, 'media' => $media, 'trade' => $trade];
    }

    /* ============================================================
       MEDIA MIX  —  where media money goes, by channel
    ============================================================ */

    /**
     * Boost spend and reach for the whole filtered set.
     *
     * The Media page summed these in the browser from
     * `activities?per_page=200`. AOPL has 687 activities; 87 carry a
     * boost amount and 38 a reach, and none of those 38 sat in the
     * first 200 rows. So the page reported Tk 12,289 of boost and a
     * reach of zero over a register holding Tk 732,022 and 30.6
     * million. A total taken from one page of a list is not a total.
     *
     * Counted here, in one query, over exactly the rows the filters
     * select.
     */
    /**
     * Bangladesh's 64 districts: administrative division, and compass zone.
     *
     * assets/bd-map.json stamps A1 Polymer's division CODES on the
     * geometry -- Bagerhat KHU, Bandarban CTG -- and map.php looks each
     * up against the current unit's divisions. Cement Sheet's codes are
     * NORTH, SOUTH, EAST, WEST; Ispat's are DHAKA, NORTHEAST, SOUTH,
     * MYMENSINGH. Not one matched, so every district took the no-data
     * fill and the map rendered a blank country next to a table reading
     * North 102, South 93.
     *
     * Two names per district, because units name their regions on two
     * different systems and both are in use here:
     *
     *   [0] the administrative division -- what Ispat's Dhaka, Sylhet
     *       and Mymensingh mean;
     *   [1] the compass zone -- what Cement Sheet's North, South, East
     *       and West mean.
     *
     * The zones follow the map A1 Polymer supplied: Rangpur and Rajshahi
     * are North; Khulna, Barishal and the lower Dhaka districts --
     * Faridpur, Gopalganj, Rajbari, Shariatpur, Madaripur -- are South;
     * Sylhet and Chattogram are East; the rest of Dhaka plus Mymensingh
     * is West. Faridpur and its neighbours sitting in South is a
     * distribution decision, not the administrative geography, and it is
     * written here because that is where the business put it.
     */
    private const DISTRICT_GEO = [
        /* Rangpur division */
        'Rangpur' => ['Rangpur','North'],      'Nilphamari' => ['Rangpur','North'],
        'Lalmonirhat' => ['Rangpur','North'],  'Kurigram' => ['Rangpur','North'],
        'Gaibandha' => ['Rangpur','North'],    'Dinajpur' => ['Rangpur','North'],
        'Thakurgaon' => ['Rangpur','North'],   'Panchagarh' => ['Rangpur','North'],

        /* Rajshahi division */
        'Rajshahi' => ['Rajshahi','North'],    'Bogura' => ['Rajshahi','North'],
        'Joypurhat' => ['Rajshahi','North'],   'Naogaon' => ['Rajshahi','North'],
        'Natore' => ['Rajshahi','North'],      'Nawabganj' => ['Rajshahi','North'],
        'Pabna' => ['Rajshahi','North'],       'Sirajgonj' => ['Rajshahi','North'],

        /* Dhaka division, upper */
        'Dhaka' => ['Dhaka','West'],           'Gazipur' => ['Dhaka','West'],
        'Narayanganj' => ['Dhaka','West'],     'Narsingdi' => ['Dhaka','West'],
        'Manikganj' => ['Dhaka','West'],       'Munshiganj' => ['Dhaka','West'],
        'Tangail' => ['Dhaka','West'],         'Kishoreganj' => ['Dhaka','West'],

        /* Dhaka division, lower -- South by the business map */
        'Faridpur' => ['Dhaka','South'],       'Gopalganj' => ['Dhaka','South'],
        'Rajbari' => ['Dhaka','South'],        'Shariatpur' => ['Dhaka','South'],
        'Madaripur' => ['Dhaka','South'],

        /* Mymensingh division */
        'Mymensingh' => ['Mymensingh','West'], 'Jamalpur' => ['Mymensingh','West'],
        'Sherpur' => ['Mymensingh','West'],    'Netrokona' => ['Mymensingh','West'],

        /* Sylhet division */
        'Sylhet' => ['Sylhet','East'],         'Sunamganj' => ['Sylhet','East'],
        'Habiganj' => ['Sylhet','East'],       'Maulvibazar' => ['Sylhet','East'],

        /* Chattogram division */
        'Chattogram' => ['Chattogram','East'], "Cox's Bazar" => ['Chattogram','East'],
        'Bandarban' => ['Chattogram','East'],  'Rangamati' => ['Chattogram','East'],
        'Khagrachari' => ['Chattogram','East'],'Cumilla' => ['Cumilla','East'],
        'Brahmanbaria' => ['Cumilla','East'],  'Chandpur' => ['Cumilla','East'],
        'Noakhali' => ['Cumilla','East'],      'Feni' => ['Cumilla','East'],
        'Lakshmipur' => ['Cumilla','East'],

        /* Khulna division */
        'Khulna' => ['Khulna','South'],        'Bagerhat' => ['Khulna','South'],
        'Satkhira' => ['Khulna','South'],      'Jashore' => ['Khulna','South'],
        'Jhenaidah' => ['Khulna','South'],     'Magura' => ['Khulna','South'],
        'Narail' => ['Khulna','South'],        'Kushtia' => ['Khulna','South'],
        'Chuadanga' => ['Khulna','South'],     'Meherpur' => ['Khulna','South'],

        /* Barishal division */
        'Barishal' => ['Barishal','South'],    'Barguna' => ['Barishal','South'],
        'Bhola' => ['Barishal','South'],       'Jhalokati' => ['Barishal','South'],
        'Patuakhali' => ['Barishal','South'],  'Pirojpur' => ['Barishal','South'],
    ];

    /**
     * Which of THIS unit's divisions each district belongs to.
     *
     * Five passes, strongest evidence first. Every one is a real answer
     * from somewhere; none is a guess dressed up as one, and a district
     * that none of them answer for is left out and stays unshaded --
     * which is the truth about it.
     *
     * @return array<string,string> normalised district => division code
     */
    public static function mapDistricts(): array
    {
        $pdo = Database::pdo();

        $stmt = $pdo->prepare('SELECT id, code, name FROM divisions WHERE sbu_id = ?');
        $stmt->execute([Sbu::id()]);

        $divisions = $stmt->fetchAll();

        $byId   = [];
        $byName = [];

        /*
         * How units actually spell their regions, read off their own data.
         *
         * Cement names some regions "EastZone", "CentralZone", and others
         * plainly -- "Cumilla", "Khulna" -- both systems in one unit.
         * Ispat calls the Cumilla and Chattogram side "NorthEast": the
         * places filed under it are Laksam, Chouddogram, Brahmanbaria and
         * Begumganj, which settles what it means. I had assumed NorthEast
         * meant Sylhet and it does not, which is exactly why this is read
         * from the register rather than guessed.
         *
         * Each variation is registered as an extra key pointing at the
         * same division, so a district can find its region however that
         * region happens to be written.
         */
        $variants = static function (string $name): array {
            $key  = compare_key($name);
            $keys = [$key];

            /* "EastZone" is East; "South Zone" is South. */
            if (str_ends_with($key, 'zone')) {
                $keys[] = substr($key, 0, -4);
            }

            /* Compass names a unit uses for a quarter of the country. */
            $synonym = [
                'northeast' => 'east',   'southeast' => 'east',
                'northwest' => 'north',  'southwest' => 'south',
                'central'   => 'west',
            ];

            foreach ($keys as $k) {
                if (isset($synonym[$k])) {
                    $keys[] = $synonym[$k];
                }
            }

            return array_unique($keys);
        };

        foreach ($divisions as $d) {
            $byId[(int)$d['id']] = (string)$d['code'];

            foreach ($variants((string)$d['name']) as $key) {
                /* First spelling wins, so an exact name is never displaced
                   by another region's abbreviation. */
                $byName[$key] ??= (string)$d['code'];
            }
        }

        $out = [];

        /* 1. a confirmed alias -- somebody answered for this name already */
        $stmt = $pdo->prepare(
            "SELECT raw_value, division_id FROM value_aliases
             WHERE sbu_id = ? AND entity_type = 'DIVISION' AND division_id IS NOT NULL"
        );
        $stmt->execute([Sbu::id()]);

        foreach ($stmt->fetchAll() as $a) {
            if ($code = $byId[(int)$a['division_id']] ?? null) {
                $out[compare_key((string)$a['raw_value'])] = $code;
            }
        }

        /* 2. a territory of that name already knows its division */
        $stmt = $pdo->prepare(
            'SELECT name, division_id FROM territories
             WHERE sbu_id = ? AND division_id IS NOT NULL'
        );
        $stmt->execute([Sbu::id()]);

        foreach ($stmt->fetchAll() as $t) {
            $key = compare_key((string)$t['name']);

            if (!isset($out[$key]) && ($code = $byId[(int)$t['division_id']] ?? null)) {
                $out[$key] = $code;
            }
        }

        /* 3 and 4. the built-in geography, against this unit's own
           division names -- administrative first, then compass zone.
           This is what makes the map work with no data entry at all. */
        foreach (self::DISTRICT_GEO as $district => [$admin, $zone]) {
            $key = compare_key($district);

            if (isset($out[$key])) {
                continue;
            }

            $code = $byName[compare_key($admin)] ?? $byName[compare_key($zone)] ?? null;

            if ($code !== null) {
                $out[$key] = $code;
            }
        }

        return $out;
    }

    public static function boostTotals(array $f = []): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = Database::pdo()->prepare(
            "SELECT COALESCE(SUM(a.boost_amount), 0) AS boost_spend,
                    COALESCE(SUM(a.boost_reach), 0)  AS boost_reach,
                    COALESCE(SUM(a.boost_amount > 0), 0) AS posts_with_spend,
                    COALESCE(SUM(a.boost_reach > 0), 0)  AS posts_with_reach,
                    COALESCE(SUM(CASE WHEN a.boost_reach > 0 THEN a.boost_amount END), 0)
                                                      AS spend_with_reach,
                    COUNT(*)                         AS posts
             FROM activities a WHERE {$where}"
        );
        $stmt->execute($params);

        $t = $stmt->fetch() ?: [];

        $spend = (float)($t['boost_spend'] ?? 0);
        $reach = (float)($t['boost_reach'] ?? 0);

        /* Per platform, over the same rows. The page used to build this
           table from a 200-row sample in the browser, so a platform's
           boost and reach read low or blank whenever its posts sat
           outside that page. */
        $plat = Database::pdo()->prepare(
            "SELECT COALESCE(NULLIF(TRIM(a.platform), ''), 'Unspecified') AS platform,
                    COUNT(*)                          AS posts,
                    COALESCE(SUM(a.actual_cost), 0)   AS production,
                    COALESCE(SUM(a.boost_amount), 0)  AS boost,
                    COALESCE(SUM(a.boost_reach), 0)   AS reach,
                    SUM(a.boost_amount > 0)           AS boosted_posts
             FROM activities a WHERE {$where}
             GROUP BY COALESCE(NULLIF(TRIM(a.platform), ''), 'Unspecified')
             ORDER BY boost DESC, posts DESC"
        );
        $plat->execute($params);

        return [
            'by_platform'      => $plat->fetchAll(),
            'boost_spend'      => $spend,
            'boost_reach'      => $reach,
            'posts'            => (int)($t['posts'] ?? 0),
            'posts_with_spend' => (int)($t['posts_with_spend'] ?? 0),
            'posts_with_reach' => (int)($t['posts_with_reach'] ?? 0),

            /* Null rather than zero when there is no reach to divide
               by -- a cost per thousand of nought reads as free
               rather than as unmeasured. */
            /* Only the spend on posts that recorded a reach. Dividing
               all boost money by the reach of some posts made every
               thousand people look cheaper than they were. */
            'cost_per_mille'   => $reach > 0
                ? (float)($t['spend_with_reach'] ?? 0) / ($reach / 1000) : null,
        ];
    }

    public static function mediaMix(array $f = []): array
    {
        /* Media buying only. Digital content is counted on the Digital
           page, never as a media channel. */
        $f['category'] = 'MEDIA';
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = Database::pdo()->prepare(
            /* One line per head AND brand / campaign, so Cement Sheet's
               own content and Dura Roof's are two lines, not one. */
            "SELECT t.name AS head,
                    NULLIF(TRIM(a.campaign), '')      AS brand,
                    CONCAT(t.name, IF(NULLIF(TRIM(a.campaign), '') IS NULL, '',
                           CONCAT(' \u{00b7} ', TRIM(a.campaign)))) AS channel,
                    COUNT(a.id)                       AS records,
                    COALESCE(SUM(a.actual_cost), 0)   AS spend,
                    COALESCE(SUM(a.planned_cost), 0)  AS budget
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id
             WHERE $where AND t.category = 'MEDIA'
             GROUP BY t.name, NULLIF(TRIM(a.campaign), '')
             ORDER BY spend DESC"
        );

        $stmt->execute($params);

        return $stmt->fetchAll();
    }


    /**
     * Media buying and digital content, counted apart.
     *
     * The Media Buying page's cards: how many buys, what they cost,
     * the reach they bought -- over MEDIA heads only -- with the split
     * by head and by platform. Beside it, the number of digital
     * content posts in the same range, as its own figure, so the two
     * counts can be read side by side and never added together.
     */
    public static function mediaTotals(array $f = []): array
    {
        $pdo = Database::pdo();

        $f['category'] = 'MEDIA';
        [$where, $params] = CementSheetActivityService::filters($f);

        $t = $pdo->prepare(
            "SELECT COUNT(*)                                        AS buys,
                    COALESCE(SUM(a.planned_cost), 0)                AS budget,
                    COALESCE(SUM(a.actual_cost), 0)                 AS spend,
                    COALESCE(SUM(a.boost_reach), 0)                 AS reach,
                    COALESCE(SUM(a.boost_reach > 0), 0)             AS buys_with_reach,
                    COALESCE(SUM(CASE WHEN a.boost_reach > 0 THEN a.actual_cost END), 0) AS spend_with_reach
             FROM activities a WHERE {$where}"
        );
        $t->execute($params);
        $tot = $t->fetch() ?: [];

        $h = $pdo->prepare(
            "SELECT t.code, t.name AS head,
                    COUNT(*)                         AS buys,
                    COALESCE(SUM(a.planned_cost), 0) AS budget,
                    COALESCE(SUM(a.actual_cost), 0)  AS spend,
                    COALESCE(SUM(a.boost_reach), 0)  AS reach
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id
             WHERE {$where}
             GROUP BY t.id, t.code, t.name
             ORDER BY spend DESC, buys DESC"
        );
        $h->execute($params);

        $p = $pdo->prepare(
            "SELECT CASE LOWER(TRIM(COALESCE(a.platform, '')))
                        WHEN '' THEN t.name WHEN 'yt' THEN 'YouTube' WHEN 'youtube' THEN 'YouTube'
                        WHEN 'fb' THEN 'Facebook' WHEN 'facebook' THEN 'Facebook'
                        ELSE TRIM(a.platform) END   AS platform,
                    COUNT(*)                         AS buys,
                    COALESCE(SUM(a.actual_cost), 0)  AS spend,
                    COALESCE(SUM(a.boost_reach), 0)  AS reach
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id
             WHERE {$where}
             GROUP BY 1
             ORDER BY spend DESC, buys DESC"
        );
        $p->execute($params);

        /* Digital content in the same range: its own count, not a buy. */
        $cf = $f;
        $cf['category'] = 'DIGITAL';
        [$cWhere, $cParams] = CementSheetActivityService::filters($cf);
        $c = $pdo->prepare(
            "SELECT COUNT(*) FROM activities a
               JOIN activity_types t ON t.id = a.activity_type_id
              WHERE {$cWhere} AND t.code <> 'WEBSITE'"
        );
        $c->execute($cParams);

        $reach = (float)($tot['reach'] ?? 0);

        return [
            'buys'            => (int)($tot['buys'] ?? 0),
            'budget'          => (float)($tot['budget'] ?? 0),
            'spend'           => (float)($tot['spend'] ?? 0),
            'reach'           => $reach,
            'buys_with_reach' => (int)($tot['buys_with_reach'] ?? 0),
            /* Only the spend on buys that reported a reach. */
            'cost_per_mille'  => $reach > 0 ? (float)($tot['spend_with_reach'] ?? 0) / ($reach / 1000) : null,
            'by_head'         => $h->fetchAll(),
            'by_platform'     => $p->fetchAll(),
            'digital_content' => (int)$c->fetchColumn(),
        ];
    }


    /* ============================================================
       LATENESS BY WORKSTREAM

       "Retail seminar: 19 of 54 ran late (35%)" is a far more
       actionable sentence than a single late count, because it names
       the workstream whose plan is not being kept.
    ============================================================ */

    public static function latenessByType(array $f = []): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = Database::pdo()->prepare(
            "SELECT t.name,
                    t.code,
                    COUNT(*)                                            AS records,
                    SUM(a.status IN ('COMPLETED','INSTALLED','PUBLISHED')) AS completed,
                    SUM(a.is_late = 1)                                  AS late,
                    COALESCE(SUM(CASE WHEN a.is_late = 1 THEN a.actual_cost END), 0) AS value_late
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id
             WHERE $where
             GROUP BY t.name, t.code
             HAVING late > 0
             ORDER BY late DESC"
        );
        $stmt->execute($params);

        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $row['late_rate'] = (int)$row['completed'] > 0
                ? round(((int)$row['late'] / (int)$row['completed']) * 100, 1)
                : null;
        }

        return $rows;
    }

    /* ============================================================
       DATA QUALITY  —  what the register cannot yet answer,
       stated plainly rather than hidden behind a zero.
    ============================================================ */

        public static function dataQuality(): array
    {
        $sbuId = Sbu::id();
        $plSql = CementSheetProductLine::sql();
        $pdo = Database::pdo();

        /* Activities: single query with conditional aggregation */
        $stmt = $pdo->prepare(
            "SELECT
                SUM(division_id IS NULL)                    AS activities_without_division,
                SUM(owner_id IS NULL)                       AS activities_without_owner,
                SUM(status IN ('COMPLETED','INSTALLED','PUBLISHED') AND actual_cost IS NULL) AS completed_without_cost,
                SUM(status IN ('COMPLETED','INSTALLED','PUBLISHED') AND (proof_link IS NULL OR proof_link = '')) AS completed_without_proof,
                SUM(status IN ('COMPLETED','INSTALLED','PUBLISHED'))                        AS completed_total,
                SUM(is_late = 1)                            AS late_count,
                COALESCE(SUM(CASE WHEN is_late = 1 THEN actual_cost END), 0) AS value_late,
                COALESCE(SUM(CASE WHEN status IN ('COMPLETED','INSTALLED','PUBLISHED') AND (proof_link IS NULL OR proof_link = '') THEN actual_cost END), 0) AS value_no_proof
             FROM activities
             WHERE sbu_id = ? AND deleted_at IS NULL AND $plSql"
        );
        $stmt->execute([$sbuId]);
        $act = $stmt->fetch() ?: [];

        /* Assets: single query with conditional aggregation */
        $stmt = $pdo->prepare(
            "SELECT
                SUM(expiry_is_derived = 1) AS assets_expiry_derived,
                SUM(expiry_date IS NULL)   AS assets_without_expiry
             FROM assets
             WHERE sbu_id = ? AND deleted_at IS NULL AND $plSql"
        );
        $stmt->execute([$sbuId]);
        $ast = $stmt->fetch() ?: [];

        /* value_aliases: single query */
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS unconfirmed_aliases
             FROM value_aliases
             WHERE sbu_id = ? AND confirmed_at IS NULL"
        );
        $stmt->execute([$sbuId]);
        $alias = $stmt->fetch() ?: [];

        return [
            'activities_without_division'  => (int)($act['activities_without_division']  ?? 0),
            'activities_without_owner'     => (int)($act['activities_without_owner']     ?? 0),
            'completed_without_cost'       => (int)($act['completed_without_cost']       ?? 0),
            'assets_expiry_derived'        => (int)($ast['assets_expiry_derived']        ?? 0),
            'assets_without_expiry'        => (int)($ast['assets_without_expiry']        ?? 0),
            'unresolved_import_rows'       => CementSheetResolveService::openExceptionCount(),
            'unconfirmed_aliases'          => (int)($alias['unconfirmed_aliases']         ?? 0),
            'completed_without_proof'      => (int)($act['completed_without_proof']       ?? 0),
            'completed_total'              => (int)($act['completed_total']               ?? 0),
            'value_late'                   => (float)($act['value_late']                   ?? 0),
            'value_no_proof'               => (float)($act['value_no_proof']               ?? 0),
        ];
    }
}
