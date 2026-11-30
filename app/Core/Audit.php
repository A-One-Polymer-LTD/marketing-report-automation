<?php
declare(strict_types=1);

/**
 * Application-level audit (logins, imports, master edits).
 *
 * Field-level record history is NOT written here - that is the job of
 * the change_events triggers in database/schema.sql.
 */
final class Audit
{
    public static function log(
        string $action,
        string $entityType,
        ?int $entityId = null,
        array $details = []
    ): void {
        Database::pdo()
            ->prepare(
                'INSERT INTO audit_logs
                 (user_id, action, entity_type, entity_id, details_json, ip_address)
                 VALUES (?,?,?,?,?,?)'
            )
            ->execute([
                $_SESSION['user_id'] ?? null,
                $action,
                $entityType,
                $entityId,
                $details ? json_encode($details) : null,
                $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
    }
}
