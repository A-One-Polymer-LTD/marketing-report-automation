<?php
declare(strict_types=1);

final class CSRF
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function verify(?string $token): void
    {
        if (!$token || !hash_equals((string)($_SESSION['csrf'] ?? ''), $token)) {
            throw new RuntimeException('Invalid or expired CSRF token.');
        }
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . e(self::token()) . '">';
    }
}
