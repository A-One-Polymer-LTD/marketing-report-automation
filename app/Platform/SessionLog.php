<?php
declare(strict_types=1);

/**
 * Who is signed in, and from where.
 *
 * A PHP session is a file on the server that only the browser holding
 * its cookie can reach; nothing in the database says it exists. So a
 * super admin had no way to see that a person was signed in on three
 * machines, or that an account was open somewhere it should not be.
 *
 * This keeps one row per sign-in (database/025_sessions.sql):
 *
 *   start()    at sign-in: who, when, the network address and browser
 *   touch()    on later requests, at most once every five minutes
 *   end()      this browser signed out, timed out, or was signed out
 *   endAll()   every sign-in of a person, when they are signed out
 *              everywhere, blocked, or their password is changed
 *
 * The row is a RECORD of the session, not the session itself. Signing a
 * person out is done by users.session_version (Auth checks it on every
 * request, so it takes effect at their very next click); these rows are
 * what lets an administrator see whom to sign out.
 *
 * Nothing here may stop a sign-in or a page: every caller wraps it in
 * try/catch, and until the table exists the methods simply do nothing.
 */
final class SessionLog
{
    /** Seconds between "last active" updates for one browser. */
    private const TOUCH_EVERY = 300;

    /** Rows older than this are deleted. */
    private const KEEP_DAYS = 180;

    private static ?bool $installed = null;

    public static function installed(): bool
    {
        if (self::$installed !== null) {
            return self::$installed;
        }

        try {
            Database::pdo()->query('SELECT 1 FROM user_sessions LIMIT 1');
            self::$installed = true;
        } catch (Throwable $e) {
            self::$installed = false;
        }

        return self::$installed;
    }

    private static function open(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    /** A sign-in: start the record for this browser. */
    public static function start(int $userId, int $sbuId): void
    {
        if (!self::open()) {
            return;
        }

        /* Asked once, then not again for ten minutes: before the table is
           created this must not cost a failed query on every request. */
        $_SESSION['sess_try'] = time();

        if (!self::installed()) {
            return;
        }

        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO user_sessions (user_id, sbu_id, ip_address, user_agent, started_at, last_seen_at)
             VALUES (?, ?, ?, ?, NOW(), NOW())'
        )->execute([
            $userId,
            $sbuId,
            self::ip(),
            mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
        ]);

        $_SESSION['sess_row']  = (int)$pdo->lastInsertId();
        $_SESSION['sess_seen'] = time();

        /* Housekeeping, about one sign-in in fifty. */
        if (random_int(1, 50) === 1) {
            $pdo->exec('DELETE FROM user_sessions WHERE last_seen_at < NOW() - INTERVAL ' . self::KEEP_DAYS . ' DAY');
        }
    }

    /** A request from a signed-in browser: keep "last active" roughly current. */
    public static function touch(int $userId, int $sbuId): void
    {
        if (!self::open()) {
            return;
        }

        $row = (int)($_SESSION['sess_row'] ?? 0);

        /* Signed in before this existed (or before the table did): start
           the record now, so people already at work are listed too. */
        if (!$row) {
            if (time() - (int)($_SESSION['sess_try'] ?? 0) >= 600) {
                self::start($userId, $sbuId);
            }
            return;
        }

        if (time() - (int)($_SESSION['sess_seen'] ?? 0) < self::TOUCH_EVERY) {
            return;
        }

        $_SESSION['sess_seen'] = time();

        Database::pdo()
            ->prepare('UPDATE user_sessions SET last_seen_at = NOW(), ip_address = ? WHERE id = ? AND ended_at IS NULL')
            ->execute([self::ip(), $row]);
    }

    /** This browser's sign-in is over. */
    public static function end(string $reason): void
    {
        $row = (int)($_SESSION['sess_row'] ?? 0);

        if (!$row || !self::installed()) {
            return;
        }

        Database::pdo()
            ->prepare('UPDATE user_sessions SET ended_at = NOW(), ended_reason = ? WHERE id = ? AND ended_at IS NULL')
            ->execute([mb_substr($reason, 0, 20), $row]);
    }

    /** Every sign-in a person has is over. */
    public static function endAll(int $userId, string $reason): void
    {
        if (!self::installed()) {
            return;
        }

        Database::pdo()
            ->prepare('UPDATE user_sessions SET ended_at = NOW(), ended_reason = ? WHERE user_id = ? AND ended_at IS NULL')
            ->execute([mb_substr($reason, 0, 20), $userId]);
    }

    /**
     * The sign-ins of one unit, newest activity first.
     *
     * "Open" means not ended and seen recently enough that the session
     * can still be alive: within the idle limit when .env sets one
     * (SESSION_IDLE_MINUTES), within the cookie's life when it does not.
     * $past adds the ones that ended in the last 30 days.
     *
     * @param int[] $units
     */
    public static function board(array $units, bool $past = false): array
    {
        if (!self::installed()) {
            return ['installed' => false, 'rows' => [], 'idle_minutes' => Env::int('SESSION_IDLE_MINUTES', 0)];
        }

        $units = array_values(array_unique(array_map('intval', $units)));
        $in    = implode(',', $units ?: [0]);

        $idle    = Env::int('SESSION_IDLE_MINUTES', 0);
        $aliveIn = $idle > 0
            ? ($idle * 60) + self::TOUCH_EVERY
            : max(1, Env::int('SESSION_COOKIE_DAYS', 365)) * 86400;

        $where = "s.ended_at IS NULL AND s.last_seen_at >= NOW() - INTERVAL $aliveIn SECOND";
        if ($past) {
            $where = "($where) OR s.last_seen_at >= NOW() - INTERVAL 30 DAY";
        }

        $rows = Database::pdo()->query(
            "SELECT s.id, s.user_id, s.sbu_id, s.ip_address, s.user_agent, s.started_at, s.last_seen_at,
                    s.ended_at, s.ended_reason,
                    (s.ended_at IS NULL AND s.last_seen_at >= NOW() - INTERVAL $aliveIn SECOND) AS is_open,
                    TIMESTAMPDIFF(SECOND, s.last_seen_at, NOW()) AS idle_seconds,
                    u.staff_id, u.full_name, u.status, u.is_super_admin, r.role_name
               FROM user_sessions s
               JOIN users u ON u.id = s.user_id
               JOIN roles r ON r.id = u.role_id
              WHERE u.sbu_id IN ($in) AND ($where)
              ORDER BY is_open DESC, s.last_seen_at DESC
              LIMIT 500"
        )->fetchAll();

        $me   = (int)($_SESSION['user_id'] ?? 0);
        $mine = (int)($_SESSION['sess_row'] ?? 0);

        return [
            'installed'    => true,
            'idle_minutes' => $idle,
            'rows'         => array_map(static fn(array $r): array => [
                'id'          => (int)$r['id'],
                'user_id'     => (int)$r['user_id'],
                'sbu_id'      => (int)$r['sbu_id'],
                'staff_id'    => $r['staff_id'],
                'name'        => $r['full_name'],
                'account'     => !empty($r['is_super_admin']) ? 'Super admin' : $r['role_name'],
                'blocked'     => $r['status'] !== 'ACTIVE',
                'ip'          => $r['ip_address'],
                'agent'       => $r['user_agent'],
                'started_at'  => $r['started_at'],
                'last_seen'   => $r['last_seen_at'],
                'idle'        => max(0, (int)$r['idle_seconds']),
                'open'        => (bool)$r['is_open'],
                'ended_at'    => $r['ended_at'],
                'ended'       => $r['ended_reason'],
                'me'          => (int)$r['user_id'] === $me,
                'this_device' => (int)$r['id'] === $mine,
            ], $rows),
        ];
    }

    private static function ip(): ?string
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');

        return $ip !== '' ? mb_substr($ip, 0, 45) : null;
    }
}
