<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of SalesService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Sales\SalesService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetSalesService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to SalesService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Regional sales and market share.
 *
 * "Sales data — input tab required."
 *
 * Phase 1 §4.1 is explicit that sales arrives by file upload now and by
 * ERP connector later, and that the connector must replace the upload
 * without rework. So both routes land on the same rows through the same
 * validation here — a connector added later calls upsert() and nothing
 * else in the system changes.
 *
 * Rows are keyed on (period, granularity, division, territory, category),
 * enforced by a unique index using COALESCE key columns, so re-uploading
 * a corrected month updates rather than duplicates.
 */
final class CementSheetSalesService
{
    public const GRAINS = ['MONTH', 'QUARTER', 'YEAR'];

    /**
     * Insert or update one canonical sales row.
     * Returns the id.
     */
    public static function upsert(array $d): int
    {
        Validator::required($d, ['period_start', 'granularity']);

        $grain = Validator::inSet($d['granularity'], self::GRAINS, 'Granularity');
        $start = Validator::date($d['period_start'], 'Period start');

        /* The end of a period is arithmetic, not something to be typed
           differently by every person who uploads a file. */
        $end = self::periodEnd($start, $grain);

        if (!empty($d['period_end'])) {
            $given = Validator::date($d['period_end'], 'Period end');
            if ($given < $start) {
                throw new InvalidArgumentException('Period end cannot precede period start.');
            }
            $end = $given;
        }

        $value    = ($d['sales_value'] ?? '') !== ''
            ? Validator::amount($d['sales_value'], 'Sales value') : null;
        $quantity = ($d['sales_quantity'] ?? '') !== ''
            ? Validator::amount($d['sales_quantity'], 'Sales quantity') : null;

        if ($value === null && $quantity === null) {
            throw new InvalidArgumentException(
                'A sales row needs a value or a quantity — a period on its own says nothing.'
            );
        }

        $share = null;

        if (($d['market_share'] ?? '') !== '') {
            $share = (float)$d['market_share'];

            if ($share < 0 || $share > 100) {
                throw new InvalidArgumentException('Market share must be between 0 and 100.');
            }
        }

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO sales_actuals
             (period_start, period_end, granularity, division_id, territory_id,
              product_category, sales_value, sales_quantity, market_share,
              entered_by, source_note)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               period_end     = VALUES(period_end),
               sales_value    = VALUES(sales_value),
               sales_quantity = VALUES(sales_quantity),
               market_share   = VALUES(market_share),
               entered_by     = VALUES(entered_by),
               source_note    = VALUES(source_note)'
        )->execute([
            $start,
            $end,
            $grain,
            Validator::optionalId($d['division_id']  ?? null),
            Validator::optionalId($d['territory_id'] ?? null),
            ($d['product_category'] ?? '') !== ''
                ? clean_text((string)$d['product_category']) : null,
            $value,
            $quantity,
            $share,
            $_SESSION['user_id'] ?? null,
            ($d['source_note'] ?? '') !== '' ? clean_text((string)$d['source_note']) : null,
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('SALES_UPSERT', 'sales_actual', $id ?: null, [
            'period' => $start, 'grain' => $grain,
        ]);

        return $id;
    }

    /** Bulk load from a pasted or uploaded sheet. */
    public static function bulkUpsert(array $rows): array
    {
        $loaded = 0;
        $errors = [];

        foreach ($rows as $index => $row) {
            try {
                self::upsert((array)$row);
                $loaded++;
            } catch (Throwable $e) {
                $errors[] = ['row' => $index + 2, 'message' => $e->getMessage()];
            }
        }

        return ['loaded' => $loaded, 'failed' => count($errors), 'errors' => $errors];
    }

    public static function search(array $f = []): array
    {
        $where  = ['1=1'];
        $params = [];

        $where[] = Sbu::where('s', $params);

        $scope = Auth::divisionScope();

        if ($scope !== null) {
            $where[]  = 's.division_id = ?';
            $params[] = $scope;
        } elseif (!empty($f['division_id'])) {
            $where[]  = 's.division_id = ?';
            $params[] = (int)$f['division_id'];
        }

        if (!empty($f['from'])) {
            $where[]  = 's.period_start >= ?';
            $params[] = Validator::date($f['from'], 'From date');
        }

        if (!empty($f['to'])) {
            $where[]  = 's.period_start <= ?';
            $params[] = Validator::date($f['to'], 'To date');
        }

        if (!empty($f['granularity'])) {
            $where[]  = 's.granularity = ?';
            $params[] = Validator::inSet($f['granularity'], self::GRAINS, 'Granularity');
        }

        $stmt = Database::pdo()->prepare(
            'SELECT s.*, d.name AS division_name, t.name AS territory_name,
                    u.full_name AS entered_by_name
             FROM sales_actuals s
             LEFT JOIN divisions d   ON d.id = s.division_id
             LEFT JOIN territories t ON t.id = s.territory_id
             LEFT JOIN users u       ON u.id = s.entered_by
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY s.period_start DESC, d.sort_order
             LIMIT 1000'
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * The Phase 1 headline: marketing spend laid over sales by region.
     *
     * "Divisions with high spend and low share, or high share and no
     * activity, become visible immediately."
     */
    public static function versusSpend(array $f = []): array
    {
        $from = !empty($f['from']) ? Validator::date($f['from'], 'From date') : date('Y-01-01');
        $to   = !empty($f['to'])   ? Validator::date($f['to'], 'To date')     : date('Y-12-31');

        $stmt = Database::pdo()->prepare(
            "SELECT d.id, d.code, d.name,
                    COALESCE(sa.sales_value, 0)     AS sales_value,
                    sa.market_share,
                    COALESCE(ac.actual_cost, 0)     AS marketing_spend,
                    COALESCE(ac.records, 0)         AS activities
             FROM divisions d
             LEFT JOIN (
               SELECT division_id,
                      SUM(sales_value) AS sales_value,
                      AVG(market_share) AS market_share
               FROM sales_actuals
               WHERE " . Sbu::sql() . "
                 AND period_start BETWEEN ? AND ?
               GROUP BY division_id
             ) sa ON sa.division_id = d.id
             LEFT JOIN (
               SELECT division_id,
                      SUM(actual_cost) AS actual_cost,
                      COUNT(*)         AS records
               FROM activities
               WHERE deleted_at IS NULL
                 AND " . Sbu::sql() . "
                 AND COALESCE(executed_date, planned_date) BETWEEN ? AND ?
               GROUP BY division_id
             ) ac ON ac.division_id = d.id
             WHERE d.status = 'ACTIVE' AND d.is_geographic = 1
               AND " . Sbu::sql('d') . "

             ORDER BY d.sort_order"
        );

        $stmt->execute([$from, $to, $from, $to]);

        $rows = $stmt->fetchAll();

        /* Where the sales feed is connected, its figures replace the
           hand-entered ones: they are complete and current. Market share
           still comes from the recorded periods, which is the only place
           it exists. */
        $feed = [];
        $source = 'feed';

        /* The daily sales ledger is the unit's sales of record once it holds
           rows. Its bases reach a division through sales_base_divisions;
           a base not yet mapped is missing here, not zero. */
        if (CementSheetDailySalesService::available()) {
            $feed = CementSheetDailySalesService::salesByDivision($from, $to);
            $source = 'ledger';
            if (!$feed) {
                $feed = [0 => 0.0];
            }
        } elseif (CementSheetSalesAnalyticsService::available()) {
            $stmt = Database::pdo()->prepare(
                "SELECT o.division_id, SUM(m.order_value) AS sales_value
                 FROM sales_month_base m
                 JOIN sales_org o ON o.sbu_id = m.sbu_id AND o.level = 'BASE' AND o.ext_id = m.base_id
                 WHERE m.sbu_id = ? AND m.month_start BETWEEN DATE_FORMAT(?, '%Y-%m-01') AND ?
                   AND o.division_id IS NOT NULL
                 GROUP BY o.division_id"
            );
            $stmt->execute([Sbu::id(), $from, $to]);
            $feed = array_column($stmt->fetchAll(), 'sales_value', 'division_id');
        }

        foreach ($rows as &$row) {
            $row['sales_source'] = 'recorded';

            if ($feed) {
                $row['sales_value']  = (float)($feed[$row['id']] ?? 0);
                $row['sales_source'] = $source;
            }
        }
        unset($row);

        /* Spend per taka of sales, which is the comparison that makes a
           mismatch obvious. Null where there is no sales figure — an
           absent denominator is not a zero. */
        foreach ($rows as &$row) {
            $row['spend_per_sales'] = (float)$row['sales_value'] > 0
                ? round((float)$row['marketing_spend'] / (float)$row['sales_value'], 4)
                : null;
        }

        return $rows;
    }

    private static function periodEnd(string $start, string $grain): string
    {
        $d = new DateTimeImmutable($start);

        return match ($grain) {
            'MONTH'   => $d->modify('last day of this month')->format('Y-m-d'),
            'QUARTER' => $d->add(new DateInterval('P3M'))
                           ->sub(new DateInterval('P1D'))->format('Y-m-d'),
            'YEAR'    => $d->add(new DateInterval('P1Y'))
                           ->sub(new DateInterval('P1D'))->format('Y-m-d'),
            default   => $d->format('Y-m-d'),
        };
    }
}