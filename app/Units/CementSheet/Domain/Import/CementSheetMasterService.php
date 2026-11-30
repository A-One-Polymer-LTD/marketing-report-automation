<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of MasterService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Import\MasterService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetMasterService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to MasterService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Every master list the UI needs, in one place.
 *
 * Activity and asset types are configuration: adding "Mason Meet" is a
 * row in activity_types, never a code change. The API exposes them the
 * same way it exposes divisions, so a new type appears in every dropdown
 * the moment it is saved.
 */
final class CementSheetMasterService
{
    private const SETS = [
        'divisions',
        'territories',
        'staff',
        'vendors',
        'trade_partners',
        'activity_types',
        'asset_types',
        'design_heads',
    ];

    public static function sets(): array
    {
        return self::SETS;
    }

    /** Everything a form needs, in one round trip. */
    public static function formMeta(): array
    {
        return [
            'divisions'      => self::divisions(),
            'territories'    => self::territories(),
            'staff'          => self::staff(),
            'vendors'        => self::vendors(),
            'trade_partners' => self::tradePartners(),
            'activity_types' => self::activityTypes(),
            'asset_types'    => self::assetTypes(),
            'design_heads'   => self::designHeads(),
        ];
    }

    public static function set(string $name): array
    {
        return match ($name) {
            'divisions'      => self::divisions(),
            'territories'    => self::territories(),
            'staff'          => self::staff(),
            'vendors'        => self::vendors(),
            'trade_partners' => self::tradePartners(),
            'activity_types' => self::activityTypes(),
            'asset_types'    => self::assetTypes(),
            'design_heads'   => self::designHeads(),
            default          => throw new InvalidArgumentException("Unknown master set: $name"),
        };
    }

    /**
     * Every master list is a list for one business unit. The query
     * carries a single ? for it, so a list that forgets the unit does
     * not silently return all four companies' regions -- it fails.
     */
    private static function scoped(string $sql): array
    {
        /* Head Office reads all four units, so the single ? has
           nothing to bind and is replaced with a clause that always
           holds. Every other session binds its own unit. */
        if (Sbu::isGroup()) {
            return Database::pdo()
                ->query(preg_replace('/\bsbu_id = \?/', '1=1', $sql, 1))
                ->fetchAll();
        }

        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }

    public static function divisions(): array
    {
        return self::scoped(
            "SELECT id, code, name, sort_order, is_national
             FROM divisions
             WHERE sbu_id = ? AND status = 'ACTIVE'
             ORDER BY sort_order, name"
        );
    }

    public static function territories(): array
    {
        return self::scoped(
            "SELECT t.id, t.code, t.name, t.division_id, d.name AS division_name
             FROM territories t
             LEFT JOIN divisions d ON d.id = t.division_id
             WHERE t.sbu_id = ? AND t.status = 'ACTIVE'
             ORDER BY d.sort_order, t.name"
        );
    }

    public static function staff(): array
    {
        return self::scoped(
            "SELECT s.id, s.code, s.name, s.designation, s.division_id, d.name AS division_name
             FROM staff s
             LEFT JOIN divisions d ON d.id = s.division_id
             WHERE s.sbu_id = ? AND s.status = 'ACTIVE'
             ORDER BY s.name"
        );
    }

    public static function vendors(): array
    {
        return self::scoped(
            "SELECT id, name, vendor_type, contact_name, phone
             FROM vendors
             WHERE sbu_id = ? AND status = 'ACTIVE'
             ORDER BY name"
        );
    }

    public static function tradePartners(): array
    {
        return self::scoped(
            "SELECT p.id, p.code, p.name, p.partner_type, p.division_id,
                    p.territory_id, d.name AS division_name
             FROM trade_partners p
             LEFT JOIN divisions d ON d.id = p.division_id
             WHERE p.sbu_id = ? AND p.status = 'ACTIVE'
             ORDER BY p.name"
        );
    }

    public static function activityTypes(): array
    {
        $types = self::scoped(
            "SELECT id, code, parent_code, name, category, budget_head, unit_label,
                    is_supporting, requires_region, lateness_mode, default_lead_days,
                    status_set, help_text, attribute_schema, sort_order
             FROM activity_types
             WHERE sbu_id = ? AND status = 'ACTIVE'
             ORDER BY sort_order, name"
        );

        /*
         * Which heads leave a standing asset behind.
         *
         * The form has to say so, because for these heads the asset is
         * no longer optional: ActivityService files them on both
         * registers whether or not the box is ticked. A checkbox that is
         * quietly overridden is worse than no checkbox.
         *
         * Answered by AssetService, so the list the form shows and the
         * decision the save makes cannot disagree.
         */
        foreach ($types as &$t) {
            $t['standing_asset_type_id'] = CementSheetAssetService::standingAssetType(
                (string)$t['name'], (string)$t['code']
            );
        }

        return $types;
    }

    public static function assetTypes(): array
    {
        return self::scoped(
            "SELECT id, code, name, asset_class, ooh_group, audience, track_sqft,
                    default_lifetime_months, requires_partner, requires_coordinates,
                    help_text, attribute_schema
             FROM asset_types
             WHERE sbu_id = ? AND status = 'ACTIVE'
             ORDER BY name"
        );
    }

    /**
     * The "Design for" list.
     *
     * This used to be CementSheetDesignService::DESIGN_FOR, a PHP constant, so
     * adding a design head meant editing a source file and
     * redeploying. Every other list here is a table somebody can add
     * to under Admin; this one was the exception for no reason beyond
     * having started small.
     *
     * Ordered by sort_order then name so a unit can put its own most
     * common heads at the top, with the seeded ones falling into place
     * around them.
     */
    public static function designHeads(): array
    {
        return self::scoped(
            "SELECT id, code, name, sort_order
             FROM design_heads
             WHERE sbu_id = ? AND status = 'ACTIVE'
             ORDER BY COALESCE(sort_order, 500), name"
        );
    }

    /* ============================================================
       WRITES
    ============================================================ */

    public static function createVendor(array $d): int
    {
        Validator::required($d, ['name']);

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO vendors (name, vendor_type, contact_name, phone)
             VALUES (?,?,?,?)'
        )->execute([
            clean_text((string)$d['name']),
            ($d['vendor_type'] ?? '')  ?: null,
            ($d['contact_name'] ?? '') ?: null,
            ($d['phone'] ?? '')        ?: null,
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('VENDOR_CREATE', 'vendor', $id, ['name' => $d['name']]);

        return $id;
    }

    public static function createTradePartner(array $d): int
    {
        Validator::required($d, ['name', 'partner_type']);

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO trade_partners
             (code, name, partner_type, division_id, territory_id, contact_name, phone, address)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([
            ($d['code'] ?? '') ?: null,
            clean_text((string)$d['name']),
            Validator::inSet($d['partner_type'], ['DEALER', 'RETAILER', 'DISTRIBUTOR'], 'Partner type'),
            Validator::optionalId($d['division_id']  ?? null),
            Validator::optionalId($d['territory_id'] ?? null),
            ($d['contact_name'] ?? '') ?: null,
            ($d['phone'] ?? '')        ?: null,
            ($d['address'] ?? '')      ?: null,
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('PARTNER_CREATE', 'trade_partner', $id, ['name' => $d['name']]);

        return $id;
    }

    public static function createActivityType(array $d): int
    {
        Validator::required($d, ['code', 'name', 'category']);

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO activity_types
             (code, name, category, unit_label, is_supporting,
              requires_region, attribute_schema, sort_order)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([
            strtoupper(trim((string)$d['code'])),
            clean_text((string)$d['name']),
            Validator::inSet(
                $d['category'],
                ['ENGAGEMENT', 'VISIBILITY', 'DIGITAL', 'MEDIA', 'TRADE', 'OTHER'],
                'Category'
            ),
            ($d['unit_label'] ?? '') ?: null,
            !empty($d['is_supporting'])   ? 1 : 0,
            isset($d['requires_region']) ? (int)(bool)$d['requires_region'] : 1,
            json_encode($d['attribute_schema'] ?? new stdClass()),
            (int)($d['sort_order'] ?? 0),
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('ACTIVITY_TYPE_CREATE', 'activity_type', $id, ['code' => $d['code']]);

        return $id;
    }

    /**
     * A new design head.
     *
     * sbu_id is deliberately not in the INSERT: the sbu_bi_design_heads
     * trigger fills it from the session, refuses a write naming another
     * unit, and refuses one with no unit at all. Every other create
     * method here works the same way, and the guarantee is the
     * database's rather than this method's.
     *
     * The code is what gets stored on each request, so it is upper-cased
     * and space-free -- SHOP_SIGN, not "Shop sign". The name is what
     * people read, and can be changed later without touching a single
     * existing request.
     */
    public static function createDesignHead(array $d): int
    {
        Validator::required($d, ['code', 'name']);

        $code = strtoupper(preg_replace(
            '/[^A-Z0-9]+/i', '_', trim((string)$d['code'])
        ) ?? '');

        $code = trim($code, '_');

        if ($code === '') {
            throw new InvalidArgumentException(
                'A design head needs a code made of letters or numbers.'
            );
        }

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO design_heads (code, name, sort_order) VALUES (?,?,?)'
        )->execute([
            $code,
            clean_text((string)$d['name']),
            isset($d['sort_order']) && $d['sort_order'] !== ''
                ? (int)$d['sort_order']
                : null,
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('DESIGN_HEAD_CREATE', 'design_head', $id, ['code' => $code]);

        return $id;
    }

    public static function createAssetType(array $d): int
    {
        Validator::required($d, ['code', 'name', 'asset_class']);

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO asset_types
             (code, name, asset_class, default_lifetime_months,
              requires_partner, requires_coordinates, attribute_schema)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([
            strtoupper(trim((string)$d['code'])),
            clean_text((string)$d['name']),
            Validator::inSet($d['asset_class'], ['SITE', 'DEALER', 'MOBILE'], 'Asset class'),
            !empty($d['default_lifetime_months']) ? (int)$d['default_lifetime_months'] : null,
            !empty($d['requires_partner'])     ? 1 : 0,
            !empty($d['requires_coordinates']) ? 1 : 0,
            json_encode($d['attribute_schema'] ?? new stdClass()),
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('ASSET_TYPE_CREATE', 'asset_type', $id, ['code' => $d['code']]);

        return $id;
    }

    /* ============================================================
       MASTER DATA WRITES

       Territories, staff and trade partners were previously only
       addable through phpMyAdmin, which meant the alias resolver had
       nothing to resolve against until somebody opened the database.
    ============================================================ */

    public static function createTerritory(array $d): int
    {
        Validator::required($d, ['name']);

        $pdo = Database::pdo();
        $code = ($d['code'] ?? '') !== ''
            ? strtoupper(trim((string)$d['code']))
            : self::territoryCode($pdo, $d);

        $pdo->prepare(
            'INSERT INTO territories (division_id, code, name) VALUES (?,?,?)'
        )->execute([
            Validator::optionalId($d['division_id'] ?? null),
            $code,
            clean_text((string)$d['name']),
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('TERRITORY_CREATE', 'territory', $id, ['name' => $d['name']]);

        return $id;
    }

    /** KHU-JES from the division code and the first letters of the name. */
    private static function territoryCode(PDO $pdo, array $d): string
    {
        $prefix = 'TER';

        if (!empty($d['division_id'])) {
            $stmt = $pdo->prepare('SELECT code FROM divisions WHERE id = ? AND sbu_id = ?');
            $stmt->execute([(int)$d['division_id'], Sbu::id()]);
            $prefix = (string)($stmt->fetchColumn() ?: 'TER');
        }

        $stub = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)$d['name']), 0, 3));
        $code = $prefix . '-' . ($stub ?: 'X');

        /* Two territories can share the first three letters, so make it
           unique rather than failing on the unique key. */
        $n = 1;
        $try = $code;

        while (true) {
            $stmt = $pdo->prepare('SELECT 1 FROM territories WHERE code = ? AND sbu_id = ?');
            $stmt->execute([$try, Sbu::id()]);

            if (!$stmt->fetchColumn()) {
                return $try;
            }

            $try = $code . ++$n;
        }
    }

    public static function createStaff(array $d): int
    {
        Validator::required($d, ['name']);

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO staff (code, name, email, designation, division_id)
             VALUES (?,?,?,?,?)'
        )->execute([
            ($d['code'] ?? '') ?: null,
            clean_text((string)$d['name']),
            ($d['email'] ?? '') ?: null,
            ($d['designation'] ?? '') ?: null,
            Validator::optionalId($d['division_id'] ?? null),
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('STAFF_CREATE', 'staff', $id, ['name' => $d['name']]);

        return $id;
    }

    /** Deactivate rather than delete: existing records still point here. */
    public static function retire(string $set, int $id): void
    {
        $table = self::retirableTable($set);

        /* A division still carrying records is retired, not hidden away
           silently — but the caller is told how much points at it, so
           nobody retires Rajshahi by accident. */
        if ($table === 'divisions') {
            $stmt = Database::pdo()->prepare(
                'SELECT (SELECT COUNT(*) FROM activities
                           WHERE division_id = ? AND sbu_id = ? AND deleted_at IS NULL)
                      + (SELECT COUNT(*) FROM assets
                           WHERE division_id = ? AND sbu_id = ? AND deleted_at IS NULL)'
            );
            $stmt->execute([$id, Sbu::id(), $id, Sbu::id()]);

            $inUse = (int)$stmt->fetchColumn();

            if ($inUse > 0) {
                Audit::log('DIVISION_RETIRE_IN_USE', 'division', $id, ['records' => $inUse]);
            }
        }

        Database::pdo()
            ->prepare("UPDATE $table SET status = 'INACTIVE' WHERE id = ? AND sbu_id = ?")
            ->execute([$id, Sbu::id()]);

        Audit::log('MASTER_RETIRE', $table, $id);
    }

    /**
     * What still points at this row, counted per referencing table.
     *
     * Read from information_schema rather than a hand-written list, so
     * a foreign key added next year is found without anybody
     * remembering to update this method. A hand-written list is exactly
     * the kind of thing that goes quietly out of date and then lets a
     * delete through that should have been refused.
     *
     * @return array<string,int>  table.column => rows
     */
    public static function usage(string $set, int $id): array
    {
        $table = self::retirableTable($set);
        $pdo   = Database::pdo();

        $refs = $pdo->prepare(
            'SELECT TABLE_NAME, COLUMN_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE REFERENCED_TABLE_SCHEMA = DATABASE()
               AND REFERENCED_TABLE_NAME = ?
               AND REFERENCED_COLUMN_NAME = \'id\''
        );
        $refs->execute([$table]);

        $out = [];

        foreach ($refs->fetchAll() as $ref) {
            $child  = $ref['TABLE_NAME'];
            $column = $ref['COLUMN_NAME'];

            /* Identifiers come from information_schema, not from the
               request, so they cannot be anything but real table and
               column names — but they still get backticked. */
            $sql = "SELECT COUNT(*) FROM `$child` WHERE `$column` = ? AND sbu_id = ?";

            /* A soft-deleted row is not a reason to keep a vendor
               nobody can use. */
            if (self::hasColumn($child, 'deleted_at')) {
                $sql .= ' AND deleted_at IS NULL';
            }

            $stmt = $pdo->prepare($sql);
            $stmt->execute([$id, Sbu::id()]);

            $count = (int)$stmt->fetchColumn();

            if ($count > 0) {
                $out[$child] = ($out[$child] ?? 0) + $count;
            }
        }

        return $out;
    }

    private static function hasColumn(string $table, string $column): bool
    {
        static $cache = [];

        $key = "$table.$column";

        if (!isset($cache[$key])) {
            $stmt = Database::pdo()->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $stmt->execute([$table, $column]);

            $cache[$key] = (bool)$stmt->fetchColumn();
        }

        return $cache[$key];
    }

    /**
     * Remove the row outright.
     *
     * Only when nothing points at it. A head with eighty-nine seminars
     * behind it is part of the record and must be retired instead —
     * deleting it would either fail on the foreign key or, worse,
     * orphan eighty-nine rows and quietly break every report that joins
     * them.
     *
     * A head somebody typed wrong two minutes ago has nothing behind it
     * and should simply go, rather than sitting in the retired list for
     * ever as a reminder of a typo.
     */
    public static function delete(string $set, int $id): void
    {
        $table = self::retirableTable($set);
        $usage = self::usage($set, $id);

        if ($usage) {
            $parts = [];

            foreach ($usage as $child => $count) {
                $parts[] = $count . ' ' . str_replace('_', ' ', $child);
            }

            throw new InvalidArgumentException(
                'This cannot be deleted because ' . implode(', ', $parts)
                . ' still point at it. Retire it instead — it will disappear from every '
                . 'dropdown and every new record, and the history stays readable.'
            );
        }

        $stmt = Database::pdo()->prepare("SELECT name FROM `$table` WHERE id = ?");
        $stmt->execute([$id]);

        $name = (string)($stmt->fetchColumn() ?: '');

        if ($name === '') {
            throw new InvalidArgumentException('That record no longer exists.');
        }

        Database::pdo()->prepare("DELETE FROM `$table` WHERE id = ?")->execute([$id]);

        Audit::log('MASTER_DELETE', $table, $id, ['name' => $name]);
    }

    public static function restore(string $set, int $id): void
    {
        $table = self::retirableTable($set);

        Database::pdo()
            ->prepare("UPDATE $table SET status = 'ACTIVE' WHERE id = ?")
            ->execute([$id]);

        Audit::log('MASTER_RESTORE', $table, $id);
    }

    /* ============================================================
       DIVISIONS

       Previously only changeable in SQL, which meant a new marketing
       region needed a developer. It is the one master that every fact
       table points at, so it also needs the most care: a division is
       retired, never deleted, because activities and assets reference it.
    ============================================================ */

    public static function allDivisions(): array
    {
        return self::scoped(
            'SELECT d.*,
                    (SELECT COUNT(*) FROM activities a
                      WHERE a.division_id = d.id AND a.sbu_id = d.sbu_id
                        AND a.deleted_at IS NULL) AS activity_count,
                    (SELECT COUNT(*) FROM assets s
                      WHERE s.division_id = d.id AND s.sbu_id = d.sbu_id
                        AND s.deleted_at IS NULL) AS asset_count,
                    (SELECT COUNT(*) FROM territories t
                      WHERE t.division_id = d.id AND t.sbu_id = d.sbu_id) AS territory_count
             FROM divisions d
             WHERE d.sbu_id = ?
             ORDER BY d.sort_order, d.name'
        );
    }

    public static function createDivision(array $d): int
    {
        Validator::required($d, ['code', 'name']);

        $code = strtoupper(trim((string)$d['code']));

        if (!preg_match('/^[A-Z0-9_]{2,20}$/', $code)) {
            throw new InvalidArgumentException(
                'A division code is 2 to 20 characters, letters, digits or underscore.'
            );
        }

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO divisions (code, name, sort_order, is_national, is_geographic)
             VALUES (?,?,?,?,?)'
        )->execute([
            $code,
            clean_text((string)$d['name']),
            (int)($d['sort_order'] ?? 50),
            !empty($d['is_national'])   ? 1 : 0,
            /* Head Office and National are buckets, not places; the map
               skips anything not geographic. */
            isset($d['is_geographic']) ? (int)(bool)$d['is_geographic'] : 1,
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('DIVISION_CREATE', 'division', $id, ['code' => $code]);

        return $id;
    }

    /* ============================================================
       RENAMING

       A master can be renamed without breaking anything, because every
       record points at its id, not its text. What renaming does NOT do
       is fix past spellings in imported files — those are handled by
       value_aliases, which is a different job.
    ============================================================ */

    private const EDITABLE = [
        'divisions'      => ['name', 'code', 'sort_order', 'is_geographic', 'is_national'],
        'territories'    => ['name', 'code', 'division_id'],
        'staff'          => ['name', 'code', 'email', 'designation', 'division_id'],
        'vendors'        => ['name', 'vendor_type', 'contact_name', 'phone'],
        'trade_partners' => ['name', 'code', 'partner_type', 'division_id',
                             'territory_id', 'contact_name', 'phone', 'address'],
        'activity_types' => ['name', 'category', 'budget_head', 'unit_label',
                             'sort_order', 'requires_region', 'lateness_mode',
                             'default_lead_days', 'status_set'],
        'asset_types'    => ['name', 'asset_class', 'ooh_group', 'audience', 'track_sqft',
                             'default_lifetime_months', 'requires_partner',
                             'requires_coordinates'],
        'design_heads'   => ['name', 'code', 'sort_order'],
    ];

    /** Whitelist, so a set name can never reach SQL as a table name. */
    private static function retirableTable(string $set): string
    {
        return match ($set) {
            'divisions'      => 'divisions',
            'territories'    => 'territories',
            'staff'          => 'staff',
            'vendors'        => 'vendors',
            'trade_partners' => 'trade_partners',
            'activity_types' => 'activity_types',
            'asset_types'    => 'asset_types',
            'design_heads'   => 'design_heads',
            default => throw new InvalidArgumentException("Unknown master set: $set"),
        };
    }

    public static function update(string $set, int $id, array $d): void
    {
        if (!isset(self::EDITABLE[$set])) {
            throw new InvalidArgumentException("That master cannot be edited here.");
        }

        /*
         * A field this set does not accept is refused, out loud.
         *
         * It used to be skipped in silence: the row was written without
         * it, the screen said saved, and the value went nowhere. On an
         * activity head that is how "some fields edit and some do not"
         * looked from the outside, with nothing anywhere to say which
         * was which. Better to name the field and list what this set
         * takes than to report a success that did not happen.
         */
        $unknown = array_diff(array_keys($d), self::EDITABLE[$set]);

        if ($unknown) {
            throw new InvalidArgumentException(
                (count($unknown) === 1 ? 'Field ' : 'Fields ')
                . '"' . implode('", "', $unknown) . '" cannot be edited on ' . $set . '. '
                . 'This list accepts: ' . implode(', ', self::EDITABLE[$set]) . '.'
            );
        }

        $columns = [];
        $params  = [];

        foreach (self::EDITABLE[$set] as $field) {
            if (!array_key_exists($field, $d)) {
                continue;
            }

            $value = $d[$field];

            $params[] = match (true) {
                str_ends_with($field, '_id')  => Validator::optionalId($value),
                in_array($field, ['sort_order', 'default_lead_days',
                                  'default_lifetime_months'], true)
                    => ($value === '' || $value === null) ? null : (int)$value,
                str_starts_with($field, 'is_') || str_starts_with($field, 'requires_')
                || $field === 'track_sqft'    => (int)(bool)$value,
                $field === 'code'             => strtoupper(trim((string)$value)),
                default                       => ($value === '' ? null : clean_text((string)$value)),
            };

            $columns[] = "`$field` = ?";
        }

        /* Every name in $d is editable by the check above, so an empty
           set means the caller sent no fields at all. Saying so beats
           returning quietly and letting the screen claim it saved. */
        if (!$columns) {
            throw new InvalidArgumentException('Nothing to update: no fields were sent.');
        }

        $params[] = $id;

        Database::pdo()
            ->prepare("UPDATE `$set` SET " . implode(', ', $columns) . ' WHERE id = ?')
            ->execute($params);

        /* A head's lateness rule is copied onto its rows when they are
           written. Changing the rule afterwards left every existing row
           judged the old way -- which is how shop signs set to "due
           date" kept being reported late against their planned date. */
        if ($set === 'activity_types'
            && (array_key_exists('lateness_mode', $d) || array_key_exists('default_lead_days', $d))) {
            CementSheetActivityService::resyncLateness($id);
        }

        Audit::log('MASTER_UPDATE', $set, $id, ['fields' => array_keys($d)]);
    }
}