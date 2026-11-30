<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of AssetFilterExtra.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Asset\AssetFilterExtra.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetAssetFilterExtra by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to AssetFilterExtra, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The Assets register's wider search and its extra filters.
 *
 * CementSheetAssetService::filters() builds the WHERE clause that the register, the
 * summary strip, the totals and the Excel / CSV exports all share, so a figure
 * cannot disagree with the rows behind it. It calls apply() near its end, which
 * adds everything below to that one clause -- and so to every one of them.
 *
 * Filters (all optional; an empty value does nothing):
 *
 *   q             any number of words; EVERY word must be found somewhere in the
 *                 asset: code, name, address, site owner, contract, artwork,
 *                 source sheet, status, its type, division, territory, dealer,
 *                 vendor, or the code of the activity it came from
 *   date_from, date_to   the period, read on date_basis:
 *                   (empty)  install date, else planned date   <- default
 *                   install | planned | expiry | renewal | created
 *   territory     part of a territory name        territory_id  one territory
 *   vendor        part of a vendor name           vendor_id     one vendor
 *   partner       part of a dealer / site-owner name   trade_partner_id  one dealer
 *   condition     GOOD | FAIR | POOR | DAMAGED
 *   contract      part of a contract reference
 *   cost_min, cost_max   total cost (fabrication + rental), taka
 *   size_min, size_max   size in square feet
 *   no_expiry, no_cost, no_size   the assets with that gap
 *   installed     yes | no   (has an install date)
 *   gps           yes | no   (has a map location)
 *   rented        yes | no   (a rental amount above zero)
 *   check         overdue (planned, not installed, date passed) | expired |
 *                 expiring30 | renewal30
 *
 * Everything is bound, nothing is interpolated. Every sub-condition depends only
 * on the assets table (alias s), because filters() is used by queries that each
 * build their own FROM clause.
 */
final class CementSheetAssetFilterExtra
{
    /** What a person types for a status, and the status it means. The page says "Planned" for REQUESTED, "Completed" for LIVE. */
    private const STATUS_WORDS = [
        'planned' => 'REQUESTED', 'requested' => 'REQUESTED', 'approved' => 'APPROVED',
        'fabrication' => 'IN_FABRICATION', 'completed' => 'LIVE', 'live' => 'LIVE', 'installed' => 'LIVE',
        'renewed' => 'RENEWED', 'expired' => 'EXPIRED', 'removed' => 'REMOVED', 'damaged' => 'DAMAGED',
    ];

    private const DATE_SQL = [
        'install' => 's.install_date',
        'planned' => 's.planned_date',
        'expiry'  => 's.expiry_date',
        'renewal' => 's.renewal_date',
        'created' => 'DATE(s.created_at)',
    ];

    /** Which date a period is read on, as SQL. */
    public static function dateSql(?string $basis): string
    {
        $basis = strtolower(trim((string)$basis));

        return self::DATE_SQL[$basis] ?? 'COALESCE(s.install_date, s.planned_date)';
    }

    /**
     * @param array $f       the request's filters
     * @param array $where   the WHERE fragments so far (appended to)
     * @param array $params  their bound values (appended to, in the same order)
     */
    public static function apply(array $f, array &$where, array &$params): void
    {
        self::search($f, $where, $params);
        self::dates($f, $where, $params);

        self::byName($f, 'territory', 'territory_id', 'territories', 's.territory_id', $where, $params);
        self::byName($f, 'vendor', 'vendor_id', 'vendors', 's.vendor_id', $where, $params);

        /* A dealer, or the owner of the site where no dealer is on file. */
        if (!empty($f['trade_partner_id'])) {
            $where[]  = 's.trade_partner_id = ?';
            $params[] = (int)$f['trade_partner_id'];
        }
        $partner = self::text($f['partner'] ?? '');
        if ($partner !== '') {
            $like     = '%' . $partner . '%';
            $where[]  = '(s.site_owner_name LIKE ? OR s.trade_partner_id IN (SELECT id FROM trade_partners WHERE name LIKE ?))';
            $params[] = $like;
            $params[] = $like;
        }

        $condition = strtoupper(trim((string)($f['condition'] ?? '')));
        if ($condition !== '') {
            $where[]  = 's.cond = ?';
            $params[] = Validator::inSet($condition, ['GOOD', 'FAIR', 'POOR', 'DAMAGED'], 'Condition');
        }

        $contract = self::text($f['contract'] ?? '');
        if ($contract !== '') {
            $where[]  = 's.contract_ref LIKE ?';
            $params[] = '%' . $contract . '%';
        }

        foreach ([['cost_min', '>=', 's.total_cost'], ['cost_max', '<=', 's.total_cost'],
                  ['size_min', '>=', 's.size_sqft'],  ['size_max', '<=', 's.size_sqft']] as [$key, $op, $col]) {
            $v = self::number($f[$key] ?? null);
            if ($v !== null) {
                $where[]  = "$col $op ?";
                $params[] = $v;
            }
        }

        if (!empty($f['no_expiry'])) {
            $where[] = 's.expiry_date IS NULL';
        }
        if (!empty($f['no_cost'])) {
            $where[] = 'COALESCE(s.total_cost, 0) = 0';
        }
        if (!empty($f['no_size'])) {
            $where[] = '(s.size_sqft IS NULL OR s.size_sqft = 0)';
        }

        $yes = static function (mixed $v): ?bool {
            $v = is_scalar($v) ? strtolower(trim((string)$v)) : '';
            return $v === 'yes' || $v === '1' ? true : ($v === 'no' || $v === '0' ? false : null);
        };
        if (($v = $yes($f['installed'] ?? null)) !== null) {
            $where[] = $v ? 's.install_date IS NOT NULL' : 's.install_date IS NULL';
        }
        if (($v = $yes($f['gps'] ?? null)) !== null) {
            $where[] = $v ? '(s.latitude IS NOT NULL AND s.longitude IS NOT NULL)'
                          : '(s.latitude IS NULL OR s.longitude IS NULL)';
        }
        if (($v = $yes($f['rented'] ?? null)) !== null) {
            $where[] = $v ? 'COALESCE(s.rental_amount, 0) > 0' : 'COALESCE(s.rental_amount, 0) = 0';
        }

        switch (is_scalar($f['check'] ?? null) ? (string)$f['check'] : '') {
            case 'overdue':
                $where[] = "s.install_date IS NULL AND s.planned_date < CURDATE()
                            AND s.status IN ('REQUESTED', 'APPROVED', 'IN_FABRICATION')";
                break;
            case 'expired':
                $where[] = 's.expiry_date < CURDATE()';
                break;
            case 'expiring30':
                $where[] = 's.expiry_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 30 DAY';
                break;
            case 'renewal30':
                $where[] = 's.renewal_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 30 DAY';
                break;
        }
    }

    /* ---------------------------------------------------------------
       THE SEARCH BOX
    --------------------------------------------------------------- */

    private static function search(array $f, array &$where, array &$params): void
    {
        $q = self::text($f['q'] ?? '');
        if ($q === '') {
            return;
        }

        /* Up to eight words; each must match somewhere. "dhaka shop sign"
           finds the shop signs in Dhaka, wherever each word is written. */
        $words = array_slice(preg_split('/\s+/u', $q) ?: [], 0, 8);

        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }

            $like = '%' . $word . '%';

            $parts = [
                's.asset_code LIKE ?', 's.name LIKE ?', 's.address LIKE ?', 's.site_owner_name LIKE ?',
                's.contract_ref LIKE ?', 's.current_artwork LIKE ?', 's.legacy_id LIKE ?', 's.source_sheet LIKE ?',
                's.asset_type_id IN (SELECT id FROM asset_types WHERE name LIKE ? OR code LIKE ?)',
                's.division_id IN (SELECT id FROM divisions WHERE name LIKE ?)',
                's.territory_id IN (SELECT id FROM territories WHERE name LIKE ?)',
                's.trade_partner_id IN (SELECT id FROM trade_partners WHERE name LIKE ? OR code LIKE ?)',
                's.vendor_id IN (SELECT id FROM vendors WHERE name LIKE ?)',
                's.source_activity_id IN (SELECT id FROM activities WHERE activity_code LIKE ?)',
            ];
            $bind = [$like, $like, $like, $like, $like, $like, $like, $like, $like, $like,
                     $like, $like, $like, $like, $like, $like];

            /* "completed", "planned" ... mean a status, whatever the table calls it inside. */
            $status = self::STATUS_WORDS[strtolower($word)] ?? null;
            if ($status !== null) {
                $parts[] = 's.status = ?';
                $bind[]  = $status;
            }

            $where[] = '(' . implode(' OR ', $parts) . ')';
            array_push($params, ...$bind);
        }
    }

    /* ---------------------------------------------------------------
       THE PERIOD
    --------------------------------------------------------------- */

    private static function dates(array $f, array &$where, array &$params): void
    {
        $from = !empty($f['date_from']) ? Validator::date($f['date_from'], 'From date') : null;
        $to   = !empty($f['date_to'])   ? Validator::date($f['date_to'], 'To date') : null;

        if ($from === null && $to === null) {
            return;
        }

        $col = self::dateSql($f['date_basis'] ?? '');

        if ($from !== null) {
            $where[]  = "$col >= ?";
            $params[] = $from;
        }
        if ($to !== null) {
            $where[]  = "$col <= ?";
            $params[] = $to;
        }
    }

    /* ---------------------------------------------------------------
       HELPERS
    --------------------------------------------------------------- */

    /** One name filter: an exact id, or part of a name from the lookup table. */
    private static function byName(array $f, string $textKey, string $idKey, string $table, string $column,
                                   array &$where, array &$params): void
    {
        if (!empty($f[$idKey])) {
            $where[]  = "$column = ?";
            $params[] = (int)$f[$idKey];
        }

        $text = self::text($f[$textKey] ?? '');
        if ($text !== '') {
            /* $table is one of the three literals above, never a request value. */
            $where[]  = "$column IN (SELECT id FROM $table WHERE name LIKE ?)";
            $params[] = '%' . $text . '%';
        }
    }

    private static function text(mixed $v): string
    {
        return is_scalar($v) ? trim(clean_text((string)$v)) : '';
    }

    private static function number(mixed $v): ?float
    {
        if ($v === null || $v === '' || !is_scalar($v)) {
            return null;
        }

        $v = str_replace(',', '', trim((string)$v));

        return is_numeric($v) && is_finite((float)$v) ? (float)$v : null;
    }
}
