<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of ProductLine.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Asset\ProductLine.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetProductLine by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to ProductLine, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Product lines inside a business unit: Cement Sheet and Dura Roof.
 *
 * Two jobs, kept apart on purpose:
 *
 * READING -- which line the screens show. The switch in the header
 * sets it (?line=DURA_ROOF, ?line=all) and it is remembered per unit
 * in the session, so every page and every API call behind a page reads
 * the same slice until it is changed. sql() is the clause every query
 * on a split table adds next to its unit filter.
 *
 * WRITING -- which line a new record belongs to. forWrite() takes what
 * the form or the upload sent and REQUIRES it in a unit that has lines.
 * It never falls back to the header switch: a record filed under the
 * wrong line because somebody forgot which view they were in is
 * exactly the mistake this exists to prevent.
 *
 * A unit with no lines (every unit but Cement Sheet today) gets '1=1'
 * from sql() and NULL from forWrite(), and nothing anywhere asks.
 */
final class CementSheetProductLine
{
    private const SESSION_KEY = 'product_line';

    /** @var array<int, list<array>> lines per unit */
    private static array $cache = [];

    private static ?bool $installed = null;

    /** Set once per request from ?line=, so the switch works on any page or API call. */
    private static bool $readRequest = false;

    public static function installed(): bool
    {
        if (self::$installed !== null) {
            return self::$installed;
        }

        try {
            Database::pdo()->query('SELECT 1 FROM sbu_lines LIMIT 1');
            return self::$installed = true;
        } catch (Throwable) {
            return self::$installed = false;
        }
    }

    /** The active lines of a unit, in display order. */
    public static function all(?int $sbu = null): array
    {
        $sbu ??= Sbu::idOrNull();

        if ($sbu === null || $sbu === Sbu::HEAD_OFFICE || !self::installed()) {
            return [];
        }

        if (!isset(self::$cache[$sbu])) {
            $s = Database::pdo()->prepare(
                "SELECT id, sbu_id, code, name, short_name, accent
                 FROM sbu_lines WHERE sbu_id = ? AND status = 'ACTIVE'
                 ORDER BY sort_order, id");
            $s->execute([$sbu]);
            self::$cache[$sbu] = array_map(static function (array $r): array {
                $r['id'] = (int)$r['id'];
                $r['sbu_id'] = (int)$r['sbu_id'];
                return $r;
            }, $s->fetchAll());
        }

        return self::$cache[$sbu];
    }

    /** Does this unit split its records by line? */
    public static function enabled(?int $sbu = null): bool
    {
        return self::all($sbu) !== [];
    }

    /** A line of this unit, by id or by code ("DURA_ROOF", "dura-roof"). */
    public static function find(mixed $value, ?int $sbu = null): ?array
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }

        $v    = trim((string)$value);
        $code = strtoupper(str_replace(['-', ' '], '_', $v));

        foreach (self::all($sbu) as $line) {
            if ((ctype_digit($v) && $line['id'] === (int)$v)
                || $line['code'] === $code
                || strcasecmp($line['short_name'], $v) === 0
                || strcasecmp($line['name'], $v) === 0) {
                return $line;
            }
        }

        return null;
    }

    /* ============================================================
       READING
    ============================================================ */

    /** The line the screens are showing, or null for all of them. */
    public static function current(): ?int
    {
        $sbu = Sbu::idOrNull();

        if ($sbu === null || !self::enabled($sbu)) {
            return null;
        }

        if (!self::$readRequest && isset($_GET['line']) && session_status() === PHP_SESSION_ACTIVE) {
            self::$readRequest = true;
            $want = (string)$_GET['line'];
            $line = strtolower($want) === 'all' ? null : self::find($want, $sbu);
            $_SESSION[self::SESSION_KEY][$sbu] = $line['id'] ?? null;
        }

        $id = $_SESSION[self::SESSION_KEY][$sbu] ?? null;

        return $id !== null && self::find((int)$id, $sbu) ? (int)$id : null;
    }

    public static function currentRow(): ?array
    {
        $id = self::current();

        return $id !== null ? self::find($id) : null;
    }

    /**
     * The clause a query adds beside its unit filter.
     *
     *   "... WHERE " . Sbu::sql('a') . " AND " . CementSheetProductLine::sql('a')
     *
     * The id is an integer from the unit's own sbu_lines rows, never
     * anything from the request, so it is safe to concatenate.
     */
    public static function sql(string $alias = ''): string
    {
        $id = self::current();

        if ($id === null) {
            return '1=1';
        }

        return ($alias === '' ? 'line_id' : "{$alias}.line_id") . ' = ' . $id;
    }

    /** Same clause with a leading AND, for queries built by concatenation. */
    public static function and(string $alias = ''): string
    {
        return ' AND ' . self::sql($alias);
    }

    /** "Dura Roof", or the unit's name when nothing is selected -- for page titles and exports. */
    public static function label(): string
    {
        $row = self::currentRow();

        return $row ? (string)$row['short_name'] : '';
    }

    /* ============================================================
       WRITING
    ============================================================ */

    /**
     * The line a new or edited record belongs to.
     *
     * In a unit with lines the value is required and must be one of
     * the unit's own; in any other unit it is NULL whatever was sent.
     */
    public static function forWrite(mixed $value, string $what = 'record'): ?int
    {
        if (!self::enabled()) {
            return null;
        }

        if ($value === null || $value === '') {
            throw new InvalidArgumentException(
                'Choose ' . self::choices() . " for this {$what}.");
        }

        $line = self::find($value);

        if (!$line) {
            throw new InvalidArgumentException(
                'Unknown product line. Choose ' . self::choices() . '.');
        }

        return $line['id'];
    }

    /**
     * For an edit: a value that was sent must be valid, and one that
     * was not sent leaves the record's line as it is (null = no change).
     */
    public static function forUpdate(array $d, string $what = 'record'): ?int
    {
        if (!self::enabled() || !array_key_exists('line_id', $d)) {
            return null;
        }

        return self::forWrite($d['line_id'], $what);
    }

    /** "Cement Sheet or Dura Roof" */
    public static function choices(): string
    {
        $names = array_map(static fn(array $l): string => $l['short_name'], self::all());

        if (count($names) <= 1) {
            return $names[0] ?? 'a product line';
        }

        $last = array_pop($names);

        return implode(', ', $names) . ' or ' . $last;
    }

    /**
     * The required Cement Sheet / Dura Roof choice, drawn on the server
     * for forms that are part of the page's own HTML. The same markup
     * SeminarApp.linePicker() draws, so SeminarApp.lineValue() reads
     * both. Empty in a unit without lines.
     */
    public static function pickerHtml(string $name = 'line_id', ?int $selected = null,
                                      string $help = 'Required. Choose which line this belongs to.',
                                      string $label = 'Product line'): string
    {
        if (!self::enabled()) {
            return '';
        }

        $h = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

        $out = '<div class="line-pick-wrap" data-line-field="' . $h($name) . '">';
        if ($label !== '') {
            $out .= '<label class="form-label mb-1">' . $h($label) . ' <span class="text-danger">*</span></label>';
        }
        $out .= '<div class="line-pick" role="radiogroup">';
        foreach (self::all() as $l) {
            $out .= '<label style="--c:' . $h($l['accent']) . '"><input type="radio" name="' . $h($name)
                  . '" value="' . (int)$l['id'] . '"' . ($selected === $l['id'] ? ' checked' : '') . ' required> '
                  . $h($l['short_name']) . '</label>';
        }

        return $out . '</div><div class="form-text">' . $h($help) . '</div></div>';
    }

    /** Everything the front end needs: the lines, which is showing, whether to ask. */
    public static function meta(): array
    {
        return [
            'enabled' => self::enabled(),
            'lines'   => array_map(static fn(array $l): array => [
                'id' => $l['id'], 'code' => $l['code'], 'name' => $l['name'],
                'short_name' => $l['short_name'], 'accent' => $l['accent'],
            ], self::all()),
            'current' => self::current(),
        ];
    }
}
