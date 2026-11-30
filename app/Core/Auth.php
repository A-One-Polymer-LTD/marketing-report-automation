<?php
declare(strict_types=1);

/**
 * Session authentication.
 *
 * Same shape as the inventory system, with one substitution: a user is
 * scoped to a DIVISION rather than a location. division_id NULL means
 * head office / national — that user sees every division.
 */
final class Auth
{
    private static ?array $cache = null;
    private static bool $sessionInvalidated = false;
    private static ?string $invalidReason = null;

    /* ============================================================
       CURRENT USER
    ============================================================ */

    public static function user(): ?array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $id = (int)($_SESSION['user_id'] ?? 0);

        if (!$id) {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT u.*,
                    r.role_code,
                    r.role_name,
                    d.code AS division_code,
                    d.name AS division_name,
                    s.code AS sbu_code,
                    s.name AS sbu_name
             FROM users u
             JOIN roles r      ON r.id = u.role_id AND r.status = 'ACTIVE'
             LEFT JOIN divisions d ON d.id = u.division_id AND d.status = 'ACTIVE'
                                  AND d.sbu_id = u.sbu_id
             LEFT JOIN sbu s   ON s.id = u.sbu_id
             WHERE u.id = ?
               AND u.status = 'ACTIVE'
               AND u.approval_status = 'APPROVED'
             LIMIT 1"
        );

        $stmt->execute([$id]);
        $user = $stmt->fetch();

        if (!$user) {
            self::$invalidReason = 'ACCOUNT_NOT_AVAILABLE';
            self::clearSession('BLOCKED');
            return null;
        }

        /*
         * Session version. Login stores $_SESSION['auth_version'];
         * a password change increments users.session_version, which
         * logs every other browser out at its next request.
         */
        $sessionVersion  = (int)($_SESSION['auth_version'] ?? 0);
        $databaseVersion = (int)($user['session_version'] ?? 0);

        if ($sessionVersion < 1 || $databaseVersion < 1 || $sessionVersion !== $databaseVersion) {
            self::$sessionInvalidated = true;
            self::$invalidReason = 'SESSION_VERSION_CHANGED';

            try {
                Audit::log('SESSION_INVALIDATED', 'user', $id, [
                    'session_version'  => $sessionVersion,
                    'database_version' => $databaseVersion,
                ]);
            } catch (Throwable $e) {
                /* Authentication still fails even if audit logging does. */
            }

            self::clearSession();
            return null;
        }

        self::$cache = $user;

        /*
         * Bind the request to this user's business unit before anything
         * else runs. It comes off the user's own row, so it cannot be
         * chosen by whoever is holding the browser.
         *
         * The one exception is a Head Office account, which reads every
         * unit anyway and may look at one of them at a time (see
         * Sbu::view). Which one is the only thing it chooses.
         */
        $lens = self::lens($user);

        if ($lens > 0) {
            Sbu::view($lens);
        } else {
            Sbu::apply((int)$user['sbu_id']);
        }

        /* Stamp the actor so the change_events triggers can record who. */
        Database::actor($id);

        /* Pick up the product-line switch (?line=) now, while the
           session is still open and before the page computes anything,
           so the whole request reads one line. */
        if (class_exists('ProductLine')) {
            try {
                ProductLine::current();
            } catch (Throwable $e) {
                error_log('ProductLine: ' . $e->getMessage());
            }
        }

        return $user;
    }

    /**
     * The unit a Head Office account is looking at, or 0 for the group.
     *
     * Asked for with ?hov=<unit id> -- on a page link or an API call --
     * and remembered in a cookie so a link that does not carry it (a
     * download, a plain location.href) stays in the same unit. hov=0
     * means the group itself. The cookie holds a unit id and nothing
     * else; the page keeps it pointing at the unit of the tab in use
     * (app.js), which is why it is readable by script.
     *
     * Honoured for a Head Office account only. For everyone else the
     * unit is the one on their own row and nothing in the request can
     * move it; this function returns 0 before it reads the request.
     *
     * Head Office's own pages (/head-office/…) always read the group.
     */
    private static function lens(array $user): int
    {
        /* Head Office, and the market intelligence login that reads as
           Head Office does. */
        if (!in_array($user['role_code'] ?? '', ['HO', 'MARKET_INTEL'], true)
            || (int)$user['sbu_id'] !== Sbu::HEAD_OFFICE) {
            return 0;
        }

        if (str_starts_with((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/head-office/')) {
            return 0;
        }

        $valid = static function (mixed $v): ?int {
            if (!is_string($v) || !ctype_digit($v) || strlen($v) > 6) {
                return null;
            }
            $id = (int)$v;
            if ($id === 0) {
                return 0;
            }
            return $id !== Sbu::HEAD_OFFICE && Sbu::find($id) !== null ? $id : null;
        };

        $asked  = $valid($_GET['hov'] ?? null);
        $cookie = $valid($_COOKIE['hov'] ?? null);

        if ($asked === null) {
            return $cookie ?? 0;
        }

        /* A page that names its unit sets it for the links that follow.
           API calls always name it themselves and leave the cookie be. */
        $isApi = str_ends_with((string)($_SERVER['SCRIPT_NAME'] ?? ''), 'api.php');

        if (!$isApi && $asked !== $cookie && !headers_sent()) {
            setcookie('hov', (string)$asked, [
                'expires'  => 0,
                'path'     => '/',
                'secure'   => (bool)(session_get_cookie_params()['secure'] ?? false),
                'httponly' => false,
                'samesite' => 'Lax',
            ]);
        }

        return $asked;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function homePath(?array $user = null): string
    {
        $user = $user ?? self::user();

        return match ($user['role_code'] ?? '') {
            'HO'                          => '/head-office/dashboard.php',
            'DESIGNER'                    => '/designer.php',
            'MARKET_INTEL'                => '/market-intel.php',
            'ADMIN', 'DIVISION', 'VIEWER' => '/dashboard.php',
            default                       => '/login.php',
        };
    }

    /* ============================================================
       SESSION VALIDATION
    ============================================================ */

    public static function validateActiveSession(bool $touchActivity = true): bool
    {
        if (!self::check()) {
            return false;
        }

        $idleMinutes = Env::int('SESSION_IDLE_MINUTES', 0);

        if ($idleMinutes > 0) {
            $limit        = $idleMinutes * 60;
            $lastActivity = (int)($_SESSION['last_activity'] ?? time());

            if (time() - $lastActivity > $limit) {
                self::$invalidReason = 'IDLE_TIMEOUT';
                self::clearSession('IDLE');
                return false;
            }
        }

        if ($touchActivity) {
            $_SESSION['last_activity'] = time();
        }

        /* "Last active" on the Signed in tab -- one small write every
           five minutes per browser, not one per request. */
        try {
            $u = self::user();
            if ($u) {
                SessionLog::touch((int)$u['id'], (int)$u['sbu_id']);
            }
        } catch (Throwable $e) {
            /* The record is a convenience; the request goes on without it. */
        }

        self::refreshSessionCookie();

        return true;
    }

    public static function requireLogin(): void
    {
        if (self::validateActiveSession()) {
            return;
        }

        $query = '';

        if (self::$sessionInvalidated) {
            $query = '?session_invalidated=1';
        } elseif (self::$invalidReason === 'IDLE_TIMEOUT') {
            $query = '?expired=1';
        }

        /* An API request must not be answered with a login page. */
        if (self::wantsJson()) {
            Response::error('Authentication required.', 401);
        }

        header('Location:/login.php' . $query);
        exit;
    }

    public static function requireRoles(array $roles, bool $super = false): void
    {
        self::requireLogin();

        $user = self::user();

        /*
         * The market intelligence team reads the whole system: in an
         * operating unit as a Viewer does, in Head Office as Head Office
         * does. Its only writes are market share, which the Market
         * Intelligence routes check for themselves.
         */
        $role = (string)($user['role_code'] ?? '');
        if ($role === 'MARKET_INTEL' && !in_array('MARKET_INTEL', $roles, true)) {
            $role = Sbu::isGroup() ? 'HO' : 'VIEWER';
        }

        /* Head Office looking at one unit is a viewer of that unit. */
        if ($role === 'HO' && Sbu::isLens() && !in_array('HO', $roles, true)) {
            $role = 'VIEWER';
        }

        /*
         * Staff logins are on the roles grid (Access) once 022 has run.
         * Their account type no longer decides anything, so the old
         * names are read for what they meant: a list with VIEWER in it
         * means "any staff member", a list with only ADMIN in it means
         * "someone who can change things". Which section they may change
         * is checked where it is known -- Access::page() at the top of
         * every page, Access::gate() at the top of the API.
         */
        $staffOk = null;
        if ($user && in_array($role, ['ADMIN', 'DIVISION', 'VIEWER'], true)
            && class_exists('Access') && Access::installed()) {
            $staffOk = in_array('VIEWER', $roles, true)
                || (array_intersect(['ADMIN', 'DIVISION'], $roles) && max(Access::levels()) >= Access::EDIT);
        }

        if (
            !$user
            || ($staffOk === null ? !in_array($role, $roles, true) : !$staffOk)
            || ($super && !(bool)($user['is_super_admin'] ?? false))
        ) {
            if (self::wantsJson()) {
                Response::error('You do not have access to this action.', 403);
            }

            /* A designer who follows an old link lands on their own page. */
            if ($user && ($user['role_code'] ?? '') === 'DESIGNER' && !in_array('DESIGNER', $roles, true)) {
                header('Location: /designer.php');
                exit;
            }

            http_response_code(403);
            exit('Forbidden');
        }
    }

    /* ============================================================
       DIVISION SCOPING

       Every fact table carries division_id precisely so this is a
       WHERE clause and never a separate set of tables.
    ============================================================ */

    /**
     * NULL means "no restriction".
     *
     * A user with a division_id sees that division only, whatever their
     * role. 003_roles.sql retired the DIVISION role and turned its
     * holders into HODs on the promise that "their division_id still
     * narrows what they see" -- but this method only honoured the
     * retired role, so from that day a division manager saw, and as an
     * HOD could edit, every division in the unit. Head Office is never
     * narrowed: it reads across units and has no division of its own.
     * To give someone the whole unit, clear division_id on their user
     * row (Admin -> People).
     */
    public static function divisionScope(): ?int
    {
        $user = self::user();

        if (!$user) {
            return null;
        }

        if (in_array($user['role_code'], ['HO', 'MARKET_INTEL'], true)) {
            return null;
        }

        if (!empty($user['division_id'])) {
            return (int)$user['division_id'];
        }

        return null;
    }

    public static function canAccessDivision(?int $divisionId): bool
    {
        $scope = self::divisionScope();

        return $scope === null || $scope === $divisionId;
    }

    public static function canWrite(): bool
    {
        $user = self::user();

        /* HO is deliberately absent. Head Office reads across all four
           units, which is a different power from an admin's rather
           than a larger one -- and the guard triggers refuse its
           writes anyway, so allowing them here would only turn a
           clean refusal into a database error. */
        if (!$user || Sbu::isGroup() || Sbu::isLens()) {
            return false;
        }

        /* On the roles grid: can change something somewhere. Pages ask
           Access::can('<section>', Access::EDIT) for their own part. */
        if (in_array($user['role_code'], ['ADMIN', 'DIVISION', 'VIEWER'], true)
            && class_exists('Access') && Access::installed()) {
            return max(Access::levels()) >= Access::EDIT;
        }

        return in_array($user['role_code'], ['ADMIN', 'DIVISION'], true);
    }

    /** Does this session read every business unit? */
    public static function isHeadOffice(): bool
    {
        $user = self::user();

        return ($user['role_code'] ?? '') === 'HO'
            || (($user['role_code'] ?? '') === 'MARKET_INTEL' && Sbu::isGroup());
    }

    /* ============================================================
       INVALIDATION INFO
    ============================================================ */

    public static function wasSessionInvalidated(): bool
    {
        return self::$sessionInvalidated;
    }

    public static function invalidReason(): ?string
    {
        return self::$invalidReason;
    }

    /* ============================================================
       LOGIN THROTTLE
    ============================================================ */

    private static function key(string $staffId, int $sbuId = 0): string
    {
        /* The unit is in the hash, or eight bad guesses at Cement's
           staff ID 01234 would lock out Polymer's 01234 as well. */
        return hash(
            'sha256',
            $sbuId . '|' . strtolower(trim($staffId))
            . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
        );
    }

    private static function guard(string $staffId, string $type, int $sbuId = 0): void
    {
        $minutes = max(1, Env::int('LOGIN_WINDOW_MINUTES', 15));

        $stmt = Database::pdo()->prepare(
            "SELECT COUNT(*)
             FROM auth_attempts
             WHERE key_hash = ?
               AND attempt_type = ?
               AND was_successful = 0
               AND attempted_at >= DATE_SUB(NOW(), INTERVAL {$minutes} MINUTE)"
        );

        $stmt->execute([self::key($staffId, $sbuId), $type]);

        if ((int)$stmt->fetchColumn() >= Env::int('LOGIN_MAX_ATTEMPTS', 8)) {
            throw new RuntimeException('Too many attempts. Try again later.');
        }
    }

    private static function record(string $staffId, string $type, bool $ok, int $sbuId = 0): void
    {
        Database::pdo()
            ->prepare(
                'INSERT INTO auth_attempts (key_hash, attempt_type, was_successful)
                 VALUES (?,?,?)'
            )
            ->execute([self::key($staffId, $sbuId), $type, $ok ? 1 : 0]);
    }

    /* ============================================================
       LOGIN
    ============================================================ */

    /**
     * Staff IDs are unique within a unit, not across the group, so the
     * unit is part of what identifies the person signing in. It is
     * checked in the WHERE clause rather than after the row comes back:
     * a Cement staff ID must not even find the Polymer row it collides
     * with, or a wrong-unit sign-in would leak that the ID exists.
     */
    public static function attempt(string $staffId, string $password, int $sbuId): array
    {
        $staffId = trim($staffId);

        self::guard($staffId, 'LOGIN', $sbuId);

        $pdo  = Database::pdo();
        $stmt = $pdo->prepare(
            "SELECT u.*, r.role_code
             FROM users u
             JOIN roles r ON r.id = u.role_id AND r.status = 'ACTIVE'
             WHERE u.staff_id = ? AND u.sbu_id = ?
             LIMIT 1"
        );

        $stmt->execute([$staffId, $sbuId]);
        $user = $stmt->fetch();

        /* Every write from here on -- session_version, last_login_at --
           belongs to this unit, so the triggers need to know before the
           first of them runs. */
        Sbu::apply($sbuId);

        $ok = $user
            && $user['status'] === 'ACTIVE'
            && $user['approval_status'] === 'APPROVED'
            && password_verify($password, (string)$user['password_hash']);

        self::record($staffId, 'LOGIN', (bool)$ok, $sbuId);

        if (!$ok) {
            throw new RuntimeException('Invalid credentials or account not approved.');
        }

        $sessionVersion = (int)($user['session_version'] ?? 0);

        if ($sessionVersion < 1) {
            $pdo->prepare(
                'UPDATE users SET session_version = 1
                 WHERE id = ? AND (session_version IS NULL OR session_version < 1)'
            )->execute([(int)$user['id']]);

            $sessionVersion = 1;
        }

        session_regenerate_id(true);

        $_SESSION['user_id']       = (int)$user['id'];
        $_SESSION['auth_version']  = $sessionVersion;
        $_SESSION['last_activity'] = time();
        unset($_SESSION['sess_row'], $_SESSION['sess_seen'], $_SESSION['sess_try']);

        /* The record of this sign-in, for Roles & access -> Signed in. */
        try {
            SessionLog::start((int)$user['id'], $sbuId);
        } catch (Throwable $e) {
            /* A record that cannot be written must not stop a sign-in. */
        }

        self::$cache = null;
        self::$sessionInvalidated = false;
        self::$invalidReason = null;

        try {
            $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')
                ->execute([(int)$user['id']]);
        } catch (Throwable $e) {
            /* Last-login tracking must not block authentication. */
        }

        try {
            Audit::log('LOGIN', 'user', (int)$user['id'], [
                'session_version' => $sessionVersion,
            ]);
        } catch (Throwable $e) {
            /* Same. */
        }

        self::refreshSessionCookie();

        $authenticated = self::user();

        if (!$authenticated) {
            throw new RuntimeException('Unable to establish authenticated session.');
        }

        return $authenticated;
    }

    /* ============================================================
       PASSWORD RESET (staff id + date of birth, as in inventory)
    ============================================================ */

    public static function beginReset(string $staffId, string $birthDate, int $sbuId): void
    {
        $staffId   = trim($staffId);
        $birthDate = trim($birthDate);

        if ($staffId === '' || $birthDate === '') {
            throw new RuntimeException('Staff ID and Date of Birth are required.');
        }

        self::guard($staffId, 'RESET', $sbuId);

        $stmt = Database::pdo()->prepare(
            "SELECT id FROM users
             WHERE staff_id = ? AND birth_date = ? AND sbu_id = ?
               AND status = 'ACTIVE' AND approval_status = 'APPROVED'
             LIMIT 1"
        );

        $stmt->execute([$staffId, $birthDate, $sbuId]);

        $id = (int)($stmt->fetchColumn() ?: 0);

        self::record($staffId, 'RESET', $id > 0, $sbuId);

        if (!$id) {
            throw new RuntimeException('The provided details could not be verified.');
        }

        session_regenerate_id(true);

        $_SESSION['reset_uid'] = $id;
        $_SESSION['reset_sbu'] = $sbuId;
        $_SESSION['reset_exp'] = time() + (Env::int('PASSWORD_RESET_WINDOW_MINUTES', 10) * 60);
    }

    public static function finishReset(string $password, string $confirmPassword): void
    {
        $id      = (int)($_SESSION['reset_uid'] ?? 0);
        $expires = (int)($_SESSION['reset_exp'] ?? 0);

        if (!$id || !$expires || time() > $expires) {
            unset($_SESSION['reset_uid'], $_SESSION['reset_exp'], $_SESSION['reset_sbu']);
            throw new RuntimeException('Reset authorization expired. Please start again.');
        }

        if ($password !== $confirmPassword) {
            throw new RuntimeException('Passwords do not match.');
        }

        if (strlen($password) < 10) {
            throw new RuntimeException('Password must be at least 10 characters.');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);

        /* The password row belongs to a unit, and the update guard in
           the database checks it. Nobody is signed in during a reset,
           so the unit comes from the first leg of the flow. */
        if ($sbuId = (int)($_SESSION['reset_sbu'] ?? 0)) {
            Sbu::apply($sbuId);
        }

        Database::transaction(function (PDO $pdo) use ($id, $hash): void {
            $stmt = $pdo->prepare(
                'UPDATE users
                 SET password_hash = ?,
                     session_version = GREATEST(COALESCE(session_version, 0), 1) + 1,
                     updated_at = NOW()
                 WHERE id = ?'
            );

            $stmt->execute([$hash, $id]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Unable to update password.');
            }
        });

        unset($_SESSION['reset_uid'], $_SESSION['reset_exp'], $_SESSION['reset_sbu']);

        try {
            SessionLog::endAll($id, 'PASSWORD_CHANGED');
        } catch (Throwable $e) {
        }

        try {
            Audit::log('PASSWORD_RESET', 'user', $id, [
                'all_existing_sessions_invalidated' => true,
            ]);
        } catch (Throwable $e) {
        }

        if ((int)($_SESSION['user_id'] ?? 0) === $id) {
            self::$sessionInvalidated = true;
            self::$invalidReason = 'PASSWORD_CHANGED';
            self::clearSession('PASSWORD_CHANGED');
        } else {
            session_regenerate_id(true);
        }
    }

    public static function logout(): void
    {
        Sbu::reset();

        /* The unit Head Office was looking at ends with the sign-in. */
        if (isset($_COOKIE['hov']) && !headers_sent()) {
            setcookie('hov', '', ['expires' => time() - 3600, 'path' => '/']);
        }

        self::clearSession();
        self::$sessionInvalidated = false;
        self::$invalidReason = null;
    }

    /* ============================================================
       INTERNALS
    ============================================================ */

    private static function wantsJson(): bool
    {
        return str_contains($_SERVER['SCRIPT_NAME'] ?? '', 'api.php')
            || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
            || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    }

    private static function refreshSessionCookie(): void
    {
        if (
            session_status() !== PHP_SESSION_ACTIVE
            || !ini_get('session.use_cookies')
            || session_id() === ''
        ) {
            return;
        }

        $params   = session_get_cookie_params();
        $lifetime = (int)($params['lifetime'] ?? 0);

        if ($lifetime <= 0) {
            return;
        }

        setcookie(session_name(), session_id(), [
            'expires'  => time() + $lifetime,
            'path'     => $params['path'] ?: '/',
            'domain'   => $params['domain'] ?? '',
            'secure'   => (bool)($params['secure'] ?? false),
            'httponly' => (bool)($params['httponly'] ?? true),
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    private static function clearSession(string $reason = 'SIGNED_OUT'): void
    {
        /* Close the record of this sign-in before the session that names it
           is emptied. (Signed out by an administrator, the record is already
           closed and this changes nothing.) */
        try {
            SessionLog::end($reason);
        } catch (Throwable $e) {
        }

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();

            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => $params['path'] ?: '/',
                'domain'   => $params['domain'] ?? '',
                'secure'   => (bool)($params['secure'] ?? false),
                'httponly' => (bool)($params['httponly'] ?? true),
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        self::$cache = null;
    }
}