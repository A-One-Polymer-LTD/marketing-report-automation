<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of MarketVisitService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Market\MarketVisitService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetMarketVisitService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to MarketVisitService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Market visits: what a person saw when they went to a market.
 *
 * One record per visit -- the area (division, territory, market, area / thana),
 * the day (date, time), and what was observed, with optional competitor notes
 * and a follow-up that can be ticked off. Every business unit has the same
 * page; each unit sees only its own visits, the Cement Sheet / Dura Roof
 * switch applies as on every other page, and a division login sees and writes
 * only its own division.
 *
 * The table is created on first use (CREATE TABLE IF NOT EXISTS), so the page
 * works as soon as the files are uploaded. The same statement is in the
 * delivery notes for a server whose database user may not create tables.
 */
final class CementSheetMarketVisitService
{
    public const TYPES = [
        'ROUTINE'    => 'Routine market visit',
        'DEALER'     => 'Dealer / retailer visit',
        'COMPETITOR' => 'Competitor check',
        'ISSUE'      => 'Complaint / issue',
        'NEW_MARKET' => 'New market survey',
        'ACTIVATION' => 'Activation / event check',
    ];

    public const CONDITIONS = [
        'STRONG'  => 'Strong',
        'AVERAGE' => 'Average',
        'WEAK'    => 'Weak',
    ];

    public const CREATE_SQL = "CREATE TABLE IF NOT EXISTS market_visits (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        sbu_id TINYINT UNSIGNED NOT NULL,
        line_id INT UNSIGNED NULL,
        visit_date DATE NOT NULL,
        time_from TIME NULL,
        time_to TIME NULL,
        division_id BIGINT UNSIGNED NULL,
        territory_id BIGINT UNSIGNED NULL,
        market_name VARCHAR(150) NOT NULL,
        area VARCHAR(150) NULL,
        visit_type VARCHAR(20) NULL,
        outlets_visited INT UNSIGNED NULL,
        visited_with VARCHAR(200) NULL,
        market_condition VARCHAR(10) NULL,
        observation TEXT NOT NULL,
        competitor_notes TEXT NULL,
        action_needed TEXT NULL,
        follow_up_done TINYINT(1) NOT NULL DEFAULT 0,
        created_by BIGINT UNSIGNED NULL,
        updated_by BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        deleted_at DATETIME NULL,
        KEY mv_unit_date (sbu_id, visit_date),
        KEY mv_unit_division (sbu_id, division_id),
        KEY mv_creator (created_by)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    private const SELECT = "
        SELECT v.id, v.line_id, v.visit_date, v.time_from, v.time_to, v.division_id, v.territory_id,
               v.market_name, v.area, v.visit_type, v.outlets_visited, v.visited_with, v.market_condition,
               v.observation, v.competitor_notes, v.action_needed, v.follow_up_done,
               v.created_by, v.created_at, v.updated_at,
               d.name AS division_name, t.name AS territory_name, u.full_name AS visitor
          FROM market_visits v
          LEFT JOIN divisions d   ON d.id = v.division_id
          LEFT JOIN territories t ON t.id = v.territory_id
          LEFT JOIN users u       ON u.id = v.created_by";

    private static bool $ready = false;

    /** Make the table if it is not there yet. Once per request. */
    public static function ensureTable(): void
    {
        if (self::$ready) {
            return;
        }
        Database::pdo()->exec(self::CREATE_SQL);
        self::$ready = true;
    }

    /* ============================================================
       READING
    ============================================================ */

    /**
     * WHERE for the list, the figures and Excel (alias v).
     *
     * q, division_id, territory_id, visitor (user id), visit_type, condition,
     * follow (open | done | none), from, to, mine (1 = only my visits)
     */
    public static function filters(array $f): array
    {
        $where  = ['v.deleted_at IS NULL', 'v.sbu_id = ?', CementSheetProductLine::sql('v')];
        $params = [Sbu::id()];

        $scope = Auth::divisionScope();
        if ($scope !== null) {
            $where[]  = 'v.division_id = ?';
            $params[] = $scope;
        } elseif (!empty($f['division_id'])) {
            $where[]  = 'v.division_id = ?';
            $params[] = (int)$f['division_id'];
        }

        foreach (['territory_id' => 'v.territory_id', 'visitor' => 'v.created_by'] as $key => $col) {
            if (!empty($f[$key]) && is_scalar($f[$key])) {
                $where[]  = "$col = ?";
                $params[] = (int)$f[$key];
            }
        }
        if (!empty($f['mine'])) {
            $where[]  = 'v.created_by = ?';
            $params[] = (int)(Auth::user()['id'] ?? 0);
        }

        $type = self::pick($f, 'visit_type');
        if ($type !== '' && isset(self::TYPES[$type])) {
            $where[]  = 'v.visit_type = ?';
            $params[] = $type;
        }
        $cond = self::pick($f, 'condition');
        if ($cond !== '' && isset(self::CONDITIONS[$cond])) {
            $where[]  = 'v.market_condition = ?';
            $params[] = $cond;
        }

        switch (strtolower(self::pick($f, 'follow'))) {
            case 'open': $where[] = "COALESCE(v.action_needed, '') <> '' AND v.follow_up_done = 0"; break;
            case 'done': $where[] = "COALESCE(v.action_needed, '') <> '' AND v.follow_up_done = 1"; break;
            case 'none': $where[] = "COALESCE(v.action_needed, '') = ''"; break;
        }

        if (!empty($f['from'])) {
            $where[]  = 'v.visit_date >= ?';
            $params[] = Validator::date($f['from'], 'From date');
        }
        if (!empty($f['to'])) {
            $where[]  = 'v.visit_date <= ?';
            $params[] = Validator::date($f['to'], 'To date');
        }

        $q = trim(clean_text(self::pick($f, 'q')));
        if ($q !== '') {
            foreach (array_slice(preg_split('/\s+/u', $q) ?: [], 0, 8) as $word) {
                if ($word === '') continue;
                $like    = '%' . $word . '%';
                $where[] = '(v.market_name LIKE ? OR v.area LIKE ? OR v.observation LIKE ? OR v.competitor_notes LIKE ?
                             OR v.action_needed LIKE ? OR v.visited_with LIKE ?
                             OR v.division_id IN (SELECT id FROM divisions WHERE name LIKE ?)
                             OR v.territory_id IN (SELECT id FROM territories WHERE name LIKE ?)
                             OR v.created_by IN (SELECT id FROM users WHERE full_name LIKE ?))';
                array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like);
            }
        }

        return [implode(' AND ', $where), $params];
    }

    public static function search(array $f): array
    {
        self::ensureTable();
        [$where, $params] = self::filters($f);
        $pdo     = Database::pdo();
        $perPage = max(1, min(200, (int)($f['per_page'] ?? 30)));
        $page    = max(1, (int)($f['page'] ?? 1));

        $count = $pdo->prepare("SELECT COUNT(*) FROM market_visits v WHERE $where");
        $count->execute($params);
        $total = (int)$count->fetchColumn();

        $stmt = $pdo->prepare(self::SELECT . " WHERE $where
             ORDER BY v.visit_date DESC, COALESCE(v.time_from, '23:59') DESC, v.id DESC
             LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
        $stmt->execute($params);

        $me    = (int)(Auth::user()['id'] ?? 0);
        $admin = self::isAdmin();
        $items = array_map(static function (array $r) use ($me, $admin): array {
            $r['can_edit']   = $admin || (int)$r['created_by'] === $me;
            $r['type_label'] = self::TYPES[$r['visit_type'] ?? ''] ?? '';
            $r['condition_label'] = self::CONDITIONS[$r['market_condition'] ?? ''] ?? '';
            return $r;
        }, $stmt->fetchAll());

        return ['items' => $items, 'total' => $total, 'page' => $page,
                'pages' => max(1, (int)ceil($total / $perPage)), 'per_page' => $perPage];
    }

    /** The cards and the panels, over every visit that matches. */
    public static function totals(array $f): array
    {
        self::ensureTable();
        [$where, $params] = self::filters($f);
        $pdo = Database::pdo();

        $s = $pdo->prepare("SELECT COUNT(*) AS visits,
                    COUNT(DISTINCT LOWER(TRIM(v.market_name))) AS markets,
                    COUNT(DISTINCT v.territory_id) AS territories,
                    COUNT(DISTINCT v.created_by) AS visitors,
                    COALESCE(SUM(v.outlets_visited), 0) AS outlets,
                    SUM(COALESCE(v.action_needed, '') <> '' AND v.follow_up_done = 0) AS open_follow,
                    SUM(COALESCE(v.action_needed, '') <> '' AND v.follow_up_done = 1) AS done_follow,
                    SUM(v.market_condition = 'WEAK') AS weak,
                    SUM(v.market_condition = 'STRONG') AS strong,
                    MIN(v.visit_date) AS first_day, MAX(v.visit_date) AS last_day
               FROM market_visits v WHERE $where");
        $s->execute($params);
        $sum = $s->fetch() ?: [];
        foreach ($sum as $k => $v) {
            if (!in_array($k, ['first_day', 'last_day'], true)) $sum[$k] = (int)$v;
        }

        $by = static function (string $key, string $label, string $join = '', int $limit = 12) use ($pdo, $where, $params): array {
            $st = $pdo->prepare("SELECT $key AS k, $label AS label, COUNT(*) AS n,
                        SUM(COALESCE(v.action_needed, '') <> '' AND v.follow_up_done = 0) AS open_follow
                   FROM market_visits v $join WHERE $where
                  GROUP BY k, label ORDER BY n DESC, label LIMIT $limit");
            $st->execute($params);
            return array_map(static fn(array $r): array => ['key' => $r['k'], 'label' => (string)($r['label'] ?? ''),
                'n' => (int)$r['n'], 'open' => (int)$r['open_follow']], $st->fetchAll());
        };

        $types = [];
        foreach ($by('v.visit_type', 'v.visit_type') as $r) {
            $r['label'] = self::TYPES[$r['key'] ?? ''] ?? 'Type not given';
            $types[] = $r;
        }
        $conds = [];
        foreach ($by('v.market_condition', 'v.market_condition') as $r) {
            $r['label'] = self::CONDITIONS[$r['key'] ?? ''] ?? 'Not rated';
            $conds[] = $r;
        }

        $months = $pdo->prepare("SELECT DATE_FORMAT(v.visit_date, '%Y-%m') AS m, COUNT(*) AS n
               FROM market_visits v WHERE $where GROUP BY m ORDER BY m DESC LIMIT 12");
        $months->execute($params);

        return [
            'summary'  => $sum,
            'division' => $by('v.division_id', "COALESCE(d.name, 'No division')", 'LEFT JOIN divisions d ON d.id = v.division_id'),
            'territory'=> $by('v.territory_id', "COALESCE(t.name, 'No territory')", 'LEFT JOIN territories t ON t.id = v.territory_id'),
            'visitor'  => $by('v.created_by', "COALESCE(u.full_name, 'Unknown')", 'LEFT JOIN users u ON u.id = v.created_by'),
            'type'     => $types,
            'condition'=> $conds,
            'month'    => array_reverse(array_map(static fn(array $r): array => ['key' => $r['m'], 'label' => $r['m'], 'n' => (int)$r['n']], $months->fetchAll())),
        ];
    }

    /** Every matching visit, for Excel. */
    public static function all(array $f, int $cap = 20000): array
    {
        self::ensureTable();
        [$where, $params] = self::filters($f);
        $stmt = Database::pdo()->prepare(self::SELECT . " WHERE $where ORDER BY v.visit_date DESC, v.id DESC LIMIT $cap");
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** The lists the filter bar and the form need. */
    public static function meta(): array
    {
        self::ensureTable();
        $pdo    = Database::pdo();
        $scope  = Auth::divisionScope();

        $divisions = CementSheetMasterService::divisions();
        $territories = CementSheetMasterService::territories();
        if ($scope !== null) {
            $divisions   = array_values(array_filter($divisions, static fn($d) => (int)$d['id'] === $scope));
            $territories = array_values(array_filter($territories, static fn($t) => (int)$t['division_id'] === $scope));
        }

        $v = $pdo->prepare("SELECT DISTINCT u.id, u.full_name FROM market_visits m JOIN users u ON u.id = m.created_by
                             WHERE m.sbu_id = ? AND m.deleted_at IS NULL ORDER BY u.full_name");
        $v->execute([Sbu::id()]);

        $mk = $pdo->prepare("SELECT market_name, MAX(area) AS area, MAX(division_id) AS division_id, MAX(territory_id) AS territory_id,
                                    COUNT(*) AS n
                               FROM market_visits WHERE sbu_id = ? AND deleted_at IS NULL
                              GROUP BY market_name ORDER BY n DESC, market_name LIMIT 300");
        $mk->execute([Sbu::id()]);

        return [
            'divisions'   => array_map(static fn($d) => ['id' => (int)$d['id'], 'name' => $d['name']], $divisions),
            'territories' => array_map(static fn($t) => ['id' => (int)$t['id'], 'name' => $t['name'],
                                                          'division_id' => $t['division_id'] !== null ? (int)$t['division_id'] : null], $territories),
            'visitors'    => array_map(static fn($u) => ['id' => (int)$u['id'], 'name' => $u['full_name']], $v->fetchAll()),
            'markets'     => $mk->fetchAll(),
            'types'       => self::TYPES,
            'conditions'  => self::CONDITIONS,
            'scope'       => $scope,
            'me'          => (int)(Auth::user()['id'] ?? 0),
            'can_write'   => Access::can('market_visit', Access::EDIT),
            'unit'        => Sbu::name(),
        ];
    }

    /* ============================================================
       WRITING
    ============================================================ */

    public static function save(array $d): array
    {
        self::ensureTable();
        $pdo = Database::pdo();
        $id  = !empty($d['id']) ? (int)$d['id'] : null;

        if ($id !== null) {
            self::own($id);
        }

        $text = static function (mixed $v, int $max): ?string {
            $v = is_scalar($v) ? trim(clean_text((string)$v)) : '';
            return $v === '' ? null : mb_substr($v, 0, $max);
        };
        $time = static function (mixed $v, string $name): ?string {
            $v = is_scalar($v) ? trim((string)$v) : '';
            if ($v === '') return null;
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $v)) {
                throw new InvalidArgumentException("$name must be a time such as 10:30.");
            }
            return substr($v, 0, 5);
        };

        $date = Validator::date($d['visit_date'] ?? '', 'Visit date');
        if ($date > date('Y-m-d', strtotime('+60 days'))) {
            throw new InvalidArgumentException('The visit date is more than two months ahead. Check the date.');
        }

        $market = $text($d['market_name'] ?? '', 150);
        if ($market === null) {
            throw new InvalidArgumentException('Write the market or bazaar you visited.');
        }
        $observation = is_scalar($d['observation'] ?? null) ? trim((string)$d['observation']) : '';
        if (mb_strlen($observation) < 5) {
            throw new InvalidArgumentException('Write what you observed in the market (a few words at least).');
        }
        $observation = mb_substr($observation, 0, 8000);

        $scope    = Auth::divisionScope();
        $division = $scope ?? (!empty($d['division_id']) ? (int)$d['division_id'] : null);
        if ($division !== null) {
            $ok = $pdo->prepare('SELECT 1 FROM divisions WHERE id = ? AND sbu_id = ?');
            $ok->execute([$division, Sbu::id()]);
            if (!$ok->fetchColumn()) throw new InvalidArgumentException('Unknown division.');
        }
        $territory = !empty($d['territory_id']) ? (int)$d['territory_id'] : null;
        if ($territory !== null) {
            $ok = $pdo->prepare('SELECT division_id FROM territories WHERE id = ? AND sbu_id = ?');
            $ok->execute([$territory, Sbu::id()]);
            $row = $ok->fetch();
            if (!$row) throw new InvalidArgumentException('Unknown territory.');
            if ($division === null && $row['division_id'] !== null) $division = (int)$row['division_id'];
            if ($scope !== null && (int)$row['division_id'] !== $scope) throw new InvalidArgumentException('That territory is outside your division.');
        }

        $type = is_scalar($d['visit_type'] ?? null) ? strtoupper(trim((string)$d['visit_type'])) : '';
        $type = isset(self::TYPES[$type]) ? $type : null;
        $cond = is_scalar($d['market_condition'] ?? null) ? strtoupper(trim((string)$d['market_condition'])) : '';
        $cond = isset(self::CONDITIONS[$cond]) ? $cond : null;

        $outlets = $d['outlets_visited'] ?? '';
        $outlets = is_scalar($outlets) && trim((string)$outlets) !== '' ? max(0, min(100000, (int)$outlets)) : null;

        $from = $time($d['time_from'] ?? '', 'Start time');
        $to   = $time($d['time_to'] ?? '', 'End time');
        if ($from !== null && $to !== null && $to < $from) {
            throw new InvalidArgumentException('The end time is before the start time.');
        }

        $line = CementSheetProductLine::enabled()
            ? CementSheetProductLine::forWrite(($d['line_id'] ?? '') !== '' ? $d['line_id'] : CementSheetProductLine::current(), 'market visit')
            : null;

        $fields = [
            'line_id' => $line, 'visit_date' => $date, 'time_from' => $from, 'time_to' => $to,
            'division_id' => $division, 'territory_id' => $territory,
            'market_name' => $market, 'area' => $text($d['area'] ?? '', 150),
            'visit_type' => $type, 'outlets_visited' => $outlets,
            'visited_with' => $text($d['visited_with'] ?? '', 200),
            'market_condition' => $cond, 'observation' => $observation,
            'competitor_notes' => $text($d['competitor_notes'] ?? '', 8000),
            'action_needed' => $text($d['action_needed'] ?? '', 8000),
            'follow_up_done' => !empty($d['follow_up_done']) ? 1 : 0,
        ];
        $me = (int)(Auth::user()['id'] ?? 0) ?: null;

        if ($id === null) {
            $cols = array_keys($fields);
            $pdo->prepare('INSERT INTO market_visits (sbu_id, ' . implode(', ', $cols) . ', created_by, updated_by)
                           VALUES (?, ' . implode(', ', array_fill(0, count($cols), '?')) . ', ?, ?)')
                ->execute(array_merge([Sbu::id()], array_values($fields), [$me, $me]));
            $id = (int)$pdo->lastInsertId();
        } else {
            $set = implode(', ', array_map(static fn($c) => "$c = ?", array_keys($fields)));
            $pdo->prepare("UPDATE market_visits SET $set, updated_by = ? WHERE id = ? AND sbu_id = ?")
                ->execute(array_merge(array_values($fields), [$me, $id, Sbu::id()]));
        }

        return ['id' => $id];
    }

    public static function delete(int $id): void
    {
        self::ensureTable();
        self::own($id);
        Database::pdo()->prepare('UPDATE market_visits SET deleted_at = NOW(), updated_by = ? WHERE id = ? AND sbu_id = ?')
            ->execute([(int)(Auth::user()['id'] ?? 0) ?: null, $id, Sbu::id()]);
    }

    public static function follow(int $id, bool $done): void
    {
        self::ensureTable();
        self::own($id);
        Database::pdo()->prepare('UPDATE market_visits SET follow_up_done = ?, updated_by = ? WHERE id = ? AND sbu_id = ?')
            ->execute([$done ? 1 : 0, (int)(Auth::user()['id'] ?? 0) ?: null, $id, Sbu::id()]);
    }

    /* ============================================================
       HELPERS
    ============================================================ */

    /** Admins and super admins may change anyone's visit; everybody else their own. */
    public static function isAdmin(): bool
    {
        return Access::isSuper() || Access::can('admin_data', Access::EDIT);
    }

    private static function own(int $id): void
    {
        $st = Database::pdo()->prepare('SELECT created_by, division_id FROM market_visits WHERE id = ? AND sbu_id = ? AND deleted_at IS NULL');
        $st->execute([$id, Sbu::id()]);
        $row = $st->fetch();
        if (!$row) {
            throw new InvalidArgumentException('That visit is not on the register any more.');
        }
        $scope = Auth::divisionScope();
        if ($scope !== null && (int)$row['division_id'] !== $scope) {
            throw new InvalidArgumentException('That visit is outside your division.');
        }
        if (!self::isAdmin() && (int)$row['created_by'] !== (int)(Auth::user()['id'] ?? 0)) {
            throw new InvalidArgumentException('Only the person who wrote this visit (or an admin) can change it.');
        }
    }

    private static function pick(array $f, string $key): string
    {
        return isset($f[$key]) && is_scalar($f[$key]) ? trim((string)$f[$key]) : '';
    }
}
