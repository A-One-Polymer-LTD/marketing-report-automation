<?php
declare(strict_types=1);

final class Database
{
    private static ?PDO $pdo = null;
    private static ?int $actor = null;
    private static ?int $sbu = null;

    public static function pdo(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            Env::get('DB_HOST', '127.0.0.1'),
            Env::int('DB_PORT', 3306),
            Env::get('DB_NAME', 'seminar_management')
        );

        self::$pdo = new PDO(
            $dsn,
            (string)Env::get('DB_USER', 'root'),
            (string)Env::get('DB_PASS', ''),
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+06:00'",
            ]
        );

        return self::$pdo;
    }

    /**
     * Tell MySQL who is making the change, so the change_events
     * triggers can stamp an actor. Called once per request, right
     * after the session resolves to a user.
     *
     * The history is written by the database, not by PHP - that is
     * the only way it cannot be forgotten in a new code path.
     */
    public static function actor(?int $userId): void
    {
        if ($userId === self::$actor) {
            return;
        }

        self::$actor = $userId;

        self::pdo()
            ->prepare('SET @app_user_id := ?')
            ->execute([$userId]);
    }

    /**
     * Tell MySQL which business unit this request belongs to.
     *
     * The sbu_bi_/sbu_bu_/sbu_bd_ triggers read @app_sbu_id on every
     * insert, update and delete: an insert with no sbu_id is stamped
     * with it, and anything touching another unit's row is refused.
     * Reads are scoped in PHP; writes are scoped here, where a
     * forgotten clause cannot get past it.
     */
    public static function sbu(?int $sbuId): void
    {
        if ($sbuId === self::$sbu) {
            return;
        }

        self::$sbu = $sbuId;

        self::pdo()
            ->prepare('SET @app_sbu_id := ?')
            ->execute([$sbuId]);
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();

        try {
            $result = $fn($pdo);
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Alias. The inventory codebase calls Database::transaction() in
     * Auth::finishReset() while only defining tx() - a latent fatal
     * error on every password reset. Both names exist here so the
     * same mistake cannot happen again.
     */
    public static function transaction(callable $fn): mixed
    {
        return self::tx($fn);
    }
}
