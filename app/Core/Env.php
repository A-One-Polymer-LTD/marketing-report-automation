<?php
declare(strict_types=1);

/**
 * Minimal .env reader. No Composer, no dependency.
 * Loaded once from app/bootstrap.php before anything else.
 */
final class Env
{
    private static array $values = [];

    public static function load(string $path): void
    {
        if (!is_file($path)) {
            throw new RuntimeException('Missing .env file. Copy .env.example to .env.');
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key   = trim($key);
            $value = trim($value);

            if (($value[0] ?? '') === '"' && str_ends_with($value, '"')) {
                $value = substr($value, 1, -1);
            }

            self::$values[$key] = $value;
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::$values[$key] ?? $_ENV[$key] ?? getenv($key) ?: $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        return in_array(
            strtolower((string)self::get($key, $default ? 'true' : 'false')),
            ['1', 'true', 'yes', 'on'],
            true
        );
    }

    public static function int(string $key, int $default = 0): int
    {
        return (int)self::get($key, $default);
    }
}
