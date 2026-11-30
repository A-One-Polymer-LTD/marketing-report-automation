<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of TerritoryRoiService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Roi\TerritoryRoiService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetTerritoryRoiService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to TerritoryRoiService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Territory sales impact of marketing programs.
 *
 * Answers, for every completed seminar: did net sales in the territory where
 * it ran go up, stay the same or go down afterwards — and did that happen
 * faster than the rest of the division?
 *
 *   Territory  = the sales bases mapped to the activity's territory
 *                (Sales Data -> Base mapping). An unmapped base whose name is
 *                exactly the territory name is used too, but flagged.
 *   Baseline   = 3 full months before the event month.
 *   Post       = 3 full months after it (the event month is excluded unless
 *                the program ran on day one).
 *   Control    = the other bases in the same division; the territory's
 *                baseline is grown by the control's own change and only the
 *                sales above that expectation count as incremental.
 *
 * This is the geography fallback from the design document, so confidence is
 * capped at Medium. A saved customer cohort on the cohort tab stays the
 * High-confidence method.
 *
 * Calculated live from monthly sums (one grouped query), so no cron is
 * needed and a newly uploaded day shows up on the next page load.
 */
final class CementSheetTerritoryRoiService
{
    /** Fewer sales days than this in a month is treated as a gap in a DAILY upload. */
    public const MIN_MONTH_DAYS = 15;
    /** A 30-day window needs at least this many sales days in a DAILY upload. */
    public const MIN_30_DAYS = 15;
    /** At or below this many dated rows a month, a unit is reporting monthly, not daily. */
    public const MONTHLY_MAX_DAYS = 3;
    /** Clean control needs at least this many bases with baseline sales. */
    public const MIN_CONTROL_BASES = 3;
    public const MAX_PROGRAMS = 1000;

    /**
     * Decision cut-offs, written down once so the screen, the export and the
     * calculation page cannot disagree -- and so nobody has to guess what
     * "Review" meant.
     *
     * Without a contribution margin there is no ROI, so the recommendation is
     * made on the uplift alone and can never be "Scale": scaling spend is a
     * money decision and needs the money figure.
     */
    public const SCALE_ROI = 0.50;

    /**
     * The three bases, in the order the design document prefers them.
     *
     *   seasonal  this year's growth less last year's own growth over the
     *             same calendar months. The default: it is the only one of
     *             the three that is not fooled by a seasonal quarter.
     *   pre_post  post 3 full months against pre 3 full months. The simplest
     *             to check by hand, and the document's stated main view.
     *   control   difference-in-differences against the rest of the division.
     *             Offered, never the default: "the rest of the division" is
     *             not a matched control, and on a monthly feed its own swings
     *             produced adjusted upliftss like -319.9% that said nothing
     *             about the program.
     */
    public const BASES = ['seasonal', 'pre_post', 'control'];

    /**
     * How far this year's baseline may sit from last year's before the two
     * stop being the same thing.
     *
     * The year-on-year adjustment assumes the prior-year months describe the
     * same set of sales. When a territory's baseline is a fraction of what it
     * was a year earlier -- Manikgonj ran at Tk 42 lakh a month in Apr-Jun
     * 2025 and Tk 5.7 lakh in Apr-Jun 2026 -- the bases underneath it have
     * almost certainly been remapped, and last year is describing a different
     * territory. The figure is still shown, because the drop may be real, but
     * it is flagged and confidence drops: a counterfactual built on different
     * sales is not evidence.
     */
    public const LY_LEVEL_BAND = 0.60;

    private static function basis(array $f): string
    {
        $b = (string)($f['basis'] ?? '');
        /* Links and bookmarks from the previous naming still work. */
        $b = ['unadjusted' => 'pre_post', 'primary' => 'seasonal', 'adjusted' => 'control'][$b] ?? $b;
        return in_array($b, self::BASES, true) ? $b : 'seasonal';
    }

    /**
     * Is this request allowed to turn sales into money?
     *
     * Gross profit and ROI need a contribution margin Finance owns, and a
     * margin that is wrong makes every return on the page wrong with it. So
     * the effectiveness views do not compute them at all: they answer "did
     * sales grow, and by how much more than last year". Only the ROI tab asks
     * for them, with the margin it is using named on screen.
     */
    private static function roiOn(array $f): bool
    {
        return !empty($f['roi']) && $f['roi'] !== '0';
    }

    private static array $ctx = [];

    private static function q(string $sql, array $p = []): PDOStatement
    {
        $s = Database::pdo()->prepare($sql);
        $s->execute($p);
        return $s;
    }

    /* ============================================================
       SHARED CONTEXT: loaded days, base -> territory, monthly sums
    ============================================================ */

    /** Lower-case, drop brackets, team words and punctuation: "Savar (Lion)" -> "savar". */
    public static function norm(string $s): string
    {
        $s = mb_strtolower($s);
        $s = (string)preg_replace('/\([^)]*\)/u', ' ', $s);
        $s = (string)preg_replace('/\b(lion|tiger|base|territory)\b/u', ' ', $s);
        $s = (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
        return trim((string)preg_replace('/\s+/', ' ', $s));
    }

    private static function team(array $f): string
    {
        $t = trim((string)($f['team'] ?? ''));
        return mb_strlen($t) > 60 ? '' : $t;
    }

    /** Loaded sales days for the unit, with certified no-sales days counted as loaded. */
    private static function days(): array
    {
        if (isset(self::$ctx['days'])) return self::$ctx['days'];
        $sbu = Sbu::id();
        $days = self::cache() ? self::$ctx['cache_days']
            : self::q('SELECT DISTINCT sale_date FROM sales_daily_lines WHERE sbu_id = ?', [$sbu])->fetchAll(PDO::FETCH_COLUMN);
        try {
            $cert = self::q('SELECT sales_day FROM sales_coverage WHERE sbu_id = ?', [$sbu])->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $cert = [];
        }
        $set = array_fill_keys(array_merge($days, $cert), true);
        ksort($set);
        $list = array_keys($set);
        $perMonth = [];
        foreach ($days as $d) {
            $m = substr($d, 0, 7);
            $perMonth[$m] = ($perMonth[$m] ?? 0) + 1;
        }
        return self::$ctx['days'] = [
            'set' => $set,
            'first' => $days ? min($days) : null,
            'last' => $days ? max($days) : null,
            'per_month' => $perMonth,
            'count' => count($days),
        ];
    }

    /**
     * Does this unit report sales monthly rather than daily?
     *
     * A Lion-style feed sends every invoice day, so a loaded month holds
     * 20-26 dates. Cement Sheet sends one dated row a month -- the month's
     * total. Both are complete data; only the shape differs. Judging a
     * monthly feed by a daily feed's rule would mark every month a gap and
     * leave the whole ROI screen empty, which is what it did.
     *
     * The test is the feed's own shape: three or more loaded months, and
     * most of them carrying no more than MONTHLY_MAX_DAYS dates. Most
     * rather than all, so one stray day-level batch cannot flip a monthly
     * unit back to the daily rule and empty its ROI screen again -- and so
     * one thin month at the start of a daily feed cannot do the reverse.
     */
    public const MONTHLY_SHARE = 0.8;

    private static function monthly(): bool
    {
        if (isset(self::$ctx['monthly'])) return self::$ctx['monthly'];
        $per = self::days()['per_month'];
        if (count($per) < 3) return self::$ctx['monthly'] = false;
        $thin = 0;
        foreach ($per as $n) {
            if ($n <= self::MONTHLY_MAX_DAYS) $thin++;
        }
        return self::$ctx['monthly'] = $thin / count($per) >= self::MONTHLY_SHARE;
    }

    /** Dated rows a month must carry before it counts -- one for a monthly feed. */
    private static function minMonthDays(): int
    {
        return self::monthly() ? 1 : self::MIN_MONTH_DAYS;
    }

    /**
     * complete | partial | gap | not_loaded | future
     * A month is complete when data exists after it (or its last day is loaded),
     * it is not the first month cut short, and it has enough sales days.
     */
    /**
     * A month can be loaded and still be missing most of its sales.
     *
     * monthState() asks whether a month has dated rows in it. That is not
     * the same question as whether it has its invoices. A1 Polymer's 2026
     * carried 264 of 304 days, so every month passed -- while holding
     * Tk 86 cr against 2025's Tk 574 cr. Jan-Sep 2026 were loaded at about
     * a seventh of normal and October at full volume, so a program with its
     * baseline in late 2025 and its post months in early 2026 compared a
     * complete quarter against a starved one and reported a collapse that
     * never happened: the unit's own Apr-Jun to Aug-Oct change was +227%,
     * while the page said -66%.
     *
     * So the unit's monthly totals are compared with each other. A month
     * holding less than THIN_SHARE of the median month is called thin: the
     * figure is still shown, because sales really can fall, but every
     * measurement that touches it is flagged and dropped to Low confidence.
     */
    public const THIN_SHARE = 0.25;

    /** Unit-wide net sales per month, one grouped query. */
    private static function unitMonths(): array
    {
        if (isset(self::$ctx['unit_months'])) return self::$ctx['unit_months'];
        try {
            $rows = self::cache()
                ? self::q('SELECT month AS m, SUM(net_sales) AS v FROM sales_base_month WHERE sbu_id = ? GROUP BY month', [Sbu::id()])->fetchAll()
                : self::q("SELECT DATE_FORMAT(sale_date, '%Y-%m') AS m, SUM(net_sales) AS v
                           FROM sales_daily_lines WHERE sbu_id = ? GROUP BY m", [Sbu::id()])->fetchAll();
        } catch (Throwable $e) {
            return self::$ctx['unit_months'] = [];
        }
        $out = [];
        foreach ($rows as $r) $out[(string)$r['m']] = (float)$r['v'];
        ksort($out);
        return self::$ctx['unit_months'] = $out;
    }

    /** ['Y-m' => ['value'=>, 'median'=>, 'share'=>]] for the under-loaded months. */
    private static function thinMonths(): array
    {
        if (isset(self::$ctx['thin'])) return self::$ctx['thin'];
        $m = self::unitMonths();
        /* Needs enough months to have a normal to compare against. */
        if (count($m) < 6) return self::$ctx['thin'] = [];
        $vals = array_values($m);
        sort($vals);
        $median = $vals[intdiv(count($vals), 2)];
        $out = [];
        if ($median > 0) {
            foreach ($m as $k => $v) {
                if ($v < $median * self::THIN_SHARE) {
                    $out[$k] = ['value' => $v, 'median' => $median, 'share' => $v / $median];
                }
            }
        }
        return self::$ctx['thin'] = $out;
    }

    private static function monthState(string $ym): string
    {
        $d = self::days();
        if (!$d['last']) return 'not_loaded';
        $start = $ym . '-01';
        $end = CementSheetRoiMath::date($start)->modify('last day of this month')->format('Y-m-d');
        if ($start > $d['last']) return 'future';
        $n = $d['per_month'][$ym] ?? 0;
        if ($n === 0) return 'not_loaded';
        /*
         * A monthly feed carries one dated row per month -- the month's
         * total, usually dated the 1st. Judged by the daily rule below,
         * the newest month is always "partial" (its one row sits before
         * the month's last day), and so is every window that includes
         * it. On Cement Sheet that marked 349 programs "baseline not
         * fully loaded" over months that were entirely loaded. A month
         * a monthly feed has sent is complete; the only open question
         * is whether the CURRENT calendar month's figure is final, and
         * that month is still in the future for any 3-month window that
         * matters, so it is left to the 'future' test above.
         */
        if (self::monthly()) {
            return $ym >= date('Y-m') ? 'partial' : 'complete';
        }
        if ($d['last'] < $end) return 'partial';
        /* A monthly feed is dated once a month, often on the last day, so the
           first-month-cut-short test only makes sense for a daily feed. */
        if (!self::monthly() && $d['first'] > CementSheetRoiMath::date($start)->modify('+3 days')->format('Y-m-d')) return 'partial';
        return $n >= self::minMonthDays() ? 'complete' : 'gap';
    }

    private static function windowLoaded(string $from, string $to): string
    {
        $d = self::days();
        if (!$d['last']) return 'not_loaded';
        /* A monthly feed carries one dated total a month, so no 30-day window
           can be read from it. The design rule is explicit: never turn missing
           sales into a number -- the immediate signal is simply not available
           for this unit, and the 3-month view carries the measurement. */
        if (self::monthly()) return 'not_loaded';
        $lastIncl = CementSheetRoiMath::date($to)->modify('-1 day')->format('Y-m-d');
        if ($lastIncl > $d['last']) return 'observing';
        if ($from < $d['first']) return 'not_loaded';
        $n = 0;
        for ($x = CementSheetRoiMath::date($from); $x->format('Y-m-d') < $to; $x = $x->modify('+1 day')) {
            if (isset($d['set'][$x->format('Y-m-d')])) $n++;
        }
        return $n >= self::MIN_30_DAYS ? 'complete' : 'gap';
    }

    /**
     * Monthly base x team totals, rebuilt only when the sales revision moves
     * (every upload batch bumps it). Without database/006 the page still
     * works, reading the ledger live.
     */
    private static function cache(): bool
    {
        if (isset(self::$ctx['cache'])) return self::$ctx['cache'];
        $sbu = Sbu::id();
        try {
            $rev = CementSheetSalesIntegrationService::revision($sbu);
            $st = self::q('SELECT revision, days_json FROM sales_base_month_state WHERE sbu_id = ?', [$sbu])->fetch();
            if ($st && (int)$st['revision'] === $rev) {
                self::$ctx['cache_days'] = json_decode((string)$st['days_json'], true) ?: [];
                return self::$ctx['cache'] = true;
            }
            if (!self::q('SELECT GET_LOCK(?, 0)', ['sales-base-month-' . $sbu])->fetchColumn()) {
                return self::$ctx['cache'] = false;
            }
            try {
                $days = self::q('SELECT DISTINCT sale_date FROM sales_daily_lines WHERE sbu_id = ? ORDER BY sale_date', [$sbu])->fetchAll(PDO::FETCH_COLUMN);
                Database::tx(function () use ($sbu, $rev, $days): void {
                    self::q('DELETE FROM sales_base_month WHERE sbu_id = ?', [$sbu]);
                    self::q("INSERT INTO sales_base_month (sbu_id, month, base, team, net_sales)
                             SELECT sbu_id, DATE_FORMAT(sale_date, '%Y-%m'), base, team, SUM(net_sales)
                             FROM sales_daily_lines WHERE sbu_id = ? GROUP BY sbu_id, DATE_FORMAT(sale_date, '%Y-%m'), base, team", [$sbu]);
                    self::q('INSERT INTO sales_base_month_state (sbu_id, revision, days_json, built_at) VALUES (?,?,?,NOW())
                             ON DUPLICATE KEY UPDATE revision = VALUES(revision), days_json = VALUES(days_json), built_at = NOW()',
                        [$sbu, $rev, json_encode($days)]);
                });
                self::$ctx['cache_days'] = $days;
                return self::$ctx['cache'] = true;
            } finally {
                self::q('SELECT RELEASE_LOCK(?)', ['sales-base-month-' . $sbu]);
            }
        } catch (Throwable $e) {
            return self::$ctx['cache'] = false;
        }
    }

    /** Every base that has sold, and the territory / division it belongs to. */
    private static function bases(): array
    {
        if (isset(self::$ctx['bases'])) return self::$ctx['bases'];

        $sbu = Sbu::id();

        $territories = self::q(
            'SELECT id, name, division_id FROM territories WHERE sbu_id = ?',
            [$sbu]
        )->fetchAll();

        $tById = [];
        $tByName = [];

        foreach ($territories as $t) {
            $id = (int)$t['id'];
            $tById[$id] = $t;
            $tByName[self::norm((string)$t['name'])][] = $id;
        }

        /*
         * Normalize sales_base_divisions keys.
         * Ispat has bases where the spelling/case/space differs between
         * sales_daily_lines and the mapping table.
         */
        $mapped = [];
        foreach (self::q(
            'SELECT base, territory_id, division_id
             FROM sales_base_divisions
             WHERE sbu_id = ?',
            [$sbu]
        )->fetchAll() as $m) {
            $mapped[self::norm((string)$m['base'])] = $m;
        }

        $names = self::cache()
            ? self::q('SELECT DISTINCT base FROM sales_base_month WHERE sbu_id = ?', [$sbu])->fetchAll(PDO::FETCH_COLUMN)
            : self::q('SELECT DISTINCT base FROM sales_daily_lines WHERE sbu_id = ?', [$sbu])->fetchAll(PDO::FETCH_COLUMN);

        $byTerritory = [];
        $territoryOf = [];
        $division = [];
        $how = [];
        $stats = ['total'=>count($names),'mapped'=>0,'name_match'=>0,'division_only'=>0,'unmatched'=>0];

        foreach ($names as $b) {
            $key = self::norm((string)$b);
            $m = $mapped[$key] ?? null;

            if ($m && !empty($m['territory_id'])) {
                $tid = (int)$m['territory_id'];
                $byTerritory[$tid][] = $b;
                $territoryOf[$b] = $tid;
                $division[$b] = $m['division_id']
                    ? (int)$m['division_id']
                    : (($tById[$tid]['division_id'] ?? null) ? (int)$tById[$tid]['division_id'] : null);
                $how[$b] = 'MAPPED';
                $stats['mapped']++;
                continue;
            }

            if ($m && !empty($m['division_id'])) {
                $division[$b] = (int)$m['division_id'];
                $how[$b] = 'DIVISION_ONLY';
                $stats['division_only']++;
                continue;
            }

            $ids = $tByName[$key] ?? [];
            /* "Dumuria_R", "Paikgasa-1", "Joypurhat Sadar": the same territory
               with the sales system's tag, number or "Sadar" on it. */
            if (count($ids) !== 1 && method_exists('CementSheetDailySalesService', 'placeCandidates')) {
                foreach (CementSheetDailySalesService::placeCandidates((string)$b) as $cand) {
                    $try = $tByName[self::norm($cand)] ?? [];
                    if (count($try) === 1) {
                        $ids = $try;
                        break;
                    }
                }
            }
            if (count($ids) === 1) {
                $tid = $ids[0];
                $byTerritory[$tid][] = $b;
                $territoryOf[$b] = $tid;
                $division[$b] = (int)$tById[$tid]['division_id'];
                $how[$b] = 'NAME';
                $stats['name_match']++;
                continue;
            }

            $how[$b] = 'UNMATCHED';
            $stats['unmatched']++;
        }

        self::$ctx['bases'] = [
            'names'=>$names,
            'by_territory'=>$byTerritory,
            'territory_of'=>$territoryOf,
            'division'=>$division,
            'how'=>$how,
            'stats'=>$stats
        ];

        return self::$ctx['bases'];
    }

    /** [base][team][Y-m] => net sales, loaded once per request for the whole range. */
    private static function matrix(string $from, string $to): array
    {
        $key = $from . '|' . $to;
        if (isset(self::$ctx['matrix'][$key])) return self::$ctx['matrix'][$key];
        $rows = self::cache()
            ? self::q('SELECT base, team, month AS m, net_sales AS v FROM sales_base_month WHERE sbu_id = ? AND month >= ? AND month < ?',
                [Sbu::id(), substr($from, 0, 7), substr($to, 0, 7)])->fetchAll()
            : self::q(
                "SELECT base, team, DATE_FORMAT(sale_date, '%Y-%m') AS m, SUM(net_sales) AS v
                 FROM sales_daily_lines WHERE sbu_id = ? AND sale_date >= ? AND sale_date < ?
                 GROUP BY base, team, m",
                [Sbu::id(), $from, $to]
            )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[$r['base']][$r['team']][$r['m']] = (float)$r['v'];
        }
        /* Remember what was read, so a month outside it is "not loaded", never 0. */
        $out["\0range"] = [substr($from, 0, 7), substr($to, 0, 7)];
        return self::$ctx['matrix'][$key] = $out;
    }

    /** Sum of a set of bases in one month; null when the month is not a complete month. */
    private static function monthSum(array $mx, array $bases, string $ym, string $team, bool $allowPartial = false): ?float
    {
        $state = self::monthState($ym);
        if ($state !== 'complete' && !($allowPartial && $state === 'partial')) return null;
        $range = $mx["\0range"] ?? null;
        if ($range && ($ym < $range[0] || $ym >= $range[1])) return null;
        $s = 0.0;
        foreach ($bases as $b) {
            if (!isset($mx[$b])) continue;
            if ($team === '') {
                foreach ($mx[$b] as $byMonth) $s += $byMonth[$ym] ?? 0.0;
            } else {
                $s += $mx[$b][$team][$ym] ?? 0.0;
            }
        }
        return $s;
    }

    private static function sumMonths(array $mx, array $bases, array $months, string $team): ?float
    {
        $s = 0.0;
        foreach ($months as $m) {
            $v = self::monthSum($mx, $bases, $m, $team);
            if ($v === null) return null;
            $s += $v;
        }
        return $s;
    }

    private static function daySum(array $bases, string $from, string $to, string $team): ?float
    {
        if (self::windowLoaded($from, $to) !== 'complete') return null;
        if (!$bases) return 0.0;
        $p = array_merge([Sbu::id(), $from, $to], $bases);
        $sql = 'SELECT COALESCE(SUM(net_sales),0) FROM sales_daily_lines WHERE sbu_id = ? AND sale_date >= ? AND sale_date < ? AND base IN ('
            . implode(',', array_fill(0, count($bases), '?')) . ')';
        if ($team !== '') {
            $sql .= ' AND team = ?';
            $p[] = $team;
        }
        return (float)self::q($sql, $p)->fetchColumn();
    }

    /* ============================================================
       PROGRAMS
    ============================================================ */

    private static function programs(array $f): array
    {
        $where = ["a.sbu_id = ?", "a.deleted_at IS NULL", "a.executed_date IS NOT NULL",
            "a.status IN ('COMPLETED','INSTALLED','PUBLISHED')",
            "(t.category = 'ENGAGEMENT' OR LOWER(t.name) LIKE '%seminar%' OR t.code LIKE 'SEM%' OR p.activity_id IS NOT NULL)"];
        $p = [Sbu::id()];
        $scope = Auth::divisionScope();
        if ($scope !== null) {
            $where[] = 'COALESCE(tr.division_id, a.division_id) = ?';
            $p[] = $scope;
        } elseif (!empty($f['division_id']) && ctype_digit((string)$f['division_id'])) {
            $where[] = 'COALESCE(tr.division_id, a.division_id) = ?';
            $p[] = (int)$f['division_id'];
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (!empty($f[$k])) {
                $where[] = "a.executed_date $op ?";
                $p[] = CementSheetRoiMath::date((string)$f[$k])->format('Y-m-d');
            }
        }
        if (!empty($f['type_id']) && ctype_digit((string)$f['type_id'])) {
            $where[] = 'a.activity_type_id = ?';
            $p[] = (int)$f['type_id'];
        }
        if (!empty($f['territory_id']) && ctype_digit((string)$f['territory_id'])) {
            $where[] = 'a.territory_id = ?';
            $p[] = (int)$f['territory_id'];
        }
        if (!empty($f['id']) && ctype_digit((string)$f['id'])) {
            $where[] = 'a.id = ?';
            $p[] = (int)$f['id'];
        }
        return self::q(
            'SELECT a.id, a.activity_code, a.title, a.executed_date, a.actual_cost, a.actual_quantity, a.division_id,
                    a.territory_id, a.venue, a.location, t.name AS type_name, tr.name AS territory_name,
                    COALESCE(tr.division_id, a.division_id) AS measure_division_id, d.name AS division_name,
                    p.cost AS approved_cost, p.margin AS approved_margin, p.finance_approved_by, p.finance_approved_at,
                    p.updated_at AS program_updated_at
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id AND t.sbu_id = a.sbu_id
             LEFT JOIN territories tr ON tr.id = a.territory_id AND tr.sbu_id = a.sbu_id
             LEFT JOIN divisions d ON d.id = COALESCE(tr.division_id, a.division_id)
             LEFT JOIN roi_programs p ON p.sbu_id = a.sbu_id AND p.activity_id = a.id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY a.executed_date DESC, a.id DESC LIMIT ' . (self::MAX_PROGRAMS + 1),
            $p
        )->fetchAll();
    }

    /** Every dated seminar in the unit (unfiltered), for overlap and clean-control checks. */
    private static function allPrograms(): array
    {
        if (isset(self::$ctx['all'])) return self::$ctx['all'];
        /* Programs without a territory count too: they are measured on their
           division, and they still overlap the window of anything else there. */
        return self::$ctx['all'] = self::q(
            "SELECT a.id, a.activity_code, a.executed_date, a.territory_id,
                    COALESCE(tr.division_id, a.division_id) AS measure_division_id
               FROM activities a
               JOIN activity_types t ON t.id = a.activity_type_id AND t.sbu_id = a.sbu_id
               LEFT JOIN territories tr ON tr.id = a.territory_id AND tr.sbu_id = a.sbu_id
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND a.executed_date IS NOT NULL
                AND (a.territory_id IS NOT NULL OR a.division_id IS NOT NULL)
                AND a.status IN ('COMPLETED','INSTALLED','PUBLISHED')
                AND (t.category = 'ENGAGEMENT' OR LOWER(t.name) LIKE '%seminar%' OR t.code LIKE 'SEM%')",
            [Sbu::id()]
        )->fetchAll();
    }

    /** Margin: Finance-approved on the program, else the page's what-if value, else .env. */
    /**
     * The contribution margin for one program, in this order:
     *
     *   1. A margin Finance approved on the program itself.
     *   2. Finance's unit economics for the months its extra sales were
     *      earned in (MarginService) -- the normal case, calculated from
     *      the Variable cost analyses figures, never typed as a constant.
     *   3. A figure typed on the page, only where Finance has entered
     *      nothing, and labelled as an assumption.
     *
     * With none of these, GP and ROI stay blank.
     */
    private static function recommend(string $status, ?float $roi, string $confidence, ?float $uplift, ?string $awaiting = null): string
    {
        return match (true) {
            $status === 'Observing' => 'Keep observing',
            /* Nothing is wrong with the data that exists; the months the
               program needs have simply not been uploaded yet. "Fix data"
               sent people looking for an error that was not there. */
            $status !== 'Ready' && $awaiting !== null => 'Upload sales to ' . $awaiting,
            $status !== 'Ready' => 'Fix data',
            /* With a margin: the money decision. */
            $roi !== null && $roi < 0 => 'Stop / fix',
            $roi !== null && $roi >= self::SCALE_ROI && $confidence !== 'Low' => 'Scale',
            $roi !== null => ($confidence === 'Low' ? 'Review' : 'Repeat'),
            /* Without one: the sales decision. Never "Scale" on sales alone. */
            $uplift !== null && $uplift < -CementSheetRoiMath::SAME_BAND => 'Stop / fix',
            $uplift !== null && $uplift > CementSheetRoiMath::SAME_BAND => ($confidence === 'Low' ? 'Review' : 'Repeat'),
            default => 'Review',
        };
    }

    /** The cut-offs above, as rows the calculation page and the export can print. */
    public static function cutoffs(bool $roiOn): array
    {
        $band = round(CementSheetRoiMath::SAME_BAND * 100, 1);
        return $roiOn
            ? [
                ['Scale', 'ROI >= ' . round(self::SCALE_ROI * 100) . '% and confidence is not Low',
                    'The return is large enough to put more money behind, on evidence strong enough to act on.'],
                ['Repeat', 'ROI >= 0% and confidence is not Low', 'It paid for itself. Run it again as it is.'],
                ['Review', 'ROI >= 0% but confidence is Low', 'The number is positive but the evidence is not strong enough to spend on.'],
                ['Stop / fix', 'ROI < 0%', 'The gross profit it created did not cover its cost.'],
            ]
            : [
                ['Repeat', 'uplift > +' . $band . '% and confidence is not Low', 'Sales grew by more than the flat band.'],
                ['Review', 'uplift within +/-' . $band . '%, or confidence is Low', 'No clear movement, or not enough evidence to call it.'],
                ['Stop / fix', 'uplift < -' . $band . '%', 'Sales fell after the program.'],
                ['Keep observing', 'the 3 post months are not all loaded', 'Too early to judge; the months are still arriving.'],
                ['Scale', 'not available without a contribution margin',
                    'Scaling spend is a money decision — enter a margin on the ROI tab to get it.'],
            ];
    }

    private static function margin(array $a, array $f, array $postMonths, string $eventMonth): array
    {
        /* The effectiveness views never price sales; only the ROI tab does. */
        if (!self::roiOn($f)) {
            return [null, 'Not applied — gross profit and ROI are calculated on the ROI tab, where the margin is chosen'];
        }
        $approved = !empty($a['finance_approved_by']) && ($a['program_updated_at'] ?? '') <= ($a['finance_approved_at'] ?? '');
        if ($approved && $a['approved_margin'] !== null) {
            return [(float)$a['approved_margin'], 'Finance approved on this program'];
        }
        [$m, $source] = CementSheetMarginService::forProgram($postMonths, $eventMonth);
        if ($m !== null) {
            return [$m, $source];
        }
        $page = $f['margin'] ?? '';
        if (is_numeric($page) && (float)$page > 0 && (float)$page <= 100) {
            return [(float)$page / 100, 'Assumed on screen — Finance has entered no unit economics'];
        }
        return [null, $source];
    }

    private static function cost(array $a): array
    {
        $approved = !empty($a['finance_approved_by']) && ($a['program_updated_at'] ?? '') <= ($a['finance_approved_at'] ?? '');
        if ($approved && $a['approved_cost'] !== null && (float)$a['approved_cost'] > 0) {
            return [(float)$a['approved_cost'], 'Finance approved'];
        }
        if ($a['actual_cost'] !== null && (float)$a['actual_cost'] > 0) {
            return [(float)$a['actual_cost'], 'Actual cost in the activity register'];
        }
        return [null, 'No cost recorded'];
    }

    /* ============================================================
       ONE PROGRAM
    ============================================================ */

    private static function measure(array $a, array $f, bool $detail): array
    {
        $team = self::team($f);
        $days = self::days();
        $bx = self::bases();
        $today = date('Y-m-d');
        $date = (string)$a['executed_date'];
        $flags = [];
        $tid = $a['territory_id'] ? (int)$a['territory_id'] : null;
        $div = $a['measure_division_id'] ? (int)$a['measure_division_id'] : null;

        /* Where the program ran. A unit that plans by division -- Cement Sheet
           runs its seminars against North / South / East / West, with no
           territory on the activity at all -- is measured on that division's
           bases, against the rest of the unit. A unit that plans by territory
           is measured on the territory's bases, against the rest of its
           division, which is the sharper comparison of the two. */
        $bases = $tid ? ($bx['by_territory'][$tid] ?? []) : [];
        $scope = $tid ? 'TERRITORY' : 'DIVISION';
        /* A territory the sales team has no base in -- Cement Sheet sells from
           upazila bases, and many of its seminars sit on a district territory
           none of those bases maps to -- is measured on its division, the same
           as a program with no territory at all, rather than thrown out. */
        $territoryEmpty = $tid && !$bases && $div;
        if ($territoryEmpty) {
            $scope = 'DIVISION';
        }
        if ($scope === 'DIVISION' && $div) {
            $bases = array_keys(array_filter($bx['division'], static fn($d) => $d === $div));
        }
        sort($bases);
        $nameMatched = array_values(array_filter($bases, static fn($b) => ($bx['how'][$b] ?? '') === 'NAME'));

        $w = CementSheetRoiMath::windows($date);
        $eventMonth = substr($date, 0, 7);
        $preMonths = CementSheetRoiMath::months($w['pre3'][0], $w['pre3'][1]);
        $postMonths = CementSheetRoiMath::months($w['post3'][0], $w['post3'][1]);
        $lyMonths = CementSheetRoiMath::months($w['prior_year'][0], $w['prior_year'][1]);
        /* Last year's baseline, so last year's own growth can be subtracted. */
        $lyPreMonths = CementSheetRoiMath::months($w['prior_year_pre'][0], $w['prior_year_pre'][1]);

        /* A sales base change inside the window -- two bases combined, one
           renamed or split (Sales Data › Base changes): the bases on both
           sides are read together before and after, so the change is not
           read as growth in one base and a collapse in the other. */
        $phases = [];
        if ($scope === 'TERRITORY' && $bases && class_exists('CementSheetBaseChangeService')) {
            [$bases, $phases] = CementSheetBaseChangeService::expand($bases, $bx['names'] ?? [], $preMonths[0] ?? null,
                $postMonths ? $postMonths[count($postMonths) - 1] : null);
            if ($phases) {
                /* One line for the whole change, not one per record. */
                $notes = array_values(array_unique(array_filter(array_map(static fn($c) => (string)$c['note'], $phases),
                    static fn($n) => $n !== '')));
                $flags[] = 'Territory change in this window (Sales Data › Base changes), read like-for-like on '
                    . implode(' + ', $bases) . ' — ' . implode(' · ', array_map(static fn($c) => $c['text'], $phases))
                    . ($notes ? ' · Note: ' . implode(' | ', $notes) : '');
            }
        } elseif ($scope === 'DIVISION' && $bases && class_exists('CementSheetBaseChangeService')) {
            /* Read on the whole division, so a change inside it is already
               like-for-like on both sides; it is named so nobody reads the
               restructure as growth or a drop. */
            [, $phases] = CementSheetBaseChangeService::expand($bases, $bx['names'] ?? [], $preMonths[0] ?? null,
                $postMonths ? $postMonths[count($postMonths) - 1] : null);
            if ($phases) {
                $n = count($phases);
                $flags[] = $n . ' sales territory change' . ($n === 1 ? '' : 's') . ' in this window (Sales Data › Base changes). '
                    . 'Measured on the whole division, so before and after cover the same area — '
                    . implode(' · ', array_map(static fn($c) => $c['text'], array_slice($phases, 0, 3))) . ($n > 3 ? ' · …' : '')
                    . (($phases[0]['note'] ?? '') !== '' ? ' · Note: ' . $phases[0]['note'] : '');
            }
        }

        $rangeFrom = CementSheetRoiMath::shift($eventMonth, -19) . '-01';
        $rangeTo = CementSheetRoiMath::shift($eventMonth, 7) . '-01';
        $mx = self::matrix(self::$ctx['range'][0] ?? $rangeFrom, self::$ctx['range'][1] ?? $rangeTo);

        [$cost, $costSource] = self::cost($a);
        [$margin, $marginSource] = self::margin($a, $f, $postMonths, $eventMonth);

        if (!$tid && !$div) $flags[] = 'No territory and no division on the activity — add one in the register';
        elseif (!$tid) $flags[] = 'Measured across ' . ($a['division_name'] ?? 'the division') . ' — no territory on the activity, so the whole division is the unit of measurement; confidence stays Low';
        elseif ($territoryEmpty) $flags[] = 'No sales base is mapped to ' . ($a['territory_name'] ?? 'this territory') . ', so it is measured across ' . ($a['division_name'] ?? 'its division') . '; map a base to the territory on Sales Data › Base mapping for a sharper read';
        elseif (!$bases) $flags[] = 'No sales base is mapped to ' . ($a['territory_name'] ?? 'this territory') . ' — map it on Sales Data › Base mapping';
        if (!$bases && $div && !$tid) $flags[] = 'No sales base is mapped to ' . ($a['division_name'] ?? 'this division') . ' — map bases on Sales Data › Base mapping';
        if ($nameMatched) $flags[] = 'Base matched by name only, not confirmed: ' . implode(', ', $nameMatched);
        if ($date > $today) $flags[] = 'Executed date is in the future — check the activity date';
        if (!$days['last']) $flags[] = 'No daily sales loaded yet';
        if ($cost === null) $flags[] = 'No program cost recorded';
        elseif ($costSource !== 'Finance approved') $flags[] = 'Cost not Finance approved';
        if ($margin === null) $flags[] = 'No contribution margin — enter one to see GP and ROI';

        /* Overlapping programs in the same territory inside the measurement window. */
        $winFrom = $w['pre3'][0];
        $winTo = $w['post3'][1];
        $overlap = [];
        $programmedTerritories = [];
        $programmedDivisions = [];
        foreach (self::allPrograms() as $o) {
            if ($o['executed_date'] < $winFrom || $o['executed_date'] >= $winTo || (int)$o['id'] === (int)$a['id']) continue;
            $same = $scope === 'TERRITORY'
                ? (int)$o['territory_id'] === $tid
                : (int)$o['measure_division_id'] === $div;
            if ($same) {
                $overlap[] = $o['activity_code'];
            } elseif ($o['territory_id']) {
                $programmedTerritories[(int)$o['territory_id']] = true;
            } elseif ($o['measure_division_id']) {
                /* A division-wide program contaminates its whole division as a control. */
                $programmedDivisions[(int)$o['measure_division_id']] = true;
            }
        }
        if ($overlap) {
            $flags[] = 'Other programs in this ' . ($scope === 'TERRITORY' ? 'territory' : 'division')
                . ' in the same window: ' . implode(', ', array_slice($overlap, 0, 6)) . (count($overlap) > 6 ? '…' : '');
        }

        /* Full-month evidence. */
        $pre = $bases ? self::sumMonths($mx, $bases, $preMonths, $team) : null;
        $post = $bases ? self::sumMonths($mx, $bases, $postMonths, $team) : null;
        $ly = $bases ? self::sumMonths($mx, $bases, $lyMonths, $team) : null;
        $lyPre = $bases ? self::sumMonths($mx, $bases, $lyPreMonths, $team) : null;
        $preAvg = $pre === null ? null : $pre / 3;
        $postAvg = $post === null ? null : $post / 3;
        $lyAvg = $ly === null ? null : $ly / 3;
        $lyPreAvg = $lyPre === null ? null : $lyPre / 3;

        /*
         * Is the baseline worth dividing by? Three months of Tk 53,445 are
         * not, and a percentage on them is noise with a decimal point. The
         * Taka change is still reported; only the ratio is withheld.
         */
        /*
         * Does this measurement rest on a month that is barely loaded? If so
         * the before/after comparison is between two different amounts of
         * data, not two quarters of trading.
         */
        $thinAll = self::thinMonths();
        $thinHere = [];
        foreach (['baseline' => $preMonths, 'post' => $postMonths, 'last year' => array_merge($lyPreMonths, $lyMonths)] as $label => $set) {
            foreach ($set as $m) {
                if (isset($thinAll[$m])) $thinHere[$m] = $label;
            }
        }
        if ($thinHere) {
            $worst = [];
            foreach ($thinHere as $m => $label) {
                $worst[] = date('M y', (int)strtotime($m . '-01')) . ' (' . $label . ', '
                    . round($thinAll[$m]['share'] * 100) . '% of a normal month)';
            }
            $flags[] = 'Sales are barely loaded for ' . implode(', ', array_slice($worst, 0, 4))
                . (count($worst) > 4 ? ' and ' . (count($worst) - 4) . ' more' : '')
                . ' — the unit\'s typical month is ' . self::tk($thinAll[array_key_first($thinHere)]['median'])
                . '. Before and after are being compared on different amounts of data, so this result is not trustworthy '
                . 'until those months are re-uploaded on Sales Data';
        }

        $material = CementSheetRoiMath::material($pre, 3);
        if ($pre !== null && !$material) {
            $flags[] = 'Baseline is only ' . number_format((float)$pre) . ' Tk over 3 months, under the '
                . number_format(CementSheetRoiMath::floor(3)) . ' Tk floor — percentages are withheld and the change is shown in Taka';
        }

        $postDone = 0;
        $postSoFar = 0.0;
        foreach ($postMonths as $m) {
            $v = $bases ? self::monthSum($mx, $bases, $m, $team) : null;
            if ($v === null) break;
            $postDone++;
            $postSoFar += $v;
        }
        $earlyAvg = $postDone > 0 ? $postSoFar / $postDone : null;

        /* Previous month, event month, next month. */
        $mPrev = CementSheetRoiMath::shift($eventMonth, -1);
        $mNext = CementSheetRoiMath::shift($eventMonth, 1);
        $prevMonth = $bases ? self::monthSum($mx, $bases, $mPrev, $team) : null;
        $eventValue = $bases ? self::monthSum($mx, $bases, $eventMonth, $team, true) : null;
        $nextMonth = $bases ? self::monthSum($mx, $bases, $mNext, $team) : null;

        /* 30-day windows. */
        $pre30 = $bases ? self::daySum($bases, $w['pre30'][0], $w['pre30'][1], $team) : null;
        $post30 = $bases ? self::daySum($bases, $w['post30'][0], $w['post30'][1], $team) : null;

        /* Control: the rest of the division, clean of other programmed territories when possible. */
        $control = null;
        if ($bases && ($div || $scope === 'DIVISION')) {
            $rest = [];
            $clean = [];
            foreach ($bx['division'] as $b => $d) {
                /* Control for a territory is the rest of its division; for a
                   division it is every other division in the unit. */
                $outside = $scope === 'TERRITORY' ? ($d === $div) : ($d !== null && $d !== $div);
                if (!$outside || in_array($b, $bases, true)) continue;
                $rest[] = $b;
                $bt = $bx['territory_of'][$b] ?? null;
                $dirty = ($bt !== null && isset($programmedTerritories[$bt]))
                    || ($d !== null && isset($programmedDivisions[$d]));
                if (!$dirty) $clean[] = $b;
            }
            $withBaseline = static function (array $set) use ($mx, $preMonths, $team): int {
                $n = 0;
                foreach ($set as $b) {
                    if (isset($mx[$b]) && (self::sumMonths($mx, [$b], $preMonths, $team) ?? 0) > 0) $n++;
                    if ($n >= self::MIN_CONTROL_BASES) break;
                }
                return $n;
            };
            $useClean = $withBaseline($clean) >= self::MIN_CONTROL_BASES;
            $set = $useClean ? $clean : $rest;
            $cPre = $set ? self::sumMonths($mx, $set, $preMonths, $team) : null;
            $cPost = $set ? self::sumMonths($mx, $set, $postMonths, $team) : null;
            $reliable = $set && $withBaseline($set) >= self::MIN_CONTROL_BASES && $cPre !== null && $cPre > 0;
            $control = ['bases' => count($set), 'clean' => $useClean, 'pre' => $cPre, 'post' => $cPost, 'reliable' => $reliable]
                + CementSheetRoiMath::controlAdjusted($pre, $post, $cPre, $cPost);
            if (!$reliable) {
                $flags[] = 'Fewer than ' . self::MIN_CONTROL_BASES . ' comparable bases '
                    . ($scope === 'TERRITORY' ? 'in the division' : 'outside this division') . ' — no control adjustment';
            } elseif (!$useClean) {
                $flags[] = 'Control includes ' . ($scope === 'TERRITORY' ? 'territories' : 'divisions') . ' that had their own programs';
            }
        } elseif ($bases) {
            $flags[] = 'Territory has no division — no control adjustment';
        }

        /*
         * Last year, like for like. The same three baseline months and the
         * same three post months, one year earlier, so last year's own
         * before -> after change is known and can be taken out.
         */
        $seasonal = CementSheetRoiMath::seasonal($pre, $post, $lyPre, $ly, 3);

        /*
         * Two ways the year-on-year adjustment can mislead, both named on the
         * row rather than quietly folded into the headline.
         */
        $lyShift = CementSheetRoiMath::material($lyPre, 3) ? CementSheetRoiMath::uplift($pre, $lyPre) : null;
        $lyComparable = $lyShift === null || abs($lyShift) <= self::LY_LEVEL_BAND;
        if (!$lyComparable) {
            $flags[] = 'Baseline is ' . ($lyShift > 0 ? 'up' : 'down') . ' '
                . number_format(abs($lyShift) * 100, 1) . '% on the same months last year ('
                . self::tk($pre) . ' against ' . self::tk($lyPre) . ') — too far apart to be the same set of sales. '
                . 'The sales bases for this territory have probably changed; record it on Sales Data › Base changes, '
                . 'because until then the year-on-year figure compares two different territories';
        }
        /* Subtracting a negative raises the claim. That is the formula working
           as intended, but only if last year was a normal year. */
        if (($seasonal['ly_uplift'] ?? null) !== null && $seasonal['ly_uplift'] < -CementSheetRoiMath::SAME_BAND) {
            $flags[] = 'The same months fell ' . number_format(abs($seasonal['ly_uplift']) * 100, 1)
                . '% last year, so taking last year out raises this program\'s figure rather than lowering it — '
                . 'worth confirming last year was normal before relying on it';
        }
        if (!$seasonal['reliable'] && $post !== null) {
            $flags[] = $lyPre === null || $ly === null
                ? 'Same months last year not loaded (' . $lyPreMonths[0] . '–' . end($lyMonths)
                  . ') — the year-on-year check cannot be made, so growth here is not separated from seasonality'
                : 'Last year\'s baseline is under the materiality floor — year-on-year adjustment not applied';
        }

        /* Three bases, all three computed, so the table can show them side by side. */
        $prePost = CementSheetRoiMath::returns($post, $pre, $margin, $cost)
            + ['uplift' => $material ? CementSheetRoiMath::uplift($postAvg, $preAvg) : null];
        $seasonalEcon = $seasonal['reliable']
            ? CementSheetRoiMath::economics($seasonal['incremental_sales'], $margin, $cost) + ['uplift' => $seasonal['uplift']]
            : null;
        $controlEcon = $control && $control['reliable'] && $control['incremental_sales'] !== null
            ? CementSheetRoiMath::economics($control['incremental_sales'], $margin, $cost)
              + ['uplift' => $material ? $control['adjusted_uplift'] : null]
            : null;

        /*
         * A whole division's change is not one program's doing.
         *
         * A Tk 6,800 tea party with no territory on it is measured against
         * every base in its division. Reading the division's quarter as that
         * party's incremental sales produced Tk 47.92 lakh of "extra sales"
         * and a ROAS of 704x -- a number with no defensible meaning, which
         * then sat in the portfolio and the ranking next to real ones.
         *
         * So at division scope the percentages stay (sales in that division
         * did move, and by how much is worth knowing) but the money
         * attribution is withheld: no incremental sales, no gross profit, no
         * ROI, no ROAS. Mapping the activity to a territory, or saving a
         * participant cohort, is what makes it attributable.
         */
        $attributable = $scope === 'TERRITORY';
        if (!$attributable) {
            $strip = static fn(?array $e): ?array => $e === null ? null : array_merge($e,
                ['incremental_sales' => null, 'incremental_gp' => null, 'roi' => null, 'roas' => null]);
            $prePost = $strip($prePost);
            $seasonalEcon = $strip($seasonalEcon);
            $controlEcon = $strip($controlEcon);
            $flags[] = 'Measured on a whole division, so the extra sales cannot be attributed to this program alone — '
                . 'the percentage change is shown, but incremental sales, GP and ROI are withheld. '
                . 'Put a territory on the activity, or save a participant cohort, to get them';
        }

        $basis = self::basis($f);
        /* Fall back down the list rather than showing nothing. */
        $selected = match ($basis) {
            'pre_post' => $prePost,
            'control' => $controlEcon ?? $seasonalEcon ?? $prePost,
            default => $seasonalEcon ?? $prePost,
        };
        $basisLabel = match (true) {
            $selected === $seasonalEcon => 'Year-on-year adjusted (this year\'s growth less last year\'s own growth)',
            $selected === $controlEcon => $scope === 'TERRITORY' ? 'Control adjusted (rest of division)' : 'Control adjusted (other divisions)',
            default => '3-month pre / post',
        };
        if ($basis === 'seasonal' && $seasonalEcon === null && $post !== null) {
            $basisLabel .= ' — year-on-year not available, so the plain pre / post figure is shown';
        }

        /* Kept for callers and exports written against the old names. */
        $unadjusted = $prePost;
        $adjusted = $controlEcon;

        /* Status. */
        $awaitingMonth = null;
        if (!$bases || !$days['last'] || $date > $today) $status = 'Not measurable';
        elseif ($pre === null) {
            $status = 'Not measurable';
            $lastMonth = substr((string)$days['last'], 0, 7);
            if (end($preMonths) > $lastMonth) {
                /* The baseline runs past the newest sales on file: not a
                   gap, just months nobody has uploaded yet. */
                $awaitingMonth = end($preMonths);
                $flags[] = 'Sales are loaded only to ' . date('M Y', strtotime($lastMonth . '-01'))
                    . '; the baseline for this program needs ' . date('M', strtotime($preMonths[0] . '-01'))
                    . '–' . date('M Y', strtotime(end($preMonths) . '-01'))
                    . ' — upload the missing months on Sales Data';
            } else {
                $flags[] = 'Baseline months ' . $preMonths[0] . ' to ' . end($preMonths) . ' are not fully loaded';
            }
        } elseif ($post === null) {
            $status = $postMonths[2] >= substr((string)$days['last'], 0, 7) || self::monthState(end($postMonths)) === 'future' ? 'Observing' : 'Not measurable';
            if ($status === 'Not measurable') $flags[] = 'Post months have a gap in the loaded sales';
        } elseif ($preAvg <= 0) {
            $status = 'Not measurable';
            $flags[] = 'No positive baseline sales in the ' . ($scope === 'TERRITORY' ? 'territory' : 'division');
        } else $status = 'Ready';

        /*
         * Confidence is about the evidence, not about which basis was chosen.
         *
         * It used to drop to Low whenever the rest-of-division control was
         * unreliable, which was almost always -- so nearly every program read
         * "Low confidence" whatever the state of its own sales, and the word
         * stopped carrying information. These are the things that genuinely
         * weaken a read, each of them named on the row:
         *
         *   - another program ran on the same sales in the same window
         *   - the base was matched to the territory by name, not confirmed
         *   - the baseline is too small to divide by
         *   - the same months last year are missing, so seasonality is unknown
         *   - the program is measured on a whole division, where the seminar
         *     touched a few bases and the rest dilute the signal
         *
         * Geography is the design document's lower-confidence fallback to a
         * customer cohort, so a territory read is capped at Medium and a
         * division read at Low however clean it is.
         */
        $weak = [];
        if ($overlap) $weak[] = 'another program ran on the same sales in this window';
        if ($nameMatched) $weak[] = 'base matched by name only';
        if (!$material) $weak[] = 'baseline below the materiality floor';
        if (!$seasonal['reliable']) $weak[] = 'no year-on-year comparison';
        if (!$lyComparable) $weak[] = 'baseline is ' . number_format(abs($lyShift) * 100, 1)
            . '% from last year\'s, so the two years are probably not the same set of sales';
        if ($thinHere) $weak[] = count($thinHere) . ' month' . (count($thinHere) === 1 ? '' : 's')
            . ' in this measurement hold a fraction of a normal month\'s sales';
        if ($scope === 'DIVISION') $weak[] = 'measured on a whole division, not a territory';
        $confidence = $status !== 'Ready' || $weak ? 'Low' : 'Medium';

        $upliftSel = $selected['uplift'];
        $earlyUplift = $material ? CementSheetRoiMath::uplift($earlyAvg, $preAvg) : null;
        $verdict = $status === 'Ready' ? CementSheetRoiMath::verdict($upliftSel)
            : ($status === 'Observing' && $earlyUplift !== null ? CementSheetRoiMath::verdict($earlyUplift) . ' (early)' : 'Not measurable');
        /* The same call in the words people use in the meeting. */
        $movement = $status === 'Ready' ? CementSheetRoiMath::movement($upliftSel)
            : ($status === 'Observing' && $earlyUplift !== null ? CementSheetRoiMath::movement($earlyUplift) . ' (early)' : 'Not measurable');

        /* Monthly curve: 6 months before to 6 after, with last year and the division control. */
        $series = [];
        $curve = [];
        for ($k = -6; $k <= 6; $k++) {
            $m = CementSheetRoiMath::shift($eventMonth, $k);
            $state = self::monthState($m);
            $v = $bases ? self::monthSum($mx, $bases, $m, $team, true) : null;
            $lyv = $bases ? self::monthSum($mx, $bases, CementSheetRoiMath::shift($m, -12), $team) : null;
            $cv = $control && $control['bases'] ? self::monthSum($mx, $set ?? [], $m, $team, true) : null;
            $series[] = ['offset' => $k, 'month' => $m, 'state' => $state, 'value' => $v, 'value_ly' => $lyv, 'control' => $cv,
                'window' => in_array($m, $preMonths, true) ? 'pre' : (in_array($m, $postMonths, true) ? 'post' : ($m === $eventMonth ? 'event' : ''))];
            $curve[] = $state === 'complete' ? $v : null;
        }
        $changes = CementSheetRoiMath::changes(array_column($series, 'value'));
        $ma = CementSheetRoiMath::moving($curve, 3);
        foreach ($series as $i => &$s) {
            $s['mom'] = $s['state'] === 'complete' && ($series[$i - 1]['state'] ?? '') === 'complete' ? $changes[$i] : null;
            $s['ma3'] = $ma[$i];
            $s['index'] = $preAvg && $s['state'] === 'complete' ? $s['value'] / $preAvg * 100 : null;
            $s['control_index'] = $control && $control['pre'] && $s['control'] !== null && $s['state'] === 'complete' ? $s['control'] / ($control['pre'] / 3) * 100 : null;
        }
        unset($s);
        /* Momentum: slope from the first baseline month to the latest complete month in the window. */
        $trendPts = [];
        foreach ($series as $s) {
            if ($s['offset'] >= -3) $trendPts[] = $s['state'] === 'complete' ? $s['value'] : null;
        }
        $trend = CementSheetRoiMath::slope($trendPts);
        $preTrend = CementSheetRoiMath::slope(array_map(static fn($s) => $s['state'] === 'complete' ? $s['value'] : null, array_slice($series, 0, 6)));
        $postTrend = CementSheetRoiMath::slope(array_map(static fn($s) => $s['state'] === 'complete' ? $s['value'] : null, array_slice($series, 6)));

        $recommendation = self::recommend($status, $selected['roi'], $confidence, $upliftSel,
            $awaitingMonth !== null ? date('M Y', strtotime($awaitingMonth . '-01')) : null);

        $out = [
            'id' => (int)$a['id'], 'activity_code' => $a['activity_code'], 'title' => $a['title'], 'type_name' => $a['type_name'],
            'executed_date' => $date, 'territory_id' => $tid, 'territory_name' => $a['territory_name'],
            'division_id' => $div, 'division_name' => $a['division_name'],
            'measured_on' => $scope, 'bases' => $bases, 'team' => $team,
            /* Programs with the same key are measured on exactly the same sales. */
            'pool_key' => $bases ? $scope . ':' . ($scope === 'TERRITORY' ? $tid : $div) . ':' . $preMonths[0] . ':' . $postMonths[0] . ':' . $team : null,
            'pool' => null,
            'status' => $status, 'confidence' => $confidence, 'confidence_why' => $weak,
            'verdict' => $verdict, 'movement' => $movement,
            'recommendation' => $recommendation, 'awaiting_sales' => $awaitingMonth !== null ? date('M Y', strtotime($awaitingMonth . '-01')) : null,
            'cost' => $cost, 'cost_source' => $costSource, 'margin' => $margin, 'margin_source' => $marginSource,
            'prev_month' => ['month' => $mPrev, 'value' => $prevMonth],
            'event_month' => ['month' => $eventMonth, 'value' => $eventValue, 'state' => self::monthState($eventMonth)],
            'next_month' => ['month' => $mNext, 'value' => $nextMonth],
            'mom_next_vs_prev' => CementSheetRoiMath::uplift($nextMonth, $prevMonth),
            /* Each view carries its own Taka change and whether its baseline
               was big enough to divide by, so no screen has to guess. */
            'material' => $material, 'base_floor' => CementSheetRoiMath::floor(3), 'attributable' => $attributable,
            'pre30' => $pre30, 'post30' => $post30,
            'uplift30' => CementSheetRoiMath::material($pre30, 1) ? CementSheetRoiMath::uplift($post30, $pre30) : null,
            'change30' => CementSheetRoiMath::change($post30, $pre30, 1),
            'pre3' => $pre, 'post3' => $post, 'pre3_avg' => $preAvg, 'post3_avg' => $postAvg,
            'uplift3' => $material ? CementSheetRoiMath::uplift($postAvg, $preAvg) : null,
            'change3' => CementSheetRoiMath::change($post, $pre, 3),
            'post_months_done' => $postDone, 'early_avg' => $earlyAvg, 'early_uplift' => $earlyUplift,
            /* Last year, both sides of it. */
            'prior_year' => $ly, 'prior_year_avg' => $lyAvg,
            'prior_year_pre' => $lyPre, 'prior_year_pre_avg' => $lyPreAvg,
            'prior_year_months' => $lyMonths, 'prior_year_pre_months' => $lyPreMonths,
            'yoy' => CementSheetRoiMath::material($ly, 3) ? CementSheetRoiMath::uplift($post, $ly) : null,
            'yoy_change' => CementSheetRoiMath::change($post, $ly, 3),
            'ly_uplift' => $seasonal['ly_uplift'],
            'ly_level_shift' => $lyShift, 'ly_comparable' => $lyComparable,
            'seasonal' => $seasonal,
            'control' => $control, 'basis' => $basis, 'basis_label' => $basisLabel,
            'pre_post' => $prePost, 'seasonal_econ' => $seasonalEcon, 'control_econ' => $controlEcon,
            'unadjusted' => $unadjusted, 'adjusted' => $adjusted, 'selected' => $selected,
            'trend' => ['direction' => $trend['direction'], 'pct' => $trend['pct'], 'points' => $trend['points'],
                'pre_pct' => $preTrend['pct'], 'post_pct' => $postTrend['pct']],
            'spark' => array_map(static fn($s) => $s['state'] === 'complete' || $s['state'] === 'partial' ? $s['value'] : null, $series),
            'event_offset_index' => 6,
            'flags' => $flags,
            'phases' => array_map(static fn($c) => ['month' => $c['month'], 'text' => $c['text'], 'note' => $c['note']], $phases),
        ];
        if ($detail) {
            $out['windows'] = [
                'pre30' => ['from' => $w['pre30'][0], 'to_exclusive' => $w['pre30'][1], 'value' => $pre30, 'state' => self::windowLoaded(...$w['pre30'])],
                'post30' => ['from' => $w['post30'][0], 'to_exclusive' => $w['post30'][1], 'value' => $post30, 'state' => self::windowLoaded(...$w['post30'])],
                'pre3' => ['from' => $w['pre3'][0], 'to_exclusive' => $w['pre3'][1], 'value' => $pre, 'months' => $preMonths],
                'post3' => ['from' => $w['post3'][0], 'to_exclusive' => $w['post3'][1], 'value' => $post, 'months' => $postMonths],
                'prior_year_pre' => ['from' => $w['prior_year_pre'][0], 'to_exclusive' => $w['prior_year_pre'][1], 'value' => $lyPre, 'months' => $lyPreMonths],
                'prior_year' => ['from' => $w['prior_year'][0], 'to_exclusive' => $w['prior_year'][1], 'value' => $ly, 'months' => $lyMonths],
            ];
            $out['series'] = $series;
            $out['base_detail'] = array_map(static fn($b) => ['base' => $b, 'how' => $bx['how'][$b] ?? '',
                'pre3' => self::sumMonths($mx, [$b], $preMonths, $team), 'post3' => self::sumMonths($mx, [$b], $postMonths, $team)], $bases);
            foreach ($out['base_detail'] as &$bd) $bd['uplift'] = CementSheetRoiMath::uplift($bd['post3'], $bd['pre3']);
            unset($bd);
            /* Team split for the same months, whatever the team filter. */
            $teams = [];
            foreach ($bases as $b) foreach (array_keys($mx[$b] ?? []) as $t) $teams[$t] = true;
            $out['teams'] = [];
            foreach (array_keys($teams) as $t) {
                $tPre = self::sumMonths($mx, $bases, $preMonths, (string)$t);
                $tPost = self::sumMonths($mx, $bases, $postMonths, (string)$t);
                $out['teams'][] = ['team' => $t === '' ? 'No team' : $t,
                    'values' => array_map(static fn($s) => self::monthSum($mx, $bases, $s['month'], (string)$t, true), $series),
                    'pre3' => $tPre, 'post3' => $tPost, 'uplift3' => CementSheetRoiMath::uplift($tPost, $tPre)];
            }
            $out['formula'] = [
                'The event month is left out of both 3-month averages unless the program ran on day one, because part of it happened before the program.',
                'Month is complete when the unit has at least ' . self::MIN_MONTH_DAYS . ' sales days in it and later data exists; partial and missing months are never counted as zero.',
                '30-day uplift = (sales in the 30 days from the program date − the 30 days before) ÷ the 30 days before',
                '3-month uplift = (average of the 3 full months after the event month − average of the 3 full months before) ÷ the before average. Using totals instead of averages gives the same percentage, because both sides are divided by 3.',
                'Year-on-year level = post 3 months ÷ the same 3 months last year − 1. On its own this mixes the program with a year of ordinary business growth.',
                'Year-on-year adjusted uplift = this year\'s 3-month growth − last year\'s own growth over the same calendar months. This is the headline figure.',
                'Incremental sales (year-on-year adjusted) = post 3 months − pre 3 months × (1 + last year\'s own growth)',
                'Incremental sales (plain pre/post) = post 3 months − pre 3 months. Credits all growth to the program, including seasonal growth.',
                'Control adjusted: expected post = pre 3 months × (1 + change in the rest of the division); incremental = post − expected. Offered for comparison only — the rest of a division is not a matched control.',
                'No percentage is printed on a baseline under Tk ' . number_format(CementSheetRoiMath::floor(3)) . ' over 3 months (Tk '
                    . number_format(CementSheetRoiMath::MIN_BASE_MONTH) . ' a month); the Taka change is shown instead.',
                'Every figure is calculated on unrounded values and only rounded for display, to one decimal place, half away from zero. The Excel export carries the unrounded fractions.',
                'Incremental GP = incremental sales × contribution margin; ROI = (GP − cost) ÷ cost; ROAS = incremental sales ÷ cost. These are calculated on the ROI tab only, with the margin named there.',
            ];
            $out['interpretation'] = 'Territory sales include every customer in the mapped bases, not only participants. This is an observed association, not proof the program caused it.';
        }
        return $out;
    }

    /* ============================================================
       LISTING, DETAIL, EXPLORER
    ============================================================ */

    private static function prepareRange(array $programs): void
    {
        $days = self::days();
        $min = null;
        $max = null;
        foreach ($programs as $a) {
            $m = substr((string)$a['executed_date'], 0, 7);
            $lo = CementSheetRoiMath::shift($m, -19);
            $hi = CementSheetRoiMath::shift($m, 7);
            $min = $min === null || $lo < $min ? $lo : $min;
            $max = $max === null || $hi > $max ? $hi : $max;
        }
        if ($min === null) return;
        /* Clamp to the loaded data so a stray 2029 date cannot widen the scan. */
        if ($days['last'] && $max . '-01' > $days['last']) $max = CementSheetRoiMath::shift(substr($days['last'], 0, 7), 1);
        if ($days['first'] && $min . '-01' < $days['first']) $min = substr($days['first'], 0, 7);
        if ($min > $max) $min = $max;
        self::$ctx['range'] = [$min . '-01', $max . '-01'];
    }

    /**
     * Programs that share one measurement share one result.
     *
     * Measured by territory or by division, every program in the same place
     * with the same before/after months looks at exactly the same sales. Cement
     * Sheet ran a dozen seminars across North Division in one month; each of
     * them, measured alone, claimed the division's whole increase, so the
     * portfolio counted one increase a dozen times and every seminar showed an
     * identical, inflated return.
     *
     * Here the group is measured once. Its extra sales and extra GP are split
     * among the programs in proportion to their cost (equally when a cost is
     * missing), so the totals add up to the real increase; ROI and ROAS are
     * the group's -- the only return the evidence can support -- and each
     * program says who it was measured with.
     */
    private static function pool(array &$items): void
    {
        $groups = [];
        foreach ($items as $k => $i) {
            if ($i['pool_key'] !== null && in_array($i['status'], ['Ready', 'Observing'], true)) {
                $groups[$i['pool_key']][] = $k;
            }
        }
        foreach ($groups as $keys) {
            $n = count($keys);
            if ($n < 2) continue;
            $costs = array_map(static fn($k) => $items[$k]['cost'], $keys);
            $allCosted = !in_array(null, $costs, true) && min($costs) > 0;
            $total = $allCosted ? array_sum($costs) : null;
            $first = $items[$keys[0]];
            $place = $first['measured_on'] === 'TERRITORY' ? ($first['territory_name'] ?? 'the territory') : ($first['division_name'] ?? 'the division');
            $scale = static function (?array $e, float $share) use ($total): ?array {
                if ($e === null) return null;
                $inc = $e['incremental_sales'] ?? null;
                $gp = $e['incremental_gp'] ?? null;
                return array_merge($e, [
                    'incremental_sales' => $inc === null ? null : $inc * $share,
                    'incremental_gp' => $gp === null ? null : $gp * $share,
                    'roi' => $gp === null || !$total ? null : ($gp - $total) / $total,
                    'roas' => $inc === null || !$total ? null : $inc / $total,
                ]);
            };
            foreach ($keys as $k) {
                $i = &$items[$k];
                $share = $allCosted ? $i['cost'] / $total : 1 / $n;
                $i['selected'] = $scale($i['selected'], $share);
                /* Every basis is split the same way, so whichever one the
                   reader picks, the programs still add up to one increase. */
                $i['pre_post'] = $scale($i['pre_post'], $share);
                $i['seasonal_econ'] = $scale($i['seasonal_econ'], $share);
                $i['control_econ'] = $scale($i['control_econ'], $share);
                $i['adjusted'] = $i['control_econ'];
                $i['unadjusted'] = $i['pre_post'];
                $i['pool'] = ['size' => $n, 'share' => $share, 'group_cost' => $total, 'place' => $place,
                    'months' => $first['event_month']['month'], 'split' => $allCosted ? 'cost' : 'equal'];
                $i['flags'][] = 'Measured together with ' . ($n - 1) . ' other program' . ($n === 2 ? '' : 's') . ' in ' . $place
                    . ' around ' . $first['event_month']['month'] . ' — they share the same sales, so the extra sales are split '
                    . ($allCosted ? 'by cost (' . round($share * 100) . '% here)' : 'equally') . ' and ROI is the group\'s';
                $i['recommendation'] = self::recommend($i['status'], $i['selected']['roi'] ?? null, $i['confidence'], $i['selected']['uplift'] ?? null, $i['awaiting_sales'] ?? null);
                unset($i);
            }
        }
    }

    public static function listing(array $f, bool $export = false): array
    {
        self::$ctx = [];
        $rows = self::programs($f);
        if (count($rows) > self::MAX_PROGRAMS) throw new InvalidArgumentException('Narrow the filters to at most ' . self::MAX_PROGRAMS . ' programs');
        self::prepareRange($rows);

        $items = [];
        foreach ($rows as $a) {
            $r = self::measure($a, $f, false);
            if (!empty($f['status']) && $r['status'] !== $f['status']) continue;
            if (!empty($f['confidence']) && $r['confidence'] !== $f['confidence']) continue;
            if (!empty($f['verdict']) && !str_starts_with($r['verdict'], (string)$f['verdict'])) continue;
            $items[] = $r;
        }
        self::pool($items);

        /* Totals over Ready programs. */
        $t = ['programs' => count($items), 'ready' => 0, 'observing' => 0, 'not_measurable' => 0,
            'pre3' => 0.0, 'post3' => 0.0, 'incremental_sales' => 0.0, 'incremental_gp' => 0.0, 'cost' => 0.0,
            'gp_programs' => 0, 'increasing' => 0, 'same' => 0, 'decreasing' => 0, 'rising' => 0, 'flat' => 0, 'falling' => 0];
        /*
         * Early reads: programs still inside their 3 post months, but with
         * one or two of them loaded. They are not Ready and are never added
         * into the Ready totals -- but a unit whose programs all ran in the
         * last quarter (Ispat: every one of 69 in June-August) otherwise
         * sees a page of zeros while the evidence is sitting right there.
         */
        $t += ['early' => 0, 'early_increasing' => 0, 'early_same' => 0, 'early_decreasing' => 0,
               'early_rising' => 0, 'early_flat' => 0, 'early_falling' => 0,
               'early_pre' => 0.0, 'early_post' => 0.0, 'early_cost' => 0.0,
               /* Cost of every measured program, whether or not Finance
                  has entered a margin: the cost is known either way, and
                  "—" read as though it were not. */
               'cost_measured' => 0.0, 'cost_programs' => 0,
               /*
                * Growth and de-growth kept apart.
                *
                * A net figure hides the shape of the portfolio: Tk 10 lakh
                * net can be ten programs that all grew a little, or twenty
                * that grew and eighteen that fell. Both the count and the
                * Taka are carried on each side so the split can be shown.
                */
               'growth_programs' => 0, 'degrowth_programs' => 0, 'flat_programs' => 0,
               'growth_taka' => 0.0, 'degrowth_taka' => 0.0,
               'immaterial' => 0,
               /* Ready, but measured on a whole division, so no money is
                  attributed to them. Counted so the ROI tab can say why its
                  program count is lower than the Ready count. */
               'unattributable' => 0];
        /*
         * Sales levels, in two buckets that must never be added together.
         *
         * A territory measurement reads one territory's bases. A division
         * measurement reads every base in the division -- including the
         * territories that have their own programs. Summing both counts the
         * same taka twice, so the headline is taken from one bucket and the
         * other is reported beside it.
         *
         * Within a bucket each measurement appears once, however many
         * programs were pooled onto it.
         */
        $bucket = ['measurements' => 0, 'pre3' => 0.0, 'post3' => 0.0,
            'growth_taka' => 0.0, 'degrowth_taka' => 0.0,
            'yoy_measurements' => 0, 'yoy_pre3' => 0.0, 'yoy_post3' => 0.0,
            'yoy_ly_pre3' => 0.0, 'yoy_ly_post3' => 0.0,
            /* Incremental sales and GP are added program by program, not per
               measurement: pool() has already split a shared increase between
               the programs that shared it, so they sum to it exactly once.
               They still belong in a bucket, because a division's increase
               and its territories' increases are the same taka. */
            'incremental_sales' => 0.0, 'incremental_gp' => 0.0, 'cost' => 0.0, 'gp_programs' => 0,
            'cost_measured' => 0.0];
        $t['levels'] = ['territory' => $bucket, 'division' => $bucket];
        /*
         * Sales levels are summed once per MEASUREMENT, not once per program.
         *
         * A dozen seminars in one division in one month all read the same
         * division sales. Their incremental sales are already split between
         * them by pool(), so those can be added up program by program -- but
         * the levels (baseline, post, prior year) are the same taka seen a
         * dozen times, and adding them per program inflated the portfolio
         * baseline into the hundreds of crore and made the headline growth
         * figure meaningless. Counted once per pool, the levels are the real
         * sales the portfolio was measured on.
         */
        $seen = [];
        foreach ($items as $i) {
            $t[match ($i['status']) { 'Ready' => 'ready', 'Observing' => 'observing', default => 'not_measurable' }]++;
            if ($i['status'] === 'Observing' && ($i['early_uplift'] ?? null) !== null && ($i['pre3_avg'] ?? 0) > 0) {
                $t['early']++;
                $t['early_pre']  += $i['pre3_avg'];
                $t['early_post'] += $i['early_avg'];
                $t['early_cost'] += (float)($i['cost'] ?? 0);
                $u = (float)$i['early_uplift'];
                $t[$u > CementSheetRoiMath::SAME_BAND ? 'early_increasing' : ($u < -CementSheetRoiMath::SAME_BAND ? 'early_decreasing' : 'early_same')]++;
                $ed = 'early_' . strtolower((string)($i['trend']['direction'] ?? ''));
                if (isset($t[$ed])) $t[$ed]++;
            }
            if ($i['status'] !== 'Ready') continue;
            if (empty($i['attributable'])) $t['unattributable']++;
            $scopeBucket = $i['measured_on'] === 'TERRITORY' ? 'territory' : 'division';
            $t['levels'][$scopeBucket]['incremental_sales'] += $i['selected']['incremental_sales'] ?? 0;
            if (($i['selected']['incremental_gp'] ?? null) !== null && $i['cost'] !== null) {
                $t['levels'][$scopeBucket]['incremental_gp'] += $i['selected']['incremental_gp'];
                $t['levels'][$scopeBucket]['cost'] += $i['cost'];
                $t['levels'][$scopeBucket]['gp_programs']++;
            }
            /* Growth / de-growth: the verdict is per program, because each
               program carries its own recommendation. */
            $u = $i['selected']['uplift'] ?? null;
            if ($u === null) $t['immaterial']++;
            elseif ($u > CementSheetRoiMath::SAME_BAND) $t['growth_programs']++;
            elseif ($u < -CementSheetRoiMath::SAME_BAND) $t['degrowth_programs']++;
            else $t['flat_programs']++;

            /* Levels: once per measurement, and kept in separate buckets by
               scope. Everything below this block is per program, so it must
               not be skipped for a pooled duplicate. */
            $key = $i['pool_key'] ?? ('p' . $i['id']);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $b = $i['measured_on'] === 'TERRITORY' ? 'territory' : 'division';
                $lv = &$t['levels'][$b];
                $lv['measurements']++;
                $lv['pre3'] += $i['pre3'];
                $lv['post3'] += $i['post3'];
                $chg = (float)($i['change3']['change'] ?? 0);
                if ($chg >= 0) $lv['growth_taka'] += $chg; else $lv['degrowth_taka'] += $chg;
                if ($i['prior_year'] !== null && $i['prior_year_pre'] !== null) {
                    $lv['yoy_measurements']++;
                    $lv['yoy_pre3'] += $i['pre3'];
                    $lv['yoy_post3'] += $i['post3'];
                    $lv['yoy_ly_pre3'] += $i['prior_year_pre'];
                    $lv['yoy_ly_post3'] += $i['prior_year'];
                }
                unset($lv);
            }
            if ($i['cost'] !== null) {
                $t['cost_measured'] += (float)$i['cost'];
                $t['cost_programs']++;
                $t['levels'][$scopeBucket]['cost_measured'] += (float)$i['cost'];
            }
            $v = explode(' ', $i['verdict'])[0];
            if (isset($t[strtolower($v)])) $t[strtolower($v)]++;
            $d = strtolower($i['trend']['direction']);
            if (isset($t[$d])) $t[$d]++;
        }
        $t['early_uplift'] = $t['early_pre'] > 0 ? $t['early_post'] / $t['early_pre'] - 1 : null;
        /*
         * Portfolio figures come from the totals, never from an average of
         * the programs' own percentages. The average of four ROIs of 84, 47,
         * 9 and -18 is 30.5%, which is not the portfolio's return on its
         * spend and belongs to no programme at all.
         *
         * The headline uses the territory bucket when there is one, because
         * it is the sharper read and cannot contain itself. A unit that
         * plans entirely by division -- no territory on any activity --
         * falls back to the division bucket, and the caption says which.
         */
        foreach (['territory', 'division'] as $b) {
            $l = &$t['levels'][$b];
            $l['uplift3'] = CementSheetRoiMath::uplift($l['post3'], $l['pre3']);
            $l['change3'] = $l['post3'] - $l['pre3'];
            $l['yoy_this'] = CementSheetRoiMath::uplift($l['yoy_post3'], $l['yoy_pre3']);
            $l['yoy_last'] = CementSheetRoiMath::uplift($l['yoy_ly_post3'], $l['yoy_ly_pre3']);
            $l['yoy_adjusted'] = $l['yoy_this'] === null || $l['yoy_last'] === null ? null : $l['yoy_this'] - $l['yoy_last'];
            $l['yoy_level'] = CementSheetRoiMath::uplift($l['yoy_post3'], $l['yoy_ly_post3']);
            unset($l);
        }
        $primary = $t['levels']['territory']['measurements'] > 0 ? 'territory' : 'division';
        $t['level_basis'] = $primary;
        $t['level_note'] = $primary === 'territory'
            ? ($t['levels']['division']['measurements'] > 0
                ? $t['levels']['territory']['measurements'] . ' territory measurements. '
                  . $t['levels']['division']['measurements'] . ' division-wide measurements are counted separately below — '
                  . 'a division\'s sales already contain its territories\', so the two cannot be added.'
                : $t['levels']['territory']['measurements'] . ' territory measurements, each counted once.')
            : $t['levels']['division']['measurements'] . ' division-wide measurements — no program has a territory, so the whole division is the unit of measurement.';
        foreach (['measurements', 'pre3', 'post3', 'uplift3', 'change3', 'growth_taka', 'degrowth_taka',
                  'yoy_measurements', 'yoy_this', 'yoy_last', 'yoy_adjusted', 'yoy_level',
                  'incremental_sales', 'incremental_gp', 'cost', 'gp_programs'] as $k) {
            $t[$k] = $t['levels'][$primary][$k];
        }
        $t['movement'] = CementSheetRoiMath::movement($t['uplift3']);
        $t['incremental_pct'] = $t['pre3'] > 0 ? $t['incremental_sales'] / $t['pre3'] : null;
        $t['roi'] = $t['cost'] > 0 && $t['gp_programs'] ? ($t['incremental_gp'] - $t['cost']) / $t['cost'] : null;
        /* Sales returned per taka needs no margin, so it is shown even
           before Finance enters one; ROI (on gross profit) waits for it. */
        /* Both sides from the same bucket, so the ratio means something. */
        $primaryCostAll = $t['levels'][$primary]['cost_measured'];
        $t['roas'] = $t['cost'] > 0 && $t['gp_programs'] ? $t['incremental_sales'] / $t['cost']
            : ($primaryCostAll > 0 ? $t['incremental_sales'] / $primaryCostAll : null);
        $t['gp_share'] = $t['incremental_sales'] != 0.0 && $t['gp_programs'] ? $t['incremental_gp'] / $t['incremental_sales'] : null;
        /*
         * Break-even ROAS = 1 / margin. At a 22% contribution margin a
         * program must return 4.55x its cost in extra sales before it has
         * made a single taka; below that it loses money even though its
         * sales went up. Reported next to ROAS so the bar is visible.
         */
        $t['break_even_roas'] = $t['gp_share'] !== null && $t['gp_share'] > 0 ? 1 / $t['gp_share'] : null;

        /* Cohort curve: average index (baseline month average = 100) at each month offset. */
        $curve = [];
        $ready = array_values(array_filter($items, static fn($i) => in_array($i['status'], ['Ready', 'Observing'], true) && $i['pre3_avg'] > 0));
        for ($k = -3; $k <= 3; $k++) {
            $vals = [];
            $lyVals = [];
            foreach ($ready as $i) {
                $v = $i['spark'][6 + $k] ?? null;
                $state = self::monthState(CementSheetRoiMath::shift($i['event_month']['month'], $k));
                if ($v !== null && $state === 'complete') $vals[] = $v / $i['pre3_avg'] * 100;
            }
            $curve[] = ['offset' => $k, 'label' => $k === 0 ? 'Event' : ($k < 0 ? 'M' . $k : 'M+' . $k),
                'index' => $vals ? array_sum($vals) / count($vals) : null, 'programs' => count($vals)];
        }
        /* Same offsets last year, indexed to last year's own baseline. */
        foreach ($curve as &$c) {
            $vals = [];
            foreach ($ready as $i) {
                if (!$i['bases']) continue;
                $mx = self::matrix(...self::$ctx['range']);
                $em = $i['event_month']['month'];
                $lyBase = self::sumMonths($mx, $i['bases'], [CementSheetRoiMath::shift($em, -15), CementSheetRoiMath::shift($em, -14), CementSheetRoiMath::shift($em, -13)], $i['team']);
                $lyv = self::monthSum($mx, $i['bases'], CementSheetRoiMath::shift($em, $c['offset'] - 12), $i['team']);
                if ($lyBase && $lyv !== null) $vals[] = $lyv / ($lyBase / 3) * 100;
            }
            $c['index_ly'] = $vals ? array_sum($vals) / count($vals) : null;
            $c['programs_ly'] = count($vals);
        }
        unset($c);

        /* Territories behind the programs: latest 3 complete months vs the 3 before, and the 12-month slope. */
        $territories = self::territorySummary($items, $f);

        /* Ranked on incremental sales, so only programs that have any. A
           division-wide program is not credited with money (see measure()),
           and listing it here as "sales —" ranked nowhere helped nobody. */
        $ranking = array_values(array_filter($items, static fn($i) => $i['status'] === 'Ready'
            && !empty($i['attributable']) && ($i['selected']['incremental_sales'] ?? null) !== null));
        usort($ranking, static fn($a, $b) => ($b['selected']['incremental_gp'] ?? $b['selected']['incremental_sales'] ?? -INF)
            <=> ($a['selected']['incremental_gp'] ?? $a['selected']['incremental_sales'] ?? -INF));

        /* Nothing Ready yet: rank on the early reads instead, and say so.
           One entry per pooled measurement, so ten seminars sharing the
           same division sales do not fill the list with one number. */
        $rankingEarly = false;
        if (!$ranking) {
            $seen = [];
            foreach ($items as $i) {
                if ($i['status'] !== 'Observing' || ($i['early_uplift'] ?? null) === null) continue;
                $k = $i['pool_key'] ?? ('p' . $i['id']);
                if (isset($seen[$k])) continue;
                $seen[$k] = true;
                /* No Taka figure on an early read: a division-wide change is
                   not one seminar's doing, and pooling only splits it once
                   the program is Ready. The % change is the honest part. */
                $i['selected'] = ['uplift' => $i['early_uplift'], 'incremental_gp' => null, 'roi' => null,
                    'incremental_sales' => null];
                $ranking[] = $i;
            }
            usort($ranking, static fn($a, $b) => $b['selected']['uplift'] <=> $a['selected']['uplift']);
            $rankingEarly = (bool)$ranking;
        }

        return [
            'items' => $items,
            'totals' => $t,
            'curve' => $curve,
            'territories' => $territories,
            'ranking_early' => $rankingEarly,
            'ranking' => array_map(static fn($i) => ['id' => $i['id'], 'title' => $i['title'] ?: $i['activity_code'],
                'early' => $i['status'] !== 'Ready', 'months_done' => (int)($i['post_months_done'] ?? 0),
                'division_name' => $i['division_name'],
                'territory_name' => $i['territory_name'], 'uplift' => $i['selected']['uplift'], 'incremental_gp' => $i['selected']['incremental_gp'],
                'incremental_sales' => $i['selected']['incremental_sales'], 'roi' => $i['selected']['roi'], 'recommendation' => $i['recommendation']],
                array_merge(array_slice($ranking, 0, 3), count($ranking) > 3 ? array_slice($ranking, -min(2, count($ranking) - 3)) : [])),
            'readiness' => self::readiness($rows),
            'team' => self::team($f),
            'basis' => self::basis($f),
            'roi_on' => self::roiOn($f),
            'cutoffs' => self::cutoffs(self::roiOn($f)),
            'base_floor' => CementSheetRoiMath::floor(3),
            'same_band' => CementSheetRoiMath::SAME_BAND,
            'notice' => 'Programs measured on the same sales in the same months are pooled: their extra sales are split between them, so totals count each increase once.'
                . (class_exists('CementSheetBaseChangeService') && ($bc = CementSheetBaseChangeService::all())
                    ? ' Sales bases changed ' . count($bc) . ' time' . (count($bc) === 1 ? '' : 's') . ' (Sales Data › Base changes): '
                      . implode('; ', array_map(static fn($c) => $c['text'], array_slice(array_reverse($bc), 0, 3)))
                      . (count($bc) > 3 ? '; …' : '') . '. A program whose window crosses a change is read like-for-like on the bases of the change.'
                    : ''),
        ];
    }

    private static function territorySummary(array $items, array $f): array
    {
        $team = self::team($f);
        $days = self::days();
        if (!$days['last']) return [];
        $bx = self::bases();
        $latest = substr($days['last'], 0, 7);
        if (self::monthState($latest) !== 'complete') $latest = CementSheetRoiMath::shift($latest, -1);
        $from = CementSheetRoiMath::shift($latest, -23) . '-01';
        $to = CementSheetRoiMath::shift($latest, 1) . '-01';
        $mx = self::matrix($from, $to);
        /*
         * A program with no territory is measured on its whole division,
         * so that is the row it belongs on. Skipping it left Ispat -- none
         * of whose programs had a territory yet -- with an empty table.
         */
        $divBases = [];
        foreach ($bx['division'] as $base => $divId) {
            $divBases[(int)$divId][] = $base;
        }
        $by = [];
        foreach ($items as $i) {
            $divId = (int)($i['measure_division_id'] ?? $i['division_id'] ?? 0);
            if ($i['territory_id']) {
                $k = 't' . $i['territory_id'];
                $by[$k] ??= ['territory_id' => $i['territory_id'], 'scope' => 'TERRITORY', 'territory_name' => $i['territory_name'],
                    'division_name' => $i['division_name'], 'programs' => 0, 'cost' => 0.0, 'last_program' => null];
            } elseif ($divId) {
                $k = 'd' . $divId;
                $by[$k] ??= ['territory_id' => null, 'division_id' => $divId, 'scope' => 'DIVISION',
                    'territory_name' => ($i['division_name'] ?: 'Division') . ' (whole division)',
                    'division_name' => $i['division_name'], 'programs' => 0, 'cost' => 0.0, 'last_program' => null];
            } else {
                continue;
            }
            $by[$k]['programs']++;
            $by[$k]['cost'] += $i['cost'] ?? 0;
            $by[$k]['last_program'] = max($by[$k]['last_program'] ?? '', $i['executed_date']);
        }
        $out = [];
        foreach ($by as $k => $row) {
            $bases = $row['scope'] === 'TERRITORY'
                ? ($bx['by_territory'][$row['territory_id']] ?? [])
                : ($divBases[$row['division_id']] ?? []);
            $months = [];
            for ($n = -11; $n <= 0; $n++) $months[] = CementSheetRoiMath::shift($latest, $n);
            $vals = array_map(static fn($m) => $bases ? self::monthSum($mx, $bases, $m, $team) : null, $months);
            $last3 = array_slice($months, 9, 3);
            $prev3 = array_slice($months, 6, 3);
            $ly3 = array_map(static fn($m) => CementSheetRoiMath::shift($m, -12), $last3);
            $l = $bases ? self::sumMonths($mx, $bases, $last3, $team) : null;
            $p = $bases ? self::sumMonths($mx, $bases, $prev3, $team) : null;
            $y = $bases ? self::sumMonths($mx, $bases, $ly3, $team) : null;
            /* The same materiality floor as the scorecards: a territory whose
               previous quarter held almost nothing is reported in Taka. */
            $growth = CementSheetRoiMath::change($l, $p, 3);
            $yoy = CementSheetRoiMath::change($l, $y, 3);
            $s = CementSheetRoiMath::slope($vals);
            $out[] = $row + ['bases' => count($bases), 'latest_month' => $latest, 'last3' => $l, 'prev3' => $p,
                'growth' => $growth['pct'], 'growth_change' => $growth['change'], 'growth_material' => $growth['material'],
                'movement' => CementSheetRoiMath::movement($growth['pct']),
                'ly3' => $y, 'yoy' => $yoy['pct'], 'yoy_change' => $yoy['change'], 'yoy_material' => $yoy['material'],
                'direction' => $s['direction'], 'slope_pct' => $s['pct'], 'spark' => $vals, 'months' => $months];
        }
        usort($out, static fn($a, $b) => ($b['growth'] ?? -INF) <=> ($a['growth'] ?? -INF));
        return $out;
    }

    /** What stands between this unit and a usable ROI screen. */
    private static function readiness(array $rows): array
    {
        $d = self::days();
        $b = self::bases()['stats'];
        $noTerr = 0;
        $future = 0;
        $noBase = 0;
        $noCost = 0;
        $approved = 0;
        $bt = self::bases()['by_territory'];
        $divisionMeasured = 0;
        $noWhere = 0;
        $bd = self::bases()['division'];
        foreach ($rows as $a) {
            if (!$a['territory_id']) {
                /* No territory is not a fault when the unit plans by division:
                   the program is measured on the division's bases instead. */
                $pd = $a['measure_division_id'] ? (int)$a['measure_division_id'] : null;
                if ($pd && in_array($pd, $bd, true)) $divisionMeasured++;
                elseif ($pd) $noBase++;
                else $noWhere++;
            }
            elseif (empty($bt[(int)$a['territory_id']])) {
                $pd = $a['measure_division_id'] ? (int)$a['measure_division_id'] : null;
                if ($pd && in_array($pd, $bd, true)) $divisionMeasured++;
                else $noBase++;
            }
            if ($a['executed_date'] > date('Y-m-d')) $future++;
            if (!empty($a['finance_approved_by'])) $approved++;
            if (($a['actual_cost'] === null || (float)$a['actual_cost'] <= 0) && empty($a['approved_cost'])) $noCost++;
        }
        $thin = self::thinMonths();
        $register = CementSheetMarginService::listing();
        $fin = $register['trailing'];
        $months = count($register['items']);
        $checks = [
            ['key' => 'sales', 'ok' => (bool)$d['last'], 'label' => self::monthly() ? 'Monthly sales loaded' : 'Daily sales loaded',
                'detail' => $d['last']
                    ? (self::monthly()
                        ? count($d['per_month']) . ' months, ' . $d['first'] . ' to ' . $d['last'] . ' — read as a monthly feed, one row a month'
                        : $d['count'] . ' sales days, ' . $d['first'] . ' to ' . $d['last'])
                    : 'No rows in the sales ledger for this unit'],
            ['key' => 'history', 'ok' => $d['first'] && $d['first'] <= date('Y-m-d', strtotime('-15 months')), 'label' => '15 months of history',
                'detail' => 'Needed for the 3-month baseline plus the same months last year'],
            /*
             * The check that would have caught A1 Polymer's phantom collapse
             * before anybody took it to a meeting.
             */
            ['key' => 'volume', 'ok' => !$thin, 'label' => 'Months loaded in full',
                'detail' => $thin
                    ? count($thin) . ' month' . (count($thin) === 1 ? '' : 's') . ' hold under '
                      . round(self::THIN_SHARE * 100) . '% of a normal month ('
                      . implode(', ', array_slice(array_map(
                          static fn($k, $v) => date('M y', (int)strtotime($k . '-01')) . ' ' . round($v['share'] * 100) . '%',
                          array_keys($thin), $thin), 0, 6))
                      . (count($thin) > 6 ? ', …' : '')
                      . '). The days are there but the invoices are not, so before/after comparisons across them are '
                      . 'measuring the upload, not the business. Re-upload those months on Sales Data.'
                    : 'Every loaded month holds a plausible volume against the unit\'s median month'],
            ['key' => 'bases', 'ok' => $b['total'] > 0 && $b['unmatched'] === 0 && $b['name_match'] === 0, 'label' => 'Bases mapped to territories',
                'detail' => $b['mapped'] . ' mapped · ' . $b['name_match'] . ' matched by name only · ' . $b['unmatched'] . ' not matched · of ' . $b['total']],
            ['key' => 'territory', 'ok' => $noWhere === 0 && $noBase === 0, 'label' => 'Programs linked to sales',
                'detail' => $noBase . ' whose territory or division has no base · ' . $noWhere . ' with neither'
                    . ($divisionMeasured ? ' · ' . $divisionMeasured . ' measured on their division' : '')],
            ['key' => 'dates', 'ok' => $future === 0, 'label' => 'Executed dates are real', 'detail' => $future . ' dated in the future'],
            ['key' => 'cost', 'ok' => $noCost === 0, 'label' => 'Program cost', 'detail' => $approved . ' Finance approved · ' . $noCost . ' with no cost'],
            ['key' => 'margin', 'ok' => $approved > 0 || $fin['margin'] !== null, 'label' => 'Contribution margin',
                'detail' => $fin['margin'] !== null
                    ? $months . ' month' . ($months === 1 ? '' : 's') . ' of Finance unit economics · latest 12 months '
                        . round($fin['margin'] * 100, 1) . '%' . ($fin['weighted'] ? ', volume weighted' : '')
                        . ' · each program uses the months its sales were earned in'
                    : 'No Finance unit economics yet — enter them on the Contribution margin tab'],
        ];
        return ['checks' => $checks, 'programs' => count($rows)];
    }

    public static function detail(int $id, array $f): array
    {
        self::$ctx = [];
        $rows = self::programs(['id' => $id] + array_intersect_key($f, ['division_id' => 1]));
        if (!$rows) throw new InvalidArgumentException('Program not found or outside your division');
        self::prepareRange($rows);
        $r = self::measure($rows[0], $f, true);
        if ($r['pool_key'] !== null) {
            /* Measure the programs it may share sales with, so the dialog shows the same split as the list. */
            $month = substr((string)$rows[0]['executed_date'], 0, 7);
            $near = self::programs(['from' => $month . '-01', 'to' => CementSheetRoiMath::date($month . '-01')->modify('last day of this month')->format('Y-m-d')]
                + array_intersect_key($f, ['division_id' => 1]));
            $items = [$r];
            foreach ($near as $a) {
                if ((int)$a['id'] === $id) continue;
                $o = self::measure($a, $f, false);
                if ($o['pool_key'] === $r['pool_key']) $items[] = $o;
            }
            self::pool($items);
            $r = $items[0];
        }
        return ['item' => $r];
    }

    /** One territory's monthly curve with every program marked on it. */
    public static function territoryTrend(array $f): array
    {
        self::$ctx = [];
        $tid = (int)($f['territory_id'] ?? 0);
        $did = (int)($f['division_id'] ?? 0);

        /*
         * A whole division can be charted too. A unit whose programs have
         * no territory yet (Ispat, until its territories are re-linked)
         * measures every program on its division, and the trend panel
         * stayed blank because it could only draw a territory.
         */
        $isDivision = !$tid && $did;
        if ($isDivision) {
            $t = self::q('SELECT d.id, CONCAT(d.name, " (whole division)") AS name, d.id AS division_id, d.name AS division_name
                            FROM divisions d WHERE d.id = ? AND d.sbu_id = ?', [$did, Sbu::id()])->fetch();
            if (!$t) throw new InvalidArgumentException('Division not found');
        } else {
            $t = self::q('SELECT t.id, t.name, t.division_id, d.name AS division_name FROM territories t LEFT JOIN divisions d ON d.id = t.division_id WHERE t.id = ? AND t.sbu_id = ?', [$tid, Sbu::id()])->fetch();
            if (!$t) throw new InvalidArgumentException('Territory not found');
        }
        $scope = Auth::divisionScope();
        if ($scope !== null && (int)$t['division_id'] !== $scope) throw new InvalidArgumentException('Territory not found');
        $team = self::team($f);
        $days = self::days();
        if (!$days['last']) return ['territory' => $t, 'available' => false];
        $span = max(6, min(36, (int)($f['months'] ?? 18)));
        $latest = substr($days['last'], 0, 7);
        $months = [];
        for ($n = -($span - 1); $n <= 0; $n++) $months[] = CementSheetRoiMath::shift($latest, $n);
        $mx = self::matrix(CementSheetRoiMath::shift($months[0], -12) . '-01', CementSheetRoiMath::shift($latest, 1) . '-01');
        $bx = self::bases();
        $rest = [];
        if ($isDivision) {
            /* The division's own bases; the control is the rest of the unit. */
            $bases = [];
            foreach ($bx['division'] as $b => $d) {
                if ((int)$d === $did) $bases[] = $b; else $rest[] = $b;
            }
        } else {
            $bases = $bx['by_territory'][$tid] ?? [];
            /* Bases combined, renamed or split over time are one line on this chart. */
            if ($bases && class_exists('CementSheetBaseChangeService')) {
                [$bases, $trendPhases] = CementSheetBaseChangeService::expand($bases, $bx['names'] ?? [], null, null);
            }
            foreach ($bx['division'] as $b => $d) if ($d === (int)$t['division_id'] && !in_array($b, $bases, true)) $rest[] = $b;
        }

        $rows = [];
        foreach ($months as $m) {
            $state = self::monthState($m);
            $rows[] = ['month' => $m, 'label' => CementSheetRoiMath::date($m . '-01')->format('M y'), 'state' => $state,
                'value' => $bases ? self::monthSum($mx, $bases, $m, $team, true) : null,
                'value_ly' => $bases ? self::monthSum($mx, $bases, CementSheetRoiMath::shift($m, -12), $team) : null,
                'control' => $rest ? self::monthSum($mx, $rest, $m, $team, true) : null];
        }
        $complete = array_map(static fn($r) => $r['state'] === 'complete' ? $r['value'] : null, $rows);
        $chg = CementSheetRoiMath::changes($complete);
        $ma = CementSheetRoiMath::moving($complete, 3);
        $firstC = null;
        $firstCtrl = null;
        foreach ($rows as $r) {
            if ($r['state'] === 'complete' && $r['value'] > 0 && $firstC === null) { $firstC = $r['value']; $firstCtrl = $r['control']; }
        }
        foreach ($rows as $i => &$r) {
            $r['mom'] = $chg[$i];
            $r['ma3'] = $ma[$i];
            $r['yoy'] = $r['state'] === 'complete' ? CementSheetRoiMath::uplift($r['value'], $r['value_ly']) : null;
            $r['index'] = $firstC && $r['state'] === 'complete' ? $r['value'] / $firstC * 100 : null;
            $r['control_index'] = $firstCtrl && $r['state'] === 'complete' && $r['control'] !== null ? $r['control'] / $firstCtrl * 100 : null;
        }
        unset($r);
        $teams = [];
        foreach ($bases as $b) foreach (array_keys($mx[$b] ?? []) as $tm) $teams[$tm] = true;
        $teamSeries = [];
        foreach (array_keys($teams) as $tm) {
            $teamSeries[] = ['team' => $tm === '' ? 'No team' : $tm,
                'values' => array_map(static fn($m) => self::monthSum($mx, $bases, $m, (string)$tm, true), $months)];
        }
        $programs = self::q(
            "SELECT a.id, a.activity_code, a.title, a.executed_date, a.actual_cost, ty.name AS type_name FROM activities a
             JOIN activity_types ty ON ty.id = a.activity_type_id
             LEFT JOIN territories tr ON tr.id = a.territory_id AND tr.sbu_id = a.sbu_id
             WHERE a.sbu_id = ? AND " . ($isDivision ? 'COALESCE(tr.division_id, a.division_id) = ?' : 'a.territory_id = ?') . "
               AND a.deleted_at IS NULL AND a.executed_date IS NOT NULL
               AND a.executed_date >= ? AND a.status IN ('COMPLETED','INSTALLED','PUBLISHED')
               AND (ty.category = 'ENGAGEMENT' OR LOWER(ty.name) LIKE '%seminar%' OR ty.code LIKE 'SEM%')
             ORDER BY a.executed_date",
            [Sbu::id(), $isDivision ? $did : $tid, $months[0] . '-01']
        )->fetchAll();
        foreach ($programs as &$p) $p['month'] = substr($p['executed_date'], 0, 7);
        unset($p);

        $idx = array_flip($months);
        $completeIdx = array_keys(array_filter($rows, static fn($r) => $r['state'] === 'complete'));
        $lastC = $completeIdx ? max($completeIdx) : null;
        $sum = static function (array $ids) use ($rows): ?float {
            $s = 0.0;
            foreach ($ids as $i) { if (!isset($rows[$i]) || $rows[$i]['state'] !== 'complete') return null; $s += $rows[$i]['value']; }
            return $s;
        };
        $last3 = $lastC !== null ? $sum([$lastC - 2, $lastC - 1, $lastC]) : null;
        $prev3 = $lastC !== null ? $sum([$lastC - 5, $lastC - 4, $lastC - 3]) : null;
        $ly3 = null;
        if ($lastC !== null && $lastC >= 2 && $bases) {
            $ly3 = self::sumMonths($mx, $bases, [CementSheetRoiMath::shift($months[$lastC - 2], -12), CementSheetRoiMath::shift($months[$lastC - 1], -12), CementSheetRoiMath::shift($months[$lastC], -12)], $team);
        }
        $slope = CementSheetRoiMath::slope($complete);
        $ctrlSlope = CementSheetRoiMath::slope(array_map(static fn($r) => $r['state'] === 'complete' ? $r['control'] : null, $rows));

        return [
            'available' => true, 'territory' => $t, 'team' => $team, 'bases' => $bases,
            'phases' => array_map(static fn($c) => ['month' => $c['month'], 'text' => $c['text'], 'note' => $c['note']], $trendPhases ?? []),
            'base_how' => array_map(static fn($b) => $bx['how'][$b] ?? '', $bases),
            'rows' => $rows, 'teams' => $teamSeries, 'programs' => $programs,
            'summary' => ['direction' => $slope['direction'], 'slope_pct' => $slope['pct'], 'r2' => $slope['r2'],
                'control_direction' => $ctrlSlope['direction'], 'control_slope_pct' => $ctrlSlope['pct'],
                'last3' => $last3, 'prev3' => $prev3,
                'growth' => CementSheetRoiMath::change($last3, $prev3, 3)['pct'],
                'growth_change' => CementSheetRoiMath::change($last3, $prev3, 3)['change'],
                'growth_material' => CementSheetRoiMath::material($prev3, 3),
                'movement' => CementSheetRoiMath::movement(CementSheetRoiMath::change($last3, $prev3, 3)['pct']),
                'ly3' => $ly3, 'yoy' => CementSheetRoiMath::change($last3, $ly3, 3)['pct'],
                'yoy_change' => CementSheetRoiMath::change($last3, $ly3, 3)['change'],
                'yoy_material' => CementSheetRoiMath::material($ly3, 3),
                'base_floor' => CementSheetRoiMath::floor(3),
                'latest_complete' => $lastC !== null ? $months[$lastC] : null],
            'note' => !$bases ? 'No sales base is mapped to this ' . ($isDivision ? 'division' : 'territory') . ' yet.'
                : ($isDivision
                    ? 'The whole division (' . count($bases) . ' bases) against the rest of the unit (' . count($rest) . ' bases).'
                    : 'Rest of ' . ($t['division_name'] ?: 'the division') . ' uses ' . count($rest) . ' other bases.'),
        ];
    }

    /* ============================================================
       CALCULATION PROOF
    ============================================================ */

    /** Taka the way the business writes it: crore and lakh above a lakh. */
    private static function tk(?float $v): string
    {
        if ($v === null) return 'not loaded';
        $a = abs($v);
        if ($a >= 1e7) return 'Tk ' . number_format($v / 1e7, 2) . ' cr';
        if ($a >= 1e5) return 'Tk ' . number_format($v / 1e5, 2) . ' lakh';
        return 'Tk ' . number_format($v);
    }

    /** A percentage at full working precision, so a reader can re-do the division. */
    private static function pc(?float $v, int $dp = 2): string
    {
        return $v === null ? '—' : ($v > 0 ? '+' : '') . number_format($v * 100, $dp) . '%';
    }

    private static function ym(?string $m): string
    {
        return $m === null ? '—' : date('M y', (int)strtotime($m . '-01'));
    }

    private static function span(array $months): string
    {
        return $months ? self::ym($months[0]) . '–' . self::ym(end($months)) : '—';
    }

    /**
     * Every number on one program's scorecard, with the formula it came from
     * and the arithmetic written out.
     *
     * This exists so that a figure can be argued with on its merits rather
     * than on whether the screen is trustworthy: each row names the rule, the
     * substitution and the result, and the results are at a precision that
     * can be checked against the monthly evidence table underneath.
     */
    public static function proof(int $id, array $f): array
    {
        $d = self::detail($id, $f);
        $i = $d['item'];
        $roiOn = self::roiOn($f);
        $w = $i['windows'] ?? [];
        $s = $i['seasonal'] ?? [];
        $row = static fn(string $label, string $formula, string $sub, string $result, string $note = '') =>
            ['label' => $label, 'formula' => $formula, 'substitution' => $sub, 'result' => $result, 'note' => $note];

        /* ---- 1. the windows ---- */
        $eventRule = substr($i['executed_date'], 8, 2) === '01'
            ? 'The program ran on the 1st, so the event month counts as the first post month.'
            : 'The event month (' . self::ym($i['event_month']['month']) . ') is left out of both averages: part of it '
              . 'happened before the program, so counting it would mix the two periods.';
        $windows = [
            $row('Baseline — 3 full months before', 'M-3 to M-1', self::span($w['pre3']['months'] ?? []),
                self::tk($i['pre3']) . ' total · ' . self::tk($i['pre3_avg']) . ' a month'),
            $row('Post — 3 full months after', 'M+1 to M+3', self::span($w['post3']['months'] ?? []),
                self::tk($i['post3']) . ' total · ' . self::tk($i['post3_avg']) . ' a month'),
            $row('Prior-year baseline', 'the same months as M-3 to M-1, one year earlier', self::span($i['prior_year_pre_months'] ?? []),
                self::tk($i['prior_year_pre']) . ($i['prior_year_pre_avg'] === null ? '' : ' total · ' . self::tk($i['prior_year_pre_avg']) . ' a month')),
            $row('Prior-year post', 'the same months as M+1 to M+3, one year earlier', self::span($i['prior_year_months'] ?? []),
                self::tk($i['prior_year']) . ($i['prior_year_avg'] === null ? '' : ' total · ' . self::tk($i['prior_year_avg']) . ' a month')),
            $row('Prior 30 days', 'the 30 days ending the day before the program', ($w['pre30']['from'] ?? '') . ' to ' . ($w['pre30']['to_exclusive'] ?? ''),
                self::tk($i['pre30']), $i['pre30'] === null ? 'This unit reports one total a month, so no 30-day window can be read from it.' : ''),
            $row('First 30 days', 'the 30 days from the program date', ($w['post30']['from'] ?? '') . ' to ' . ($w['post30']['to_exclusive'] ?? ''),
                self::tk($i['post30'])),
        ];

        /* ---- 2. the three views ---- */
        $views = [
            $row('30-day (early signal)', '(first 30d − prior 30d) ÷ prior 30d',
                $i['uplift30'] === null ? 'not available' : self::tk($i['post30']) . ' − ' . self::tk($i['pre30']) . ' = '
                    . self::tk($i['change30']['change']) . ', ÷ ' . self::tk($i['pre30']),
                self::pc($i['uplift30']), 'Fast read on a small window; one big invoice can move it.'),
            $row('3-month (plain pre/post)', '(post 3M avg − pre 3M avg) ÷ pre 3M avg',
                $i['uplift3'] === null ? 'baseline under the floor' : self::tk($i['post3_avg']) . ' − ' . self::tk($i['pre3_avg']) . ', ÷ ' . self::tk($i['pre3_avg']),
                self::pc($i['uplift3']),
                'Totals give the same percentage as averages, because both sides are divided by 3. It credits every extra taka to the program.'),
            $row('Year-on-year level', '(post 3M − same 3 months last year) ÷ last year',
                $i['yoy'] === null ? 'last year not loaded' : self::tk($i['post3']) . ' − ' . self::tk($i['prior_year']) . ' = '
                    . self::tk($i['yoy_change']['change']) . ', ÷ ' . self::tk($i['prior_year']),
                self::pc($i['yoy']),
                'Seasonality check. On its own it still mixes the program with a year of ordinary business growth.'),
        ];

        /* ---- 3. year-on-year like-for-like: the headline ---- */
        $lfl = [
            $row('Are the two years the same set of sales?',
                'this year\'s baseline must be within ' . round(self::LY_LEVEL_BAND * 100) . '% of last year\'s',
                $i['ly_level_shift'] === null ? 'last year\'s baseline not loaded'
                    : self::tk($i['pre3']) . ' against ' . self::tk($i['prior_year_pre']) . ' = ' . self::pc($i['ly_level_shift']),
                $i['ly_comparable'] ? 'Yes — comparable' : 'NO — treat everything below with caution',
                $i['ly_comparable'] ? '' : 'A gap this size normally means the territory\'s sales bases were remapped, so last year describes a different territory. Record the change on Sales Data › Base changes.'),
            $row('This year\'s growth', '(post 3M − pre 3M) ÷ pre 3M',
                $i['uplift3'] === null ? '—' : self::tk($i['post3']) . ' ÷ ' . self::tk($i['pre3']) . ' − 1', self::pc($i['uplift3'])),
            $row('Last year\'s own growth', '(prior-year post − prior-year pre) ÷ prior-year pre',
                $s['ly_uplift'] === null ? 'prior-year baseline not loaded' : self::tk($i['prior_year']) . ' ÷ ' . self::tk($i['prior_year_pre']) . ' − 1',
                self::pc($s['ly_uplift'] ?? null), 'What the same months did a year ago, with no program.'),
            $row('Growth the program can claim', 'this year\'s growth − last year\'s own growth',
                $s['uplift'] === null ? 'not available' : self::pc($i['uplift3']) . ' − ' . self::pc($s['ly_uplift'] ?? null),
                self::pc($s['uplift'] ?? null), 'The headline figure. Everything seasonal has been taken out of it.'),
            $row('Sales last year would predict', 'pre 3M × (1 + last year\'s own growth)',
                ($s['expected_post'] ?? null) === null ? '—' : self::tk($i['pre3']) . ' × (1 ' . (($s['ly_uplift'] ?? 0) >= 0 ? '+ ' : '− ')
                    . number_format(abs(($s['ly_uplift'] ?? 0) * 100), 2) . '%)',
                self::tk($s['expected_post'] ?? null)),
            $row('Incremental sales (year-on-year adjusted)', 'post 3M − sales last year would predict',
                ($s['incremental_sales'] ?? null) === null ? '—' : self::tk($i['post3']) . ' − ' . self::tk($s['expected_post'] ?? null),
                self::tk($s['incremental_sales'] ?? null), 'This is what the ROI tab prices, not the plain pre/post difference.'),
            $row('Incremental sales (plain pre/post, for comparison)', 'post 3M − pre 3M',
                $i['post3'] === null ? '—' : self::tk($i['post3']) . ' − ' . self::tk($i['pre3']),
                self::tk($i['pre_post']['incremental_sales'] ?? null),
                'Larger, because it also counts whatever the months would have done anyway.'),
        ];
        /*
         * A pooled program's own share. The rows above are the measurement --
         * one set of sales, read once. This row is what this program is
         * credited with out of it, so the programs sharing those sales add up
         * to the increase instead of each claiming all of it.
         */
        if (!empty($i['pool'])) {
            $p = $i['pool'];
            $lfl[] = $row('This program\'s share',
                'the group\'s incremental sales split ' . ($p['split'] === 'cost' ? 'in proportion to cost' : 'equally'),
                $p['size'] . ' programs measured on the same sales in ' . $p['place'] . ' around ' . self::ym($p['months'])
                    . ' · this one carries ' . round($p['share'] * 100, 1) . '%',
                self::tk($i['selected']['incremental_sales'] ?? null),
                'ROI below is the group\'s return on the group\'s cost — the only return this evidence can support.');
        }

        /* ---- 4. growth or de-growth ---- */
        $movement = [
            $row('Direction', 'growth above +' . round(CementSheetRoiMath::SAME_BAND * 100, 1) . '%, de-growth below −'
                . round(CementSheetRoiMath::SAME_BAND * 100, 1) . '%, otherwise flat',
                self::pc($i['selected']['uplift'] ?? null) . ' on the ' . $i['basis_label'],
                $i['movement']),
            $row('Change in Taka', 'post 3M − pre 3M',
                $i['change3']['change'] === null ? '—' : self::tk($i['post3']) . ' − ' . self::tk($i['pre3']),
                self::tk($i['change3']['change']), 'Reported whether or not a percentage can be.'),
            $row('Is a percentage allowed?', 'baseline ≥ Tk ' . number_format(CementSheetRoiMath::floor(3)) . ' over 3 months',
                self::tk($i['pre3']) . ' baseline', $i['material'] ? 'Yes' : 'No — percentages withheld, Taka shown instead'),
        ];

        /* ---- 5. the ROI chain ---- */
        $roi = [];
        if (!$roiOn) {
            $roi[] = $row('Gross profit and ROI', 'incremental sales × contribution margin, then (GP − cost) ÷ cost',
                'not calculated here', 'See the ROI tab',
                'Pricing sales needs a contribution margin Finance owns. The effectiveness views deliberately stop at sales, so a wrong margin cannot make every return on the page wrong.');
        } else {
            $sel = $i['selected'];
            $roi = [
                $row('Contribution margin', 'from Finance\'s unit economics, or the margin set on this tab',
                    $i['margin_source'], $i['margin'] === null ? 'not set' : number_format($i['margin'] * 100, 2) . '%'),
                $row('Incremental sales', 'on the ' . $i['basis_label'], '', self::tk($sel['incremental_sales'] ?? null)),
                $row('Incremental gross profit', 'incremental sales × margin',
                    ($sel['incremental_gp'] ?? null) === null ? '—' : self::tk($sel['incremental_sales'] ?? null) . ' × '
                        . number_format(($i['margin'] ?? 0) * 100, 2) . '%',
                    self::tk($sel['incremental_gp'] ?? null)),
                $row('Program cost', $i['cost_source'], '', self::tk($i['cost'])),
                $row('Marketing ROI', '(incremental GP − cost) ÷ cost',
                    ($sel['roi'] ?? null) === null ? '—' : '(' . self::tk($sel['incremental_gp'] ?? null) . ' − ' . self::tk($i['cost']) . ') ÷ ' . self::tk($i['cost']),
                    self::pc($sel['roi'] ?? null)),
                $row('Incremental ROAS', 'incremental sales ÷ cost',
                    ($sel['roas'] ?? null) === null ? '—' : self::tk($sel['incremental_sales'] ?? null) . ' ÷ ' . self::tk($i['cost']),
                    ($sel['roas'] ?? null) === null ? '—' : number_format($sel['roas'], 2) . 'x'),
                $row('Break-even ROAS', '1 ÷ margin',
                    ($i['margin'] ?? 0) > 0 ? '1 ÷ ' . number_format($i['margin'] * 100, 2) . '%' : '—',
                    ($i['margin'] ?? 0) > 0 ? number_format(1 / $i['margin'], 2) . 'x' : '—',
                    'Below this, extra sales do not cover the cost however good the growth looks.'),
                $row('ROI and ROAS agree', 'ROI = ROAS × margin − 1',
                    ($sel['roas'] ?? null) === null || ($i['margin'] ?? null) === null ? '—'
                        : number_format($sel['roas'], 2) . ' × ' . number_format($i['margin'] * 100, 2) . '% − 1',
                    ($sel['roas'] ?? null) === null || ($i['margin'] ?? null) === null ? '—' : self::pc($sel['roas'] * $i['margin'] - 1),
                    'A check on the chain: this must equal the ROI above.'),
            ];
        }

        /* ---- 6. confidence ---- */
        $confidence = [
            $row('Rating', 'Low if anything below applies; otherwise Medium for a territory, and never High for a geography read',
                $i['confidence_why'] ? implode('; ', $i['confidence_why']) : 'nothing weakens this read',
                $i['confidence']),
            $row('Why never High', 'the design document makes geography the lower-confidence fallback',
                'measured on ' . ($i['measured_on'] === 'TERRITORY' ? 'the territory\'s mapped bases' : 'the whole division'),
                $i['measured_on'] === 'TERRITORY' ? 'capped at Medium' : 'capped at Low',
                'A saved customer cohort of named participants is the High-confidence method.'),
        ];

        return [
            'item' => $i,
            'roi_on' => $roiOn,
            'event_rule' => $eventRule,
            'sections' => [
                ['key' => 'windows', 'title' => '1. The periods being compared', 'note' => $eventRule, 'rows' => $windows],
                ['key' => 'views', 'title' => '2. The three views of effectiveness',
                    'note' => 'The same sales read three ways. None of them is wrong; they answer different questions.', 'rows' => $views],
                ['key' => 'lfl', 'title' => '3. Year-on-year, like for like',
                    'note' => 'Last year\'s own growth over the same calendar months, taken out of this year\'s. This is the headline.', 'rows' => $lfl],
                ['key' => 'movement', 'title' => '4. Growth or de-growth', 'note' => '', 'rows' => $movement],
                ['key' => 'roi', 'title' => '5. From sales to money', 'note' => '', 'rows' => $roi],
                ['key' => 'confidence', 'title' => '6. How much weight to put on it', 'note' => '', 'rows' => $confidence],
            ],
            'rules' => $i['formula'] ?? [],
            'cutoffs' => self::cutoffs($roiOn),
        ];
    }

    public const PROOF_HEADERS = ['Section', 'Figure', 'Rule', 'Arithmetic', 'Result', 'Note'];

    public static function proofRows(array $proof): array
    {
        $rows = [];
        foreach ($proof['sections'] as $s) {
            foreach ($s['rows'] as $r) {
                $rows[] = [$s['title'], $r['label'], $r['formula'], $r['substitution'], $r['result'], $r['note']];
            }
        }
        $rows[] = ['Decision cut-offs', '', '', '', '', ''];
        foreach ($proof['cutoffs'] as [$action, $rule, $why]) {
            $rows[] = ['Decision cut-offs', $action, $rule, '', '', $why];
        }
        return $rows;
    }

    /** Excel rows, reproducing the filtered screen. */
    public static function exportRows(array $data): array
    {
        $rows = [];
        foreach ($data['items'] as $i) {
            $s = $i['selected'];
            $rows[] = [$i['activity_code'], $i['title'], $i['type_name'], $i['executed_date'], $i['division_name'], $i['territory_name'],
                implode(', ', $i['bases']), $i['team'] ?: 'All teams', $i['status'], $i['confidence'],
                implode('; ', $i['confidence_why'] ?? []), $i['verdict'], $i['movement'], $i['trend']['direction'],
                $i['cost'], $i['cost_source'], $i['margin'], $i['margin_source'],
                $i['prev_month']['value'], $i['event_month']['value'], $i['next_month']['value'],
                $i['pre30'], $i['post30'], $i['uplift30'],
                $i['pre3'], $i['post3'], $i['change3']['change'], $i['uplift3'], $i['material'] ? 'Yes' : 'No',
                $i['prior_year_pre'], $i['prior_year'], $i['yoy'], $i['ly_uplift'],
                $i['seasonal']['uplift'] ?? null, $i['seasonal']['expected_post'] ?? null, $i['seasonal']['incremental_sales'] ?? null,
                $i['pre_post']['incremental_sales'] ?? null,
                $i['control']['control_uplift'] ?? null, $i['control_econ']['incremental_sales'] ?? null,
                $i['basis_label'], $s['incremental_sales'], $s['incremental_gp'], $s['roi'], $s['roas'],
                $i['recommendation'], implode('; ', $i['flags'])];
        }
        return $rows;
    }

    /**
     * One column per figure on screen, with the percentages as unrounded
     * fractions so the workbook reproduces the screen exactly rather than
     * reproducing its rounding.
     */
    public const EXPORT_HEADERS = ['Program', 'Title', 'Type', 'Executed', 'Division', 'Territory', 'Bases', 'Team',
        'Readiness', 'Confidence', 'What weakens this read', 'Verdict', 'Growth / de-growth', 'Trend',
        'Cost BDT', 'Cost source', 'Margin (fraction)', 'Margin source',
        'Previous month BDT', 'Event month BDT', 'Next month BDT', 'Pre 30 days BDT', 'Post 30 days BDT', '30-day uplift (fraction)',
        'Pre 3 months BDT', 'Post 3 months BDT', 'Change BDT', '3M uplift (fraction)', 'Baseline above floor',
        'Prior-year pre 3 months BDT', 'Prior-year post 3 months BDT', 'YoY level (fraction)', 'Last year own growth (fraction)',
        'YoY adjusted uplift (fraction)', 'Sales last year would predict BDT', 'Incremental sales YoY adjusted BDT',
        'Incremental sales plain pre/post BDT',
        'Division control change (fraction)', 'Incremental sales control adjusted BDT',
        'Basis used', 'Incremental sales on basis BDT', 'Incremental GP BDT', 'ROI (fraction)', 'Incremental ROAS',
        'Suggested action', 'Flags'];
    /**
     * A plain one-sheet workbook (inline strings, no styles), so the export
     * does not depend on any other writer. Falls back to CSV without ZipArchive.
     */
    public static function sendWorkbook(array $headers, array $rows, string $meta, string $name): void
    {
        if (!class_exists('ZipArchive')) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $name . '.csv"');
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers, ',', '"', '');
            foreach ($rows as $r) fputcsv($out, $r, ',', '"', '');
            fclose($out);
            return;
        }
        $x = static fn($v) => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $col = static function (int $i): string {
            $s = '';
            for ($n = $i; $n >= 0; $n = intdiv($n, 26) - 1) $s = chr(65 + $n % 26) . $s;
            return $s;
        };
        $sheet = static function (array $all) use ($x, $col): string {
            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
            foreach ($all as $ri => $r) {
                $xml .= '<row r="' . ($ri + 1) . '">';
                foreach (array_values($r) as $ci => $v) {
                    $ref = $col($ci) . ($ri + 1);
                    if ($v === null || $v === '') continue;
                    if (is_int($v) || is_float($v)) $xml .= '<c r="' . $ref . '"><v>' . (is_finite((float)$v) ? $v : 0) . '</v></c>';
                    else $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
                }
                $xml .= '</row>';
            }
            return $xml . '</sheetData></worksheet>';
        };
        $tmp = tempnam(sys_get_temp_dir(), 'xl');
        $z = new ZipArchive();
        $z->open($tmp, ZipArchive::OVERWRITE);
        $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Programs" sheetId="1" r:id="rId1"/><sheet name="Filters" sheetId="2" r:id="rId2"/></sheets></workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/></Relationships>');
        $z->addFromString('xl/worksheets/sheet1.xml', $sheet(array_merge([$headers], $rows)));
        $z->addFromString('xl/worksheets/sheet2.xml', $sheet([['Generated', date('Y-m-d H:i:s')], ['Filters and totals', $meta]]));
        $z->close();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $name . '.xlsx"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
    }
}