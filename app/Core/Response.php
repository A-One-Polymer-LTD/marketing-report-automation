<?php
declare(strict_types=1);

final class Response
{
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        /* A stray broken character in some text must not blank the whole answer. */
        $body = (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        echo self::compressed($body);
        exit;
    }

    /**
     * Send an answer compressed when the browser can take it.
     *
     * A list of 500 activities is about 400 KB of JSON and about 40 KB
     * compressed -- the difference is most of the wait on a slow line.
     * Small answers are left alone (compressing 300 bytes saves nothing),
     * and so is everything when the server or PHP is already compressing
     * its output: an answer must never be compressed twice. If something
     * has already been printed (a PHP warning, on a server that shows
     * them) the answer goes out plain, so the warning stays readable
     * instead of corrupting the whole response.
     */
    private static function compressed(string $body): string
    {
        if (
            strlen($body) < 1024
            || headers_sent()
            || !function_exists('gzencode')
            || ini_get('zlib.output_compression')
            || in_array('ob_gzhandler', ob_list_handlers(), true)
            || (ob_get_level() > 0 && ob_get_length() > 0)
            || !str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '')), 'gzip')
        ) {
            return $body;
        }

        $packed = gzencode($body, 6);

        if ($packed === false) {
            return $body;
        }

        header('Content-Encoding: gzip');
        header('Vary: Accept-Encoding');
        header('Content-Length: ' . strlen($packed));

        return $packed;
    }

    public static function ok(array $data = []): never
    {
        self::json(['ok' => true] + $data);
    }

    public static function error(string $message, int $status = 422, array $errors = []): never
    {
        self::json(['ok' => false, 'message' => $message, 'errors' => $errors], $status);
    }
}