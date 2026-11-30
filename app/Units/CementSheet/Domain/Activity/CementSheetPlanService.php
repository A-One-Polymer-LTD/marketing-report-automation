<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of PlanService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Activity\PlanService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetPlanService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to PlanService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Annual plan targets — the Annual Calendar tab.
 *
 * These are the numbers everything is measured against, and they are
 * not derivable from anything else in the system: retail seminars
 * reading 15 of 80 is a different and far more useful fact than 15 of
 * however many rows happen to exist.
 *
 * plan_year is the FISCAL year label; month_no stays a CALENDAR month
 * (1-12). With a July start, plan year 2026 covers month_no 7-12 of
 * 2025 and 1-6 of 2026. Keeping month_no as a calendar month means a
 * date never has to be translated to be filed against its target.
 */
final class CementSheetPlanService
{
    public const METRICS = ['COUNT', 'QUANTITY', 'BUDGET'];

    private const MONTHS = ['Jan','Feb','Mar','Apr','May','Jun',
                            'Jul','Aug','Sep','Oct','Nov','Dec'];

    public static function months(): array
    {
        return self::MONTHS;
    }

    /**
     * The grid the Annual Calendar shows: one row per workstream and
     * metric, twelve monthly columns, ordered so the fiscal year reads
     * left to right.
     */
    public static function grid(int $year, ?int $divisionId = null): array
    {
        $start = CementSheetMetricsService::fiscalStartMonth();

        /* Fiscal-year column order: with a July start the row runs
           Jul..Dec, Jan..Jun. */
        $order = [];
        for ($i = 0; $i < 12; $i++) {
            $order[] = (($start - 1 + $i) % 12) + 1;
        }

        $params = [$year];
        $filter = '';

        if ($divisionId) {
            $filter   = ' AND p.division_id = ?';
            $params[] = $divisionId;
        } else {
            $filter = ' AND p.division_id IS NULL';
        }

        $stmt = Database::pdo()->prepare(
            "SELECT p.workstream_code, p.metric, p.month_no, p.target_value,
                    t.name AS workstream_name, t.budget_head, t.unit_label
             FROM plan_targets p
             LEFT JOIN activity_types t ON t.code = p.workstream_code
                                       AND t.sbu_id = p.sbu_id
             WHERE p.plan_year = ? AND " . Sbu::sql('p') . ' AND ' . CementSheetProductLine::sql('p') . " $filter
             ORDER BY t.sort_order, p.workstream_code, p.month_no"
        );
        $stmt->execute($params);

        $rows = [];

        foreach ($stmt->fetchAll() as $r) {
            $key = $r['workstream_code'] . '|' . $r['metric'];

            $rows[$key] ??= [
                'workstream_code' => $r['workstream_code'],
                'workstream_name' => $r['workstream_name'] ?: $r['workstream_code'],
                'budget_head'     => $r['budget_head'],
                'unit_label'      => $r['unit_label'],
                'metric'          => $r['metric'],
                'months'          => array_fill(1, 12, null),
                'total'           => 0.0,
            ];

            /* Added: with both product lines showing, each has its own row. */
            $rows[$key]['months'][(int)$r['month_no']] = ($rows[$key]['months'][(int)$r['month_no']] ?? 0.0)
                                                       + (float)$r['target_value'];
            $rows[$key]['total'] += (float)$r['target_value'];
        }

        return [
            'year'         => $year,
            'label'        => CementSheetMetricsService::yearBounds($year)[2],
            'month_order'  => $order,
            'month_names'  => array_map(fn(int $m): string => self::MONTHS[$m - 1], $order),
            'rows'         => array_values($rows),
        ];
    }

    /** Set or clear one cell of the grid. */
    public static function setCell(array $d): void
    {
        Validator::required($d, ['plan_year', 'month_no', 'workstream_code', 'metric']);

        $year   = (int)$d['plan_year'];
        $month  = (int)$d['month_no'];
        $code   = strtoupper(trim((string)$d['workstream_code']));
        $metric = Validator::inSet($d['metric'], self::METRICS, 'Metric');

        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('Month must be between 1 and 12.');
        }

        $divisionId = Validator::optionalId($d['division_id'] ?? null);
        $value      = $d['target_value'];
        $lineId     = CementSheetProductLine::forWrite($d['line_id'] ?? null, 'target');

        $pdo = Database::pdo();

        /* An empty cell means "no target", which is different from a
           target of zero. Zero says we plan to do none; blank says we
           have not decided. Deleting the row keeps that distinction. */
        if ($value === '' || $value === null) {
            $pdo->prepare(
                'DELETE FROM plan_targets
                 WHERE sbu_id = ? AND plan_year = ? AND month_no = ? AND workstream_code = ?
                   AND metric = ? AND COALESCE(division_id,0) = ? AND COALESCE(line_id,0) = ?'
            )->execute([Sbu::id(), $year, $month, $code, $metric, $divisionId ?? 0, $lineId ?? 0]);

            return;
        }

        $pdo->prepare(
            'INSERT INTO plan_targets
             (plan_year, month_no, workstream_code, metric, target_value, division_id, line_id, notes)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               target_value = VALUES(target_value), notes = VALUES(notes)'
        )->execute([
            $year, $month, $code, $metric,
            Validator::amount($value, 'Target'),
            $divisionId,
            $lineId,
            ($d['notes'] ?? '') !== '' ? clean_text((string)$d['notes']) : null,
        ]);

        Audit::log('PLAN_TARGET_SET', 'plan_target', null, [
            'year' => $year, 'month' => $month, 'code' => $code, 'metric' => $metric,
        ]);
    }

    /**
     * Load a whole Annual Calendar block at once.
     *
     * Each row is one workstream with twelve monthly figures, exactly as
     * the sheet lays it out.
     */
    public static function bulkSet(int $year, array $rows, ?int $divisionId = null, mixed $line = null): array
    {
        $lineId = CementSheetProductLine::forWrite($line, 'target upload');

        $loaded = 0;
        $errors = [];

        Database::tx(function () use ($year, $rows, $divisionId, $lineId, &$loaded, &$errors): void {
            foreach ($rows as $index => $row) {
                try {
                    $code   = strtoupper(trim((string)($row['workstream_code'] ?? '')));
                    $metric = strtoupper(trim((string)($row['metric'] ?? 'COUNT')));

                    if ($code === '') {
                        throw new InvalidArgumentException('Workstream code is missing.');
                    }

                    foreach (($row['months'] ?? []) as $month => $value) {
                        if ($value === '' || $value === null) {
                            continue;
                        }

                        self::setCell([
                            'plan_year'       => $year,
                            'month_no'        => (int)$month,
                            'workstream_code' => $code,
                            'metric'          => $metric,
                            'target_value'    => $value,
                            'division_id'     => $divisionId,
                            'line_id'         => $lineId,
                        ]);

                        $loaded++;
                    }
                } catch (Throwable $e) {
                    $errors[] = ['row' => $index + 1, 'message' => $e->getMessage()];
                }
            }
        });

        return ['loaded' => $loaded, 'failed' => count($errors), 'errors' => $errors];
    }

    /** Which years already have targets, for the year picker. */
    /** A query taking the unit as its only parameter. */
    private static function rows(string $sql): array
    {
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }

    public static function years(): array
    {
        return array_map(
            fn(array $r): int => (int)$r['plan_year'],
            self::rows(
                'SELECT DISTINCT plan_year FROM plan_targets
                 WHERE sbu_id = ? ORDER BY plan_year DESC'
            )
        );
    }

    /** Copy a whole year forward, so next year starts from last year. */
    public static function copyYear(int $from, int $to, float $factor = 1.0): int
    {
        if ($from === $to) {
            throw new InvalidArgumentException('Pick two different years.');
        }

        $stmt = Database::pdo()->prepare(
            'INSERT INTO plan_targets
               (plan_year, month_no, workstream_code, metric, target_value, division_id, line_id, notes)
             SELECT ?, month_no, workstream_code, metric, ROUND(target_value * ?, 2),
                    division_id, line_id, CONCAT("copied from ", plan_year)
             FROM plan_targets WHERE plan_year = ? AND sbu_id = ? AND ' . CementSheetProductLine::sql() . '
             ON DUPLICATE KEY UPDATE target_value = VALUES(target_value)'
        );

        $stmt->execute([$to, $factor, $from, Sbu::id()]);

        Audit::log('PLAN_TARGET_COPY', 'plan_target', null,
                   ['from' => $from, 'to' => $to, 'factor' => $factor]);

        return $stmt->rowCount();
    }
}