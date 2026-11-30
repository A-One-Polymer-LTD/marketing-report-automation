<?php
declare(strict_types=1);

/**
 * Who is a super admin, and who may change it.
 *
 * A super admin is an HOD login with one extra power in its own unit:
 * it approves posts in Create & Post, chooses who else may approve
 * them, and creates the key n8n signs in with.
 *
 * The flag is per login. Somebody with an HOD login in three units is
 * three rows in users, and being super admin in one says nothing about
 * the other two.
 *
 * Who may change it:
 *   - Head Office, for any operating unit. This is how a unit gets its
 *     first super admin; without it a unit with none could never have
 *     one except by hand-written SQL.
 *   - A unit's super admin, for the other HODs of that same unit. Not
 *     for themselves: removing your own flag by mistake could leave the
 *     unit with nobody, and only Head Office could put it back.
 *
 * Any approved, active staff login can hold it (not designers, market
 * intelligence or Head Office accounts). The Head Office card lists the
 * HOD logins; Roles & access can make anyone in the unit one. The flag
 * and the Super admin role always move together.
 *
 * The write guard on users (003_roles.sql) already allows exactly
 * this: a unit session updates its own people, a Head Office session
 * updates anyone's. No migration is needed.
 */
final class SuperAdmins
{
    /** HOD logins that can hold the flag. NULL = every operating unit. */
    public static function list(?int $sbu = null): array
    {
        $sql = "SELECT u.id, u.staff_id, u.full_name, u.sbu_id, u.is_super_admin,
                       s.short_name AS unit, s.accent, d.name AS division
                  FROM users u
                  JOIN roles r ON r.id = u.role_id
                  JOIN sbu s   ON s.id = u.sbu_id
                  LEFT JOIN divisions d ON d.id = u.division_id AND d.sbu_id = u.sbu_id
                 WHERE (r.role_code = 'ADMIN' OR u.is_super_admin = 1) AND u.status = 'ACTIVE'
                   AND u.approval_status = 'APPROVED' AND u.sbu_id <> ?";
        $args = [Sbu::HEAD_OFFICE];

        if ($sbu !== null) {
            $sql   .= ' AND u.sbu_id = ?';
            $args[] = $sbu;
        }

        $st = Database::pdo()->prepare($sql . ' ORDER BY s.sort_order, u.is_super_admin DESC, u.full_name');
        $st->execute($args);

        $me = (int)(Auth::user()['id'] ?? 0);

        return array_map(static fn(array $u): array => [
            'id'       => (int)$u['id'],
            'staff_id' => $u['staff_id'],
            'name'     => $u['full_name'],
            'sbu_id'   => (int)$u['sbu_id'],
            'unit'     => $u['unit'],
            'accent'   => $u['accent'],
            'division' => $u['division'],
            'super'    => (bool)$u['is_super_admin'],
            'me'       => (int)$u['id'] === $me,
        ], $st->fetchAll());
    }

    /** Head Office proper -- not a market intelligence login reading as it. */
    public static function isHeadOffice(): bool
    {
        return Sbu::isGroup() && (Auth::user()['role_code'] ?? '') === 'HO';
    }

    /** Whether this session may change anyone's flag at all. */
    public static function canChange(): bool
    {
        return self::isHeadOffice() || Access::isSuper();
    }

    /**
     * Turn the flag on or off for one login.
     *
     * @return array{name:string, unit:string, super:bool}
     */
    public static function set(int $userId, bool $on): array
    {
        $pdo = Database::pdo();
        $st  = $pdo->prepare(
            "SELECT u.id, u.full_name, u.sbu_id, u.is_super_admin, s.short_name AS unit
               FROM users u
               JOIN roles r ON r.id = u.role_id
               JOIN sbu s   ON s.id = u.sbu_id
              WHERE u.id = ? AND r.role_code IN ('ADMIN', 'DIVISION', 'VIEWER') AND u.status = 'ACTIVE'
                AND u.approval_status = 'APPROVED' AND u.sbu_id <> ?"
        );
        $st->execute([$userId, Sbu::HEAD_OFFICE]);
        $target = $st->fetch();

        if (!$target) {
            throw new RuntimeException('Only an approved, active staff login can be a super admin.');
        }

        if (!self::isHeadOffice()) {
            if (!self::canChange()) {
                throw new RuntimeException('Only a super admin of this unit, or Head Office, can change this.');
            }
            if ((int)$target['sbu_id'] !== Sbu::id()) {
                throw new RuntimeException('That person is not in this business unit.');
            }
            if ((int)$target['id'] === (int)(Auth::user()['id'] ?? 0)) {
                throw new RuntimeException('You cannot change your own super admin access. Another super admin of this unit, or Head Office, can.');
            }
        }

        if ((bool)$target['is_super_admin'] !== $on) {
            $pdo->prepare('UPDATE users SET is_super_admin = ? WHERE id = ?')->execute([$on ? 1 : 0, $userId]);

            /* Roles & access (022): the Super admin role goes with the
               flag; taking it away leaves them an Admin. */
            if (Access::installed()) {
                $pdo->prepare('UPDATE users SET access_role_id = (SELECT id FROM access_roles WHERE sbu_id = ? AND code = ?) WHERE id = ?')
                    ->execute([(int)$target['sbu_id'], $on ? 'SUPER_ADMIN' : 'ADMIN', $userId]);
                AccessAdmin::syncAccount($userId);
            }

            Audit::log($on ? 'USER_SUPER_ON' : 'USER_SUPER_OFF', 'user', $userId, [
                'by'  => self::isHeadOffice() ? 'HEAD_OFFICE' : 'UNIT',
                'sbu' => $target['unit'],
            ]);
        }

        return ['name' => $target['full_name'], 'unit' => $target['unit'], 'super' => $on];
    }
}
