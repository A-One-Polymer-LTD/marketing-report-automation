<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of AssetService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Asset\AssetService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetAssetService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to AssetService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The asset register.
 *
 * Classification test: if it can expire, be renewed, or be found still
 * standing next year it is an asset. Everything else is an activity.
 *
 * The expiry rule (decision D4) lives here and nowhere else:
 *
 *   explicit expiry_date          -> used as given,  expiry_is_derived = 0
 *   lifetime_months on the record -> install + n,    expiry_is_derived = 0
 *   asset_type default lifetime   -> install + n,    expiry_is_derived = 1
 *
 * The flag matters. Without it the renewal pipeline cannot tell a real
 * contract term from a guess, and a later data-quality pass has no way
 * to find every asset still running on the default.
 */
final class CementSheetAssetService
{
    public const STATUSES = [
        'REQUESTED', 'APPROVED', 'IN_FABRICATION', 'LIVE',
        'RENEWED', 'EXPIRED', 'REMOVED', 'DAMAGED',
    ];

    public const CONDITIONS = ['GOOD', 'FAIR', 'POOR', 'DAMAGED'];

    public static function create(array $d): int
    {
        Validator::required($d, ['asset_type_id', 'name']);

        $typeId     = Validator::id($d['asset_type_id'], 'Asset type');
        $type       = self::type($typeId);
        $divisionId = Validator::optionalId($d['division_id'] ?? null);
        $partnerId  = Validator::optionalId($d['trade_partner_id'] ?? null);

        /* Cement Sheet or Dura Roof: required in a unit with lines. */
        $lineId = CementSheetProductLine::forWrite($d['line_id'] ?? null, 'asset');

        if ($type['requires_partner'] && !$partnerId) {
            throw new InvalidArgumentException(
                "{$type['name']} must be attached to a dealer or retailer."
            );
        }

        if (!Auth::canAccessDivision($divisionId)) {
            throw new RuntimeException('You can only create records in your own division.');
        }

        /* A dealer asset inherits its region from the partner rather
           than having it typed again — and typed twice means wrong once. */
        if ($partnerId && !$divisionId) {
            $stmt = Database::pdo()->prepare(
                'SELECT division_id, territory_id FROM trade_partners
                 WHERE id = ? AND sbu_id = ?'
            );
            $stmt->execute([$partnerId, Sbu::id()]);

            if ($partner = $stmt->fetch()) {
                $divisionId  = $partner['division_id'] ? (int)$partner['division_id'] : null;
                $d['territory_id'] ??= $partner['territory_id'];
            }
        }

        $installDate = Validator::optionalDate($d['install_date'] ?? null, 'Install date');
        $plannedDate = Validator::optionalDate($d['planned_date'] ?? null, 'Planned date');

        [$expiryDate, $lifetimeMonths, $derived] = self::resolveExpiry(
            $installDate,
            Validator::optionalDate($d['expiry_date'] ?? null, 'Expiry date'),
            isset($d['lifetime_months']) && $d['lifetime_months'] !== ''
                ? (int)$d['lifetime_months']
                : null,
            $type['default_lifetime_months'] !== null
                ? (int)$type['default_lifetime_months']
                : null
        );

        return Database::tx(function (PDO $pdo) use (
            $d, $typeId, $type, $divisionId, $partnerId,
            $installDate, $plannedDate, $expiryDate, $lifetimeMonths, $derived, $lineId
        ): int {
            $code = self::nextCode($pdo, $type['code'], $divisionId, $installDate ?? $plannedDate);

            $pdo->prepare(
                'INSERT INTO assets
                 (asset_code, asset_type_id, name, division_id, territory_id, trade_partner_id,
                  site_owner_name, address, latitude, longitude, size_sqft,
                  vendor_id, install_date, lifetime_months, expiry_date, expiry_is_derived,
                  fabrication_cost, rental_amount, rental_frequency, contract_ref,
                  status, cond, current_artwork, attributes, source_channel, created_by, planned_date, line_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $code,
                $typeId,
                clean_text((string)$d['name']),
                $divisionId,
                Validator::optionalId($d['territory_id'] ?? null),
                $partnerId,
                ($d['site_owner_name'] ?? '') ?: null,
                ($d['address'] ?? '')         ?: null,
                self::coord($d['latitude']  ?? null, 'Latitude', 90.0),
                self::coord($d['longitude'] ?? null, 'Longitude', 180.0),
                self::nullableAmount($d['size_sqft'] ?? null, 'Size'),
                Validator::optionalId($d['vendor_id'] ?? null),
                $installDate,
                $lifetimeMonths,
                $expiryDate,
                $derived ? 1 : 0,
                self::nullableAmount($d['fabrication_cost'] ?? null, 'Fabrication cost'),
                self::nullableAmount($d['rental_amount']    ?? null, 'Rental amount'),
                !empty($d['rental_frequency'])
                    ? Validator::inSet(
                        $d['rental_frequency'],
                        ['MONTHLY', 'QUARTERLY', 'YEARLY', 'ONE_TIME'],
                        'Rental frequency'
                      )
                    : null,
                ($d['contract_ref'] ?? '') ?: null,
                Validator::inSet($d['status'] ?? 'REQUESTED', self::STATUSES, 'Status'),
                !empty($d['condition'])
                    ? Validator::inSet($d['condition'], self::CONDITIONS, 'Condition')
                    : null,
                ($d['current_artwork'] ?? '') ?: null,
                isset($d['attributes']) ? json_encode($d['attributes']) : null,
                'FORM',
                $_SESSION['user_id'] ?? null,
                $plannedDate,
                $lineId,
            ]);

            $id = (int)$pdo->lastInsertId();

            Audit::log('ASSET_CREATE', 'asset', $id, [
                'code'              => $code,
                'expiry_is_derived' => $derived,
            ]);

            /* "Also add to the activity register": one activity, linked both ways. */
            if (!empty($d['also_activity'])) {
                CementSheetActivityService::syncFromAsset($pdo, $id, Validator::optionalId($d['activity_type_id'] ?? null));
            }

            return $id;
        });
    }

    /**
     * Assets already on this register, added to the activity register in
     * one go: every asset the current filters select that has no activity
     * yet. Planned if it is not up, Completed if it is.
     *
     * @return array{considered:int, added:int, linked:int, skipped:int}
     */
    public static function alsoActivities(array $f, ?int $activityTypeId = null): array
    {
        [$where, $params] = self::filters($f);

        $stmt = Database::pdo()->prepare(
            'SELECT s.id FROM assets s WHERE ' . $where . '
                AND NOT EXISTS (SELECT 1 FROM activities a WHERE a.deleted_at IS NULL
                                   AND (a.id = s.source_activity_id OR a.asset_id = s.id))
              ORDER BY s.id LIMIT ' . (CementSheetActivityService::BULK_LIMIT + 1)
        );
        $stmt->execute($params);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        if (count($ids) > CementSheetActivityService::BULK_LIMIT) {
            throw new InvalidArgumentException(
                'More than ' . number_format(CementSheetActivityService::BULK_LIMIT) . ' assets are in view. Narrow the filters (a type or a region) and add them in parts.'
            );
        }

        $out = ['considered' => count($ids), 'added' => 0, 'linked' => 0, 'skipped' => 0];

        Database::tx(function (PDO $pdo) use ($ids, $activityTypeId, &$out): void {
            foreach ($ids as $id) {
                $activity = CementSheetActivityService::syncFromAsset($pdo, $id, $activityTypeId, false);
                if (!$activity) {
                    $out['skipped']++;
                } elseif (CementSheetActivityService::$lastSyncCreated) {
                    $out['added']++;
                } else {
                    $out['linked']++;
                }
            }
        });

        Audit::log('ASSETS_TO_ACTIVITIES', 'asset', null, $out);

        return $out;
    }

    /**
     * After an edit: make the activity if the box was ticked, and tell an
     * already-linked activity when the sign has gone up.
     */
    private static function syncActivityAfterEdit(PDO $pdo, int $id, array $d): void
    {
        /* Linked to a LIVE activity: one that was deleted is not made again
           behind the person's back. */
        $linked = $pdo->prepare(
            'SELECT 1 FROM assets s WHERE s.id = ? AND s.sbu_id = ? AND s.deleted_at IS NULL
                AND EXISTS (SELECT 1 FROM activities a WHERE a.deleted_at IS NULL
                               AND (a.id = s.source_activity_id OR a.asset_id = s.id))'
        );
        $linked->execute([$id, Sbu::id()]);

        if (!empty($d['also_activity']) || $linked->fetchColumn()) {
            CementSheetActivityService::syncFromAsset(
                $pdo, $id, Validator::optionalId($d['activity_type_id'] ?? null), !empty($d['also_activity'])
            );
        }
    }

    public static function update(int $id, array $d): void
    {
        $existing = self::find($id);

        if (!$existing) {
            throw new RuntimeException('Asset not found.');
        }

        if (!Auth::canAccessDivision($existing['division_id'] ? (int)$existing['division_id'] : null)) {
            throw new RuntimeException('You can only edit records in your own division.');
        }

        /*
         * The code is generated so nobody has to invent one, not because
         * it is fixed. A team already numbering its signs OOH-001 should
         * be able to keep doing that.
         *
         * The rename lives in ActivityService because activities and
         * assets need exactly the same two rules — stay unique, and leave
         * a trail — and two copies of that would eventually disagree.
         * Applied here before any other column, so a clashing code stops
         * the whole edit rather than half-applying it.
         */
        if (array_key_exists('asset_code', $d)) {
            CementSheetActivityService::renameCode('assets', 'asset_code', $id,
                (string)$d['asset_code'], (string)$existing['asset_code']);
        }

        $columns = [];
        $params  = [];

        foreach (['name', 'site_owner_name', 'address', 'contract_ref', 'current_artwork'] as $field) {
            if (array_key_exists($field, $d)) {
                $columns[] = "$field = ?";
                $params[]  = $d[$field] !== '' ? clean_text((string)$d[$field]) : null;
            }
        }

        foreach (['division_id', 'territory_id', 'trade_partner_id', 'vendor_id'] as $field) {
            if (array_key_exists($field, $d)) {
                $columns[] = "$field = ?";
                $params[]  = Validator::optionalId($d[$field]);
            }
        }

        foreach (['install_date', 'planned_date', 'renewal_date', 'removal_date'] as $field) {
            if (array_key_exists($field, $d)) {
                $columns[] = "$field = ?";
                $params[]  = Validator::optionalDate($d[$field], $field);
            }
        }

        foreach (['fabrication_cost', 'rental_amount', 'size_sqft'] as $field) {
            if (array_key_exists($field, $d)) {
                $columns[] = "$field = ?";
                $params[]  = self::nullableAmount($d[$field], $field);
            }
        }

        /* An explicit expiry always beats a derived one, and saying so
           must clear the derived flag. */
        if (array_key_exists('expiry_date', $d)) {
            $columns[] = 'expiry_date = ?';
            $params[]  = Validator::optionalDate($d['expiry_date'], 'Expiry date');
            $columns[] = 'expiry_is_derived = 0';
        }

        if (array_key_exists('lifetime_months', $d)) {
            $columns[] = 'lifetime_months = ?';
            $params[]  = $d['lifetime_months'] !== '' ? (int)$d['lifetime_months'] : null;
        }

        /*
         * The sign went up after it was registered: the install date is
         * typed now, the expiry box left blank. The form says the expiry
         * "will be calculated", and on a NEW asset it was -- on an edit it
         * stayed empty, so a planned sign marked as installed never
         * reached the renewal pipeline. Same rule as create(): a term the
         * person typed is kept, a blank or derived one follows the date.
         */
        if (array_key_exists('install_date', $d) && !array_key_exists('expiry_date', $d)
            && ($existing['expiry_date'] === null || (int)$existing['expiry_is_derived'] === 1)) {
            $type = self::type((int)$existing['asset_type_id']);
            $own  = array_key_exists('lifetime_months', $d)
                ? ($d['lifetime_months'] !== '' ? (int)$d['lifetime_months'] : null)
                : ((int)$existing['expiry_is_derived'] === 1 || $existing['lifetime_months'] === null
                    ? null : (int)$existing['lifetime_months']);
            [$expiry, $lifetime, $derived] = self::resolveExpiry(
                Validator::optionalDate($d['install_date'], 'Install date'), null, $own,
                $type['default_lifetime_months'] !== null ? (int)$type['default_lifetime_months'] : null
            );
            $columns[] = 'expiry_date = ?';
            $params[]  = $expiry;
            $columns[] = 'expiry_is_derived = ?';
            $params[]  = $derived ? 1 : 0;
            if (!array_key_exists('lifetime_months', $d)) {
                $columns[] = 'lifetime_months = ?';
                $params[]  = $lifetime;
            }
        }

        if (array_key_exists('status', $d)) {
            $columns[] = 'status = ?';
            $params[]  = Validator::inSet($d['status'], self::STATUSES, 'Status');
        }

        /* Moving the asset to the other product line. */
        if (array_key_exists('line_id', $d) && CementSheetProductLine::enabled()) {
            $columns[] = 'line_id = ?';
            $params[]  = CementSheetProductLine::forWrite($d['line_id'], 'asset');
        }

        if (array_key_exists('condition', $d)) {
            $columns[] = 'cond = ?';
            $params[]  = $d['condition'] !== ''
                ? Validator::inSet($d['condition'], self::CONDITIONS, 'Condition')
                : null;
        }

        if (array_key_exists('attributes', $d)) {
            $columns[] = 'attributes = ?';
            $params[]  = json_encode($d['attributes']);
        }

        /* One transaction: an activity that cannot be made means the edit
           is not saved either, rather than saved and reported as failed. */
        Database::tx(function (PDO $pdo) use ($columns, $params, $id, $d): void {
            if ($columns) {
                $params[] = $id;
                $pdo->prepare('UPDATE assets SET ' . implode(', ', $columns) .
                              ' WHERE id = ? AND deleted_at IS NULL')
                    ->execute($params);
            }

            self::syncActivityAfterEdit($pdo, $id, $d);
        });

        if ($columns) {
            Audit::log('ASSET_UPDATE', 'asset', $id, ['fields' => array_keys($d)]);
        }
    }

    public static function remove(int $id, string $reason): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A removal reason is required.');
        }

        $removed = Database::pdo()->prepare(
            'UPDATE assets SET deleted_at = NOW(), deleted_reason = ?
             WHERE id = ? AND sbu_id = ? AND deleted_at IS NULL'
        );
        $removed->execute([clean_text($reason), $id, Sbu::id()]);

        if ($removed->rowCount() === 0) {
            throw new RuntimeException('That asset was not found.');
        }

        Audit::log('ASSET_DELETE', 'asset', $id, ['reason' => $reason]);
    }

    public static function restore(int $id): void
    {
        Database::pdo()
            ->prepare('UPDATE assets SET deleted_at = NULL, deleted_reason = NULL
                       WHERE id = ? AND sbu_id = ?')
            ->execute([$id, Sbu::id()]);


        Audit::log('ASSET_RESTORE', 'asset', $id);
    }

    /* ============================================================
       READS
    ============================================================ */

    public static function find(int $id): ?array
    {
        $stmt = Database::pdo()->prepare(
            self::selectSql() . ' WHERE s.id = ? AND ' . Sbu::sql('s') . ' LIMIT 1'
        );
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    public static function search(array $f): array
    {
        [$where, $params] = self::filters($f);

        $page    = max(1, (int)($f['page'] ?? 1));
        $perPage = min(200, max(10, (int)($f['per_page'] ?? 50)));
        $offset  = ($page - 1) * $perPage;

        $pdo = Database::pdo();

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM assets s WHERE ' . $where);
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $stmt = $pdo->prepare(
            self::selectSql()
            . ' WHERE ' . $where
            . ' ORDER BY s.expiry_date IS NULL, s.expiry_date ASC, s.id DESC'
            . " LIMIT $perPage OFFSET $offset"
        );
        $stmt->execute($params);

        return [
            'items'    => $stmt->fetchAll(),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => (int)ceil($total / $perPage),
        ];
    }

    /** The expiry pipeline — the highest-value view in the system. */
    public static function expiryPipeline(): array
    {
        $scope  = Auth::divisionScope();
        $params = [];

        $sql = "SELECT renewal_bucket,
                       COUNT(*) AS asset_count,
                       MIN(expiry_date) AS soonest
                FROM v_asset_expiry
                WHERE " . Sbu::sql() . ' AND ' . CementSheetProductLine::sql() . " AND status IN ('LIVE','RENEWED')";

        if ($scope !== null) {
            $sql     .= ' AND division_id = ?';
            $params[] = $scope;
        }

        $sql .= ' GROUP BY renewal_bucket';

        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        /* Sorted here, not with ORDER BY FIELD(renewal_bucket, ...).
           renewal_bucket is text the view makes up, and it takes the
           collation of whatever connection created the view. Created
           from phpMyAdmin, that differs from the app's connection, and
           MariaDB refuses to compare the two ("Illegal mix of
           collations for operation 'field'"). */
        $order = ['EXPIRED' => 0, 'DUE_30' => 1, 'DUE_90' => 2, 'DUE_180' => 3, 'HEALTHY' => 4, 'UNKNOWN' => 5];
        usort($rows, static fn(array $a, array $b): int =>
            ($order[(string)$a['renewal_bucket']] ?? 9) <=> ($order[(string)$b['renewal_bucket']] ?? 9));

        return $rows;
    }

    public static function history(int $id): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT c.*, u.full_name AS actor_name
             FROM change_events c
             LEFT JOIN users u ON u.id = c.actor_id
             WHERE c.entity_type = 'ASSET' AND c.entity_id = ?
               AND EXISTS (SELECT 1 FROM assets s
                            WHERE s.id = c.entity_id AND " . Sbu::sql('s') . ")
             ORDER BY c.occurred_at DESC, c.id DESC
             LIMIT 200"
        );
        $stmt->execute([$id]);

        /* A move between product lines reads as names, not ids. */
        return array_map(static function (array $c): array {
            if (($c['field_name'] ?? '') === 'line_id') {
                $name = static fn($v) => $v === null || $v === '' ? '—' : ((CementSheetProductLine::find((int)$v)['short_name'] ?? null) ?? (string)$v);
                $c['field_name'] = 'product line';
                $c['old_value']  = $name($c['old_value']);
                $c['new_value']  = $name($c['new_value']);
            }
            return $c;
        }, $stmt->fetchAll());
    }

    /* ============================================================
       INTERNALS
    ============================================================ */

    /**
     * @return array{0:?string,1:?int,2:bool} expiry, lifetime, was-derived
     */
    public static function resolveExpiry(
        ?string $installDate,
        ?string $explicitExpiry,
        ?int $lifetimeMonths,
        ?int $typeDefaultMonths
    ): array {
        if ($explicitExpiry) {
            return [$explicitExpiry, $lifetimeMonths, false];
        }

        if (!$installDate) {
            return [null, $lifetimeMonths, false];
        }

        $install = new DateTimeImmutable($installDate);

        if ($lifetimeMonths) {
            return [
                $install->add(new DateInterval("P{$lifetimeMonths}M"))->format('Y-m-d'),
                $lifetimeMonths,
                false,
            ];
        }

        if ($typeDefaultMonths) {
            return [
                $install->add(new DateInterval("P{$typeDefaultMonths}M"))->format('Y-m-d'),
                $typeDefaultMonths,
                true,     /* honestly flagged as a guess */
            ];
        }

        return [null, null, false];
    }

    private static function selectSql(): string
    {
        return "SELECT s.*,
                       t.code AS type_code,
                       t.name AS type_name,
                       t.asset_class,
                       d.name AS division_name,
                       d.code AS division_code,
                       te.name AS territory_name,
                       tp.name AS partner_name,
                       v.name AS vendor_name,
                       src.activity_code AS source_activity_code,
                       DATEDIFF(s.expiry_date, CURDATE()) AS days_to_expiry,
                       CASE
                         WHEN s.expiry_date IS NULL                         THEN 'UNKNOWN'
                         WHEN s.expiry_date <  CURDATE()                    THEN 'EXPIRED'
                         WHEN s.expiry_date <= CURDATE() + INTERVAL 30  DAY THEN 'DUE_30'
                         WHEN s.expiry_date <= CURDATE() + INTERVAL 90  DAY THEN 'DUE_90'
                         WHEN s.expiry_date <= CURDATE() + INTERVAL 180 DAY THEN 'DUE_180'
                         ELSE 'HEALTHY'
                       END AS renewal_bucket
                FROM assets s
                JOIN asset_types t ON t.id = s.asset_type_id
                LEFT JOIN divisions d       ON d.id  = s.division_id
                LEFT JOIN territories te    ON te.id = s.territory_id
                LEFT JOIN trade_partners tp ON tp.id = s.trade_partner_id
                LEFT JOIN vendors v         ON v.id  = s.vendor_id
                LEFT JOIN activities src    ON src.id = s.source_activity_id AND src.deleted_at IS NULL";
    }

    /* ============================================================
       AN ACTIVITY THAT IS ALSO AN ASSET

       A shop sign is both: the work (produced, installed, paid for) is
       an activity, and the sign on the wall afterwards is an asset that
       expires and gets renewed. Ticking "also add to the asset
       register" makes -- or updates -- ONE asset for the activity:

         - source_activity_id links the two, and a unique key on it means
           saving or re-importing the activity again updates that asset
           instead of adding another;
         - the activity's asset_id points back, so each shows the other;
         - the money stays on the activity. The budget page leaves these
           assets out of "asset register spend", so it is counted once.

       Returns the asset id, or 0 when no asset type could be worked out
       and $strict is false (an import row is not failed for that).
    ============================================================ */

    /** Whether the last syncFromActivity() made a new asset (true) or updated one. */
    public static bool $lastSyncCreated = false;

    /**
     * The asset type a head files its output under, or null when the head
     * leaves nothing standing.
     *
     * Shop signs, signboards, billboards, gantries: the work is an
     * activity and the thing left on the wall afterwards is an asset, so
     * both registers have to hold it. Seminars, leaflets and stickers
     * leave nothing, and belong on the activity register alone.
     *
     * Read from the HEAD, never from the row's own title. "Signboard
     * handover seminar" is a seminar, and syncFromActivity() reads
     * titles as a fallback -- which is fine once something has already
     * decided the record is an asset, and wrong as the thing that
     * decides it.
     *
     * Resolution goes through the same asset_types aliases and keywords
     * syncFromActivity() uses to pick the type, so a head this accepts
     * is one it can actually file.
     */
    public static function standingAssetType(string $headName, string $headCode): ?int
    {
        /* An import asks this once per row and the head barely changes
           across a file, so the answer is remembered for the request.
           Keyed by unit: two units can name a head the same way and
           file it under asset types with different ids. */
        $memo = Sbu::id() . '|' . $headName . '|' . $headCode;

        if (array_key_exists($memo, self::$standingHeads)) {
            return self::$standingHeads[$memo];
        }

        self::$standingHeads[$memo] = null;

        foreach ([$headName, $headCode] as $words) {
            $code = trim($words) !== '' ? CementSheetImportService::assetTypeFor($words) : null;

            if ($code === null) {
                continue;
            }

            $find = Database::pdo()->prepare(
                "SELECT id FROM asset_types WHERE sbu_id = ? AND code = ? AND status = 'ACTIVE' LIMIT 1"
            );
            $find->execute([Sbu::id(), $code]);

            if ($id = (int)($find->fetchColumn() ?: 0)) {
                return self::$standingHeads[$memo] = $id;
            }
        }

        return null;
    }

    /** @var array<string,int|null> standingAssetType(), per request. */
    private static array $standingHeads = [];

    /**
     * Third pass: match on the place, where no legacy id joins them.
     *
     * 92 signs carry a legacy id no activity shares, and 63 jobs carry
     * one no sign shares -- the two sheets numbered the same outlets
     * differently. What they do agree on is where the sign is.
     *
     * sameOutlet() is the importer's own comparison, so a pair accepted
     * here is one the rest of the system would also call a match. Only
     * COMPLETED work is considered: an unfinished job did not put up a
     * sign, and letting one claim a standing sign is how the register
     * came to be wrong in the first place.
     *
     * Strictly one to one, both ways. A job matching two signs, or a
     * sign matched by two jobs, is dropped -- on a street with two
     * outlets of the same name the place is not enough to tell them
     * apart, and a wrong join is worse than none.
     *
     * @return array{jobs:int,signs:int,matched:int,written:int,
     *               dropped_many_signs:int,dropped_many_jobs:int,
     *               sample:list<array<string,mixed>>}
     */
    public static function linkSignsByPlace(int $sbuId, bool $commit = false): array
    {
        $pdo  = Database::pdo();
        $done = "a.status IN ('" . implode("','", CementSheetActivityService::DONE_STATUSES) . "')";

        $jobs = $pdo->prepare(
            "SELECT a.id, a.location, a.planned_date, a.executed_date
               FROM activities a JOIN activity_types t ON t.id = a.activity_type_id
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND a.asset_id IS NULL
                AND $done AND TRIM(COALESCE(a.location,'')) <> ''
                AND LOWER(CONCAT(t.code,' ',t.name)) REGEXP 'shop.?sign'"
        );
        $jobs->execute([$sbuId]);
        $openJobs = $jobs->fetchAll();

        $signs = $pdo->prepare(
            "SELECT s.id, s.asset_code, s.name, s.address, s.site_owner_name, s.install_date
               FROM assets s JOIN asset_types y ON y.id = s.asset_type_id
              WHERE s.sbu_id = ? AND s.deleted_at IS NULL AND y.ooh_group = 'SHOP_SIGN'
                AND s.status <> 'REMOVED' AND s.source_activity_id IS NULL"
        );
        $signs->execute([$sbuId]);
        $openSigns = $signs->fetchAll();

        $out = ['jobs' => count($openJobs), 'signs' => count($openSigns), 'matched' => 0,
                'written' => 0, 'dropped_many_signs' => 0, 'dropped_many_jobs' => 0, 'sample' => []];

        /* Every match first, so one-to-one can be judged over the whole
           set rather than in the order rows happen to arrive. */
        $hits = [];

        foreach ($openJobs as $job) {
            foreach ($openSigns as $sign) {
                foreach ([$sign['site_owner_name'], $sign['address'],
                          CementSheetImportService::placeOf((string)$sign['name'])] as $theirs) {
                    if ((string)$theirs !== ''
                        && CementSheetImportService::sameOutlet((string)$job['location'], (string)$theirs) > 0) {
                        $hits[(int)$job['id']][(int)$sign['id']] = $sign;
                        break;
                    }
                }
            }
        }

        /* How many jobs claim each sign. */
        $claims = [];
        foreach ($hits as $jobId => $signIds) {
            foreach (array_keys($signIds) as $signId) {
                $claims[$signId] = ($claims[$signId] ?? 0) + 1;
            }
        }

        $pairs = [];

        foreach ($hits as $jobId => $signIds) {
            if (count($signIds) > 1) {
                $out['dropped_many_signs']++;
                continue;
            }

            $signId = (int)array_key_first($signIds);

            if (($claims[$signId] ?? 0) > 1) {
                $out['dropped_many_jobs']++;
                continue;
            }

            $out['matched']++;
            $pairs[] = [(int)$jobId, $signId];

            if (count($out['sample']) < 10) {
                $sign = $signIds[$signId];
                $out['sample'][] = [
                    'job'        => (int)$jobId,
                    'asset_code' => (string)$sign['asset_code'],
                    'sign'       => mb_strimwidth((string)$sign['name'], 0, 46, '...'),
                ];
            }
        }

        if ($commit && $pairs !== []) {
            $written = 0;

            Database::tx(function (PDO $p) use ($pairs, $sbuId, &$written): void {
                $linkAsset = $p->prepare(
                    'UPDATE assets SET source_activity_id = ?
                      WHERE id = ? AND sbu_id = ? AND source_activity_id IS NULL'
                );
                $linkActivity = $p->prepare(
                    'UPDATE activities SET asset_id = ?
                      WHERE id = ? AND sbu_id = ? AND asset_id IS NULL'
                );

                foreach ($pairs as [$activityId, $assetId]) {
                    $linkAsset->execute([$activityId, $assetId, $sbuId]);
                    $linkActivity->execute([$assetId, $activityId, $sbuId]);

                    if ($linkAsset->rowCount() > 0 || $linkActivity->rowCount() > 0) {
                        $written++;
                    }
                }
            });

            $out['written'] = $written;
            Audit::log('SIGNS_LINKED_BY_PLACE', 'asset', null, ['pairs' => $written]);
        }

        return $out;
    }

    /**
     * Signs the register says are standing, which the work says are not.
     *
     * 46 tracker-sourced signs are LIVE with no install date, and their
     * job is still PLANNED. The sign cannot be on a wall if the work to
     * put it there has not happened: those rows are tracker lines
     * imported as though already installed, which is the defect this
     * class already describes --
     *
     *   "Live with no install date was never recorded as going up -- it
     *    is what a blank Status used to be read as. While the work
     *    itself is not done, such a sign is planned."
     *
     * So they go back to REQUESTED, which is what the Assets page shows
     * as Planned. The sign stays in the register; it simply stops
     * claiming to be up.
     *
     * The 173 from the inventory sheet are LEFT ALONE even though they
     * too have no install date. They are real signs somebody walked
     * round and wrote down, with no job recorded because the work
     * predates the tracker. A missing date is not evidence they are
     * down, and marking 173 standing signs as planned would be a bigger
     * error than the one being fixed.
     *
     * @return array{candidates:int,written:int,sample:list<array<string,mixed>>}
     */
    public static function correctUninstalledSigns(int $sbuId, bool $commit = false): array
    {
        $pdo  = Database::pdo();
        $done = implode("','", CementSheetActivityService::DONE_STATUSES);

        /*
         * Positive evidence only: a sign with no install date whose own
         * activity -- joined, or the only one wearing its legacy id --
         * has not happened.
         */
        $stmt = $pdo->prepare(
            "SELECT s.id, s.asset_code, s.name, s.status, s.source_sheet,
                    COALESCE(j.status, k.status) AS job_status
               FROM assets s
               JOIN asset_types y ON y.id = s.asset_type_id
               LEFT JOIN activities j ON j.id = s.source_activity_id AND j.deleted_at IS NULL
               LEFT JOIN activities k ON k.sbu_id = s.sbu_id AND k.deleted_at IS NULL
                     AND s.source_activity_id IS NULL
                     AND COALESCE(s.legacy_id,'') <> '' AND k.legacy_id = s.legacy_id
                     AND (SELECT COUNT(*) FROM activities z WHERE z.sbu_id = s.sbu_id
                           AND z.deleted_at IS NULL AND z.legacy_id = s.legacy_id) = 1
              WHERE s.sbu_id = ? AND s.deleted_at IS NULL
                AND y.ooh_group = 'SHOP_SIGN'
                AND s.status IN ('LIVE','RENEWED')
                AND s.install_date IS NULL
                AND s.source_sheet = 'POSM & OOH'
                AND COALESCE(j.status, k.status) IS NOT NULL
                AND COALESCE(j.status, k.status) NOT IN ('$done','CANCELLED')"
        );
        $stmt->execute([$sbuId]);
        $rows = $stmt->fetchAll();

        $out = ['candidates' => count($rows), 'written' => 0, 'sample' => []];

        foreach (array_slice($rows, 0, 10) as $r) {
            $out['sample'][] = [
                'asset_code' => (string)$r['asset_code'],
                'sign'       => mb_strimwidth((string)$r['name'], 0, 44, '...'),
                'was'        => (string)$r['status'],
                'job_status' => (string)$r['job_status'],
            ];
        }

        if ($commit && $rows !== []) {
            $written = 0;

            Database::tx(function (PDO $p) use ($rows, $sbuId, &$written): void {
                /* Guarded on the same conditions that selected it, so a
                   sign given an install date in the meantime is left
                   alone and a second run changes nothing. */
                $fix = $p->prepare(
                    "UPDATE assets SET status = 'REQUESTED'
                      WHERE id = ? AND sbu_id = ? AND install_date IS NULL
                        AND status IN ('LIVE','RENEWED')"
                );

                foreach ($rows as $r) {
                    $fix->execute([(int)$r['id'], $sbuId]);
                    $written += $fix->rowCount();
                }
            });

            $out['written'] = $written;
            Audit::log('SIGNS_NOT_INSTALLED_CORRECTED', 'asset', null, ['rows' => $written]);
        }

        return $out;
    }

    /**
     * The second pass: one sign with several jobs against it.
     *
     * 99 of A1 Polymer's signs carry a legacy id shared by more than one
     * activity -- 248 jobs between them -- because a sign is put up once
     * and then has renewals logged against the same id. None of those
     * ids is worn by two SIGNS, so there are no duplicates to merge
     * here; there is only the question of which job put the sign up.
     *
     * source_activity_id means the work that created this asset, so the
     * answer is the job nearest the day it went up:
     *
     *   - with an install date, the job whose own date is closest to it;
     *   - without one, the earliest job that actually happened, since a
     *     sign cannot have been installed by work still outstanding;
     *   - and if two jobs tie, nothing is chosen. A tie is the one case
     *     where the date cannot settle it, and guessing is what this
     *     whole exercise exists to avoid.
     *
     * Returns the choices with both dates on them, so the rule can be
     * read rather than trusted. $commit writes the same two columns as
     * linkSignsByLegacyId(), under the same IS NULL guards.
     *
     * @return array{considered:int,chosen:int,tied:int,written:int,
     *               sample:list<array<string,mixed>>}
     */
    public static function linkSignsByNearestDate(int $sbuId, bool $commit = false): array
    {
        $pdo = Database::pdo();

        $out = ['considered' => 0, 'chosen' => 0, 'tied' => 0, 'undated' => 0,
                'close_calls' => 0, 'collisions' => 0, 'written' => 0, 'sample' => []];

        /* One unlinked sign per legacy id, in the shop sign family. */
        $signs = $pdo->prepare(
            "SELECT s.id, s.asset_code, s.legacy_id, s.install_date, s.name
               FROM assets s JOIN asset_types y ON y.id = s.asset_type_id
              WHERE s.sbu_id = ? AND s.deleted_at IS NULL AND y.ooh_group = 'SHOP_SIGN'
                AND s.status <> 'REMOVED' AND s.source_activity_id IS NULL
                AND COALESCE(s.legacy_id,'') <> ''"
        );
        $signs->execute([$sbuId]);

        $jobsFor = $pdo->prepare(
            "SELECT a.id, a.planned_date, a.executed_date, a.status, a.location
               FROM activities a JOIN activity_types t ON t.id = a.activity_type_id
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND a.status <> 'CANCELLED'
                AND a.asset_id IS NULL AND a.legacy_id = ?
                AND LOWER(CONCAT(t.code,' ',t.name)) REGEXP 'shop.?sign'
              ORDER BY a.id"
        );

        $pairs = [];
        $taken = [];

        foreach ($signs->fetchAll() as $sign) {
            $jobsFor->execute([$sbuId, (string)$sign['legacy_id']]);
            $jobs = $jobsFor->fetchAll();

            if (count($jobs) < 2) {
                /* One job, or none: linkSignsByLegacyId() owns that case. */
                continue;
            }

            $out['considered']++;

            $install = $sign['install_date'] ?: null;
            $scored  = [];

            foreach ($jobs as $job) {
                $own = $job['executed_date'] ?: $job['planned_date'];

                if ($own === null) {
                    continue;
                }

                if ($install !== null) {
                    $score = abs((int)((strtotime((string)$own) - strtotime((string)$install)) / 86400));
                } else {
                    /* No install date: the earliest job that happened.
                       Work still outstanding cannot have put it up. */
                    if ($job['executed_date'] === null) {
                        continue;
                    }

                    $score = (int)(strtotime((string)$job['executed_date']) / 86400);
                }

                $scored[] = ['id' => (int)$job['id'], 'score' => $score,
                             'date' => (string)$own, 'status' => (string)$job['status']];
            }

            if ($scored === []) {
                /* Nothing datable: no install date and no job that has
                   actually happened. Counted, not silently dropped. */
                $out['undated']++;
                continue;
            }

            usort($scored, static fn(array $x, array $y): int => $x['score'] <=> $y['score']);

            /* A tie on the winning score is not a decision. */
            if (count($scored) > 1 && $scored[0]['score'] === $scored[1]['score']) {
                $out['tied']++;
                continue;
            }

            /* Won, but only just. Not refused -- the nearest date is
               still the best evidence there is -- but counted, because
               "80 chosen" means less if most were near-run things. */
            if (count($scored) > 1 && ($scored[1]['score'] - $scored[0]['score']) <= 7) {
                $out['close_calls']++;
            }

            /*
             * One job cannot have put up two signs.
             *
             * assets.source_activity_id carries a unique key, so writing
             * the same job against a second sign would fail and roll the
             * whole batch back. It should not be reachable -- no legacy
             * id here is worn by two signs -- but "should not" is not a
             * guard, and a rolled-back batch after a long run is a bad
             * way to find out.
             */
            if (isset($taken[$scored[0]['id']])) {
                $out['collisions']++;
                continue;
            }

            $taken[$scored[0]['id']] = true;

            $out['chosen']++;
            $pairs[] = [$scored[0]['id'], (int)$sign['id']];

            if (count($out['sample']) < 12) {
                $out['sample'][] = [
                    'asset_code'   => (string)$sign['asset_code'],
                    'sign'         => mb_strimwidth((string)$sign['name'], 0, 40, '...'),
                    'install_date' => (string)($install ?? '(none)'),
                    'jobs'         => count($jobs),
                    'chose_job'    => $scored[0]['id'],
                    'job_date'     => $scored[0]['date'],
                    'job_status'   => $scored[0]['status'],
                    'days_apart'   => $install !== null ? $scored[0]['score'] : null,
                ];
            }
        }

        if ($commit && $pairs !== []) {
            $written = 0;

            Database::tx(function (PDO $p) use ($pairs, $sbuId, &$written): void {
                $linkAsset = $p->prepare(
                    'UPDATE assets SET source_activity_id = ?
                      WHERE id = ? AND sbu_id = ? AND source_activity_id IS NULL'
                );
                $linkActivity = $p->prepare(
                    'UPDATE activities SET asset_id = ?
                      WHERE id = ? AND sbu_id = ? AND asset_id IS NULL'
                );

                foreach ($pairs as [$activityId, $assetId]) {
                    $linkAsset->execute([$activityId, $assetId, $sbuId]);
                    $linkActivity->execute([$assetId, $activityId, $sbuId]);

                    if ($linkAsset->rowCount() > 0 || $linkActivity->rowCount() > 0) {
                        $written++;
                    }
                }
            });

            $out['written'] = $written;

            Audit::log('SIGNS_LINKED_BY_NEAREST_DATE', 'asset', null, ['pairs' => $written]);
        }

        return $out;
    }

    /**
     * Join signs already on the register to the work that put them up.
     * Nothing is ever created.
     *
     * A1 Polymer's shop signs were loaded twice, from an inventory sheet
     * and from a job tracker, and nothing carries source_activity_id --
     * so both pages are right about different things and neither count
     * can be reconciled. Adding the missing records is the wrong
     * instinct: with nothing to match on, syncFromActivity() makes a
     * SECOND sign rather than finding the one already standing.
     *
     * So this writes exactly two columns, and only where both are still
     * NULL -- it cannot take a link away from a pair somebody already
     * made, and running it twice does nothing the second time. No
     * INSERT, no DELETE, and no status, date, cost or quantity is
     * touched.
     *
     * Only matches that need no judgement: one unlinked activity and one
     * unlinked sign sharing a legacy_id, with nothing else wearing it.
     * Two activities on one id is real here -- a sign taken down and put
     * back up -- and picking between them is not this function's to do,
     * so those are returned as ambiguous for a person to settle.
     *
     * @return array{heads:int,certain:int,written:int,ambiguous:int,
     *               jobs_unlinked:int,signs_unlinked:int,
     *               detail:list<array{head:string,certain:int,ambiguous:int,written:int}>}
     */
    public static function linkSignsByLegacyId(int $sbuId, bool $commit = false): array
    {
        $pdo = Database::pdo();

        $out = ['heads' => 0, 'certain' => 0, 'written' => 0, 'ambiguous' => 0,
                'jobs_unlinked' => 0, 'signs_unlinked' => 0, 'detail' => []];

        $heads = $pdo->prepare('SELECT id, code, name FROM activity_types WHERE sbu_id = ? ORDER BY name');
        $heads->execute([$sbuId]);

        foreach ($heads->fetchAll() as $h) {
            $typeId = self::standingAssetType((string)$h['name'], (string)$h['code']);

            if ($typeId === null) {
                continue;
            }

            /* The whole group, not just the one type: an importer may
               have filed a sign as "LED Sign" where the head says only
               "Shop Sign". Same family, same wall. */
            $g = $pdo->prepare('SELECT ooh_group FROM asset_types WHERE id = ? AND sbu_id = ?');
            $g->execute([$typeId, $sbuId]);
            $group = (string)($g->fetchColumn() ?: '');

            if ($group === '') {
                continue;
            }

            $out['heads']++;

            $aStmt = $pdo->prepare(
                "SELECT id, legacy_id FROM activities
                  WHERE sbu_id = ? AND deleted_at IS NULL AND activity_type_id = ?
                    AND status <> 'CANCELLED' AND asset_id IS NULL
                    AND COALESCE(legacy_id,'') <> ''"
            );
            $aStmt->execute([$sbuId, (int)$h['id']]);

            $byActivity = [];
            foreach ($aStmt->fetchAll() as $r) {
                $byActivity[(string)$r['legacy_id']][] = (int)$r['id'];
            }

            $sStmt = $pdo->prepare(
                "SELECT s.id, s.legacy_id FROM assets s
                   JOIN asset_types y ON y.id = s.asset_type_id
                  WHERE s.sbu_id = ? AND s.deleted_at IS NULL AND y.ooh_group = ?
                    AND s.status <> 'REMOVED' AND s.source_activity_id IS NULL
                    AND COALESCE(s.legacy_id,'') <> ''"
            );
            $sStmt->execute([$sbuId, $group]);

            $byAsset = [];
            foreach ($sStmt->fetchAll() as $r) {
                $byAsset[(string)$r['legacy_id']][] = (int)$r['id'];
            }

            $pairs = [];
            $ambiguous = 0;

            foreach ($byActivity as $legacy => $activityIds) {
                if (!isset($byAsset[$legacy])) {
                    continue;
                }

                if (count($activityIds) === 1 && count($byAsset[$legacy]) === 1) {
                    $pairs[] = [$activityIds[0], $byAsset[$legacy][0]];
                } else {
                    $ambiguous++;
                }
            }

            $written = 0;

            if ($commit && $pairs !== []) {
                Database::tx(function (PDO $p) use ($pairs, $sbuId, &$written): void {
                    $linkAsset = $p->prepare(
                        'UPDATE assets SET source_activity_id = ?
                          WHERE id = ? AND sbu_id = ? AND source_activity_id IS NULL'
                    );
                    $linkActivity = $p->prepare(
                        'UPDATE activities SET asset_id = ?
                          WHERE id = ? AND sbu_id = ? AND asset_id IS NULL'
                    );

                    foreach ($pairs as [$activityId, $assetId]) {
                        $linkAsset->execute([$activityId, $assetId, $sbuId]);
                        $linkActivity->execute([$assetId, $activityId, $sbuId]);

                        if ($linkAsset->rowCount() > 0 || $linkActivity->rowCount() > 0) {
                            $written++;
                        }
                    }
                });

                Audit::log('SIGNS_LINKED_BY_LEGACY_ID', 'asset', null,
                           ['head' => (string)$h['name'], 'pairs' => $written]);
            }

            $out['certain']        += count($pairs);
            $out['ambiguous']      += $ambiguous;
            $out['written']        += $written;
            $out['jobs_unlinked']  += array_sum(array_map('count', $byActivity));
            $out['signs_unlinked'] += array_sum(array_map('count', $byAsset));

            $out['detail'][] = [
                'head'      => (string)$h['name'],
                'certain'   => count($pairs),
                'ambiguous' => $ambiguous,
                'written'   => $written,
            ];
        }

        return $out;
    }

    public static function syncFromActivity(PDO $pdo, int $activityId, ?int $assetTypeId = null, bool $strict = true): int
    {
        self::$lastSyncCreated = false;
        $stmt = $pdo->prepare(
            "SELECT a.*, t.name AS type_name, t.code AS type_code
               FROM activities a JOIN activity_types t ON t.id = a.activity_type_id
              WHERE a.id = ? AND a.sbu_id = ? AND a.deleted_at IS NULL"
        );
        $stmt->execute([$activityId, Sbu::id()]);
        $a = $stmt->fetch();

        if (!$a) {
            throw new RuntimeException('Activity not found.');
        }

        $existing = $pdo->prepare(
            'SELECT id, asset_type_id FROM assets WHERE sbu_id = ? AND source_activity_id = ? AND deleted_at IS NULL LIMIT 1'
        );
        $existing->execute([Sbu::id(), $activityId]);
        $current = $existing->fetch() ?: null;

        /* The asset this activity already points at (made on the Assets
           page with "also add to Activities"), or the same row uploaded on
           the Assets page first: link to it, never make a second sign. */
        $known = $current !== null;   /* already a pair before this save */
        if (!$current && !empty($a['asset_id'])) {
            $own = $pdo->prepare('SELECT id, asset_type_id FROM assets WHERE sbu_id = ? AND id = ? AND deleted_at IS NULL
                                     AND (source_activity_id IS NULL OR source_activity_id = ?)');
            $own->execute([Sbu::id(), (int)$a['asset_id'], $activityId]);
            $current = $own->fetch() ?: null;
        }
        if (!$current && $a['legacy_id'] && trim((string)$a['location']) !== '') {
            $cand = $pdo->prepare('SELECT id, asset_type_id, name, address, site_owner_name FROM assets
                                    WHERE sbu_id = ? AND deleted_at IS NULL AND legacy_id = ? AND source_activity_id IS NULL');
            $cand->execute([Sbu::id(), $a['legacy_id']]);
            $hits = [];
            foreach ($cand->fetchAll() as $r) {
                foreach ([$r['site_owner_name'], $r['address'], CementSheetImportService::placeOf((string)$r['name'])] as $theirs) {
                    if (CementSheetImportService::sameOutlet((string)$a['location'], (string)$theirs) > 0) {
                        $hits[(int)$r['id']] = $r;
                        break;
                    }
                }
            }
            if (count($hits) === 1) {
                $current = reset($hits);
            }
        }
        if ($current && !$known) {
            $pdo->prepare('UPDATE assets SET source_activity_id = ? WHERE id = ? AND sbu_id = ? AND source_activity_id IS NULL')
                ->execute([$activityId, (int)$current['id'], Sbu::id()]);

            /* That sign is already up, on a recorded date: the work is done,
               whatever the activity still says. Said once, as the two are
               joined; after that each page keeps its own word. */
            $up = $pdo->prepare("SELECT install_date, fabrication_cost FROM assets WHERE id = ? AND install_date IS NOT NULL
                                    AND status IN ('LIVE','RENEWED','EXPIRED','DAMAGED')");
            $up->execute([(int)$current['id']]);
            if ($up = $up->fetch()) {
                CementSheetActivityService::completeFromAsset($pdo, $activityId, (string)$up['install_date'],
                    $up['fabrication_cost'] !== null ? (float)$up['fabrication_cost'] : null);
                $stmt->execute([$activityId, Sbu::id()]);
                $a = $stmt->fetch();
            }
        }

        /* The asset type: chosen, else the one it already has, else read
           from the activity's own words ("Shop Sign — production &
           install", "Lighting signboard"). */
        $typeId = $assetTypeId ?: ($current ? (int)$current['asset_type_id'] : null);
        if (!$typeId) {
            foreach ([(string)$a['type_name'], (string)$a['title'], (string)$a['segment'], (string)$a['type_code']] as $words) {
                $code = $words !== '' ? CementSheetImportService::assetTypeFor($words) : null;
                if ($code) {
                    $find = $pdo->prepare('SELECT id FROM asset_types WHERE sbu_id = ? AND code = ? LIMIT 1');
                    $find->execute([Sbu::id(), $code]);
                    if ($typeId = (int)($find->fetchColumn() ?: 0)) {
                        break;
                    }
                }
            }
        }
        if (!$typeId) {
            if (!$strict) {
                return 0;
            }
            throw new InvalidArgumentException(
                'Choose an asset type: nothing in "' . $a['type_name'] . '" says what kind of asset this is.'
            );
        }
        $type = self::type($typeId);

        /* Done is a standing asset (LIVE, shown as Completed); everything
           still to come is planned (REQUESTED, shown as Planned). */
        $done = in_array($a['status'], CementSheetActivityService::DONE_STATUSES, true);
        $status = match (true) {
            $done                       => 'LIVE',
            $a['status'] === 'CANCELLED' => 'REMOVED',
            default                     => 'REQUESTED',
        };
        $install = $done ? ($a['executed_date'] ?: null) : null;

        $name = trim((string)($a['title'] ?? ''));
        if ($name === '' || compare_key($name) === compare_key((string)$a['type_name'])) {
            $name = trim($type['name'] . ($a['location'] ? ' - ' . $a['location'] : ''));
        }

        $cost = $a['actual_cost'] !== null ? (float)$a['actual_cost']
              : ($a['planned_cost'] !== null ? (float)$a['planned_cost'] : null);

        if ($current) {
            $id = (int)$current['id'];
            $row = self::find($id);

            /* Once the sign is up, its life is the asset register's to
               record (renewed, expired, damaged, removed). The activity
               only moves an asset that has not gone live yet; the type
               and name are the asset's own once it exists. */
            $preLive = in_array($row['status'], ['REQUESTED', 'APPROVED', 'IN_FABRICATION'], true)
                /* "Live" with no install date was never recorded as going
                   up -- it is what a blank Status used to be read as. While
                   the work itself is not done, such a sign is planned. */
                || ($row['status'] === 'LIVE' && !$row['install_date'] && !$done && $a['status'] !== 'CANCELLED');
            if (!$preLive) {
                $status  = $row['status'];
                $install = $row['install_date'] ?: $install;
            }
            $typeId = (int)$row['asset_type_id'];
            $type   = self::type($typeId);
            $name   = (string)$row['name'];

            /* A contract term typed on the asset is kept; only a derived
               one follows the install date. */
            [$expiry, $lifetime, $derived] = (int)($row['expiry_is_derived'] ?? 0) === 1 || !$row['expiry_date']
                ? self::resolveExpiry($install, null, $row['lifetime_months'] !== null && !(int)$row['expiry_is_derived'] ? (int)$row['lifetime_months'] : null,
                                      $type['default_lifetime_months'] !== null ? (int)$type['default_lifetime_months'] : null)
                : [$row['expiry_date'], $row['lifetime_months'] !== null ? (int)$row['lifetime_months'] : null, false];

            /* Size is the same fact on both sides, so it travels with the
               rest — but COALESCE, so a size already measured on the asset
               is never wiped by an activity that was raised without one. */
            $pdo->prepare(
                'UPDATE assets SET asset_type_id = ?, name = ?, division_id = ?, territory_id = ?,
                        trade_partner_id = COALESCE(?, trade_partner_id), vendor_id = COALESCE(?, vendor_id),
                        address = COALESCE(?, address), planned_date = ?, install_date = ?,
                        lifetime_months = ?, expiry_date = ?, expiry_is_derived = ?,
                        fabrication_cost = COALESCE(?, fabrication_cost), status = ?,
                        size_sqft = COALESCE(?, size_sqft),
                        line_id = COALESCE(?, line_id)
                  WHERE id = ? AND sbu_id = ?'
            )->execute([
                $typeId, $name, $a['division_id'], $a['territory_id'],
                $a['trade_partner_id'], $a['vendor_id'], $a['location'],
                $a['planned_date'], $install, $lifetime, $expiry, $derived ? 1 : 0,
                $cost, $status, $a['size_sqft'] ?? null, $a['line_id'] ?? null, $id, Sbu::id(),
            ]);
        } else {
            [$expiry, $lifetime, $derived] = self::resolveExpiry(
                $install, null, null,
                $type['default_lifetime_months'] !== null ? (int)$type['default_lifetime_months'] : null
            );

            $code = self::nextCode($pdo, $type['code'], $a['division_id'] ? (int)$a['division_id'] : null,
                                   $install ?? $a['planned_date']);

            $pdo->prepare(
                'INSERT INTO assets
                 (asset_code, asset_type_id, name, division_id, territory_id, trade_partner_id, vendor_id,
                  address, planned_date, install_date, lifetime_months, expiry_date, expiry_is_derived,
                  fabrication_cost, status, size_sqft, source_channel, source_activity_id, created_by, source_sheet, line_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $code, $typeId, $name, $a['division_id'], $a['territory_id'], $a['trade_partner_id'], $a['vendor_id'],
                $a['location'], $a['planned_date'], $install, $lifetime, $expiry, $derived ? 1 : 0,
                $cost, $status, $a['size_sqft'] ?? null,
                $a['source_channel'] === 'EXCEL' ? 'EXCEL' : 'FORM', $activityId,
                $_SESSION['user_id'] ?? null, (string)($a['source_sheet'] ?? ''),
                /* The sign belongs to the same product line as the work. */
                $a['line_id'] ?? null,
            ]);
            $id = (int)$pdo->lastInsertId();

            Audit::log('ASSET_FROM_ACTIVITY', 'asset', $id, ['activity' => $activityId, 'code' => $code]);
            self::$lastSyncCreated = true;
        }

        $pdo->prepare('UPDATE activities SET asset_id = ? WHERE id = ? AND sbu_id = ? AND (asset_id IS NULL OR asset_id <> ?)')
            ->execute([$id, $activityId, Sbu::id(), $id]);

        return $id;
    }

    public static function filters(array $f): array
    {
        $where  = ['s.deleted_at IS NULL'];
        $params = [];

        /* The unit first, before any caller-supplied filter. */
        $where[] = Sbu::where('s', $params);

        /* The product line (Cement Sheet / Dura Roof) the header switch
           is showing. '1=1' in a unit without lines. An explicit
           line_id filter can narrow further, never widen. */
        $where[] = CementSheetProductLine::sql('s');

        if (!empty($f['line_id']) && ($line = CementSheetProductLine::find($f['line_id']))) {
            $where[]  = 's.line_id = ?';
            $params[] = $line['id'];
        }

        $scope = Auth::divisionScope();

        if ($scope !== null) {
            $where[]  = 's.division_id = ?';
            $params[] = $scope;
        } elseif (!empty($f['division_id'])) {
            $where[]  = 's.division_id = ?';
            $params[] = (int)$f['division_id'];
        }

        if (!empty($f['asset_type_id'])) {
            $where[]  = 's.asset_type_id = ?';
            $params[] = (int)$f['asset_type_id'];
        }

        if (!empty($f['status'])) {
            $where[]  = 's.status = ?';
            $params[] = Validator::inSet($f['status'], self::STATUSES, 'Status');
        }

        if (!empty($f['expiring_days'])) {
            $where[]  = 's.expiry_date IS NOT NULL AND s.expiry_date <= CURDATE() + INTERVAL ? DAY';
            $params[] = (int)$f['expiring_days'];
        }

        /* Quick views: not up yet, standing, and also on the activity register. */
        if (($f['stage'] ?? '') === 'done') {
            $where[] = "s.status IN ('LIVE','RENEWED')";
        } elseif (($f['stage'] ?? '') === 'open') {
            $where[] = "s.status IN ('REQUESTED','APPROVED','IN_FABRICATION')";
        }

        if (!empty($f['with_activity'])) {
            $where[] = 'EXISTS (SELECT 1 FROM activities ax WHERE ax.id = s.source_activity_id AND ax.deleted_at IS NULL)';
        }

        /* The rows one upload put here -- see the note in
           CementSheetActivityService::filters(). */
        if (!empty($f['import_batch_id'])) {
            $where[]  = 's.import_batch_id = ?';
            $params[] = (int)$f['import_batch_id'];
        }

        /*
         * An explicit set of records.
         *
         * Same as the register: the history panel names the records an
         * earlier import wrote, by id.
         * Capped, because a filter is a WHERE clause and not a
         * way to post an unbounded list to the database.
         */
        if (!empty($f['ids'])) {
            $ids = array_slice(array_values(array_unique(array_filter(array_map(
                'intval',
                is_array($f['ids']) ? $f['ids'] : explode(',', (string)$f['ids'])
            )))), 0, 500);

            if ($ids) {
                $where[] = 's.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                foreach ($ids as $id) {
                    $params[] = $id;
                }
            } else {
                /* An id list that resolves to nothing must return
                   nothing, never everything. */
                $where[] = '1 = 0';
            }
        }

        /* Used by the shop sign reconciliation panel to open exactly the
           assets it counted. */
        if (!empty($f['ooh_group'])) {
            $where[]  = 's.asset_type_id IN (SELECT id FROM asset_types WHERE ooh_group = ?)';
            $params[] = Validator::inSet(strtoupper((string)$f['ooh_group']),
                                         ['BILLBOARD', 'SHOP_SIGN', 'OTHER_OOH'], 'OOH group');
        }

        if (isset($f['source_sheet']) && $f['source_sheet'] !== '') {
            $where[]  = 's.source_sheet = ?';
            $params[] = $f['source_sheet'] === '(form)' ? '' : (string)$f['source_sheet'];
        }

        if (!empty($f['no_install_date'])) {
            $where[] = 's.install_date IS NULL';
        }

        if (!empty($f['derived_only'])) {
            $where[] = 's.expiry_is_derived = 1';
        }

        /* The search box, the period, territory, vendor, cost and size
           filters: AssetFilterExtra.php. The old three-column search is
           kept for a server that does not have that file yet. */
        if (class_exists('CementSheetAssetFilterExtra')) {
            CementSheetAssetFilterExtra::apply($f, $where, $params);
        } elseif (!empty($f['q'])) {
            $where[]  = '(s.asset_code LIKE ? OR s.name LIKE ? OR s.address LIKE ?)';
            $term     = '%' . clean_text((string)$f['q']) . '%';
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        return [implode(' AND ', $where), $params];
    }

    /* ============================================================
       RECONCILIATION  --  activity register against asset register
    ============================================================ */

    /**
     * Shop signs (and billboards) as the activity register counts them,
     * next to the asset register.
     *
     * The two will not agree on their own, and the reasons are specific:
     *
     *   - the assets came from more than one sheet. "Shop Sign Details"
     *     is an inventory of signs that exist; the POSM & OOH tracker is
     *     a list of jobs, and it produced assets as well as activities,
     *     so the same sign can be counted from both;
     *   - an activity is a job, planned or done. An asset is a sign that
     *     stands. A planned job with nothing installed is not a sign yet,
     *     but tracker rows were imported as LIVE assets regardless;
     *   - no activity is linked to its asset, so nothing ties one count
     *     to the other.
     *
     * This does not change anything. It shows the gap and where it comes
     * from, and each figure opens the records behind it.
     */
    public static function reconcile(): array
    {
        $pdo   = Database::pdo();
        $scope = Auth::divisionScope();

        $groups = [
            'SHOP_SIGN' => ['label' => 'Shop signs', 'match' => ['shopsign', 'signboard']],
            'BILLBOARD' => ['label' => 'Billboards', 'match' => ['billboard', 'unipole', 'gantry']],
        ];

        /* Activity heads for each group, recognised by name or code. */
        $stmt = $pdo->prepare('SELECT id, code, name FROM activity_types WHERE sbu_id = ?');
        $stmt->execute([Sbu::id()]);
        $types = $stmt->fetchAll();

        $out = [];

        foreach ($groups as $group => $g) {
            $typeIds = [];
            $typeNames = [];

            foreach ($types as $t) {
                $hay = preg_replace('/[^a-z]/', '', strtolower($t['code'] . ' ' . $t['name']));

                foreach ($g['match'] as $needle) {
                    if (str_contains((string)$hay, $needle)) {
                        $typeIds[]   = (int)$t['id'];
                        $typeNames[] = $t['name'];
                        break;
                    }
                }
            }

            $divFilterA = $scope !== null ? ' AND a.division_id = ' . (int)$scope : '';
            $divFilterS = $scope !== null ? ' AND s.division_id = ' . (int)$scope : '';

            /*
             * Both sides are scoped the same way, or part of the
             * difference between them is just the scoping.
             *
             * The product line the header switch is showing: every other
             * figure on this page is counted through filters(), which
             * applies it. This panel builds its own SQL and left it out,
             * so with a line selected it counted every line's signs and
             * then linked into a register showing one line's -- the
             * number and the records behind it did not agree.
             *
             * Cancelled work is left out because REMOVED signs are:
             * syncFromActivity() turns a CANCELLED activity into a
             * REMOVED asset, so counting the job while dropping the sign
             * it made moved the gap by every job that was called off.
             */
            $lineA = CementSheetProductLine::and('a');
            $lineS = CementSheetProductLine::and('s');

            /* The same words for "the work happened" that
               syncFromActivity() uses to decide a sign is standing.
               ('COMPLETED','INSTALLED') alone disagreed with it. */
            $isDone = "a.status IN ('" . implode("','", CementSheetActivityService::DONE_STATUSES) . "')";

            /* Activities, by division. */
            $act = [];
            $actTotal = ['records' => 0, 'planned_qty' => 0.0, 'installed_qty' => 0.0, 'done' => 0];

            if ($typeIds) {
                $in = implode(',', $typeIds);
                $stmt = $pdo->prepare(
                    "SELECT a.division_id,
                            COUNT(*)                                            AS records,
                            COALESCE(SUM(COALESCE(a.planned_quantity, 1)), 0)   AS planned_qty,
                            /*
                             * Installed signs, counted the way planned
                             * ones are: the quantity recorded against
                             * work that is done, and one sign for a done
                             * job nobody typed a quantity on.
                             *
                             * SUM(actual_quantity) over every row read a
                             * quantity off jobs that had not happened and
                             * read nothing off finished ones left blank,
                             * so the figure contradicted the caption
                             * printed under it, which counts done rows.
                             */
                            COALESCE(SUM(CASE WHEN $isDone
                                              THEN COALESCE(a.actual_quantity, a.planned_quantity, 1)
                                         END), 0)                               AS installed_qty,
                            SUM($isDone)                                        AS done
                     FROM activities a
                     WHERE a.sbu_id = ? AND a.deleted_at IS NULL
                       AND a.status <> 'CANCELLED'
                       AND a.activity_type_id IN ($in) $divFilterA $lineA
                     GROUP BY a.division_id"
                );
                $stmt->execute([Sbu::id()]);

                foreach ($stmt->fetchAll() as $r) {
                    $act[(int)$r['division_id']] = $r;
                    $actTotal['records']       += (int)$r['records'];
                    $actTotal['planned_qty']   += (float)$r['planned_qty'];
                    $actTotal['installed_qty'] += (float)$r['installed_qty'];
                    $actTotal['done']          += (int)$r['done'];
                }
            }

            /* Assets, by division and by source. REMOVED signs are gone. */
            $base = "FROM assets s JOIN asset_types t ON t.id = s.asset_type_id
                     WHERE s.sbu_id = ? AND s.deleted_at IS NULL AND t.ooh_group = ?
                       AND s.status <> 'REMOVED' $divFilterS $lineS";

            $stmt = $pdo->prepare(
                "SELECT s.division_id, COUNT(*) AS assets,
                        SUM(s.status IN ('LIVE','RENEWED')) AS live,
                        SUM(s.status IN ('LIVE','RENEWED') AND s.install_date IS NULL) AS live_no_install
                 $base GROUP BY s.division_id"
            );
            $stmt->execute([Sbu::id(), $group]);

            $ast = [];
            $astTotal = ['assets' => 0, 'live' => 0, 'live_no_install' => 0];

            foreach ($stmt->fetchAll() as $r) {
                $ast[(int)$r['division_id']] = $r;
                $astTotal['assets']          += (int)$r['assets'];
                $astTotal['live']            += (int)$r['live'];
                $astTotal['live_no_install'] += (int)$r['live_no_install'];
            }

            if (!$typeIds && $astTotal['assets'] === 0) {
                continue;
            }

            $stmt = $pdo->prepare(
                "SELECT s.source_sheet, COUNT(*) AS assets,
                        SUM(s.install_date IS NULL) AS no_install
                 $base GROUP BY s.source_sheet ORDER BY assets DESC"
            );
            $stmt->execute([Sbu::id(), $group]);
            $sources = array_map(static fn(array $r): array => [
                'source_sheet' => $r['source_sheet'] === '' ? '(form)' : $r['source_sheet'],
                'assets'       => (int)$r['assets'],
                'no_install'   => (int)$r['no_install'],
            ], $stmt->fetchAll());

            /*
             * Paired with a sign, tested the way alsoAssets() tests it:
             * from either side, and only against a sign that is still
             * there. a.asset_id IS NOT NULL counted activities whose
             * asset had since been deleted, and missed every pair
             * recorded only on the asset's source_activity_id -- so the
             * panel could say nothing was linked while the "add to the
             * other register" button found nothing left to link.
             */
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM activities a
                 WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND a.status <> 'CANCELLED'
                   AND a.activity_type_id IN (" . ($typeIds ? implode(',', $typeIds) : '0') . ") $divFilterA $lineA
                   AND EXISTS (SELECT 1 FROM assets x
                                WHERE x.deleted_at IS NULL
                                  AND (x.source_activity_id = a.id OR x.id = a.asset_id))"
            );
            $stmt->execute([Sbu::id()]);
            $linked = (int)$stmt->fetchColumn();

            /* One row per division that has either side. */
            $stmt = $pdo->prepare('SELECT id, name, sort_order FROM divisions WHERE sbu_id = ?');
            $stmt->execute([Sbu::id()]);
            $names = [];
            foreach ($stmt->fetchAll() as $d) {
                $names[(int)$d['id']] = $d;
            }

            $rows = [];
            foreach (array_unique(array_merge(array_keys($act), array_keys($ast))) as $divId) {
                $a = $act[$divId] ?? [];
                $s = $ast[$divId] ?? [];
                $rows[] = [
                    'division_id'   => $divId ?: null,
                    'division_name' => $names[$divId]['name'] ?? 'No division',
                    'sort'          => $names[$divId]['sort_order'] ?? 999,
                    'records'       => (int)($a['records'] ?? 0),
                    'planned_qty'   => (float)($a['planned_qty'] ?? 0),
                    'installed_qty' => (float)($a['installed_qty'] ?? 0),
                    'assets'        => (int)($s['assets'] ?? 0),
                    'live'          => (int)($s['live'] ?? 0),
                    'gap'           => (int)($s['assets'] ?? 0) - (int)($a['records'] ?? 0),
                    /*
                     * Signs against signs. One activity row is a job that
                     * can be for many signs -- planned_quantity says how
                     * many -- so a record count was never going to equal
                     * an asset count, and differencing the two described
                     * nothing anybody could act on. This is the figure
                     * that should reach zero.
                     */
                    'sign_gap'      => (int)round((float)($s['live'] ?? 0)
                                                  - (float)($a['installed_qty'] ?? 0)),
                ];
            }
            usort($rows, static fn($x, $y) => $x['sort'] <=> $y['sort']);

            $out[] = [
                'group'           => $group,
                'label'           => $g['label'],
                'activity_heads'  => $typeNames,
                'activity_type_ids' => $typeIds,
                'activities'      => $actTotal,
                'assets'          => $astTotal,
                'sources'         => $sources,
                'linked'          => $linked,
                'by_division'     => $rows,
            ];
        }

        return $out;
    }

    private static function type(int $id): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT * FROM asset_types
             WHERE id = ? AND sbu_id = ? AND status = 'ACTIVE' LIMIT 1"
        );
        $stmt->execute([$id, Sbu::id()]);

        $type = $stmt->fetch();

        if (!$type) {
            throw new RuntimeException('Unknown or inactive asset type.');
        }

        return $type;
    }

    private static function nextCode(
        PDO $pdo,
        string $typeCode,
        ?int $divisionId,
        ?string $installDate
    ): string {
        $short = strtoupper(substr(preg_replace('/[^A-Z0-9]/i', '', $typeCode), 0, 6));

        $divisionCode = 'NAT';

        if ($divisionId) {
            $stmt = $pdo->prepare('SELECT code FROM divisions WHERE id = ? AND sbu_id = ?');
            $stmt->execute([$divisionId, Sbu::id()]);
            $divisionCode = (string)($stmt->fetchColumn() ?: 'NAT');
        }

        $year   = CementSheetMetricsService::yearOf($installDate ?: date('Y-m-d'));
        $prefix = "$short-$divisionCode-$year";

        return next_sequence($pdo, 'assets', 'asset_code', $prefix);
    }

    /**
     * A coordinate, checked against the real world before the database.
     *
     * The columns are DECIMAL(9,6), so anything from 1000 up overflows and
     * MySQL answers with SQLSTATE[22003]. This only tested that the value
     * was a number, so an out-of-range paste became a 500 and the whole
     * asset failed to save: on 2 November someone tried eight times in two
     * minutes and lost the record every time, with nothing on screen to say
     * which field was wrong.
     *
     * Latitude is -90..90 and longitude -180..180 by definition, both well
     * inside what the column holds, so checking the geography checks the
     * storage too -- and the message names the field and the bounds.
     */
    private static function coord(mixed $value, string $name = 'Coordinate', float $limit = 180.0): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_numeric($value)) {
            throw new InvalidArgumentException($name . ' must be a number.');
        }

        $n = (float)$value;

        if (!is_finite($n) || $n < -$limit || $n > $limit) {
            throw new InvalidArgumentException(sprintf(
                '%s must be between %s and %s — got %s.',
                $name,
                rtrim(rtrim(number_format(-$limit, 1, '.', ''), '0'), '.'),
                rtrim(rtrim(number_format($limit, 1, '.', ''), '0'), '.'),
                rtrim(rtrim((string)$n, '0'), '.')
            ));
        }

        return round($n, 6);
    }

    private static function nullableAmount(mixed $value, string $name): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Validator::amount($value, $name);
    }
}