<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of DailySalesService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Sales\DailySalesService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetDailySalesService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to DailySalesService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Sales analytics over the daily sales ledger (sales_daily_lines).
 *
 * Every business unit reads its own rows only. Every breakdown answers
 * the same three questions in one indexed pass:
 *
 *   cur   the selected dates
 *   prev  the same number of days immediately before  (momentum)
 *   ly    the same dates last year                      (seasonality)
 *
 * A comparison window with no sales loaded at all is reported as null,
 * never as zero: "not loaded" and "sold nothing" are different facts,
 * and a zero would turn every growth figure into a false +100%.
 */
final class CementSheetDailySalesService
{
    public const LEVELS = ['sales_head', 'dsm', 'asm', 'base', 'customer'];

    private const FILTERS = ['team', 'sales_head', 'dsm', 'asm', 'base', 'customer_type', 'product_group', 'customer_code'];

    private static function q(string $sql, array $p = []): PDOStatement
    {
        $s = Database::pdo()->prepare($sql);
        $s->execute($p);
        return $s;
    }

    /** Does this unit have any daily sales? False before 010 is imported. */
    public static function available(?int $sbu = null): bool
    {
        try {
            return (bool)self::q('SELECT 1 FROM sales_daily_lines WHERE sbu_id = ? LIMIT 1', [$sbu ?? Sbu::id()])->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function span(): array
    {
        $sbu = Sbu::id();
        $r = self::q(
            'SELECT MIN(sale_date) AS first_day, MAX(sale_date) AS last_day, MAX(received_at) AS refreshed_at
             FROM sales_daily_lines WHERE sbu_id = ?',
            [$sbu]
        )->fetch() ?: [];

        /* Every year that actually holds sales, newest first, with the days
           and the first/last day loaded in each. The page offers these as the
           year picker: a year that is loaded but sits outside the newest
           calendar year used to be unreachable from the period presets, so
           history uploaded after the current year simply never appeared. */
        $years = [];
        foreach (self::q(
            "SELECT YEAR(sale_date) AS y, COUNT(DISTINCT sale_date) AS days_loaded, COUNT(*) AS line_count,
                    MIN(sale_date) AS first_day, MAX(sale_date) AS last_day, SUM(net_sales) AS net_sales
             FROM sales_daily_lines WHERE sbu_id = ? GROUP BY YEAR(sale_date) ORDER BY y DESC",
            [$sbu]
        )->fetchAll() as $y) {
            $years[] = [
                'year' => (int)$y['y'],
                'days_loaded' => (int)$y['days_loaded'],
                'line_count' => (int)$y['line_count'],
                'first_day' => (string)$y['first_day'],
                'last_day' => (string)$y['last_day'],
                'net_sales' => round((float)$y['net_sales'], 2),
            ];
        }

        return ['first_day' => $r['first_day'] ?? null, 'last_day' => $r['last_day'] ?? null,
            'refreshed_at' => $r['refreshed_at'] ?? null, 'years' => $years];
    }

    /* ============================================================
       PERIOD AND FILTERS
    ============================================================ */

    private static function day(mixed $v): ?DateTimeImmutable
    {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $d && $d->format('Y-m-d') === $v ? $d : null;
    }

    /** A four-digit year from the request, or null. */
    private static function year(array $f): ?int
    {
        $y = trim((string)($f['year'] ?? ''));
        return preg_match('/^\d{4}$/', $y) && (int)$y >= 1970 && (int)$y <= 2999 ? (int)$y : null;
    }

    /**
     * Selected window plus its comparison windows.
     *
     * `year` selects one calendar year, cut at the last day loaded inside it.
     * Explicit `from` / `to` still win. With neither, the default stays the
     * newest loaded year to date — but the year is now selectable, so sales
     * loaded for an earlier year are reachable instead of invisible.
     */
    public static function window(array $f, ?array $span = null): array
    {
        $span = $span ?? self::span();
        $last = self::day($span['last_day'] ?? null) ?? new DateTimeImmutable('today');
        $year = self::year($f);

        $to = self::day($f['to'] ?? null);
        $from = self::day($f['from'] ?? null);

        if ($year !== null) {
            $yFrom = self::day(sprintf('%04d-01-01', $year)) ?? $last;
            $yTo = self::day(sprintf('%04d-12-31', $year)) ?? $last;
            /* Only clip to the last loaded day inside the selected year itself:
               clipping to the ledger's overall last day would empty an older year. */
            $from = $from ?? $yFrom;
            $to = $to ?? ($last < $yTo && $last >= $yFrom ? $last : $yTo);
        } else {
            $to = $to ?? $last;
            $from = $from ?? $to->modify('first day of january this year');
        }

        if ($to < $from) {
            throw new InvalidArgumentException('The "to" date is before the "from" date.');
        }
        $days = (int)$from->diff($to)->days + 1;
        if ($days > 1830) {
            throw new InvalidArgumentException('Choose a period of at most five years.');
        }

        $prevTo = $from->modify('-1 day');
        $prevFrom = $from->modify('-' . $days . ' days');
        $lyFrom = $from->modify('-1 year');
        $lyTo = $to->modify('-1 year');

        $fmt = static fn(DateTimeImmutable $d): string => $d->format('Y-m-d');

        return [
            'from' => $fmt($from), 'to' => $fmt($to), 'days' => $days,
            'prev_from' => $fmt($prevFrom), 'prev_to' => $fmt($prevTo),
            'ly_from' => $fmt($lyFrom), 'ly_to' => $fmt($lyTo),
            'scan_from' => $fmt(min($prevFrom, $lyFrom)),
            'grain' => $days <= 62 ? 'day' : 'month',
            'label' => $from->format('j M Y') . ' – ' . $to->format('j M Y'),
            'year' => $year,
        ];
    }

    /** The division a restricted user is locked to, else the requested one. */
    private static function division(array $f): int|string|null
    {
        $scope = Auth::divisionScope();
        if ($scope !== null) {
            return $scope;
        }
        $d = $f['division_id'] ?? '';
        if ($d === 'unmapped') {
            return 'unmapped';
        }
        return ctype_digit((string)$d) && (int)$d > 0 ? (int)$d : null;
    }

    private static function filters(array $f, array &$p, string $a = 'l'): string
    {
        $sql = '';

        foreach (self::FILTERS as $col) {
            if (isset($f[$col]) && is_scalar($f[$col]) && trim((string)$f[$col]) !== '') {
                $sql .= " AND $a.$col = ?";
                $p[] = trim((string)$f[$col]);
            }
        }

        $division = self::division($f);

        /* The bases of a division, worked out once (baseMap) and matched
           by exact name -- not a name comparison repeated for every one of
           the year's sales lines, which is what made a division filter
           take seconds. */
        if ($division === 'unmapped') {
            $sql .= " AND $a.base NOT IN (SELECT bm.base FROM " . self::baseMap() . " bm WHERE bm.division_id IS NOT NULL)";
        }
        elseif (is_int($division)) {
            $sql .= " AND $a.base IN (SELECT bm.base FROM " . self::baseMap() . " bm WHERE bm.division_id = ?)";
            $p[] = $division;
        }

        return $sql;
    }

    /**
     * Every base that appears in the sales lines, with the division it is
     * mapped to: a derived table (base, division_id), one row per base
     * and division.
     *
     * The base map is matched to the sales lines on a tidied name (case
     * and spaces ignored), and no index can help with that. Done against
     * every sales line it was 46,000 lines x 500 bases = millions of
     * comparisons per query. Done here against the few hundred DISTINCT
     * bases it is a few thousand; the sales lines then join on the exact
     * name, which is indexed.
     *
     * The unit id is written into the SQL as a number (it is an integer
     * from the session, never text from the request) so this can sit in
     * a FROM clause without disturbing the order of the ? parameters.
     */
    private static function baseMap(): string
    {
        $sbu = (int)Sbu::id();

        return "(SELECT DISTINCT b.base, bd.division_id
                   FROM (SELECT DISTINCT base FROM sales_daily_lines WHERE sbu_id = $sbu) b
                   JOIN sales_base_divisions bd ON bd.sbu_id = $sbu
                    AND LOWER(REPLACE(bd.base,' ','')) = LOWER(REPLACE(b.base,' ','')))";
    }

    /** Days with any sales loaded in each window, across the whole unit (filters ignored on purpose). */
    private static function loaded(array $w): array
    {
        $r = self::q(
            'SELECT COUNT(DISTINCT CASE WHEN sale_date BETWEEN ? AND ? THEN sale_date END) AS cur,
                    COUNT(DISTINCT CASE WHEN sale_date BETWEEN ? AND ? THEN sale_date END) AS prev,
                    COUNT(DISTINCT CASE WHEN sale_date BETWEEN ? AND ? THEN sale_date END) AS ly
             FROM sales_daily_lines WHERE sbu_id = ? AND sale_date BETWEEN ? AND ?',
            [$w['from'], $w['to'], $w['prev_from'], $w['prev_to'], $w['ly_from'], $w['ly_to'], Sbu::id(), $w['scan_from'], $w['to']]
        )->fetch();
        return ['cur' => (int)$r['cur'], 'prev' => (int)$r['prev'], 'ly' => (int)$r['ly']];
    }

    private static function growth(?float $now, ?float $then): ?float
    {
        return $now === null || $then === null || $then <= 0 ? null : round(($now - $then) / $then * 100, 1);
    }

    /** cur / prev / ly and customer counts, grouped by an expression (or not grouped). */
    private static function compare(array $f, array $w, ?string $group, string $extra = '', string $order = 'cur DESC', int $limit = 0, string $from = 'sales_daily_lines l'): array
    {
        $p = [$w['from'], $w['to'], $w['prev_from'], $w['prev_to'], $w['ly_from'], $w['ly_to'], $w['from'], $w['to'], $w['prev_from'], $w['prev_to']];
        $select = ($group !== null ? "$group AS name, " : '') . $extra . "
            SUM(CASE WHEN l.sale_date BETWEEN ? AND ? THEN l.net_sales ELSE 0 END) AS cur,
            SUM(CASE WHEN l.sale_date BETWEEN ? AND ? THEN l.net_sales ELSE 0 END) AS prev,
            SUM(CASE WHEN l.sale_date BETWEEN ? AND ? THEN l.net_sales ELSE 0 END) AS ly,
            COUNT(DISTINCT CASE WHEN l.sale_date BETWEEN ? AND ? AND l.net_sales > 0 THEN l.customer_code END) AS customers,
            COUNT(DISTINCT CASE WHEN l.sale_date BETWEEN ? AND ? AND l.net_sales > 0 THEN l.customer_code END) AS customers_prev";
        $p[] = Sbu::id();
        $p[] = $w['scan_from'];
        $p[] = $w['to'];
        $where = self::filters($f, $p);
        $sql = "SELECT $select FROM $from WHERE l.sbu_id = ? AND l.sale_date BETWEEN ? AND ? $where";
        if ($group !== null) {
            $sql .= " GROUP BY $group HAVING cur <> 0 OR prev <> 0 OR ly <> 0 ORDER BY $order";
            if ($limit > 0) {
                $sql .= ' LIMIT ' . $limit;
            }
        }
        return self::q($sql, $p)->fetchAll();
    }

    /** Turn raw sums into figures, with null for windows that hold no data. */
    private static function decorate(array $rows, array $loaded, ?float $total = null): array
    {
        $total = $total ?? array_sum(array_map(static fn($r) => (float)$r['cur'], $rows));
        foreach ($rows as &$r) {
            $cur = (float)$r['cur'];
            $prev = $loaded['prev'] ? (float)$r['prev'] : null;
            $ly = $loaded['ly'] ? (float)$r['ly'] : null;
            $r['cur'] = round($cur, 2);
            $r['prev'] = $prev === null ? null : round($prev, 2);
            $r['ly'] = $ly === null ? null : round($ly, 2);
            $r['customers'] = (int)$r['customers'];
            $r['customers_prev'] = $loaded['prev'] ? (int)$r['customers_prev'] : null;
            $r['share'] = $total > 0 ? round($cur / $total * 100, 1) : null;
            $r['growth_prev'] = self::growth($cur, $prev);
            $r['growth_ly'] = self::growth($cur, $ly);
        }
        return $rows;
    }

    /* ============================================================
       PAGE DATA
    ============================================================ */

    public static function overview(array $f): array
    {
        $span = self::span();
        if (!$span['last_day']) {
            return ['available' => false];
        }
        $w = self::window($f, $span);
        $loaded = self::loaded($w);

        $level = in_array($f['level'] ?? '', self::LEVELS, true) ? (string)$f['level'] : self::defaultLevel($f);

        return [
            'available' => true,
            'span' => $span,
            'window' => $w,
            'loaded' => $loaded,
            'kpi' => self::kpi($f, $w, $loaded),
            'trend' => self::trend($f, $w),
            'teams' => self::breakdown($f, $w, $loaded, 'l.team'),
            'types' => self::breakdown($f, $w, $loaded, 'l.customer_type'),
            'groups' => self::breakdown($f, $w, $loaded, 'l.product_group'),
            'divisions' => self::divisions($f, $w, $loaded),
            'drill' => self::drill($f, $w, $loaded, $level),
            'movers' => self::movers($f, $w, $loaded),
        ];
    }

    private static function defaultLevel(array $f): string
    {
        $set = static fn(string $c): bool => isset($f[$c]) && trim((string)$f[$c]) !== '';
        return match (true) {
            $set('base') => 'customer',
            $set('asm') => 'base',
            $set('dsm') => 'asm',
            $set('sales_head') => 'dsm',
            default => 'sales_head',
        };
    }

    public static function kpi(array $f, array $w, array $loaded): array
    {
        $t = self::compare($f, $w, null)[0] ?? ['cur' => 0, 'prev' => 0, 'ly' => 0, 'customers' => 0, 'customers_prev' => 0];
        $cur = (float)$t['cur'];
        $prev = $loaded['prev'] ? (float)$t['prev'] : null;
        $ly = $loaded['ly'] ? (float)$t['ly'] : null;

        /* Days with sales, returns and the biggest day, for the selected window only. */
        $p = [Sbu::id(), $w['from'], $w['to']];
        $where = self::filters($f, $p);
        $d = self::q(
            "SELECT COUNT(DISTINCT l.sale_date) AS sales_days,
                    SUM(CASE WHEN l.net_sales < 0 THEN -l.net_sales ELSE 0 END) AS returns_value,
                    COUNT(DISTINCT l.base) AS bases,
                    COUNT(*) AS line_count
             FROM sales_daily_lines l WHERE l.sbu_id = ? AND l.sale_date BETWEEN ? AND ? $where",
            $p
        )->fetch();

        /* Customers with sales now and none in the 90 days before: new or regained. */
        $lookFrom = (new DateTimeImmutable($w['from']))->modify('-90 days')->format('Y-m-d');
        $lookTo = (new DateTimeImmutable($w['from']))->modify('-1 day')->format('Y-m-d');
        $lookLoaded = (int)self::q('SELECT 1 FROM sales_daily_lines WHERE sbu_id = ? AND sale_date BETWEEN ? AND ? LIMIT 1', [Sbu::id(), $lookFrom, $lookTo])->fetchColumn();
        $new = null;
        if ($lookLoaded) {
            $p = [Sbu::id(), $w['from'], $w['to']];
            $where = self::filters($f, $p);
            $p[] = $lookFrom;
            $p[] = $lookTo;
            $new = (int)self::q(
                "SELECT COUNT(DISTINCT l.customer_code) FROM sales_daily_lines l
                 WHERE l.sbu_id = ? AND l.sale_date BETWEEN ? AND ? AND l.net_sales > 0 $where
                   AND NOT EXISTS (SELECT 1 FROM sales_daily_lines o WHERE o.sbu_id = l.sbu_id AND o.customer_code = l.customer_code
                                   AND o.sale_date BETWEEN ? AND ? AND o.net_sales > 0)",
                $p
            )->fetchColumn();
        }

        $spend = self::spend($f, $w['from'], $w['to']);
        $days = (int)$d['sales_days'];
        $customers = (int)$t['customers'];

        /*
         * "Average per sales day" only means anything if the unit reports by
         * the day.
         *
         * Cement Sheet sends one dated row a month -- the month's total. That
         * gave COUNT(DISTINCT sale_date) = 10 for ten months, so the tile
         * divided a year's sales by ten and published Tk 60.53 cr as a daily
         * average. The real figure is Tk 2.48 cr: the number on screen was
         * twenty-four times too big, and was a monthly total wearing a daily
         * label. The same mistake made the weekday chart read individual
         * months as Monday and Thursday averages.
         *
         * So the feed's own shape decides what is published: a daily feed
         * gets a daily average, a monthly feed gets a monthly one, and the
         * page says which it is.
         */
        $feed = self::feedGrain();
        $months = count(array_unique(array_map(
            static fn(string $k): string => substr($k, 0, 7),
            self::q(
                'SELECT DISTINCT sale_date FROM sales_daily_lines WHERE sbu_id = ? AND sale_date BETWEEN ? AND ?',
                [Sbu::id(), $w['from'], $w['to']]
            )->fetchAll(PDO::FETCH_COLUMN) ?: []
        )));

        return [
            'cur' => round($cur, 2), 'prev' => $prev, 'ly' => $ly,
            'growth_prev' => self::growth($cur, $prev), 'growth_ly' => self::growth($cur, $ly),
            'customers' => $customers,
            'customers_prev' => $loaded['prev'] ? (int)$t['customers_prev'] : null,
            'new_customers' => $new,
            'sales_days' => $days,
            'feed' => $feed,
            'months_with_sales' => $months,
            /* A daily feed only. On a monthly feed this is a month's total
               and must never be labelled per day. */
            'per_day' => $feed === 'day' && $days ? round($cur / $days, 2) : null,
            'per_month' => $feed === 'month' && $months ? round($cur / $months, 2) : null,
            'per_customer' => $customers ? round($cur / $customers, 2) : null,
            'returns_value' => round((float)$d['returns_value'], 2),
            'bases' => (int)$d['bases'],
            'spend' => $spend,
            'spend_per_100' => $cur > 0 && $spend !== null ? round($spend / $cur * 100, 2) : null,
        ];
    }

    /** Marketing spend (actual cost) in the window, for the division filter only. */
    private static function spend(array $f, string $from, string $to): ?float
    {
        $division = self::division($f);
        if ($division === 'unmapped') {
            return null;
        }
        /* Spend is recorded by division only; against a DSM's or a product's sales it would mean nothing. */
        foreach (self::FILTERS as $col) {
            if (isset($f[$col]) && is_scalar($f[$col]) && trim((string)$f[$col]) !== '') {
                return null;
            }
        }
        $p = [$from, $to];
        $sql = 'SELECT COALESCE(SUM(actual_cost),0) FROM activities WHERE deleted_at IS NULL AND ' . Sbu::sql()
            . ' AND COALESCE(executed_date, planned_date) BETWEEN ? AND ?';
        if (is_int($division)) {
            $sql .= ' AND division_id = ?';
            $p[] = $division;
        }
        return (float)self::q($sql, $p)->fetchColumn();
    }

    public static function trend(array $f, array $w, ?string $grain = null): array
    {
        $grain = $grain ?? $w['grain'];
        $bucket = $grain === 'day' ? 'l.sale_date' : "DATE_FORMAT(l.sale_date, '%Y-%m')";
        $lyBucket = $grain === 'day' ? 'DATE_ADD(l.sale_date, INTERVAL 1 YEAR)' : "DATE_FORMAT(DATE_ADD(l.sale_date, INTERVAL 1 YEAR), '%Y-%m')";

        $series = static function (string $expr, string $from, string $to, bool $filtered) use ($f): array {
            $p = [Sbu::id(), $from, $to];
            $where = $filtered ? self::filters($f, $p) : '';
            $rows = self::q("SELECT $expr AS k, SUM(l.net_sales) AS v FROM sales_daily_lines l WHERE l.sbu_id = ? AND l.sale_date BETWEEN ? AND ? $where GROUP BY k", $p)->fetchAll();
            return array_column($rows, 'v', 'k');
        };

        $cur = $series($bucket, $w['from'], $w['to'], true);
        $ly = $series($lyBucket, $w['ly_from'], $w['ly_to'], true);
        $curLoaded = $series($bucket, $w['from'], $w['to'], false);
        $lyLoaded = $series($lyBucket, $w['ly_from'], $w['ly_to'], false);

        return self::trendRows($w, $grain, $cur, $ly, $curLoaded, $lyLoaded);
    }

    /** Buckets for a window from already-summed maps: null where the unit has no sales loaded. */
    private static function trendRows(array $w, string $grain, array $cur, array $ly, array $curLoaded, array $lyLoaded): array
    {
        $out = [];
        $d = new DateTimeImmutable($w['from']);
        $end = new DateTimeImmutable($w['to']);
        if ($grain === 'month') {
            $d = $d->modify('first day of this month');
        }
        while ($d <= $end) {
            $k = $grain === 'day' ? $d->format('Y-m-d') : $d->format('Y-m');
            $out[] = [
                'key' => $k,
                'label' => $grain === 'day' ? $d->format('j M') : $d->format('M y'),
                'value' => array_key_exists($k, $curLoaded) ? round((float)($cur[$k] ?? 0), 2) : null,
                'value_ly' => array_key_exists($k, $lyLoaded) ? round((float)($ly[$k] ?? 0), 2) : null,
            ];
            $d = $grain === 'day' ? $d->modify('+1 day') : $d->modify('+1 month');
        }
        return self::shape($out, $grain, $w);
    }

    /**
     * Growth shape of a trend: change on the previous bucket, moving average,
     * running totals against last year, and a fitted slope that says whether
     * the curve is rising. A month cut short by the period (the current
     * month, say) is marked partial and kept out of every growth figure, so a
     * half month never reads as a collapse.
     */
    private static function shape(array $out, string $grain, array $w): array
    {
        foreach ($out as &$r) {
            if ($grain === 'month') {
                $start = $r['key'] . '-01';
                $end = (new DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');
                $r['partial'] = $start < $w['from'] || $end > $w['to'];
            } else {
                $r['partial'] = false;
            }
        }
        unset($r);
        $window = $grain === 'day' ? 7 : 3;
        $full = array_map(static fn($r) => $r['partial'] ? null : $r['value'], $out);
        $mom = CementSheetRoiMath::changes($full);
        $ma = CementSheetRoiMath::moving($full, $window);
        $cum = 0.0;
        $cumLy = 0.0;
        $lyOk = true;
        foreach ($out as $i => &$r) {
            $r['mom'] = $mom[$i] === null ? null : round($mom[$i] * 100, 1);
            $r['ma'] = $ma[$i] === null ? null : round($ma[$i], 2);
            $g = $r['partial'] ? null : CementSheetRoiMath::uplift($r['value'], $r['value_ly']);
            $r['yoy'] = $g === null ? null : round($g * 100, 1);
            $cum += (float)($r['value'] ?? 0);
            $lyOk = $lyOk && $r['value_ly'] !== null;
            $cumLy += (float)($r['value_ly'] ?? 0);
            $r['cum'] = round($cum, 2);
            $r['cum_ly'] = $lyOk ? round($cumLy, 2) : null;
        }
        unset($r);
        $s = CementSheetRoiMath::slope($full);
        $ly = CementSheetRoiMath::slope(array_map(static fn($r) => $r['partial'] ? null : $r['value_ly'], $out));
        return ['grain' => $grain, 'rows' => $out, 'ma_window' => $window,
            'summary' => ['direction' => $s['direction'], 'slope_pct' => $s['pct'] === null ? null : round($s['pct'] * 100, 2),
                'r2' => $s['r2'] === null ? null : round($s['r2'], 2), 'points' => $s['points'],
                'ly_direction' => $ly['direction'], 'ly_slope_pct' => $ly['pct'] === null ? null : round($ly['pct'] * 100, 2)]];
    }

    /**
     * Every team side by side (Tiger, Lion ...) over the same window and
     * filters. The page's own team filter is ignored here on purpose.
     */
    public static function teams(array $f): array
    {
        $span = self::span();
        if (!$span['last_day']) {
            return ['available' => false];
        }
        $w = self::window($f, $span);
        $loaded = self::loaded($w);
        unset($f['team']);
        $grain = $w['grain'];
        $sbu = Sbu::id();

        /* 1. Totals per team: this period, previous period, last year. */
        $rows = self::decorate(self::compare($f, $w, 'l.team', '', 'cur DESC'), $loaded);

        /* 2-3. Buckets per team for this period and last year, plus which buckets hold any data at all. */
        $bucket = $grain === 'day' ? 'l.sale_date' : "DATE_FORMAT(l.sale_date, '%Y-%m')";
        $lyBucket = $grain === 'day' ? 'DATE_ADD(l.sale_date, INTERVAL 1 YEAR)' : "DATE_FORMAT(DATE_ADD(l.sale_date, INTERVAL 1 YEAR), '%Y-%m')";
        $byTeam = static function (string $expr, string $from, string $to) use ($f, $sbu): array {
            $p = [$sbu, $from, $to];
            $where = self::filters($f, $p);
            $out = [];
            foreach (self::q("SELECT l.team AS t, $expr AS k, SUM(l.net_sales) AS v FROM sales_daily_lines l
                              WHERE l.sbu_id = ? AND l.sale_date BETWEEN ? AND ? $where GROUP BY t, k", $p)->fetchAll() as $r) {
                $out[$r['t']][$r['k']] = $r['v'];
            }
            return $out;
        };
        $cur = $byTeam($bucket, $w['from'], $w['to']);
        $ly = $byTeam($lyBucket, $w['ly_from'], $w['ly_to']);
        $keys = static fn(string $expr, string $from, string $to): array => array_fill_keys(
            self::q("SELECT DISTINCT $expr FROM sales_daily_lines l WHERE l.sbu_id = ? AND l.sale_date BETWEEN ? AND ?", [$sbu, $from, $to])->fetchAll(PDO::FETCH_COLUMN), 1);
        $curLoaded = $keys($bucket, $w['from'], $w['to']);
        $lyLoaded = $keys($lyBucket, $w['ly_from'], $w['ly_to']);

        /* 4. Customer types per team. */
        $p = [$sbu, $w['from'], $w['to']];
        $where = self::filters($f, $p);
        $types = [];
        foreach (self::q("SELECT l.team AS t, l.customer_type AS name, SUM(l.net_sales) AS cur,
                                 COUNT(DISTINCT CASE WHEN l.net_sales > 0 THEN l.customer_code END) AS customers
                          FROM sales_daily_lines l WHERE l.sbu_id = ? AND l.sale_date BETWEEN ? AND ? $where
                          GROUP BY t, name ORDER BY cur DESC", $p)->fetchAll() as $r) {
            $types[$r['t']][] = ['name' => $r['name'], 'cur' => round((float)$r['cur'], 2), 'customers' => (int)$r['customers']];
        }

        /* 5. Base movers per team. */
        $movers = self::moverRows($f, $w, $loaded, 'l.team');

        $out = [];
        foreach ($rows as $k) {
            $team = (string)$k['name'];
            $tt = $types[$team] ?? [];
            $sum = array_sum(array_column($tt, 'cur'));
            foreach ($tt as &$ty) {
                $ty['share'] = $sum > 0 ? round($ty['cur'] / $sum * 100, 1) : null;
            }
            unset($ty);
            $out[] = [
                'team' => $team === '' ? 'No team' : $team, 'key' => $team,
                'kpi' => ['cur' => $k['cur'], 'prev' => $k['prev'], 'ly' => $k['ly'],
                    'growth_prev' => $k['growth_prev'], 'growth_ly' => $k['growth_ly'], 'share' => $k['share'],
                    'customers' => $k['customers'], 'customers_prev' => $k['customers_prev'],
                    'per_customer' => $k['customers'] ? round($k['cur'] / $k['customers'], 2) : null],
                'trend' => self::trendRows($w, $grain, $cur[$team] ?? [], $ly[$team] ?? [], $curLoaded, $lyLoaded),
                'types' => array_slice($tt, 0, 8),
                'movers' => self::pickMovers($movers[$team] ?? [], $loaded, 5),
            ];
        }
        return ['available' => true, 'window' => $w, 'loaded' => $loaded, 'teams' => $out,
            'total' => round(array_sum(array_map(static fn($r) => (float)$r['cur'], $rows)), 2)];
    }

    /** Net sales per base for this period and the previous one only (a narrower scan than compare()). */
    private static function moverRows(array $f, array $w, array $loaded, ?string $split = null): array
    {
        if (!$loaded['prev']) {
            return [];
        }
        $p = [$w['from'], $w['to'], $w['prev_from'], $w['prev_to'], Sbu::id(), $w['prev_from'], $w['to']];
        $where = self::filters($f, $p);
        $splitSel = $split ? "$split AS s," : "'' AS s,";
        $rows = self::q("SELECT $splitSel l.base AS name, MAX(l.asm) AS parent,
                    SUM(CASE WHEN l.sale_date BETWEEN ? AND ? THEN l.net_sales ELSE 0 END) AS cur,
                    SUM(CASE WHEN l.sale_date BETWEEN ? AND ? THEN l.net_sales ELSE 0 END) AS prev
                 FROM sales_daily_lines l WHERE l.sbu_id = ? AND l.sale_date BETWEEN ? AND ? $where
                 GROUP BY s, l.base", $p)->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[$r['s']][] = $r;
        }
        return $out;
    }

    private static function pickMovers(array $rows, array $loaded, int $n): array
    {
        if (!$loaded['prev']) {
            return ['up' => [], 'down' => [], 'available' => false];
        }
        $up = [];
        $down = [];
        foreach ($rows as $r) {
            $cur = (float)$r['cur'];
            $prev = (float)$r['prev'];
            $x = ['name' => $r['name'], 'parent' => $r['parent'], 'cur' => round($cur, 2), 'prev' => round($prev, 2),
                'change' => round($cur - $prev, 2), 'growth_prev' => self::growth($cur, $prev)];
            if ($x['change'] > 0) $up[] = $x;
            elseif ($x['change'] < 0) $down[] = $x;
        }
        usort($up, static fn($a, $b) => $b['change'] <=> $a['change']);
        usort($down, static fn($a, $b) => $a['change'] <=> $b['change']);
        return ['up' => array_slice($up, 0, $n), 'down' => array_slice($down, 0, $n), 'available' => true,
            'rising' => count($up), 'falling' => count($down), 'bases' => count($rows)];
    }

    /** Bases that gained and lost the most against the previous period of the same length. */
    public static function movers(array $f, array $w, array $loaded, int $n = 8): array
    {
        return self::pickMovers(self::moverRows($f, $w, $loaded)[''] ?? [], $loaded, $n);
    }

    private static function breakdown(array $f, array $w, array $loaded, string $expr, int $limit = 50): array
    {
        return self::decorate(self::compare($f, $w, $expr, '', 'cur DESC', $limit), $loaded);
    }

    public static function drill(array $f, array $w, array $loaded, string $level): array
    {
        if ($level === 'customer') {
            $rows = self::compare($f, $w, 'l.customer_code',
                'MAX(l.customer_name) AS customer_name, MAX(l.customer_type) AS customer_type, MAX(l.base) AS base_name, MAX(l.asm) AS asm_name,',
                'cur DESC', 300);
        } else {
            $parent = ['sales_head' => "''", 'dsm' => 'MAX(l.sales_head)', 'asm' => 'MAX(l.dsm)', 'base' => 'MAX(l.asm)'][$level];
            $rows = self::compare($f, $w, 'l.' . $level, "$parent AS parent,", 'cur DESC', 500);
        }
        $total = (float)(self::compare($f, $w, null)[0]['cur'] ?? 0);

        $path = [];
        foreach (['sales_head', 'dsm', 'asm', 'base'] as $col) {
            if (isset($f[$col]) && trim((string)$f[$col]) !== '') {
                $path[] = ['key' => $col, 'name' => trim((string)$f[$col])];
            }
        }

        return ['level' => $level, 'path' => $path, 'rows' => self::decorate($rows, $loaded, $total), 'truncated' => count($rows) >= ($level === 'customer' ? 300 : 500)];
    }

    /** Sales by marketing division through the base mapping, laid beside marketing spend. */
    public static function divisions(array $f, array $w, array $loaded): array
    {
        $rows = self::compare($f, $w, 'COALESCE(bd.division_id, 0)', '', 'cur DESC', 0,
            'sales_daily_lines l LEFT JOIN ' . self::baseMap() . ' bd ON bd.base = l.base');
        $byId = [];
        foreach (self::decorate($rows, $loaded) as $r) {
            $byId[(int)$r['name']] = $r;
        }

        $p = [$w['from'], $w['to']];
        $spend = self::q(
            'SELECT division_id, SUM(actual_cost) AS spend, COUNT(*) AS activities FROM activities
             WHERE deleted_at IS NULL AND ' . Sbu::sql() . ' AND COALESCE(executed_date, planned_date) BETWEEN ? AND ?
             GROUP BY division_id',
            $p
        )->fetchAll();
        $spendBy = [];
        foreach ($spend as $s) {
            $spendBy[(int)$s['division_id']] = $s;
        }

        $scope = self::division($f);
        $hierarchyFiltered = false;
        foreach (self::FILTERS as $col) {
            if (isset($f[$col]) && trim((string)$f[$col]) !== '') {
                $hierarchyFiltered = true;
            }
        }

        $out = [];
        /* Geographic divisions only, as on the dashboard: "National" spend has no place to sell. */
        $divisions = self::q('SELECT id, name FROM divisions WHERE status = \'ACTIVE\' AND is_geographic = 1 AND ' . Sbu::sql() . ' ORDER BY sort_order, name')->fetchAll();
        foreach ($divisions as $d) {
            $id = (int)$d['id'];
            if ($scope === 'unmapped' || (is_int($scope) && $scope !== $id)) {
                continue;
            }
            $s = $byId[$id] ?? null;
            $sp = isset($spendBy[$id]) ? (float)$spendBy[$id]['spend'] : 0.0;
            if (!$s && (!$sp || $hierarchyFiltered)) {
                continue;
            }
            $cur = $s ? (float)$s['cur'] : 0.0;
            $out[] = [
                'division_id' => $id, 'name' => $d['name'],
                'cur' => $s ? $s['cur'] : 0, 'share' => $s['share'] ?? null, 'ly' => $s['ly'] ?? null,
                'growth_prev' => $s['growth_prev'] ?? null, 'growth_ly' => $s['growth_ly'] ?? null,
                'customers' => $s['customers'] ?? 0,
                'spend' => round($sp, 2), 'activities' => isset($spendBy[$id]) ? (int)$spendBy[$id]['activities'] : 0,
                'spend_per_100' => $cur > 0 && !$hierarchyFiltered ? round($sp / $cur * 100, 2) : null,
                'has_sales' => $s !== null,
            ];
        }
        if (isset($byId[0]) && ($scope === null || $scope === 'unmapped')) {
            {
                $out[] = ['division_id' => 'unmapped', 'name' => 'Not mapped to a division', 'cur' => $byId[0]['cur'],
                    'share' => $byId[0]['share'], 'ly' => $byId[0]['ly'], 'growth_prev' => $byId[0]['growth_prev'],
                    'growth_ly' => $byId[0]['growth_ly'], 'customers' => $byId[0]['customers'],
                    'spend' => null, 'activities' => null, 'spend_per_100' => null, 'has_sales' => true];
            }
        }
        return ['rows' => $out, 'spend_comparable' => !$hierarchyFiltered];
    }

    /** Filter lists: the hierarchy as tuples so the page can cascade the selects. */
    public static function options(): array
    {
        $sbu = Sbu::id();
        return [
            'hierarchy' => self::q('SELECT team, sales_head, dsm, asm, base FROM sales_daily_lines WHERE sbu_id = ? GROUP BY team, sales_head, dsm, asm, base ORDER BY sales_head, dsm, asm, base LIMIT 5000', [$sbu])->fetchAll(),
            'customer_types' => self::q('SELECT DISTINCT customer_type FROM sales_daily_lines WHERE sbu_id = ? ORDER BY customer_type', [$sbu])->fetchAll(PDO::FETCH_COLUMN),
            'product_groups' => self::q("SELECT DISTINCT product_group FROM sales_daily_lines WHERE sbu_id = ? AND product_group <> '' ORDER BY product_group", [$sbu])->fetchAll(PDO::FETCH_COLUMN),
            'divisions' => self::q('SELECT id, name FROM divisions WHERE status = \'ACTIVE\' AND is_geographic = 1 AND ' . Sbu::sql() . ' ORDER BY sort_order, name')->fetchAll(),
            'span' => self::span(),
        ];
    }

    /* ============================================================
       DASHBOARD
    ============================================================ */

    public static function dashboard(array $f): array
    {
        $span = self::span();
        if (!$span['last_day']) {
            return ['available' => false];
        }
        /* The dashboard's year, cut at the last day that has sales. A `year`
           parameter picks an earlier loaded year instead of the newest one. */
        $last = $span['last_day'];
        $year = self::year($f);
        $anchor = $year !== null ? sprintf('%04d', $year) : substr($last, 0, 4);
        $from = self::day($f['from'] ?? null)?->format('Y-m-d') ?? $anchor . '-01-01';
        $to = self::day($f['to'] ?? null)?->format('Y-m-d') ?? min($last, $anchor . '-12-31');
        if ($to > $last) {
            $to = $last;
        }
        if ($to < $from) {
            return ['available' => true, 'span' => $span, 'in_range' => false];
        }
        $filters = ['division_id' => $f['division_id'] ?? ''];
        $w = self::window(['from' => $from, 'to' => $to], $span);
        $loaded = self::loaded($w);

        /* Month to date: the last loaded month so far, against the same days of the month before. */
        $lastDay = new DateTimeImmutable($to);
        $mFrom = $lastDay->modify('first day of this month');
        $pmFrom = $mFrom->modify('-1 month');
        $pmTo = $pmFrom->modify('+' . ((int)$lastDay->format('j') - 1) . ' days');
        if ($pmTo->format('m') !== $pmFrom->format('m')) {
            $pmTo = $pmFrom->modify('last day of this month');
        }
        $mw = ['from' => $mFrom->format('Y-m-d'), 'to' => $to, 'prev_from' => $pmFrom->format('Y-m-d'), 'prev_to' => $pmTo->format('Y-m-d'),
            'ly_from' => $mFrom->modify('-1 year')->format('Y-m-d'), 'ly_to' => $lastDay->modify('-1 year')->format('Y-m-d')];
        $mw['scan_from'] = min($mw['prev_from'], $mw['ly_from']);
        $mLoaded = self::loaded($mw);
        $m = self::compare($filters, $mw, null)[0];

        return [
            'available' => true, 'in_range' => true, 'span' => $span, 'window' => $w, 'loaded' => $loaded,
            'kpi' => self::kpi($filters, $w, $loaded),
            'mtd' => [
                'label' => $mFrom->format('M Y') . ' to ' . $lastDay->format('j M'),
                'cur' => round((float)$m['cur'], 2),
                'prev' => $mLoaded['prev'] ? round((float)$m['prev'], 2) : null,
                'growth_prev' => self::growth((float)$m['cur'], $mLoaded['prev'] ? (float)$m['prev'] : null),
                'prev_label' => $pmFrom->format('j M') . ' – ' . $pmTo->format('j M'),
            ],
            /*
             * The trend's buckets.
             *
             * This was pinned to 'month', so the panel drew twelve bars a
             * year however the sales arrived -- and said "Net sales by
             * month" over a figure that came from a file of individual
             * days. The daily shape is the one that shows a dead week or a
             * month carried by its last three days, so it is offered, and
             * the labels follow whichever is chosen rather than being
             * written into the page. Month stays the default: a year at
             * daily grain is 300-odd bars and nobody reads that first.
             */
            'trend' => self::trend($filters, $w, ($f['grain'] ?? '') === 'day' ? 'day' : 'month'),
            'dsms' => self::breakdown($filters, $w, $loaded, 'l.dsm', 8),
            'types' => self::breakdown($filters, $w, $loaded, 'l.customer_type', 8),

            /* The dashboard's sales section: who sells it, where, and what
               is moving. Every list is non-empty rows only, biggest first. */
            'heads' => self::breakdown($filters, $w, $loaded, 'l.sales_head', 8),
            /* Share of ALL sales, not of the ten shown. */
            'bases' => self::decorate(self::compare($filters, $w, 'l.base', '', 'cur DESC', 10), $loaded, (float)(self::compare($filters, $w, null)[0]['cur'] ?? 0)),
            'groups' => array_values(array_filter(
                self::breakdown($filters, $w, $loaded, 'l.product_group', 8),
                static fn(array $r): bool => trim((string)$r['name']) !== ''
            )),
            'divisions' => self::divisionTotals($filters, $w, $loaded),
            'movers' => self::movers($filters, $w, $loaded, 5),
            'customers_top' => self::topCustomers($filters, $w, $loaded, 10),
            'weekday' => self::weekday($filters, $w),
        ];
    }

    /**
     * Sales by marketing division for the dashboard, fast.
     *
     * divisions() joins every sales line to the base map on a
     * normalised name, which takes seconds on a year of lines. Here the
     * lines are summed per base first (a few hundred rows) and the base
     * map is applied in PHP, so the same totals come back in a fraction
     * of the time. Spend is marketing spend recorded in the division.
     */
    private static function divisionTotals(array $f, array $w, array $loaded): array
    {
        $byBase = self::compare($f, $w, 'l.base');

        $map = [];
        foreach (self::q(
            "SELECT bd.base, bd.division_id, d.name, d.is_geographic FROM sales_base_divisions bd
               JOIN divisions d ON d.id = bd.division_id
              WHERE bd.sbu_id = ? AND bd.division_id IS NOT NULL",
            [Sbu::id()]
        )->fetchAll() as $m) {
            $map[strtolower(str_replace(' ', '', (string)$m['base']))] = [(int)$m['division_id'], (string)$m['name'], (int)$m['is_geographic'] === 1];
        }

        $out = [];
        foreach ($byBase as $r) {
            $key = strtolower(str_replace(' ', '', (string)$r['name']));
            [$id, $name, $geo] = $map[$key] ?? [0, 'Not mapped to a division', false];
            $out[$id] ??= ['division_id' => $id ?: 'unmapped', 'name' => $name, 'geo' => $geo, 'cur' => 0.0, 'ly' => 0.0, 'prev' => 0.0];
            $out[$id]['cur']  += (float)$r['cur'];
            $out[$id]['ly']   += (float)$r['ly'];
            $out[$id]['prev'] += (float)$r['prev'];
        }

        $spend = [];
        foreach (self::q(
            'SELECT division_id, SUM(actual_cost) AS spend FROM activities
              WHERE deleted_at IS NULL AND ' . Sbu::sql() . ' AND COALESCE(executed_date, planned_date) BETWEEN ? AND ?
              GROUP BY division_id',
            [$w['from'], $w['to']]
        )->fetchAll() as $s) {
            $spend[(int)$s['division_id']] = (float)$s['spend'];
        }

        $total = array_sum(array_column($out, 'cur'));
        $rows  = [];
        foreach ($out as $id => $r) {
            if ($r['cur'] == 0.0) {
                continue;
            }
            $ly = $loaded['ly'] ? $r['ly'] : null;
            $sp = $id ? ($spend[$id] ?? 0.0) : null;
            $rows[] = [
                'division_id'   => $r['division_id'],
                'name'          => $r['name'],
                'geo'           => $r['geo'],
                'cur'           => round($r['cur'], 2),
                'ly'            => $ly === null ? null : round($ly, 2),
                'share'         => $total > 0 ? round($r['cur'] / $total * 100, 1) : null,
                'growth_ly'     => self::growth($r['cur'], $ly),
                'spend'         => $sp === null ? null : round($sp, 2),
                'spend_per_100' => $sp !== null && $r['cur'] > 0 ? round($sp / $r['cur'] * 100, 2) : null,
            ];
        }
        usort($rows, static fn($a, $b) => $b['cur'] <=> $a['cur']);

        return $rows;
    }

    /** Biggest customers in the window, with their base and share. */
    private static function topCustomers(array $f, array $w, array $loaded, int $n): array
    {
        $rows = self::compare($f, $w, 'l.customer_code',
            'MAX(l.customer_name) AS customer_name, MAX(l.base) AS base_name,', 'cur DESC', $n);
        $total = (float)(self::compare($f, $w, null)[0]['cur'] ?? 0);

        return self::decorate($rows, $loaded, $total);
    }

    /** Average net sales per selling day, by day of the week (Sat first, the working week here). */
    /**
     * Does this unit report by the day, or one total a month?
     *
     * The same test TerritoryRoiService uses, for the same reason: both
     * shapes are complete data, only the grain differs, and judging a
     * monthly feed by a daily feed's rules produces nonsense. Three or more
     * loaded months, most of them carrying no more than MONTHLY_MAX_DAYS
     * dated days, is a monthly feed. "Most" rather than "all", so one
     * day-level batch cannot flip a monthly unit.
     */
    public const MONTHLY_MAX_DAYS = 3;
    public const MONTHLY_SHARE = 0.8;

    private static ?string $feedGrain = null;
    private static ?int $feedGrainSbu = null;

    public static function feedGrain(): string
    {
        if (self::$feedGrain !== null && self::$feedGrainSbu === Sbu::id()) {
            return self::$feedGrain;
        }
        self::$feedGrainSbu = Sbu::id();
        try {
            $rows = self::q(
                "SELECT DATE_FORMAT(sale_date, '%Y-%m') AS m, COUNT(DISTINCT sale_date) AS d
                   FROM sales_daily_lines WHERE sbu_id = ? GROUP BY m",
                [Sbu::id()]
            )->fetchAll();
        } catch (Throwable $e) {
            return self::$feedGrain = 'day';
        }
        if (count($rows) < 3) {
            return self::$feedGrain = 'day';
        }
        $thin = 0;
        foreach ($rows as $r) {
            if ((int)$r['d'] <= self::MONTHLY_MAX_DAYS) $thin++;
        }
        return self::$feedGrain = $thin / count($rows) >= self::MONTHLY_SHARE ? 'month' : 'day';
    }

    private static function weekday(array $f, array $w): array
    {
        /* One dated row a month lands on whatever weekday the month began
           on, so a weekday breakdown of it is an accident, not a pattern. */
        if (self::feedGrain() === 'month') {
            return [];
        }
        $p = [Sbu::id(), $w['from'], $w['to']];
        $where = self::filters($f, $p);
        $rows = self::q(
            "SELECT DAYOFWEEK(d.sale_date) AS dow, COUNT(*) AS days, AVG(d.v) AS avg_value
               FROM (SELECT l.sale_date, SUM(l.net_sales) AS v
                       FROM sales_daily_lines l
                      WHERE l.sbu_id = ? AND l.sale_date BETWEEN ? AND ? $where
                      GROUP BY l.sale_date) d
              GROUP BY dow",
            $p
        )->fetchAll();

        $names = [7 => 'Sat', 1 => 'Sun', 2 => 'Mon', 3 => 'Tue', 4 => 'Wed', 5 => 'Thu', 6 => 'Fri'];
        $by = [];
        foreach ($rows as $r) {
            $by[(int)$r['dow']] = $r;
        }

        $out = [];
        foreach ($names as $dow => $label) {
            if (!isset($by[$dow])) {
                continue;
            }
            $out[] = ['day' => $label, 'days' => (int)$by[$dow]['days'],
                      'avg' => round((float)$by[$dow]['avg_value'], 2)];
        }

        return $out;
    }

    /** Sales by division id for a date range, for the spend-against-sales views. */
    public static function salesByDivision(string $from, string $to): array
    {
        $rows = self::q(
            "SELECT bd.division_id, SUM(l.net_sales) AS v FROM sales_daily_lines l
             JOIN " . self::baseMap() . " bd ON bd.base = l.base AND bd.division_id IS NOT NULL
             WHERE l.sbu_id = ? AND l.sale_date BETWEEN ? AND ? GROUP BY bd.division_id",
            [Sbu::id(), $from, $to]
        )->fetchAll();
        return array_map('floatval', array_column($rows, 'v', 'division_id'));
    }

    /* ============================================================
       EXPORT
    ============================================================ */

    /** CSV of the current drill level, exactly as filtered on screen. */
    public static function exportCsv(array $f): void
    {
        $span = self::span();
        if (!$span['last_day']) {
            throw new InvalidArgumentException('No sales loaded yet.');
        }
        $w = self::window($f, $span);
        $loaded = self::loaded($w);
        $level = in_array($f['level'] ?? '', self::LEVELS, true) ? (string)$f['level'] : self::defaultLevel($f);
        $d = self::drill($f, $w, $loaded, $level);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sales-' . $level . '-' . $w['from'] . '-to-' . $w['to'] . '.csv"');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        $head = $level === 'customer'
            ? ['Customer code', 'Customer name', 'Type', 'Base', 'ASM']
            : [ucwords(str_replace('_', ' ', $level)), 'Parent'];
        fputcsv($out, array_merge($head, ['Net sales ' . $w['from'] . ' to ' . $w['to'], 'Contribution %', 'Active customers',
            'Previous ' . $w['days'] . ' days', 'vs previous %', 'Same period last year', 'vs last year %']), ',', '"', '');
        foreach ($d['rows'] as $r) {
            $lead = $level === 'customer'
                ? [$r['name'], $r['customer_name'], $r['customer_type'], $r['base_name'], $r['asm_name']]
                : [$r['name'], $r['parent'] ?? ''];
            fputcsv($out, array_merge($lead, [$r['cur'], $r['share'], $r['customers'], $r['prev'], $r['growth_prev'], $r['ly'], $r['growth_ly']]), ',', '"', '');
        }
        fclose($out);
        exit;
    }

    /* ============================================================
       BASE -> DIVISION MAPPING
    ============================================================ */

    /**
     * Where a base belongs, read from what the sales team already sends.
     *
     * Three names arrive with every sales line, and each is tried in turn:
     *
     *   1. The base itself, as a territory name. Base names repeat across
     *      the country (there is a Sherpur in Bogura and one in Mymensingh),
     *      so a territory match is trusted only when the sales head or the
     *      DSM does not point at a different division. A disagreement is
     *      shown as a conflict and never applied automatically.
     *   2. The sales head, as a division name. Units like Cement Sheet
     *      organise sales by 'North Division' / 'East Total', which are
     *      their marketing divisions with a suffix -- an exact match, so
     *      every base under that head is mapped in one click.
     *   3. The DSM (zone) name, as a division name.
     *
     * A fuzzy candidate is only offered when it is close (>= 70%) and the
     * division is a real region: 'National' is never guessed, because it
     * matches every unrecognised name a little and none of them well.
     */
    private const SUGGEST_MIN_SCORE = 0.70;

    private static function suggest(string $base, string $dsm, string $salesHead, array $territoryDivision): array
    {
        $none = ['territory_id' => null, 'division_id' => null, 'method' => null, 'how' => null, 'conflict_division_id' => null, 'territory_candidate' => null];
        try {
            $byHead = self::divisionFromName($salesHead);
            $byDsm  = self::divisionFromName($dsm);

            /* The confident authority, if any: head first, then DSM. */
            $authority = null;
            foreach ([$byHead, $byDsm] as $d) {
                if ($d['id'] !== null && $d['how'] !== 'CANDIDATE') {
                    $authority = (int)$d['id'];
                    break;
                }
            }

            $t = CementSheetResolveService::resolve('TERRITORY', self::territoryName($base));
            if ($t['id'] && isset($territoryDivision[$t['id']])) {
                $byTerritory = $territoryDivision[$t['id']];
                $conflict = $authority !== null && $authority !== $byTerritory;
                return ['territory_id' => (int)$t['id'], 'division_id' => $byTerritory, 'method' => 'TERRITORY_NAME',
                    'how' => $conflict ? 'CONFLICT' : $t['how'], 'conflict_division_id' => $conflict ? $authority : null];
            }
            if ($byHead['id'] !== null && $byHead['how'] !== 'CANDIDATE') {
                return ['territory_id' => null, 'division_id' => (int)$byHead['id'], 'method' => 'SALES_HEAD_NAME', 'how' => $byHead['how'], 'conflict_division_id' => null];
            }
            if ($byDsm['id'] !== null && $byDsm['how'] !== 'CANDIDATE') {
                return ['territory_id' => null, 'division_id' => (int)$byDsm['id'], 'method' => 'DSM_NAME', 'how' => $byDsm['how'], 'conflict_division_id' => null];
            }
            foreach ([['SALES_HEAD_NAME', $byHead], ['DSM_NAME', $byDsm]] as [$method, $d]) {
                if ($d['id'] !== null) {
                    return ['territory_id' => null, 'division_id' => (int)$d['id'], 'method' => $method, 'how' => 'CANDIDATE', 'conflict_division_id' => null];
                }
            }
        } catch (Throwable $e) {
            /* A suggestion is a convenience; mapping still works by hand. */
        }
        return $none;
    }

    /**
     * Resolve a sales-hierarchy label ('North Division', 'East Total',
     * 'Khulna Zone') to one of this unit's geographic divisions.
     * Returns ['id' => int|null, 'how' => 'EXACT'|'ALIAS'|'CANDIDATE'|null].
     */
    private static function divisionFromName(string $label): array
    {
        $name = trim((string)preg_replace('/\([^)]*\)|\b(division|divisions|total|totals|zone|zones|region|regions|area|areas)\b/i', ' ', $label));
        $name = trim((string)preg_replace('/\s+/', ' ', $name));
        if ($name === '') {
            return ['id' => null, 'how' => null];
        }
        $geo = self::geographicDivisions();
        $d = CementSheetResolveService::resolve('DIVISION', $name);
        if ($d['id'] && isset($geo[(int)$d['id']])) {
            return ['id' => (int)$d['id'], 'how' => $d['how']];
        }
        foreach ($d['candidates'] ?? [] as $c) {
            $id = (int)($c['id'] ?? 0);
            if ($id && isset($geo[$id]) && (float)($c['score'] ?? 0) >= self::SUGGEST_MIN_SCORE) {
                return ['id' => $id, 'how' => 'CANDIDATE'];
            }
            break; /* Candidates are ranked; only the best one is worth showing. */
        }
        return ['id' => null, 'how' => null];
    }

    /** id => name of this unit's regional divisions -- the only valid mapping targets. */
    private static function geographicDivisions(): array
    {
        static $cache = null;
        if ($cache === null) {
            $rows = self::q("SELECT id, name FROM divisions WHERE is_geographic = 1 AND is_national = 0 AND status = 'ACTIVE' AND " . Sbu::sql())->fetchAll();
            $cache = array_column($rows, 'name', 'id');
        }
        return $cache;
    }

    private static function territoryDivisions(): array
    {
        $rows = self::q('SELECT t.id, t.division_id FROM territories t JOIN divisions d ON d.id = t.division_id AND d.is_geographic = 1 WHERE ' . Sbu::sql('t'))->fetchAll();
        return array_map('intval', array_column($rows, 'division_id', 'id'));
    }

    public static function bases(): array
    {
        $since = (new DateTimeImmutable('today'))->modify('-12 months')->format('Y-m-d');
        $rows = self::q(
            /* The lines are summed per base first (a few hundred rows) and
               the base map is matched to those -- not to every sales line,
               which took several seconds. */
            "SELECT l.base, MAX(l.asm) AS asm, MAX(l.dsm) AS dsm, MAX(l.sales_head) AS sales_head,
                    MAX(l.value_12m) AS value_12m, MAX(l.last_sale) AS last_sale,
                    bd.territory_id, bd.division_id, bd.method
             FROM (SELECT base, MAX(asm) AS asm, MAX(dsm) AS dsm, MAX(sales_head) AS sales_head,
                          SUM(CASE WHEN sale_date >= ? THEN net_sales ELSE 0 END) AS value_12m,
                          MAX(sale_date) AS last_sale
                     FROM sales_daily_lines WHERE sbu_id = ? GROUP BY base) l
             LEFT JOIN sales_base_divisions bd ON bd.sbu_id = ? AND LOWER(REPLACE(bd.base,' ','')) = LOWER(REPLACE(l.base,' ',''))
             GROUP BY l.base, bd.territory_id, bd.division_id, bd.method
             ORDER BY bd.division_id IS NOT NULL, value_12m DESC",
            [$since, Sbu::id(), Sbu::id()]
        )->fetchAll();
        $td = self::territoryDivisions();
        foreach ($rows as &$r) {
            $r['suggestion'] = $r['territory_id'] ? null : self::suggest((string)$r['base'], (string)$r['dsm'], (string)$r['sales_head'], $td);
            if ($r['suggestion'] && !$r['suggestion']['territory_id']) {
                /* No territory of this name yet: is there one that is nearly this name? */
                $r['suggestion']['territory_candidate'] = self::closestTerritory(self::territoryName((string)$r['base']));
            }
        }
        return $rows;
    }

    /**
     * Map a base to a division. A base IS a territory: the sales team's
     * base list is the territory list, so mapping never leaves a base
     * without one. Given a division and no territory, the base's own
     * territory is found by name (through the alias resolver) or created
     * under that division, and linked. A territory that already exists
     * under another division is moved to the chosen one -- the mapping
     * decision is the source of truth for where a base sits.
     *
     * A base that merely LOOKS like an existing territory (a hand-typed
     * spelling such as 'Rajshahi -1' against the feed's 'Rajshahi-1') is
     * not created as a duplicate: a very close match in the same division
     * is linked and the spelling confirmed as an alias; a close match
     * elsewhere is returned as needs_review with the candidate, and
     * nothing is saved until a person chooses to link or create.
     * $createIfClose is that person's answer: create anyway.
     *
     * Returns ['territory_id', 'division_id', 'territory_created',
     *          'territory_moved', 'needs_review' => bool, 'candidate' => ?array].
     */
    public static function mapBase(string $base, ?int $territoryId, ?int $divisionId, string $method = 'MANUAL', bool $createIfClose = false): array
    {
        $base = CementSheetSalesIntegrationService::text($base, 120, 'base');
        $created = false;
        $moved = false;
        if ($territoryId) {
            $t = self::q('SELECT t.name, d.id AS division_id FROM territories t LEFT JOIN divisions d ON d.id = t.division_id AND d.is_geographic = 1 WHERE t.id = ? AND ' . Sbu::sql('t'), [$territoryId])->fetch();
            if (!$t) {
                throw new InvalidArgumentException('That territory does not belong to this business unit.');
            }
            $divisionId = $divisionId ?: ($t['division_id'] ? (int)$t['division_id'] : null);
            /* A person linked this base to a territory by hand: remember the spelling, so the
               next upload and the next import resolve it without asking. */
            $name = self::territoryName($base);
            $r = CementSheetResolveService::resolve('TERRITORY', $name);
            if ((int)($r['id'] ?? 0) !== $territoryId) {
                CementSheetResolveService::confirm('TERRITORY', $name, $territoryId);
            }
        }
        if ($divisionId && !self::q('SELECT 1 FROM divisions WHERE id = ? AND is_geographic = 1 AND ' . Sbu::sql(), [$divisionId])->fetchColumn()) {
            throw new InvalidArgumentException('Choose a geographic division of this business unit.');
        }
        if (!$territoryId && $divisionId) {
            [$territoryId, $created, $moved, $candidate] = self::territoryForBase($base, $divisionId, $createIfClose);
            if (!$territoryId && $candidate) {
                return ['territory_id' => null, 'division_id' => $divisionId, 'territory_created' => false, 'territory_moved' => false,
                    'needs_review' => true, 'candidate' => $candidate];
            }
        }
        if (!$territoryId && !$divisionId) {
            self::q('DELETE FROM sales_base_divisions WHERE sbu_id = ? AND base = ?', [Sbu::id(), $base]);
        } else {
            self::q(
                'INSERT INTO sales_base_divisions (sbu_id, base, territory_id, division_id, method, updated_by) VALUES (?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE territory_id = VALUES(territory_id), division_id = VALUES(division_id), method = VALUES(method), updated_by = VALUES(updated_by)',
                [Sbu::id(), $base, $territoryId, $divisionId, $method, Auth::user()['id'] ?? null]
            );
        }
        Audit::log('SALES_BASE_MAP', 'sales_base', null, ['base' => $base, 'territory_id' => $territoryId, 'division_id' => $divisionId, 'method' => $method,
            'territory_created' => $created, 'territory_moved' => $moved]);
        return ['territory_id' => $territoryId, 'division_id' => $divisionId, 'territory_created' => $created, 'territory_moved' => $moved,
            'needs_review' => false, 'candidate' => null];
    }

    /** How to write a territory name from a base: underscores as spaces, single-spaced. */
    private static function territoryName(string $base): string
    {
        return trim((string)preg_replace('/\s+/', ' ', str_replace('_', ' ', $base)));
    }

    /** Above this a same-division spelling is linked without asking; above LINK_REVIEW_SCORE a person is asked. */
    private const LINK_AUTO_SCORE = 0.85;
    private const LINK_REVIEW_SCORE = 0.70;

    /**
     * The territory that stands for a base, under the given division.
     * Found by name (exact or confirmed alias, so 'Nawabganj_Dinajpur'
     * and 'Nawabganj Dinajpur' are one place), else the closest existing
     * spelling is considered, else created.
     *
     * Returns [territory_id, created, moved, candidate]. When territory_id
     * is null and candidate is set, the caller must ask before creating.
     */
    private static function territoryForBase(string $base, int $divisionId, bool $createIfClose): array
    {
        $name = self::territoryName($base);
        $r = CementSheetResolveService::resolve('TERRITORY', $name);
        if ($r['id']) {
            $id = (int)$r['id'];
            $row = self::q('SELECT division_id, status FROM territories WHERE id = ? AND ' . Sbu::sql(), [$id])->fetch();
            if (!$row) {
                return [null, false, false, null];
            }
            $moved = (int)$row['division_id'] !== $divisionId;
            if ($moved || $row['status'] !== 'ACTIVE') {
                self::q("UPDATE territories SET division_id = ?, status = 'ACTIVE' WHERE id = ? AND " . Sbu::sql(), [$divisionId, $id]);
                CementSheetResolveService::forgetMaster();
                if ($moved) {
                    Audit::log('TERRITORY_MOVE', 'territory', $id, ['from_division_id' => $row['division_id'], 'to_division_id' => $divisionId, 'base' => $base]);
                }
            }
            return [$id, false, $moved, null];
        }

        /* The district inside the base name, if this unit already has it. */
        $inside = self::containedTerritory($base);
        if ($inside) {
            CementSheetResolveService::confirm('TERRITORY', $name, $inside['id']);
            Audit::log('TERRITORY_ALIAS_AUTO', 'territory', $inside['id'], ['base' => $base, 'by' => 'base name contains the territory']);
            return [$inside['id'], false, false, null];
        }

        $c = self::closestTerritory($name);
        if ($c && !$createIfClose) {
            if ($c['score'] >= self::LINK_AUTO_SCORE && (int)$c['division_id'] === $divisionId) {
                /* Same place, same division, one character apart: link it and keep the spelling. */
                CementSheetResolveService::confirm('TERRITORY', $name, (int)$c['id'], (float)$c['score']);
                Audit::log('TERRITORY_ALIAS_AUTO', 'territory', (int)$c['id'], ['base' => $base, 'score' => $c['score']]);
                return [(int)$c['id'], false, false, null];
            }
            return [null, false, false, $c];
        }

        $id = CementSheetMasterService::createTerritory(['name' => $name, 'division_id' => $divisionId]);
        CementSheetResolveService::forgetMaster();
        self::$territoryIndex = [];
        return [$id, true, false, null];
    }

    /**
     * Words that name no place on their own. A territory called 'Sadar' or
     * 'North' must never swallow every base that happens to contain the word.
     */
    private const GENERIC_WORDS = ['sadar', 'north', 'south', 'east', 'west', 'central', 'zone', 'area',
        'region', 'division', 'total', 'sales', 'town', 'city', 'new', 'old', 'main'];

    /**
     * Territories per unit, with words, division and program count.
     * Keyed by unit id; rebuilt for a unit when one is added or removed.
     *
     * @var array<int, list<array>>
     */
    private static array $territoryIndex = [];

    /** The base name as words, lowercased: 'Nawabganj_Dinajpur' -> ['nawabganj','dinajpur']. */
    private static function words(string $name): array
    {
        $w = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(self::territoryName($name), 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY);
        return $w ?: [];
    }

    /**
     * An existing territory whose name sits inside the base name.
     *
     * Cement Sheet's bases are 'upazila_district': 'Nawabganj_Dinajpur',
     * 'Kaliganj_Satkhira', 'Piganj_Rangpur'. The programs, meanwhile, were
     * entered against the district territories -- Dinajpur, Satkhira,
     * Rangpur. Reading the district out of the base name is what puts the
     * two on the same territory, and it is exact rather than fuzzy: every
     * word of the territory name must appear in the base name.
     *
     * A territory made only of generic words, or of nothing longer than
     * three letters, is skipped: 'Sadar' would otherwise match half the
     * country. A territory carrying programs wins, then the longest name.
     */
    private static function containedTerritory(string $base): ?array
    {
        $bw = self::words($base);
        if (!$bw) {
            return null;
        }
        $best = null;
        foreach (self::territoryIndex() as $t) {
            $tw = $t['words'];
            /* Strictly inside: a territory with the base's full name is the base's
               own territory, not the district it sits in, and must never win. */
            if (!$tw || count($tw) >= count($bw)) {
                continue;
            }
            $real = false;
            foreach ($tw as $w) {
                if (!in_array($w, $bw, true)) {
                    continue 2;
                }
                if (mb_strlen($w) >= 4 && !in_array($w, self::GENERIC_WORDS, true)) {
                    $real = true;
                }
            }
            if (!$real) {
                continue;
            }
            /* The point is to meet the programs, so a territory carrying programs
               beats one that carries none; among equals the longer name wins. */
            $better = $best === null
                || ($t['programs'] > 0) > ($best['programs'] > 0)
                || (($t['programs'] > 0) === ($best['programs'] > 0) && count($tw) > count($best['words']));
            if ($better) {
                $best = $t;
            }
        }
        return $best;
    }

    /**
     * Kept per unit, not once.
     *
     * The query is scoped by Sbu::sql, so the rows are right; holding
     * them in one slot was what was wrong. Nothing in a page switches
     * unit halfway through, so this never showed -- but the weekly
     * report walks all four in one process, and the second unit would
     * have been handed the first one's territories under its own name.
     * Keyed by unit it cannot happen, and no caller has to remember to
     * clear anything.
     */
    private static function territoryIndex(): array
    {
        $sbu = Sbu::idOrNull() ?? 0;

        if (!isset(self::$territoryIndex[$sbu])) {
            $rows = self::q(
                "SELECT t.id, t.name, t.division_id, d.name AS division_name,
                        (SELECT COUNT(*) FROM activities a WHERE a.territory_id = t.id AND a.sbu_id = t.sbu_id) AS programs
                   FROM territories t
                   LEFT JOIN divisions d ON d.id = t.division_id
                  WHERE t.status = 'ACTIVE' AND " . Sbu::sql('t')
            )->fetchAll();
            self::$territoryIndex[$sbu] = [];
            foreach ($rows as $r) {
                self::$territoryIndex[$sbu][] = ['id' => (int)$r['id'], 'name' => (string)$r['name'],
                    'division_id' => $r['division_id'] ? (int)$r['division_id'] : null, 'division_name' => $r['division_name'],
                    'programs' => (int)$r['programs'], 'words' => self::words((string)$r['name'])];
            }
        }
        return self::$territoryIndex[$sbu];
    }

    /**
     * Point every mapped base at the territory its programs already use.
     *
     * Bases mapped before the district was read out of the base name got a
     * territory of their own -- 'Nawabganj Dinajpur' beside the existing
     * 'Dinajpur' the seminars were entered against. Sales sat on one, spend
     * on the other, and ROI could measure neither. This walks the mapped
     * bases, moves each to the contained district territory, remembers the
     * base spelling as an alias, and removes the territory it created if
     * nothing else points at it.
     *
     * Bases mapped by hand (method MANUAL) are never touched. Territories
     * entered by hand are never deleted: only ones carrying no programs,
     * locations, assets, partners or other bases go.
     *
     * Returns ['relinked' => n, 'removed' => n, 'unchanged' => n].
     */
    public static function relinkBases(): array
    {
        /* All or nothing: a failure half-way must not leave some bases moved
           and their old territories deleted while the rest stay put. */
        $result = Database::tx(function (): array {
            $relinked = 0;
            $removed = 0;
            $unchanged = 0;
            /* A base someone mapped by hand is their decision, not a guess to improve on:
               only rows the mapper itself wrote are moved. */
            $rows = self::q("SELECT base, territory_id FROM sales_base_divisions WHERE territory_id IS NOT NULL AND method <> 'MANUAL' AND " . Sbu::sql())->fetchAll();
            foreach ($rows as $r) {
                $base = (string)$r['base'];
                $old = (int)$r['territory_id'];
                $c = self::containedTerritory($base);
                if (!$c || $c['id'] === $old) {
                    $unchanged++;
                    continue;
                }
                self::q('UPDATE sales_base_divisions SET territory_id = ? WHERE sbu_id = ? AND base = ?', [$c['id'], Sbu::id(), $base]);
                CementSheetResolveService::confirm('TERRITORY', self::territoryName($base), $c['id']);
                $relinked++;
                if (self::removeUnusedTerritory($old)) {
                    $removed++;
                    /* Gone from the table, so gone from the index too -- a later
                       base must never be pointed at a territory that no longer
                       exists. The index is held per unit now, so the removal
                       reaches into this unit's list rather than the top level,
                       which holds units and not territories. */
                    $sbu = Sbu::idOrNull() ?? 0;

                    if (isset(self::$territoryIndex[$sbu])) {
                        self::$territoryIndex[$sbu] = array_values(array_filter(
                            self::$territoryIndex[$sbu],
                            static fn(array $t): bool => $t['id'] !== $old
                        ));
                    }

                    CementSheetResolveService::forgetMaster();
                }
            }
            return ['relinked' => $relinked, 'removed' => $removed, 'unchanged' => $unchanged];
        });
        CementSheetResolveService::forgetMaster();
        self::$territoryIndex = [];
        Audit::log('SALES_BASE_RELINK', 'sales_base', null, $result);
        return $result;
    }

    /** Delete a territory only when nothing at all points at it. Returns true when it went. */
    private static function removeUnusedTerritory(int $id): bool
    {
        $used = (int)self::q(
            'SELECT (SELECT COUNT(*) FROM activities WHERE territory_id = ?)
                  + (SELECT COUNT(*) FROM activity_locations WHERE territory_id = ?)
                  + (SELECT COUNT(*) FROM assets WHERE territory_id = ?)
                  + (SELECT COUNT(*) FROM trade_partners WHERE territory_id = ?)
                  + (SELECT COUNT(*) FROM sales_base_divisions WHERE territory_id = ?) AS used',
            [$id, $id, $id, $id, $id]
        )->fetchColumn();
        if ($used > 0) {
            return false;
        }
        self::q('UPDATE sales_org SET territory_id = NULL WHERE territory_id = ? AND ' . Sbu::sql(), [$id]);
        self::q('DELETE FROM value_aliases WHERE territory_id = ? AND ' . Sbu::sql(), [$id]);
        self::q('DELETE FROM territories WHERE id = ? AND ' . Sbu::sql(), [$id]);
        Audit::log('TERRITORY_DELETE', 'territory', $id, ['reason' => 'merged into the district territory its base belongs to']);
        return true;
    }

    /** The closest existing territory to a name, with its division, or null when nothing is close enough to matter. */
    private static function closestTerritory(string $name): ?array
    {
        try {
            $cands = CementSheetResolveService::candidates('TERRITORY', $name, 1);
        } catch (Throwable $e) {
            return null;
        }
        $top = $cands[0] ?? null;
        if (!$top || (float)$top['score'] < self::LINK_REVIEW_SCORE) {
            return null;
        }
        $row = self::q('SELECT t.division_id, d.name AS division_name FROM territories t LEFT JOIN divisions d ON d.id = t.division_id WHERE t.id = ? AND ' . Sbu::sql('t'), [(int)$top['id']])->fetch();
        return ['id' => (int)$top['id'], 'name' => (string)$top['name'], 'score' => (float)$top['score'],
            'division_id' => $row ? (int)$row['division_id'] : null, 'division_name' => $row['division_name'] ?? null];
    }

    /**
     * Apply exact and already-confirmed matches only. A fuzzy candidate
     * always waits for a person -- for the division and for the territory:
     * a base that looks like an existing territory elsewhere is left for
     * review rather than created twice.
     * Returns ['mapped' => n, 'territories_created' => n, 'review' => n].
     */
    public static function autoMap(): array
    {
        $n = 0;
        $created = 0;
        $review = 0;
        foreach (self::bases() as $b) {
            $s = $b['suggestion'];
            if ($s && $s['division_id'] && in_array($s['how'], ['EXACT', 'ALIAS'], true)) {
                $r = self::mapBase((string)$b['base'], $s['territory_id'], $s['division_id'], (string)$s['method']);
                if ($r['needs_review']) {
                    $review++;
                    continue;
                }
                $n++;
                if ($r['territory_created']) {
                    $created++;
                }
            }
        }
        return ['mapped' => $n, 'territories_created' => $created, 'review' => $review];
    }
}