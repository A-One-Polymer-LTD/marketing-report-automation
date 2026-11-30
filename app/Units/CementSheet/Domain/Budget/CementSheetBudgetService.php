<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of BudgetService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Budget\BudgetService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetBudgetService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to BudgetService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The marketing budget workbook.
 *
 * Deliberately separate from plan_targets. Those are volume targets —
 * eighty seminars, sixty posts — and they answer "did we do the work".
 * This answers "did we spend what we said we would", and the two have
 * different taxonomies: Outdoor is one budget line covering several
 * activity heads, while Facebook and Youtube are separate lines the
 * register calls by a single name.
 *
 * Keeping them apart means neither has to be distorted to fit the other.
 */
final class CementSheetBudgetService
{
    private const MONTHS = ['Jan','Feb','Mar','Apr','May','Jun',
                            'Jul','Aug','Sep','Oct','Nov','Dec'];

    /* ============================================================
       HEADS
    ============================================================ */

    /** A query taking the unit as its only parameter. */
    private static function rows(string $sql): array
    {
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }

    public static function heads(): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT * FROM budget_heads WHERE sbu_id = ? AND status = 'ACTIVE'
             ORDER BY sort_order, name"
        );
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }

    public static function saveHead(array $d): int
    {
        Validator::required($d, ['name']);

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO budget_heads (name, description, type_codes, sort_order)
             VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE
               description = VALUES(description),
               type_codes  = VALUES(type_codes),
               sort_order  = VALUES(sort_order)'
        )->execute([
            clean_text((string)$d['name']),
            ($d['description'] ?? '') !== '' ? clean_text((string)$d['description']) : null,
            ($d['type_codes'] ?? '') !== '' ? strtoupper(trim((string)$d['type_codes'])) : null,
            (int)($d['sort_order'] ?? 50),
        ]);

        /*
         * lastInsertId() is 0 when ON DUPLICATE KEY UPDATE only
         * updated. The importer took that 0 as a budget head id and
         * every monthly figure for an existing head failed on the
         * foreign key — which is why budget_lines was empty however
         * many times the workbook was loaded.
         *
         * Read the id back by name instead. It is the unique key, so
         * this is exact whether the row was inserted or updated.
         */
        $id = (int)$pdo->lastInsertId();

        if (!$id) {
            $stmt = $pdo->prepare('SELECT id FROM budget_heads WHERE name = ? AND sbu_id = ?');
            $stmt->execute([clean_text((string)$d['name']), Sbu::id()]);
            $id = (int)($stmt->fetchColumn() ?: 0);
        }

        if (!$id) {
            throw new RuntimeException(
                'Could not save the budget head "' . $d['name'] . '".'
            );
        }

        Audit::log('BUDGET_HEAD_SAVE', 'budget_head', $id, ['name' => $d['name']]);

        return $id;
    }

    /* ============================================================
       THE GRID
    ============================================================ */

    /**
     * Budget against actual, one row per head, twelve months across.
     *
     * Columns run in fiscal order, so a July-to-June year reads left to
     * right the way the business thinks about it, while the underlying
     * month numbers stay calendar months.
     */
    public static function grid(int $year, ?int $divisionId = null): array
    {
        $start = CementSheetMetricsService::fiscalStartMonth();

        $order = [];
        for ($i = 0; $i < 12; $i++) {
            $order[] = (($start - 1 + $i) % 12) + 1;
        }

        $params = [$year];
        $filter = $divisionId ? ' AND v.division_id = ?' : ' AND v.division_id IS NULL';

        if ($divisionId) {
            $params[] = $divisionId;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT v.budget_head_id, v.budget_head, v.description,
                    v.month_no, v.budget, v.actual
             FROM v_budget_vs_actual v
             WHERE v.plan_year = ? AND " . Sbu::sql('v') . ' AND ' . CementSheetProductLine::sql('v') . " $filter
             ORDER BY v.budget_head_id, v.month_no"
        );
        $stmt->execute($params);

        $rows = [];

        foreach ($stmt->fetchAll() as $r) {
            $key = (int)$r['budget_head_id'];

            $rows[$key] ??= [
                'budget_head_id' => $key,
                'budget_head'    => $r['budget_head'],
                'description'    => $r['description'],
                'months'         => array_fill(1, 12, null),
                'actuals'        => array_fill(1, 12, 0.0),
                'budget_total'   => 0.0,
                'actual_total'   => 0.0,
            ];

            /* Added, not assigned: with "Both" lines showing, Cement
               Sheet and Dura Roof each have a row for the same month. */
            $m = (int)$r['month_no'];
            $rows[$key]['months'][$m]   = ($rows[$key]['months'][$m] ?? 0.0) + (float)$r['budget'];
            $rows[$key]['actuals'][$m] += (float)$r['actual'];
            $rows[$key]['budget_total'] += (float)$r['budget'];
            $rows[$key]['actual_total'] += (float)$r['actual'];
        }

        /*
         * Actual spend, worked out here rather than by the view.
         *
         * The view links an activity head to a budget head only through
         * budget_heads.type_codes. Anwar Cement and Anwar Ispat had no
         * codes on any head, so their whole annual budget showed Tk 0
         * spent; Cement Sheet's Tk 7.8 crore of conferences and A1
         * Polymer's stickers, leaflets and events were in no head at all
         * and simply did not appear. Now: the codes first, then the head's
         * own "budget head" label, then a head of the same name -- and
         * whatever still matches nothing is shown on its own line
         * instead of disappearing from the total.
         */
        [$actuals, $unlinked] = self::actualsByHead($year, $divisionId);

        foreach ($rows as &$row) {
            $row['actuals']      = array_fill(1, 12, 0.0);
            $row['actual_total'] = 0.0;
        }
        unset($row);

        foreach ($actuals as $headId => $info) {
            $rows[$headId] ??= [
                'budget_head_id' => $headId,
                'budget_head'    => $info['name'],
                'description'    => null,
                'months'         => array_fill(1, 12, null),
                'actuals'        => array_fill(1, 12, 0.0),
                'budget_total'   => 0.0,
                'actual_total'   => 0.0,
            ];
            foreach ($info['months'] as $m => $v) {
                $rows[$headId]['actuals'][$m] += $v;
                $rows[$headId]['actual_total'] += $v;
            }
            $rows[$headId]['activity_heads'] = $info['types'];
        }

        if ($unlinked['total'] > 0) {
            arsort($unlinked['types']);
            $names = [];
            foreach (array_slice($unlinked['types'], 0, 8, true) as $n => $v) {
                $names[] = $n . ' (Tk ' . number_format($v / 100000, 2) . ' lakh)';
            }
            $rows[0] = [
                'budget_head_id' => 0,
                'budget_head'    => 'Not linked to a budget head',
                'description'    => 'Spent under: ' . implode(', ', $names)
                    . (count($unlinked['types']) > 8 ? ' and ' . (count($unlinked['types']) - 8) . ' more' : '')
                    . '. Link these activity heads to a budget head (Budget heads, "Activity heads covered").',
                'months'         => array_fill(1, 12, null),
                'actuals'        => $unlinked['months'],
                'budget_total'   => 0.0,
                'actual_total'   => $unlinked['total'],
                'unlinked'       => true,
                'activity_heads' => array_keys($unlinked['types']),
            ];
        }

        /* Budget heads in their own order, the unlinked line last. */
        $unl = $rows[0] ?? null;
        unset($rows[0]);
        $rows = array_values($rows);
        if ($unl) {
            $rows[] = $unl;
        }

        $budgetTotal = array_sum(array_column($rows, 'budget_total'));

        foreach ($rows as &$row) {
            $row['variance'] = $row['actual_total'] - $row['budget_total'];

            /* Percentage of the whole budget — the column the finance
               sheet carries next to every line. */
            $row['share'] = $budgetTotal > 0
                ? round($row['budget_total'] / $budgetTotal * 100, 2)
                : null;

            /* Utilisation is meaningless against a zero budget, so it
               stays null rather than becoming a misleading 0% or ∞. */
            $row['used'] = $row['budget_total'] > 0
                ? round($row['actual_total'] / $row['budget_total'] * 100, 1)
                : null;
        }

        $projections = self::projections($year);

        return [
            'year'         => $year,
            'label'        => CementSheetMetricsService::yearBounds($year)[2],
            'month_order'  => $order,
            'month_names'  => array_map(fn(int $m): string => self::MONTHS[$m - 1], $order),
            'rows'         => $rows,
            'budget_total' => $budgetTotal,
            'actual_total' => array_sum(array_column($rows, 'actual_total')),
            'projections'  => $projections,
            'projected_total' => array_sum($projections),
            'years'        => self::years(),
        ];
    }

    /**
     * Actual spend in a calendar year, by budget head.
     *
     * @return array{0: array<int, array{name:string, months:array<int,float>, types:array<int,string>}>,
     *               1: array{total:float, months:array<int,float>, types:array<string,float>}}
     */
    private static function actualsByHead(int $year, ?int $divisionId): array
    {
        [$from, $to] = CementSheetMetricsService::yearBounds($year);

        $out      = [];
        $unlinked = ['total' => 0.0, 'months' => array_fill(1, 12, 0.0), 'types' => []];

        foreach (self::activitySpend($from, $to, $divisionId) as $r) {
            $m = (int)substr($r['month'], 5, 2);
            $v = (float)$r['spend'];

            if (!$r['head']) {
                $unlinked['total']     += $v;
                $unlinked['months'][$m] += $v;
                $unlinked['types'][$r['type']] = ($unlinked['types'][$r['type']] ?? 0) + $v;
                continue;
            }

            $id = (int)$r['head']['id'];
            $out[$id] ??= ['name' => (string)$r['head']['name'], 'months' => array_fill(1, 12, 0.0), 'types' => []];
            $out[$id]['months'][$m] += $v;
            if (!in_array($r['type'], $out[$id]['types'], true)) {
                $out[$id]['types'][] = $r['type'];
            }
        }

        /* Signs and billboards kept only in the asset register. */
        $assetTypes = [];
        foreach (self::assetSpend($from, $to, $divisionId, array_keys($out)) as $r) {
            $id = (int)$r['head']['id'];
            $m  = (int)substr($r['month'], 5, 2);
            $out[$id] ??= ['name' => (string)$r['head']['name'], 'months' => array_fill(1, 12, 0.0), 'types' => []];
            $out[$id]['months'][$m] += (float)$r['spend'];
            $assetTypes[$id][$r['type']] = true;
        }
        foreach ($assetTypes as $id => $types) {
            $out[$id]['types'][] = 'asset register (' . implode(', ', array_keys($types)) . ')';
        }

        return [$out, $unlinked];
    }

    /**
     * The unit's budget heads, indexed by the activity-head codes they
     * cover and by their own name.
     *
     * @return array{0: array<string,array>, 1: array<string,array>}
     */
    private static function headIndex(): array
    {
        $heads = self::rows("SELECT id, name, type_codes FROM budget_heads WHERE sbu_id = ? AND status = 'ACTIVE' ORDER BY sort_order, id");

        $byCode = $byName = [];
        foreach ($heads as $h) {
            foreach (array_filter(array_map('trim', explode(',', (string)$h['type_codes']))) as $code) {
                $byCode[strtoupper($code)] ??= $h;
            }
            $byName[compare_key((string)$h['name'])] ??= $h;
        }

        return [$byCode, $byName];
    }

    /**
     * Recorded activity spend between two dates, by activity head and
     * month, each line with the budget head it belongs to (or null).
     *
     * An activity head belongs to a budget head through the head's codes
     * first, then the activity head's own "budget head" label, then a
     * budget head of the same name.
     *
     * @return list<array{type:string, month:string, spend:float, head:?array}>
     */
    private static function activitySpend(string $from, string $to, ?int $divisionId): array
    {
        [$byCode, $byName] = self::headIndex();

        $params = [Sbu::id(), $from, $to];
        $divSql = '';
        if ($divisionId) {
            $divSql   = ' AND a.division_id = ?';
            $params[] = $divisionId;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT t.id, t.code, t.name, t.budget_head,
                    DATE_FORMAT(COALESCE(a.executed_date, a.planned_date), '%Y-%m') AS month,
                    SUM(a.actual_cost) AS spend
               FROM activities a
               JOIN activity_types t ON t.id = a.activity_type_id
              WHERE a.deleted_at IS NULL AND a.sbu_id = ? AND " . CementSheetProductLine::sql('a') . "
                AND a.actual_cost IS NOT NULL AND a.actual_cost <> 0
                AND COALESCE(a.executed_date, a.planned_date) BETWEEN ? AND ? $divSql
              GROUP BY t.id, t.code, t.name, t.budget_head, month"
        );
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[] = [
                'type'  => (string)$r['name'],
                'month' => (string)$r['month'],
                'spend' => (float)$r['spend'],
                'head'  => $byCode[strtoupper((string)$r['code'])]
                    ?? ($r['budget_head'] !== null ? ($byName[compare_key((string)$r['budget_head'])] ?? null) : null)
                    ?? ($byName[compare_key((string)$r['name'])] ?? null),
            ];
        }

        return $out;
    }

    /**
     * Spend on signs, billboards and POP that lives only in the asset
     * register, by budget head and month of installation.
     *
     * Anwar Ispat's billboards, road signs and POP (Tk 3.3 crore) and
     * Anwar Cement's billboards and shop signs (Tk 1.4 crore) were moved
     * out of the activity register into the asset register, so their
     * Outdoor and Trade Marketing lines showed nothing spent. An asset's
     * cost now counts against the head its sheet or type names (POP ->
     * the head covering POP, a billboard -> the one covering billboards
     * or OOH, else Outdoor).
     *
     * A head that already has activity spend in the window keeps only
     * that: where the same signs are recorded both as work (activities)
     * and as inventory (assets) -- A1 Polymer's shop signs -- counting
     * both would double the spend.
     *
     * @param  int[] $skipHeads budget heads with activity spend already
     * @return list<array{type:string, month:string, spend:float, head:array}>
     */
    private static function assetSpend(string $from, string $to, ?int $divisionId, array $skipHeads): array
    {
        [$byCode, $byName] = self::headIndex();

        $params = [Sbu::id(), $from, $to];
        $divSql = '';
        if ($divisionId) {
            $divSql   = ' AND s.division_id = ?';
            $params[] = $divisionId;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT at.code, at.name, at.ooh_group, s.source_sheet,
                    DATE_FORMAT(s.install_date, '%Y-%m') AS month,
                    SUM(COALESCE(s.total_cost, COALESCE(s.fabrication_cost, 0) + COALESCE(s.rental_amount, 0))) AS spend
               FROM assets s
               JOIN asset_types at ON at.id = s.asset_type_id
              WHERE s.deleted_at IS NULL AND s.sbu_id = ? AND " . CementSheetProductLine::sql('s') . "
                AND s.install_date BETWEEN ? AND ? $divSql
                /* An asset registered from an activity: the activity
                   already carries that money, so it is counted there. */
                AND NOT EXISTS (SELECT 1 FROM activities sa
                                 WHERE sa.id = s.source_activity_id AND sa.deleted_at IS NULL)
              GROUP BY at.code, at.name, at.ooh_group, s.source_sheet, month
             HAVING spend > 0"
        );
        $stmt->execute($params);

        $norm = static fn(?string $v): string =>
            trim((string)preg_replace('/[^A-Z0-9]+/', '_', strtoupper((string)$v)), '_');

        $skip = array_flip(array_map('intval', $skipHeads));
        $out  = [];

        foreach ($stmt->fetchAll() as $r) {
            $bare = preg_replace('/^AST_/', '', strtoupper((string)$r['code']));

            $head = null;
            foreach ([$norm($r['source_sheet']), $bare, 'OOH_' . $bare, $norm($r['ooh_group']), 'OOH', 'OUTDOOR'] as $code) {
                if ($code !== '' && isset($byCode[$code])) {
                    $head = $byCode[$code];
                    break;
                }
            }
            foreach (['outdoor', 'outdoor ooh', 'ooh'] as $name) {
                $head ??= $byName[$name] ?? null;
            }

            if (!$head || isset($skip[(int)$head['id']])) {
                continue;
            }

            $out[] = [
                'type'  => (string)$r['name'],
                'month' => (string)$r['month'],
                'spend' => (float)$r['spend'],
                'head'  => $head,
            ];
        }

        return $out;
    }

    /* ============================================================
       EVERY UPLOADED BUDGET HEAD, FOR A PERIOD

       The Budget page opened on seven clusters (Media, POSM, OOH,
       Engagement ...) derived from the activity heads -- not the heads
       the unit actually budgets by. A1 Polymer uploads eighteen (TV,
       Press, Facebook, Youtube, Plumber Tea Party ...), Cement Sheet
       twelve; none of them were visible outside the Annual budget tab.

       This is those heads, for any date range: the approved budget for
       the months in range, what the register spent against each, the
       records behind it, and which activity heads feed it. Spend that
       belongs to no head is one line of its own, so the totals add up.
    ============================================================ */

    public static function headsSummary(array $f): array
    {
        $pdo = Database::pdo();

        $fromDate = self::day($f['from'] ?? null) ?? date('Y') . '-01-01';
        $toDate   = self::day($f['to'] ?? null) ?? date('Y') . '-12-31';
        if ($fromDate > $toDate) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }
        $fromMonth = substr($fromDate, 0, 7);
        $toMonth   = substr($toDate, 0, 7);

        $scope = Auth::divisionScope() ?? Validator::optionalId($f['division_id'] ?? null);

        /* ---- approved budget, per head, in the window and in its year(s) ---- */
        $sql = "SELECT l.budget_head_id,
                       SUM(CASE WHEN CONCAT(l.plan_year, '-', LPAD(l.month_no, 2, '0')) BETWEEN ? AND ? THEN l.amount ELSE 0 END) AS budget,
                       SUM(l.amount) AS budget_year
                  FROM budget_lines l
                 WHERE l.sbu_id = ? AND " . CementSheetProductLine::sql('l') . " AND l.plan_year BETWEEN ? AND ?";
        $params = [$fromMonth, $toMonth, Sbu::id(), (int)substr($fromDate, 0, 4), (int)substr($toDate, 0, 4)];
        if ($scope) {
            $sql .= ' AND (l.division_id = ? OR l.division_id IS NULL)';
            $params[] = (int)$scope;
        } else {
            $sql .= ' AND l.division_id IS NULL';
        }
        $stmt = $pdo->prepare($sql . ' GROUP BY l.budget_head_id');
        $stmt->execute($params);
        $budget = [];
        foreach ($stmt->fetchAll() as $r) {
            $budget[(int)$r['budget_head_id']] = [(float)$r['budget'], (float)$r['budget_year']];
        }

        /* ---- the heads themselves, in their own order ---- */
        $rows = [];
        foreach (self::heads() as $h) {
            $id = (int)$h['id'];
            $rows[$id] = [
                'id'             => $id,
                'name'           => (string)$h['name'],
                'description'    => $h['description'],
                'budget'         => $budget[$id][0] ?? 0.0,
                'budget_year'    => $budget[$id][1] ?? 0.0,
                'actual'         => 0.0,
                'asset_actual'   => 0.0,
                'records'        => 0,
                'activity_heads' => [],
            ];
        }

        /* ---- spend, through the same head mapping the Annual budget uses ---- */
        $unlinked = ['actual' => 0.0, 'records' => 0, 'types' => []];
        foreach (self::activitySpend($fromDate, $toDate, $scope ? (int)$scope : null) as $r) {
            if (!$r['head']) {
                $unlinked['actual'] += $r['spend'];
                $unlinked['types'][$r['type']] = true;
                continue;
            }
            $id = (int)$r['head']['id'];
            if (!isset($rows[$id])) {
                continue;
            }
            $rows[$id]['actual'] += $r['spend'];
            $rows[$id]['activity_heads'][$r['type']] = true;
        }

        foreach (self::assetSpend($fromDate, $toDate, $scope ? (int)$scope : null,
                     array_keys(array_filter($rows, fn($r) => $r['actual'] > 0))) as $r) {
            $id = (int)$r['head']['id'];
            if (isset($rows[$id])) {
                $rows[$id]['actual']       += $r['spend'];
                $rows[$id]['asset_actual'] += $r['spend'];
                $rows[$id]['activity_heads']['asset register: ' . $r['type']] = true;
            }
        }

        /* ---- records behind each head (costed or not) ---- */
        [$byCode, $byName] = self::headIndex();
        $cp = [Sbu::id(), $fromDate, $toDate];
        $cDiv = '';
        if ($scope) {
            $cDiv = ' AND a.division_id = ?';
            $cp[] = (int)$scope;
        }
        $cnt = $pdo->prepare(
            "SELECT t.code, t.name, t.budget_head, COUNT(*) AS n
               FROM activities a JOIN activity_types t ON t.id = a.activity_type_id
              WHERE a.deleted_at IS NULL AND a.sbu_id = ? AND " . CementSheetProductLine::sql('a') . "
                AND COALESCE(a.executed_date, a.planned_date) BETWEEN ? AND ? $cDiv
              GROUP BY t.id, t.code, t.name, t.budget_head"
        );
        $cnt->execute($cp);
        foreach ($cnt->fetchAll() as $c) {
            $head = $byCode[strtoupper((string)$c['code'])]
                ?? ($c['budget_head'] !== null ? ($byName[compare_key((string)$c['budget_head'])] ?? null) : null)
                ?? ($byName[compare_key((string)$c['name'])] ?? null);
            if ($head && isset($rows[(int)$head['id']])) {
                $rows[(int)$head['id']]['records'] += (int)$c['n'];
                $rows[(int)$head['id']]['activity_heads'][(string)$c['name']] = true;
            } elseif (!$head) {
                $unlinked['records'] += (int)$c['n'];
            }
        }

        $out = array_values($rows);
        if ($unlinked['actual'] > 0) {
            $out[] = [
                'id' => 0, 'name' => 'Not linked to a budget head',
                'description' => 'Link these activity heads to a budget head under Annual budget → Budget heads.',
                'budget' => 0.0, 'budget_year' => 0.0, 'actual' => $unlinked['actual'], 'asset_actual' => 0.0,
                'records' => $unlinked['records'], 'activity_heads' => $unlinked['types'], 'unlinked' => true,
            ];
        }

        $budgetTotal = array_sum(array_column($out, 'budget'));
        $actualTotal = array_sum(array_column($out, 'actual'));

        foreach ($out as &$r) {
            $r['activity_heads'] = array_keys($r['activity_heads']);
            sort($r['activity_heads']);
            $r['budget']   = round($r['budget'], 2);
            $r['actual']   = round($r['actual'], 2);
            $r['variance'] = round($r['actual'] - $r['budget'], 2);
            $r['used']     = $r['budget'] > 0 ? round($r['actual'] / $r['budget'] * 100, 1) : null;
            $r['share']    = $actualTotal > 0 ? round($r['actual'] / $actualTotal * 100, 1) : null;
            $r['has_data'] = $r['budget'] > 0 || $r['actual'] > 0 || $r['records'] > 0;
        }
        unset($r);

        return [
            'from'         => $fromDate,
            'to'           => $toDate,
            'rows'         => $out,
            'heads'        => count(self::heads()),
            'budget_total' => round($budgetTotal, 2),
            'budget_year_total' => round(array_sum(array_column($out, 'budget_year')), 2),
            'actual_total' => round($actualTotal, 2),
            'uploaded'     => (bool)$budget,
        ];
    }

    private static function day(mixed $v): ?string
    {
        $v = trim((string)($v ?? ''));
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }

    public static function years(): array
    {
        return array_map(
            fn(array $r): int => (int)$r['plan_year'],
            self::rows(
                'SELECT DISTINCT plan_year FROM budget_lines
                 WHERE sbu_id = ? ORDER BY plan_year DESC'
            )
        );
    }

    /** Projected sales per month, keyed 1-12. */
    public static function projections(int $year): array
    {
        $out = array_fill(1, 12, 0.0);

        $stmt = Database::pdo()->prepare(
            'SELECT month_no, projected_sales FROM budget_projections
             WHERE plan_year = ? AND sbu_id = ?'
        );
        $stmt->execute([$year, Sbu::id()]);

        foreach ($stmt->fetchAll() as $r) {
            $out[(int)$r['month_no']] = (float)$r['projected_sales'];
        }

        return $out;
    }

    /* ============================================================
       WRITING
    ============================================================ */

    public static function setCell(array $d): void
    {
        Validator::required($d, ['budget_head_id', 'plan_year', 'month_no']);

        $month = (int)$d['month_no'];

        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('Month must be between 1 and 12.');
        }

        $divisionId = Validator::optionalId($d['division_id'] ?? null);
        $value      = $d['amount'] ?? '';

        /* Cement Sheet and Dura Roof each have their own budget. The
           line comes from the request -- the grid sends the one it is
           showing -- and is required in a unit that has lines. */
        $lineId = CementSheetProductLine::forWrite($d['line_id'] ?? null, 'budget figure');

        $pdo = Database::pdo();

        /* An empty cell means no budget set, which is not the same as a
           budget of zero. Zero says we plan to spend nothing; blank says
           nobody has decided. Deleting the row keeps that difference. */
        if ($value === '' || $value === null) {
            $pdo->prepare(
                'DELETE FROM budget_lines
                 WHERE sbu_id = ? AND budget_head_id = ? AND plan_year = ? AND month_no = ?
                   AND COALESCE(division_id, 0) = ? AND COALESCE(line_id, 0) = ?'
            )->execute([
                Sbu::id(), (int)$d['budget_head_id'], (int)$d['plan_year'],
                $month, $divisionId ?? 0, $lineId ?? 0,
            ]);

            return;
        }

        $pdo->prepare(
            'INSERT INTO budget_lines
             (budget_head_id, plan_year, month_no, amount, division_id, line_id, notes, updated_by)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               amount = VALUES(amount), notes = VALUES(notes), updated_by = VALUES(updated_by)'
        )->execute([
            (int)$d['budget_head_id'], (int)$d['plan_year'], $month,
            Validator::amount($value, 'Budget'),
            $divisionId,
            $lineId,
            ($d['notes'] ?? '') !== '' ? clean_text((string)$d['notes']) : null,
            $_SESSION['user_id'] ?? null,
        ]);
    }

    public static function setProjection(int $year, int $month, mixed $value): void
    {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('Month must be between 1 and 12.');
        }

        Database::pdo()->prepare(
            'INSERT INTO budget_projections (plan_year, month_no, projected_sales)
             VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE projected_sales = VALUES(projected_sales)'
        )->execute([$year, $month, Validator::amount($value, 'Projected sales')]);
    }

    /* ============================================================
       IMPORT

       Reads the workbook's own layout: a head name, an optional
       description, then twelve monthly figures. Head names that are
       already known are matched; new ones are created rather than
       rejected, because a budget line the sheet carries is a fact
       about the plan whether or not this system has met it before.
    ============================================================ */

    private const SKIP = ['total', 'grand total', 'x (projected)', '% of y:', '% of y', ''];

    public static function import(
        int $year, array $rows, int $firstMonth = 1, ?int $divisionId = null, mixed $line = null
    ): array {
        /* One workbook is one line's budget. Checked before anything is
           read, so a missing choice fails the upload rather than every
           row of it. */
        $lineId = CementSheetProductLine::forWrite($line, 'budget upload');

        /*
         * Every head, not only the active ones. heads() filters to
         * ACTIVE because that is what the grid should show; using the
         * same list here meant a retired head in the workbook was
         * treated as new, re-inserted against a unique name, and its
         * whole row of figures lost.
         */
        $known = [];

        foreach (self::rows('SELECT id, name FROM budget_heads WHERE sbu_id = ?') as $h) {
            $known[compare_key($h['name'])] = (int)$h['id'];
        }

        $loaded = $created = 0;
        $skipped = [];
        $errors  = [];

        foreach ($rows as $index => $row) {
            $row = array_values((array)$row);

            $name = trim((string)($row[0] ?? ''));
            $desc = trim((string)($row[1] ?? ''));
            $key  = compare_key($name);

            /*
             * The projection row is labelled in whichever column the
             * sheet happens to use.
             *
             * In the real workbook "X (Projected)" sits in the
             * description column with the name column blank, so looking
             * only at the name silently dropped projected turnover —
             * and budget-as-a-percentage-of-sales quietly became
             * unavailable rather than wrong, which is harder to notice.
             */
            $label = strtolower($name !== '' ? $name : $desc);

            if ($name === '' || in_array(strtolower($name), self::SKIP, true)) {
                if (str_starts_with($label, 'x (projected')
                    || str_contains($label, 'projected')) {
                    self::importProjections($year, $row, $firstMonth);
                    $skipped[] = 'X (Projected) — read as projected turnover';
                    continue;
                }

                $skipped[] = $name ?: '(blank)';
                continue;
            }

            try {
                $headId = $known[$key] ?? null;

                if (!$headId) {
                    $headId = self::saveHead([
                        'name'        => $name,
                        'description' => trim((string)($row[1] ?? '')) ?: null,
                        'sort_order'  => 500 + $index,
                    ]);
                    $known[$key] = $headId;
                    $created++;
                }

                for ($i = 0; $i < 12; $i++) {
                    $raw = $row[2 + $i] ?? '';
                    $month = (($firstMonth - 1 + $i) % 12) + 1;

                    $clean = is_string($raw)
                        ? trim(str_replace([',', ' ', 'BDT', 'Tk'], '', $raw))
                        : $raw;

                    if ($clean === '' || $clean === null) {
                        continue;
                    }

                    /* A cell that is not a number is worth naming. A
                       formula that never calculated, or a stray "n/a",
                       otherwise vanishes and the head quietly comes out
                       short by a month. */
                    if (!is_numeric($clean)) {
                        $errors[] = [
                            'row'     => $index + 1,
                            'name'    => $name,
                            'message' => self::MONTHS[$month - 1] . ' reads "'
                                       . trim((string)$raw) . '", which is not a number.',
                        ];
                        continue;
                    }

                    self::setCell([
                        'budget_head_id' => $headId,
                        'plan_year'      => $year,
                        'month_no'       => $month,
                        'amount'         => $clean,
                        'division_id'    => $divisionId,
                        'line_id'        => $lineId,
                    ]);

                    $loaded++;
                }
            } catch (Throwable $e) {
                $errors[] = ['row' => $index + 1, 'name' => $name, 'message' => $e->getMessage()];
            }
        }

        Audit::log('BUDGET_IMPORT', 'budget_lines', null,
                   ['year' => $year, 'cells' => $loaded, 'new_heads' => $created, 'line_id' => $lineId]);

        return [
            'loaded'    => $loaded,
            'heads_new' => $created,
            'skipped'   => $skipped,
            'errors'    => $errors,
        ];
    }

    private static function importProjections(int $year, array $row, int $firstMonth): void
    {
        for ($i = 0; $i < 12; $i++) {
            $raw = $row[2 + $i] ?? '';
            $clean = is_string($raw) ? trim(str_replace([',', ' '], '', $raw)) : $raw;

            if ($clean === '' || !is_numeric($clean)) {
                continue;
            }

            self::setProjection($year, (($firstMonth - 1 + $i) % 12) + 1, $clean);
        }
    }

    /* ============================================================
       THE HEADLINE

       Budget, actual and projected turnover in one place, because the
       question is never "what did we spend" on its own — it is what we
       spent against what we said, against what the company sold.
    ============================================================ */

    public static function summary(int $year, ?int $divisionId = null): array
    {
        $grid = self::grid($year, $divisionId);

        $projected = $grid['projected_total'];

        return [
            'year'            => $year,
            'label'           => $grid['label'],
            'budget'          => $grid['budget_total'],
            'actual'          => $grid['actual_total'],
            'variance'        => $grid['actual_total'] - $grid['budget_total'],
            'used'            => $grid['budget_total'] > 0
                ? round($grid['actual_total'] / $grid['budget_total'] * 100, 1) : null,
            'projected_sales' => $projected,

            /* The board's ratio: marketing budget as a share of the
               turnover it is meant to support. */
            'budget_of_sales' => $projected > 0
                ? round($grid['budget_total'] / $projected * 100, 3) : null,
            'actual_of_sales' => $projected > 0
                ? round($grid['actual_total'] / $projected * 100, 3) : null,

            'heads'           => count($grid['rows']),
            'unmapped'        => array_values(array_map(
                fn(array $r): string => $r['budget_head'],
                array_filter($grid['rows'], fn(array $r): bool => $r['actual_total'] == 0.0)
            )),
        ];
    }
    /* ============================================================
       THE APPROVED BUDGET, MONTH BY MONTH

       This exists because the chart on the Budget page was drawing the
       wrong thing under the right label.

       It plotted metrics/trend, whose two series are planned_cost and
       actual_cost -- both summed off the ACTIVITIES table. Neither has
       anything to do with budget_lines. So a unit with 25.91 cr
       approved across twelve months showed nothing in October,
       November and December, because no activity happened to be
       planned in those months; and the two series matched each other
       every month, because a row's planned_cost and actual_cost are
       usually the same figure.

       A chart labelled "Budget against actual" has to read the budget.
    ============================================================ */

    /**
     * Approved budget and recorded spend for each month in the window.
     *
     * The budget side comes from budget_lines, which is where an
     * approved annual plan lives. The actual side goes through
     * CementSheetActivityService::filters() so it is scoped exactly as the list
     * and every other figure on the page is.
     *
     * Months with a budget and no spend are kept. They are the whole
     * point: an empty October is "nothing has happened yet against
     * 68.5 lakh", which is a different fact from "October does not
     * exist", and the old chart could not tell them apart.
     */
    public static function monthlySeries(array $f): array
    {
        $pdo = Database::pdo();

        /* ---- the window, as whole months ---- */
        $from = self::monthKey($f['from'] ?? null);
        $to   = self::monthKey($f['to'] ?? null);

        if ($from === null || $to === null) {
            $year = (int)($f['plan_year'] ?? CementSheetMetricsService::yearOf(date('Y-m-d')));
            $from ??= sprintf('%04d-01', $year);
            $to   ??= sprintf('%04d-12', $year);
        }

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        /*
         * Carry the window out to the end of the budgeted year.
         *
         * The page defaults its "to" date to today, which is right for a
         * register of work already done and wrong for a budget: money
         * approved for October is the most useful thing on the chart in
         * September. Cutting the last three months off made 22.16 lakh
         * of approved budget invisible and made the chart disagree with
         * the Annual budget tab beside it.
         *
         * Only ever extended, never shortened, and only as far as a
         * month that actually has a budget line -- so a window the
         * person deliberately narrowed still narrows the spend, and no
         * empty year appears on the end.
         */
        $tail = $pdo->prepare(
            "SELECT MAX(CONCAT(plan_year, '-', LPAD(month_no, 2, '0')))
             FROM budget_lines WHERE sbu_id = ? AND " . CementSheetProductLine::sql() . " AND plan_year = ?"
        );
        $tail->execute([Sbu::id(), (int)substr($to, 0, 4)]);

        $lastBudgeted = (string)($tail->fetchColumn() ?: '');

        if ($lastBudgeted !== '' && $lastBudgeted > $to) {
            $to = $lastBudgeted;
        }

        /* ---- approved budget ---- */
        $sql = "SELECT CONCAT(l.plan_year, '-', LPAD(l.month_no, 2, '0')) AS month,
                       COALESCE(SUM(l.amount), 0) AS budget
                FROM budget_lines l
                WHERE l.sbu_id = ? AND " . CementSheetProductLine::sql('l') . "
                  AND CONCAT(l.plan_year, '-', LPAD(l.month_no, 2, '0')) BETWEEN ? AND ?";

        $params = [Sbu::id(), $from, $to];

        /*
         * A division filter takes that division's own lines plus the
         * national ones, because a national line is budget that unit
         * spends everywhere -- excluding it would understate the plan
         * the division is actually working to.
         */
        $scope = Auth::divisionScope() ?? ($f['division_id'] ?? null);

        if ($scope) {
            $sql .= ' AND (l.division_id = ? OR l.division_id IS NULL)';
            $params[] = (int)$scope;
        }

        $sql .= ' GROUP BY month';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $budget = [];

        foreach ($stmt->fetchAll() as $r) {
            $budget[(string)$r['month']] = (float)$r['budget'];
        }

        /* ---- recorded spend, scoped the same way as everything else ---- */
        [$where, $whereParams] = CementSheetActivityService::filters($f);

        $stmt = $pdo->prepare(
            "SELECT DATE_FORMAT(COALESCE(a.executed_date, a.planned_date), '%Y-%m') AS month,
                    COALESCE(SUM(a.actual_cost), 0) AS actual
             FROM activities a
             WHERE {$where}
             GROUP BY month"
        );
        $stmt->execute($whereParams);

        $actual = [];

        foreach ($stmt->fetchAll() as $r) {
            $actual[(string)$r['month']] = (float)$r['actual'];
        }

        /*
         * Signs, billboards and POP kept only in the asset register are
         * spend too -- the same rule as the Annual budget tab, so the two
         * agree. Only when the page is narrowed by date and division
         * alone: an asset has no activity head, status or owner to filter
         * on.
         */
        $assetTotal = 0.0;
        $narrowing  = array_diff(
            array_keys(array_filter($f, fn($v): bool => $v !== null && $v !== '')),
            ['from', 'to', 'division_id', 'plan_year', 'path', 'year', '_']
        );

        if (!$narrowing) {
            $winFrom = $from . '-01';
            $winTo   = date('Y-m-t', strtotime($to . '-01'));
            $div     = $scope ? (int)$scope : null;

            $skip = [];
            foreach (self::activitySpend($winFrom, $winTo, $div) as $r) {
                if ($r['head']) {
                    $skip[(int)$r['head']['id']] = true;
                }
            }

            foreach (self::assetSpend($winFrom, $winTo, $div, array_keys($skip)) as $r) {
                $actual[$r['month']] = ($actual[$r['month']] ?? 0.0) + $r['spend'];
                $assetTotal += $r['spend'];
            }
        }

        /* ---- every month in the window, empty ones included ---- */
        $out    = [];
        $cursor = $from;

        for ($guard = 0; $guard < 120 && $cursor <= $to; $guard++) {
            $out[] = [
                'month'  => $cursor,
                'budget' => $budget[$cursor] ?? 0.0,
                'actual' => $actual[$cursor] ?? 0.0,
            ];

            $cursor = date('Y-m', strtotime($cursor . '-01 +1 month'));
        }

        return [
            'rows'         => $out,
            'budget_total' => array_sum(array_column($out, 'budget')),
            'actual_total' => array_sum(array_column($out, 'actual')),

            /* Spend outside the budgeted window is spend the chart does
               not draw, and saying so is cheaper than being asked why
               the bars do not add up to the headline. */
            'actual_all'   => array_sum($actual),

            /* How much of the spend came from the asset register. */
            'asset_spend'  => $assetTotal,
        ];
    }

    /** 'YYYY-MM' from a date string, or null if there is not one. */
    private static function monthKey(mixed $value): ?string
    {
        $value = trim((string)($value ?? ''));

        if ($value === '') {
            return null;
        }

        $time = strtotime($value);

        return $time === false ? null : date('Y-m', $time);
    }
}