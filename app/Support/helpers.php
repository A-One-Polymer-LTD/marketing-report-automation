<?php
declare(strict_types=1);

function e(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function display_dt(?string $v): string
{
    if (!$v) {
        return '—';
    }
    return (new DateTimeImmutable($v, new DateTimeZone('Asia/Dhaka')))->format('d M Y h:i A');
}

function display_date(?string $v): string
{
    if (!$v) {
        return '—';
    }
    return (new DateTimeImmutable($v))->format('d M Y');
}

function json_body(): array
{
    /* Read once: php://input can only be read once on some SAPIs, and
       a big import body is decoded more than once per request. */
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $raw = file_get_contents('php://input') ?: '';

    /*
     * Big imports arrive gzip-compressed (app.js does it in the browser
     * for any body over a few hundred KB). A 20,000-row sheet is ~15 MB
     * of JSON and about 1 MB compressed, which fits under any host's
     * post_max_size. A custom header rather than Content-Encoding, so
     * no web server tries to be helpful with it on the way in.
     */
    if (strtolower((string)($_SERVER['HTTP_X_BODY_ENCODING'] ?? '')) === 'gzip' && $raw !== '') {
        /* Capped, so a small compressed body cannot expand without limit. */
        $inflated = @gzdecode($raw, 150 * 1024 * 1024);
        if ($inflated === false) {
            throw new InvalidArgumentException('The upload arrived damaged (could not be decompressed). Try again.');
        }
        $raw = $inflated;
    }

    if ($raw === '' && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        throw new InvalidArgumentException(
            'The upload is larger than this server accepts in one go (post_max_size = '
            . ini_get('post_max_size') . '). Reload the page so the browser compresses it, '
            . 'or ask the host to raise post_max_size.'
        );
    }

    $data = json_decode($raw, true);

    if (!is_array($data)) {
        throw new InvalidArgumentException('Invalid JSON request body.');
    }

    return $cache = $data;
}

function current_user(): array
{
    $u = Auth::user();

    if (!$u) {
        throw new RuntimeException('Authentication required.');
    }

    return $u;
}

function role_is(string ...$roles): bool
{
    $u = Auth::user();
    return $u && in_array($u['role_code'], $roles, true);
}

function super_admin(): bool
{
    $u = Auth::user();
    return $u && (bool)$u['is_super_admin'];
}

function flash(string $type, string $message): void
{
    $_SESSION['flash_messages'] ??= [];
    $_SESSION['flash_messages'][] = ['type' => $type, 'message' => $message];
}

function consume_flash(): array
{
    $messages = $_SESSION['flash_messages'] ?? [];
    unset($_SESSION['flash_messages']);
    return is_array($messages) ? $messages : [];
}


/* ============================================================
   MONEY
============================================================ */

function money(mixed $v, int $dp = 2): string
{
    return number_format((float)$v, $dp, '.', ',');
}

function taka(mixed $v): string
{
    return 'Tk ' . money($v);
}

/** Money that may genuinely not be on record. Zero and unknown differ. */
function money_or_dash(mixed $v): string
{
    return $v === null || $v === '' ? '—' : money($v);
}


/* ============================================================
   TEXT NORMALISATION

   One definition, used by the alias resolver, the Excel importer
   and the duplicate check alike. If these ever disagree, the same
   spelling resolves one way on import and another in the UI.
============================================================ */

function clean_text(string $value): string
{
    if (class_exists('Normalizer')) {
        $normalized = \Normalizer::normalize($value, \Normalizer::FORM_C);

        if ($normalized !== false) {
            $value = $normalized;
        }
    }

    $value = (string)preg_replace('/[\p{Z}\s]+/u', ' ', $value);

    return trim($value);
}

function norm_key(string $key): string
{
    return strtolower((string)preg_replace('/[^a-z0-9]+/i', '', trim($key)));
}

/**
 * The comparison form stored in value_aliases.raw_normalised.
 *
 * Punctuation is folded to a single space, because it carries no
 * identifying information and the tracker is not consistent about it.
 * 'Dhaka-East', 'Dhaka East' and 'Dhaka  East' are one division; before
 * this they were three, and 148 rows of one real import failed for a
 * region that was on the master list the whole time under a hyphen.
 *
 * Case and accents were already folded. This only adds punctuation, so
 * anything that matched before still matches.
 */
function compare_key(string $value): string
{
    $clean = clean_text($value);

    $lower = function_exists('mb_strtolower')
        ? mb_strtolower($clean, 'UTF-8')
        : strtolower($clean);

    /* Hyphens, slashes, dots, commas, ampersands, brackets -> space.
       Letters, digits and marks in any script are kept, so Bangla
       names survive this untouched. */
    $folded = preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', $lower);

    return trim((string)preg_replace('/\s+/u', ' ', (string)$folded));
}

/** Normalise a whole spreadsheet row's headers in one pass. */
function norm_row(array $row): array
{
    $out = [];

    foreach ($row as $key => $value) {
        $out[norm_key((string)$key)] = is_scalar($value) ? clean_text((string)$value) : '';
    }

    return $out;
}

/** First non-empty value among a set of header aliases. */
function pick(array $row, array $aliases): string
{
    foreach ($aliases as $alias) {
        $key = norm_key((string)$alias);

        if (isset($row[$key]) && clean_text((string)$row[$key]) !== '') {
            return clean_text((string)$row[$key]);
        }
    }

    return '';
}


/* ============================================================
   CODE GENERATION

   PLB-RAJ-2026-0043 — readable, sortable, and unique per year
   and division. Generated inside the same transaction as the
   insert so two simultaneous saves cannot collide.
============================================================ */

function next_sequence(PDO $pdo, string $table, string $column, string $prefix): string
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX($column, '-', -1) AS UNSIGNED)), 0)
         FROM $table
         WHERE $column LIKE ?
         FOR UPDATE"
    );

    $stmt->execute([$prefix . '-%']);

    $next = ((int)$stmt->fetchColumn()) + 1;

    return sprintf('%s-%04d', $prefix, $next);
}