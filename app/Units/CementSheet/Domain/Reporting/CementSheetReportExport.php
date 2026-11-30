<?php

/**
 * Excel downloads for the registers.
 *
 * Whatever the filters on the page select, this exports: every matching
 * row (not the fifty on screen), then the totals worked out over the same
 * rows, then a sheet saying which filters were applied. The rows come
 * from the same filters() the list uses, so the file and the screen can
 * never describe different records.
 *
 * Also the one place that turns a table posted from any other page into
 * a workbook ("the page as you see it").
 */
final class CementSheetReportExport
{
    /** More than this and Excel itself gets slow; say so rather than truncate quietly. */
    private const MAX_ROWS = 50000;

    public const XLSX_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /* ============================================================
       ACTIVITIES
    ============================================================ */

    public static function activities(array $f): string
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = Database::pdo()->prepare(
            "SELECT a.activity_code            AS `Activity Code`,
                    t.name                     AS `Activity Head`,
                    a.title                    AS `Title`,
                    a.description              AS `Description`,
                    d.name                     AS `Region`,
                    tr.name                    AS `Territory / City`,
                    a.location                 AS `Venue`,
                    a.segment                  AS `Segment`,
                    COALESCE(s.name, a.owner_role) AS `Owner`,
                    v.name                     AS `Vendor`,
                    a.planned_date             AS `Planned Date`,
                    a.due_date                 AS `Due Date`,
                    a.executed_date            AS `Execution Date`,
                    a.days_late                AS `Days Late`,
                    a.status                   AS `Status`,
                    a.priority                 AS `Priority`,
                    t.unit_label               AS `Unit`,
                    a.planned_quantity         AS `Planned Qty`,
                    a.actual_quantity          AS `Actual Qty`,
                    a.planned_cost             AS `Budget Plan`,
                    a.actual_cost              AS `Actual Spend`,
                    a.cost_variance            AS `Cost Variance`,
                    a.boost_amount             AS `Boost Amount`,
                    a.boost_reach              AS `Boost Reach`,
                    a.platform                 AS `Platform`,
                    a.content_type             AS `Content Type`,
                    a.proof_link               AS `Proof Link`,
                    a.remarks                  AS `Remarks`,
                    a.source_sheet             AS `Source Sheet`,
                    a.legacy_id                AS `Source ID`
               FROM activities a
               JOIN activity_types t  ON t.id  = a.activity_type_id
               LEFT JOIN divisions d  ON d.id  = a.division_id
               LEFT JOIN territories tr ON tr.id = a.territory_id
               LEFT JOIN staff s      ON s.id  = a.owner_id
               LEFT JOIN vendors v    ON v.id  = a.vendor_id
              WHERE $where
              ORDER BY (a.executed_date IS NULL) ASC, a.executed_date DESC, a.planned_date ASC, a.id DESC
              LIMIT " . self::MAX_ROWS
        );
        $stmt->execute($params);

        [$headers, $rows] = self::fetchTable($stmt);

        $d = CementSheetActivityService::detail($f);
        $o = $d['overall'];

        $sheets = [
            ['name' => 'Activities', 'headers' => $headers ?: ['Nothing matches these filters'], 'rows' => $rows],
            ['name' => 'Totals', 'headers' => ['Measure', 'Executed', 'Planned (not done yet)', 'Total'], 'rows' => self::worthShowing([
                ['Records',            $o['done_n'],  $o['open_n'],  $o['done_n'] + $o['open_n']],
                ['Quantity',           $o['qty_done'], $o['qty_open'], $o['qty_total']],
                ['Cost (Tk)',          $o['cost_done'], $o['cost_open'], $o['cost_total']],
                ['Cancelled records (not in the total)', $o['cancelled_n'], null, null],
                ['Cancelled budget (Tk, not in the total)', $o['cost_cancelled'], null, null],
                ['Already spent on work not finished (Tk)', null, $o['spent_open'], null],
                ['Already spent on cancelled work (Tk, not in the total)', $o['spent_cancelled'], null, null],
                ['Budget plan of the executed ones (Tk)', $o['cost_done_plan'], null, null],
                ['Their actual spend (Tk)', $o['cost_done_vs'], null, null],
                ['Over / (under) budget (Tk)', $o['variance'], null, null],
                ['Over / (under) budget (%)', $o['variance_pct'], null, null],
                ['Cost per unit (Tk)', $o['cost_per_unit'], null, null],
                ['Average cost per executed record (Tk)', $o['cost_per_record'], null, null],
                ['Executed late (records)', $o['late_n'], null, null],
                ['Average days late', $o['avg_days_late'], null, null],
            ])],
        ];

        $cols = ['Records', 'Executed records', 'Planned records', 'Executed qty', 'Planned qty', 'Total qty',
                 'Executed cost (Tk)', 'Planned cost (Tk)', 'Total cost (Tk)'];

        $line = static fn(array $r, bool $unit): array => array_merge(
            [$r['label']],
            $unit ? [$r['unit'] ?? ''] : [],
            [$r['records'], $r['done_n'], $r['open_n'], $r['qty_done'], $r['qty_open'], $r['qty_total'],
             $r['cost_done'], $r['cost_open'], $r['cost_total']]
        );

        $sheets[] = ['name' => 'By head', 'headers' => array_merge(['Activity head', 'Unit'], $cols),
                     'rows' => array_map(fn($r) => $line($r, true), $d['by_head'])];
        $sheets[] = ['name' => 'By region', 'headers' => array_merge(['Region'], $cols),
                     'rows' => array_map(fn($r) => $line($r, false), $d['by_region'])];
        $sheets[] = ['name' => 'By status', 'headers' => array_merge(['Status'], $cols),
                     'rows' => array_map(fn($r) => $line($r, false), $d['by_status'])];
        $sheets[] = ['name' => 'By month', 'headers' => array_merge(['Month'], $cols),
                     'rows' => array_map(fn($r) => $line($r, false), $d['by_month'])];

        return XlsxWriter::book($sheets, self::meta('Activity Register', $f, count($rows)));
    }

    /** A measure with nothing in any column is not worth a row. */
    private static function worthShowing(array $rows): array
    {
        return array_values(array_filter($rows, static function (array $r): bool {
            foreach (array_slice($r, 1) as $v) {
                if ($v !== null && $v !== '' && (float)$v !== 0.0) {
                    return true;
                }
            }

            return false;
        }));
    }

    /* ============================================================
       ASSETS
    ============================================================ */

    public static function assets(array $f): string
    {
        [$where, $params] = CementSheetAssetService::filters($f);

        $stmt = Database::pdo()->prepare(
            "SELECT s.asset_code        AS `Asset Code`,
                    s.name              AS `Name / Site`,
                    t.name              AS `Type`,
                    d.name              AS `Region`,
                    te.name             AS `Territory / City`,
                    COALESCE(tp.name, s.site_owner_name) AS `Dealer / Site Owner`,
                    s.address           AS `Address`,
                    s.size_sqft         AS `Size (sqft)`,
                    s.fabrication_cost  AS `Fabrication Cost`,
                    s.rental_amount     AS `Rental Amount`,
                    s.rental_frequency  AS `Rental Frequency`,
                    s.total_cost        AS `Total Cost`,
                    s.cost_per_sqft     AS `Cost per sqft`,
                    s.install_date      AS `Install Date`,
                    s.planned_date      AS `Planned Date`,
                    s.expiry_date       AS `Expiry Date`,
                    DATEDIFF(s.expiry_date, CURDATE()) AS `Days to Expiry`,
                    s.renewal_date      AS `Renewal Date`,
                    s.status            AS `Status`,
                    s.cond              AS `Condition`,
                    s.contract_ref      AS `Contract Ref`,
                    v.name              AS `Vendor`,
                    src.activity_code   AS `Source Activity`
               FROM assets s
               JOIN asset_types t ON t.id = s.asset_type_id
               LEFT JOIN divisions d       ON d.id  = s.division_id
               LEFT JOIN territories te    ON te.id = s.territory_id
               LEFT JOIN trade_partners tp ON tp.id = s.trade_partner_id
               LEFT JOIN vendors v         ON v.id  = s.vendor_id
               LEFT JOIN activities src    ON src.id = s.source_activity_id AND src.deleted_at IS NULL
              WHERE $where
              ORDER BY s.expiry_date IS NULL, s.expiry_date ASC, s.id DESC
              LIMIT " . self::MAX_ROWS
        );
        $stmt->execute($params);

        [$headers, $rows] = self::fetchTable($stmt);

        $d = CementSheetAssetService::detail($f);
        $o = $d['overall'];

        $sheets = [
            ['name' => 'Assets', 'headers' => $headers ?: ['Nothing matches these filters'], 'rows' => $rows],
            ['name' => 'Totals', 'headers' => ['Measure', 'Installed', 'Planned (not up yet)', 'Total'], 'rows' => self::worthShowing([
                ['Assets',                 $o['inst_n'],    $o['plan_n'],    $o['inst_n'] + $o['plan_n']],
                ['Size (sqft)',            $o['sqft_inst'], $o['sqft_plan'], $o['sqft_total']],
                ['Fabrication cost (Tk)',  $o['fab_inst'],  $o['fab_plan'],  round($o['fab_inst'] + $o['fab_plan'], 2)],
                ['Rental amount (Tk)',     $o['rent_inst'], $o['rent_plan'], round($o['rent_inst'] + $o['rent_plan'], 2)],
                ['Total cost (Tk)',        $o['cost_inst'], $o['cost_plan'], $o['cost_total']],
                ['Standing now (live or renewed)', $o['standing_n'], null, null],
                ['Removed (not in the total)', $o['removed_n'], null, null],
                ['Removed cost (Tk, not in the total)', $o['cost_removed'], null, null],
                ['Cost per sqft (Tk, assets that have a size)', $o['cost_per_sqft'], null, null],
                ['Average cost per asset (Tk)', $o['cost_per_asset'], null, null],
                ['Assets with a size recorded', $o['sized_n'], null, null],
            ])],
        ];

        $cols = ['Assets', 'Installed', 'Planned', 'Installed sqft', 'Planned sqft', 'Installed cost (Tk)',
                 'Planned cost (Tk)', 'Total cost (Tk)'];

        $line = static fn(array $r): array => [$r['label'], $r['records'], $r['inst_n'], $r['plan_n'], $r['sqft_inst'],
            $r['sqft_plan'], $r['cost_inst'], $r['cost_plan'], $r['cost_total']];

        $sheets[] = ['name' => 'By type', 'headers' => array_merge(['Asset type'], $cols), 'rows' => array_map($line, $d['by_type'])];
        $sheets[] = ['name' => 'By region', 'headers' => array_merge(['Region'], $cols), 'rows' => array_map($line, $d['by_region'])];
        $sheets[] = ['name' => 'By status', 'headers' => array_merge(['Status'], $cols), 'rows' => array_map($line, $d['by_status'])];
        $sheets[] = ['name' => 'By expiry', 'headers' => array_merge(['Expiry window (standing assets)'], $cols), 'rows' => array_map($line, $d['by_expiry'])];

        return XlsxWriter::book($sheets, self::meta('Asset Register', $f, count($rows)));
    }

    /* ============================================================
       ANY OTHER PAGE: the tables as the person sees them
    ============================================================ */

    /**
     * @param array $payload  ['title' => ..., 'filters' => [...], 'sheets' => [['name','headers','rows']]]
     */
    public static function page(array $payload): string
    {
        $sheets = [];
        $cells  = 0;

        foreach (array_slice((array)($payload['sheets'] ?? []), 0, 40) as $sheet) {
            $headers = array_map(static fn($h): string => self::text($h), array_values((array)($sheet['headers'] ?? [])));
            $headers = array_slice($headers, 0, 200);

            if (!$headers) {
                continue;
            }

            $rows = [];

            foreach (array_slice((array)($sheet['rows'] ?? []), 0, self::MAX_ROWS) as $row) {
                $out = [];

                foreach (array_slice(array_values((array)$row), 0, count($headers)) as $v) {
                    $out[] = is_int($v) || is_float($v) ? $v : self::text($v);
                }

                $cells += count($out);
                $rows[] = $out;
            }

            if ($cells > 1500000) {
                throw new RuntimeException('That is too much to put in one workbook. Narrow the filters and try again.');
            }

            $sheets[] = ['name' => self::text($sheet['name'] ?? 'Sheet'), 'headers' => $headers, 'rows' => $rows];
        }

        if (!$sheets) {
            throw new RuntimeException('There is no table on this page to export.');
        }

        $rowCount = array_sum(array_map(static fn(array $s): int => count($s['rows']), $sheets));

        return XlsxWriter::book(
            $sheets,
            self::meta(self::text($payload['title'] ?? 'Page'), (array)($payload['filters'] ?? []), $rowCount)
        );
    }

    /* ============================================================
       PIECES
    ============================================================ */

    /** @return array{0: array, 1: array} headings, then the rows as plain lists */
    private static function fetchTable(PDOStatement $stmt): array
    {
        $headers = [];
        $rows    = [];

        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!$headers) {
                $headers = array_keys($r);
            }

            $rows[] = array_values($r);
        }

        return [$headers, $rows];
    }

    private static function text(mixed $v): string
    {
        $s = trim((string)preg_replace('/\s+/u', ' ', (string)$v));

        return function_exists('mb_substr') ? mb_substr($s, 0, 32000) : substr($s, 0, 32000);
    }

    /** The "Filters" sheet: who, when, what was asked for, how many rows. */
    private static function meta(string $what, array $filters, int $rows): string
    {
        $skip = ['totals', 'page', 'per_page', 'sort', 'dir', 'hov', 'path', '_', 'what'];
        $parts = [];

        foreach ($filters as $k => $v) {
            if (in_array((string)$k, $skip, true) || $v === '' || $v === null || is_array($v)) {
                continue;
            }

            $parts[] = $k . ' = ' . $v;
        }

        return $what . '  |  ' . Sbu::name() . '  |  ' . $rows . ' row' . ($rows === 1 ? '' : 's')
             . '  |  Filters: ' . ($parts ? implode(', ', $parts) : 'none (everything)');
    }

    /** Sends the workbook. */
    public static function send(string $body, string $name): never
    {
        $file = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?: 'report';

        header('Content-Type: ' . self::XLSX_TYPE);
        header('Content-Disposition: attachment; filename="' . $file . '-' . date('Y-m-d') . '.xlsx"');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: no-store');
        echo $body;
        exit;
    }
}
