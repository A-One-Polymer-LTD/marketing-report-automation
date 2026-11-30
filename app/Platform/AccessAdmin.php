<?php
declare(strict_types=1);

/**
 * The Roles & access page: making roles, giving people roles, extras,
 * blocking, and letting new registrations in with a role.
 *
 * Who may use it: a unit's super admin, for that unit; Head Office, for
 * any operating unit (that is how a unit gets its first super admin).
 * Access::canManage() decides; every write here asks it again.
 *
 * Two rules keep a unit from locking itself out:
 *   - nobody changes their own role, extras or block (Head Office or
 *     another super admin can);
 *   - the Super admin role cannot be edited or deleted -- it is always
 *     "everything".
 */
final class AccessAdmin
{
    /** The unit this request manages: Head Office names it, a super admin always gets their own. */
    public static function unit(mixed $asked): int
    {
        if (Access::isHeadOffice()) {
            $sbu = (int)$asked;
            if (!$sbu) {
                $first = Sbu::operating()[0] ?? null;
                $sbu = $first ? (int)$first['id'] : 0;
            }
        } else {
            $sbu = Sbu::id();
        }
        if (!Access::canManage($sbu)) {
            throw new RuntimeException(Access::installed()
                ? 'Only this unit\'s super admin, or Head Office, manages roles.'
                : 'Run database/022_access_roles.sql first -- the roles tables are not there yet.');
        }
        return $sbu;
    }

    /* ============================================================
       READ
    ============================================================ */

    public static function board(int $sbu): array
    {
        $pdo = Database::pdo();
        $me = (int)(Auth::user()['id'] ?? 0);

        $roles = self::roles($sbu);
        $byId = array_column($roles, null, 'id');

        $st = $pdo->prepare(
            "SELECT u.*, r.role_code, r.role_name, d.name AS division_name
               FROM users u JOIN roles r ON r.id = u.role_id
               LEFT JOIN divisions d ON d.id = u.division_id AND d.sbu_id = u.sbu_id
              WHERE u.sbu_id = ? AND u.approval_status = 'APPROVED'
              ORDER BY u.status = 'ACTIVE' DESC, u.is_super_admin DESC, u.full_name");
        $st->execute([$sbu]);
        $rows = $st->fetchAll();

        $extrasAll = [];
        if ($rows) {
            $ids = array_map(static fn($u) => (int)$u['id'], $rows);
            $q = $pdo->query('SELECT user_id, section, level FROM access_user_perms WHERE user_id IN (' . implode(',', $ids) . ')');
            foreach ($q->fetchAll() as $x) $extrasAll[(int)$x['user_id']][$x['section']] = (int)$x['level'];
        }

        $people = [];
        $counts = [];
        foreach ($rows as $u) {
            $kind = Access::kind($u);
            $uid = (int)$u['id'];
            $p = [
                'id' => $uid, 'staff_id' => $u['staff_id'], 'name' => $u['full_name'], 'kind' => $kind,
                'account' => $u['role_name'], 'active' => $u['status'] === 'ACTIVE',
                'division_id' => $u['division_id'] ? (int)$u['division_id'] : null, 'division' => $u['division_name'],
                'me' => $uid === $me, 'last_login' => $u['last_login_at'],
            ];
            if ($kind === 'STAFF') {
                $role = Access::roleOf($u);
                $rid = $role['id'] ? (int)$role['id'] : null;
                if (!empty($u['is_super_admin'])) {
                    $sup = array_values(array_filter($roles, static fn($r) => $r['code'] === 'SUPER_ADMIN'))[0] ?? null;
                    $rid = $sup['id'] ?? $rid;
                }
                $extras = array_intersect_key($extrasAll[$uid] ?? [], Access::SECTIONS);
                $p += [
                    'role_id' => $rid,
                    'super' => !empty($u['is_super_admin']),
                    'extras' => (object)$extras,
                    'levels' => Access::levelsFor($u, $rid && isset($byId[$rid]) && $byId[$rid]['code'] !== 'SUPER_ADMIN'
                        ? ['code' => $byId[$rid]['code'], 'perms' => $byId[$rid]['saved']] : null, $extras),
                ];
                if ($rid && $p['active']) $counts[$rid] = ($counts[$rid] ?? 0) + 1;
            } else {
                $p += ['role_id' => null, 'super' => false, 'extras' => (object)[], 'levels' => Access::levelsFor($u),
                       'fixed' => match ($kind) {
                           'DESIGNER' => 'Designer account: only their own design portal.',
                           'MARKET_INTEL' => 'Market intelligence account: reads everything, edits market share.',
                           default => 'Head Office account.',
                       }];
            }
            $people[] = $p;
        }

        foreach ($roles as &$r) {
            $r['people'] = $counts[$r['id']] ?? 0;
            unset($r['saved']);
        }
        unset($r);

        $pending = $pdo->prepare(
            "SELECT u.id, u.staff_id, u.full_name, u.created_at, r.role_code, r.role_name, d.name AS division_name
               FROM users u JOIN roles r ON r.id = u.role_id
               LEFT JOIN divisions d ON d.id = u.division_id AND d.sbu_id = u.sbu_id
              WHERE u.sbu_id = ? AND u.approval_status = 'PENDING'
              ORDER BY u.created_at");
        $pending->execute([$sbu]);
        $roleIdByCode = array_column($roles, 'id', 'code');

        $divs = $pdo->prepare("SELECT id, name FROM divisions WHERE sbu_id = ? AND status = 'ACTIVE' ORDER BY sort_order, name");
        $divs->execute([$sbu]);

        $unit = Sbu::find($sbu);

        return [
            'unit' => ['id' => $sbu, 'name' => $unit['name'] ?? '', 'short' => $unit['short_name'] ?? '', 'accent' => $unit['accent'] ?? ''],
            'units' => Access::isHeadOffice()
                ? array_map(static fn($u) => ['id' => (int)$u['id'], 'name' => $u['name']], Sbu::operating()) : [],
            'sections' => array_map(static fn($k, $s) => ['key' => $k, 'label' => $s[0], 'group' => $s[1], 'max' => $s[2], 'hint' => $s[3]],
                array_keys(Access::SECTIONS), Access::SECTIONS),
            'levels' => Access::LEVELS,
            'roles' => $roles,
            'people' => $people,
            'pending' => array_map(static function ($p) use ($roleIdByCode) {
                $fixed = in_array($p['role_code'], ['DESIGNER', 'MARKET_INTEL', 'HO'], true);
                return ['id' => (int)$p['id'], 'staff_id' => $p['staff_id'], 'name' => $p['full_name'], 'asked' => $p['role_name'],
                        'division' => $p['division_name'], 'at' => $p['created_at'], 'fixed' => $fixed,
                        'role_id' => $fixed ? null : ($roleIdByCode[in_array($p['role_code'], ['ADMIN', 'DIVISION'], true) ? 'ADMIN' : 'VIEWER'] ?? null)];
            }, $pending->fetchAll()),
            'divisions' => array_map(static fn($d) => ['id' => (int)$d['id'], 'name' => $d['name']], $divs->fetchAll()),
            'head_office' => Access::isHeadOffice(),
        ];
    }

    /** A unit's roles with their full levels. */
    public static function roles(int $sbu): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM access_roles WHERE sbu_id = ? ORDER BY sort_order, name');
        $st->execute([$sbu]);
        $roles = $st->fetchAll();
        $perms = [];
        if ($roles) {
            $q = $pdo->query('SELECT role_id, section, level FROM access_role_perms WHERE role_id IN ('
                . implode(',', array_map(static fn($r) => (int)$r['id'], $roles)) . ')');
            foreach ($q->fetchAll() as $x) $perms[(int)$x['role_id']][$x['section']] = (int)$x['level'];
        }
        return array_map(static fn($r) => [
            'id' => (int)$r['id'], 'code' => $r['code'], 'name' => $r['name'], 'description' => $r['description'],
            'system' => (bool)$r['is_system'], 'locked' => $r['code'] === 'SUPER_ADMIN',
            'levels' => Access::roleLevels($r['code'], $perms[(int)$r['id']] ?? []),
            'saved' => $perms[(int)$r['id']] ?? [],
        ], $roles);
    }

    private static function role(int $sbu, int $id): array
    {
        $st = Database::pdo()->prepare('SELECT * FROM access_roles WHERE id = ? AND sbu_id = ?');
        $st->execute([$id, $sbu]);
        $r = $st->fetch();
        if (!$r) throw new RuntimeException('That role was not found in this unit.');
        return $r;
    }

    /* ============================================================
       ROLES
    ============================================================ */

    public static function saveRole(int $sbu, array $b): array
    {
        $pdo = Database::pdo();
        $id = (int)($b['id'] ?? 0);
        $name = trim(preg_replace('/\s+/', ' ', (string)($b['name'] ?? '')));
        $desc = trim((string)($b['description'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) throw new InvalidArgumentException('Give the role a name of up to 80 letters.');
        if (mb_strlen($desc) > 300) throw new InvalidArgumentException('Keep the description under 300 letters.');

        $levels = [];
        foreach (Access::SECTIONS as $k => $s) {
            $levels[$k] = max(0, min($s[2], (int)(((array)($b['levels'] ?? []))[$k] ?? 0)));
        }

        $dup = $pdo->prepare('SELECT id FROM access_roles WHERE sbu_id = ? AND name = ? AND id <> ?');
        $dup->execute([$sbu, $name, $id]);
        if ($dup->fetchColumn()) throw new InvalidArgumentException("There is already a role called \"$name\".");

        $me = (int)(Auth::user()['id'] ?? 0);
        $id = (int)Database::tx(function () use ($pdo, $sbu, $id, $name, $desc, $levels, $me) {
            if ($id) {
                $r = self::role($sbu, $id);
                if ($r['code'] === 'SUPER_ADMIN') throw new RuntimeException('The Super admin role is always everything; it cannot be changed.');
                $pdo->prepare('UPDATE access_roles SET name = ?, description = ?, updated_by = ? WHERE id = ?')
                    ->execute([$name, $desc ?: null, $me, $id]);
            } else {
                $pdo->prepare('INSERT INTO access_roles (sbu_id, name, description, is_system, sort_order, created_by, updated_by) VALUES (?,?,?,0,50,?,?)')
                    ->execute([$sbu, $name, $desc ?: null, $me, $me]);
                $id = (int)$pdo->lastInsertId();
            }
            $pdo->prepare('DELETE FROM access_role_perms WHERE role_id = ?')->execute([$id]);
            $ins = $pdo->prepare('INSERT INTO access_role_perms (role_id, section, level) VALUES (?,?,?)');
            foreach ($levels as $k => $lvl) $ins->execute([$id, $k, $lvl]);
            return $id;
        });

        self::syncAccounts($sbu, $id);
        Audit::log('ACCESS_ROLE_SAVED', 'access_role', $id, ['sbu' => $sbu, 'name' => $name, 'levels' => $levels]);
        Access::flush();
        return ['id' => $id];
    }

    public static function copyRole(int $sbu, int $id): array
    {
        $src = array_values(array_filter(self::roles($sbu), static fn($r) => $r['id'] === $id))[0] ?? null;
        if (!$src) throw new RuntimeException('That role was not found in this unit.');
        $pdo = Database::pdo();
        $name = 'Copy of ' . $src['name'];
        for ($n = 2; ; $n++) {
            $st = $pdo->prepare('SELECT 1 FROM access_roles WHERE sbu_id = ? AND name = ?');
            $st->execute([$sbu, mb_substr($name, 0, 80)]);
            if (!$st->fetchColumn()) break;
            $name = 'Copy of ' . $src['name'] . " ($n)";
        }
        return self::saveRole($sbu, ['name' => mb_substr($name, 0, 80), 'description' => $src['description'], 'levels' => $src['levels']]);
    }

    /** Delete a role. People on it move to $moveTo (or Viewer). Built-in roles stay. */
    public static function deleteRole(int $sbu, int $id, int $moveTo = 0): void
    {
        $r = self::role($sbu, $id);
        if ($r['is_system']) throw new RuntimeException('Built-in roles cannot be deleted. Edit them instead.');
        $pdo = Database::pdo();
        if (!$moveTo) {
            $st = $pdo->prepare("SELECT id FROM access_roles WHERE sbu_id = ? AND code = 'VIEWER'");
            $st->execute([$sbu]);
            $moveTo = (int)$st->fetchColumn();
        }
        $to = self::role($sbu, $moveTo);
        if ((int)$to['id'] === $id) throw new InvalidArgumentException('Pick a different role to move its people to.');
        if ($to['code'] === 'SUPER_ADMIN') throw new InvalidArgumentException('People cannot be moved into Super admin in bulk.');

        Database::tx(function () use ($pdo, $id, $moveTo) {
            $pdo->prepare('UPDATE users SET access_role_id = ? WHERE access_role_id = ?')->execute([$moveTo, $id]);
            $pdo->prepare('DELETE FROM access_roles WHERE id = ?')->execute([$id]);
        });
        self::syncAccounts($sbu, $moveTo);
        Audit::log('ACCESS_ROLE_DELETED', 'access_role', $id, ['sbu' => $sbu, 'name' => $r['name'], 'moved_to' => $to['name']]);
        Access::flush();
    }

    /* ============================================================
       PEOPLE
    ============================================================ */

    /**
     * One person's access: role, division, extras, and whether they may
     * sign in at all.
     *
     * $b: role_id, division_id (null = whole unit), extras {section: level|null},
     *     active (bool)
     */
    public static function savePerson(int $sbu, int $userId, array $b): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            "SELECT u.*, r.role_code FROM users u JOIN roles r ON r.id = u.role_id
              WHERE u.id = ? AND u.sbu_id = ? AND u.approval_status = 'APPROVED'");
        $st->execute([$userId, $sbu]);
        $u = $st->fetch();
        if (!$u) throw new RuntimeException('That person is not in this unit.');
        if (Access::kind($u) !== 'STAFF') throw new RuntimeException('Designer, market intelligence and Head Office accounts have fixed access.');
        if ((int)$u['id'] === (int)(Auth::user()['id'] ?? 0) && !Access::isHeadOffice()) {
            throw new RuntimeException('You cannot change your own access. Another super admin of this unit, or Head Office, can.');
        }

        $role = self::role($sbu, (int)($b['role_id'] ?? 0));
        $super = $role['code'] === 'SUPER_ADMIN';

        $div = $b['division_id'] ?? null;
        $div = ($div === null || $div === '' || (int)$div === 0) ? null : (int)$div;
        if ($div !== null) {
            $d = $pdo->prepare("SELECT 1 FROM divisions WHERE id = ? AND sbu_id = ?");
            $d->execute([$div, $sbu]);
            if (!$d->fetchColumn()) throw new InvalidArgumentException('That division is not in this unit.');
        }
        $active = !array_key_exists('active', $b) || !empty($b['active']);

        $roleLevels = $super ? Access::all() : Access::roleLevels($role['code'], Access::savedPerms((int)$role['id']));
        $extras = [];
        foreach ((array)($b['extras'] ?? []) as $k => $lvl) {
            if (!isset(Access::SECTIONS[$k]) || $lvl === null || $lvl === '') continue;
            $lvl = max(0, min(Access::SECTIONS[$k][2], (int)$lvl));
            if ($lvl !== $roleLevels[$k]) $extras[$k] = $lvl;   /* same as the role = not an extra */
        }
        if ($super) $extras = [];

        $me = (int)(Auth::user()['id'] ?? 0);
        Database::tx(function () use ($pdo, $userId, $role, $super, $div, $active, $extras, $me, $u) {
            $pdo->prepare('UPDATE users SET access_role_id = ?, is_super_admin = ?, division_id = ?, status = ?,
                                  session_version = session_version + ? WHERE id = ?')
                ->execute([(int)$role['id'], $super ? 1 : 0, $div, $active ? 'ACTIVE' : 'INACTIVE',
                           ($active ? 0 : 1), $userId]);
            $pdo->prepare('DELETE FROM access_user_perms WHERE user_id = ?')->execute([$userId]);
            $ins = $pdo->prepare('INSERT INTO access_user_perms (user_id, section, level, updated_by) VALUES (?,?,?,?)');
            foreach ($extras as $k => $lvl) $ins->execute([$userId, $k, $lvl, $me]);
        });
        self::syncAccount($userId);

        if (!$active) {
            /* Blocked: they are out at their next click (session_version
               above); close the records of their sign-ins to match. */
            try { SessionLog::endAll($userId, 'BLOCKED'); } catch (Throwable $e) { }
        }

        Audit::log('ACCESS_PERSON_SAVED', 'user', $userId, [
            'sbu' => $sbu, 'role' => $role['name'], 'division_id' => $div, 'active' => $active, 'extras' => $extras,
            'was' => ['role_id' => $u['access_role_id'], 'super' => (bool)$u['is_super_admin'], 'status' => $u['status']],
        ]);
        Access::flush();
        return ['ok' => true];
    }

    /* ============================================================
       WHO IS SIGNED IN
    ============================================================ */

    /** The units whose people this request may see and sign out. */
    private static function sessionUnits(int $sbu): array
    {
        /* Head Office also sees its own accounts, whichever unit is picked:
           they belong to no operating unit and would otherwise appear nowhere. */
        return Access::isHeadOffice() ? [$sbu, Sbu::HEAD_OFFICE] : [$sbu];
    }

    /** Sign-ins of the unit: open ones, and with $past the ones ended in the last 30 days. */
    public static function sessions(int $sbu, bool $past = false): array
    {
        return ['sessions' => SessionLog::board(self::sessionUnits($sbu), $past)];
    }

    /**
     * Sign a person out everywhere.
     *
     * Their session_version moves on, and Auth compares it on every
     * request -- so every browser they are signed in on is out at its
     * very next click, wherever it is. Nothing about their access
     * changes: they can sign in again with their password. (To stop
     * that, block them on the People tab.)
     *
     * It is not a change of access, so a person may do it to their own
     * account -- "I left myself signed in on the office machine".
     */
    public static function signOut(int $sbu, int $userId): array
    {
        $pdo = Database::pdo();
        $in  = implode(',', array_map('intval', self::sessionUnits($sbu)));

        $st = $pdo->prepare("SELECT id, full_name, sbu_id FROM users WHERE id = ? AND sbu_id IN ($in) AND approval_status = 'APPROVED'");
        $st->execute([$userId]);
        $u = $st->fetch();
        if (!$u) throw new RuntimeException('That person is not in this unit.');

        $pdo->prepare('UPDATE users SET session_version = GREATEST(COALESCE(session_version, 0), 1) + 1 WHERE id = ?')
            ->execute([$userId]);

        try { SessionLog::endAll($userId, 'ADMIN'); } catch (Throwable $e) { }

        $me = (int)(Auth::user()['id'] ?? 0);
        Audit::log('SIGNED_OUT_EVERYWHERE', 'user', $userId, ['sbu' => (int)$u['sbu_id'], 'by' => $me]);

        return ['name' => $u['full_name'], 'self' => $userId === $me];
    }

    /** Let a registration in with a role, or turn it away. */
    public static function decide(int $sbu, int $userId, string $decision, int $roleId = 0): void
    {
        $decision = Validator::inSet($decision, ['APPROVED', 'REJECTED'], 'Decision');
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT u.*, r.role_code FROM users u JOIN roles r ON r.id = u.role_id
                              WHERE u.id = ? AND u.sbu_id = ? AND u.approval_status = 'PENDING'");
        $st->execute([$userId, $sbu]);
        $u = $st->fetch();
        if (!$u) throw new RuntimeException('That registration is no longer waiting.');

        $fixed = Access::kind($u) !== 'STAFF';
        if ($fixed && !Access::isHeadOffice()) {
            throw new RuntimeException('Designer and market intelligence accounts are approved by Head Office.');
        }

        $rid = null;
        $super = 0;
        if ($decision === 'APPROVED' && !$fixed) {
            $role = $roleId ? self::role($sbu, $roleId) : null;
            if (!$role) {
                $code = Access::defaultCode($u);
                $q = $pdo->prepare('SELECT * FROM access_roles WHERE sbu_id = ? AND code = ?');
                $q->execute([$sbu, $code]);
                $role = $q->fetch() ?: null;
            }
            $rid = $role ? (int)$role['id'] : null;
            $super = ($role['code'] ?? '') === 'SUPER_ADMIN' ? 1 : 0;
            if ($super && !Access::canManage($sbu)) {
                throw new RuntimeException('Only a super admin, or Head Office, can let someone in as a super admin.');
            }
        }

        $pdo->prepare('UPDATE users SET approval_status = ?, approved_by = ?, approved_at = NOW(),
                              access_role_id = COALESCE(?, access_role_id), is_super_admin = ? WHERE id = ?')
            ->execute([$decision, (int)(Auth::user()['id'] ?? 0), $rid, $super, $userId]);
        if ($rid) self::syncAccount($userId);
        Audit::log('USER_' . $decision, 'user', $userId, ['sbu' => $sbu, 'role_id' => $rid, 'by' => Access::isHeadOffice() ? 'HEAD_OFFICE' : 'UNIT']);
    }

    /* ============================================================
       KEEPING THE OLD ACCOUNT TYPE IN STEP

       Every login still has its account type (users.role_id): HOD or
       Viewer for staff. Nothing decides access from it any more, but
       lists elsewhere show it, so it follows the role: anyone whose
       role lets them change something is shown as an Admin (HOD), the
       rest as a Viewer.
    ============================================================ */

    private static function syncAccounts(int $sbu, int $roleId): void
    {
        $st = Database::pdo()->prepare('SELECT id FROM users WHERE sbu_id = ? AND access_role_id = ?');
        $st->execute([$sbu, $roleId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) self::syncAccount((int)$uid);
    }

    public static function syncAccount(int $userId): void
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT u.*, r.role_code FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?');
        $st->execute([$userId]);
        $u = $st->fetch();
        if (!$u || Access::kind($u) !== 'STAFF') return;
        Access::flush();
        $edits = max(Access::levelsFor($u)) >= Access::EDIT;
        $want = $edits ? 'ADMIN' : 'VIEWER';
        if ($u['role_code'] === $want) return;
        $pdo->prepare("UPDATE users SET role_id = (SELECT id FROM roles WHERE role_code = ?) WHERE id = ?")->execute([$want, $userId]);
    }
}