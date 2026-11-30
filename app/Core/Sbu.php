<?php
declare(strict_types=1);

/**
 * The business unit a request belongs to.
 *
 * One database holds all four units. What keeps them apart is that
 * every business row carries sbu_id, every read filters on it, and
 * every write is checked against it by a trigger in the database.
 *
 * This class is the single place the unit is decided. It is resolved
 * from the signed-in user's own row -- never from a form field, a
 * query string or anything else the browser can set. If that were not
 * true, ?sbu_id=2 would be all it took.
 *
 * It fails closed. id() throws rather than returning a default,
 * because a query that quietly falls back to unit 1 is worse than one
 * that stops: the first shows the wrong company's numbers to someone
 * who has no way of knowing they are wrong.
 */
final class Sbu
{
    /** The unit id reserved for Head Office. Owns no business rows. */
    public const HEAD_OFFICE = 5;

    private static ?int   $id   = null;
    private static ?array $row  = null;
    private static ?array $all  = null;

    /** Head Office is looking at one unit through its own screens. */
    private static bool   $lens = false;

    /** Used only if the sbu table is not there yet, mid-deploy. */
    private const FALLBACK = [
        'id'          => 1,
        'code'        => 'A1POLYMER',
        'name'        => 'A1 Polymer',
        'short_name'  => 'A1 Polymer',
        'logo_file'   => 'a1-logo.png',
        'accent'      => '#0b4ea2',
        'code_prefix' => 'AP',
    ];

    /* ============================================================
       SETTING IT
    ============================================================ */

    /**
     * Bind this request to a unit.
     *
     * Called from Auth::user() with the unit on the user's own row, and
     * from registration with the unit the applicant picked -- the one
     * moment a person legitimately names a unit, because they do not
     * have an account yet.
     *
     * Also hands the id to MySQL as @app_sbu_id, which is what the
     * sbu_bi_/sbu_bu_/sbu_bd_ triggers check every insert, update and
     * delete against. Reads are scoped by the application; writes are
     * scoped by the database, so a forgotten clause cannot put one
     * unit's row into another unit's books.
     */
    public static function apply(int $id): void
    {
        if ($id < 1) {
            throw new RuntimeException('Invalid business unit.');
        }

        if (self::$id === $id) {
            return;
        }

        self::$id  = $id;
        self::$row = null;

        Database::sbu($id);
    }

    /**
     * Head Office looking at one operating unit, read-only.
     *
     * Head Office may already read every unit. This narrows what it
     * reads to ONE of them, so that unit's own pages -- dashboard,
     * registers, reports -- work for a Head Office person exactly as
     * they do for a viewer inside the unit. It gives nothing new: it is
     * the same data Head Office sees on its own pages, one unit at a
     * time.
     *
     * The session is bound to the unit exactly as a viewer's is, reads
     * and the database's own unit guard alike, so every page behaves as
     * it does for the unit's own people -- including the background work
     * a viewer's open page drives (the scheduled-post publisher), which
     * would otherwise half-finish against a guard set to another unit.
     *
     * What keeps it read-only is Access: the session has View and
     * nothing more in every section, so the API refuses every add,
     * change, import, approval and delete, and no screen offers one.
     *
     * Only Auth::user() calls this, and only for a Head Office account.
     */
    public static function view(int $id): void
    {
        if ($id === self::HEAD_OFFICE || self::find($id) === null) {
            throw new RuntimeException('That business unit was not found.');
        }

        self::$id   = $id;
        self::$row  = null;
        self::$lens = true;

        Database::sbu($id);
    }

    /** Is this a Head Office session viewing one unit? */
    public static function isLens(): bool
    {
        return self::$lens;
    }

    /* ============================================================
       READING IT
    ============================================================ */

    public static function id(): int
    {
        if (self::$id === null) {
            throw new RuntimeException(
                'No business unit for this request. Sign in again.'
            );
        }

        return self::$id;
    }

    public static function idOrNull(): ?int
    {
        return self::$id;
    }

    /** The unit's own row: name, logo, accent, code prefix. */
    public static function current(): array
    {
        if (self::$row !== null) {
            return self::$row;
        }

        $found = self::find(self::id());

        return self::$row = $found ?? self::FALLBACK;
    }

    public static function find(int $id): ?array
    {
        foreach (self::all() as $unit) {
            if ((int)$unit['id'] === $id) {
                return $unit;
            }
        }

        return null;
    }

    /** Every active unit, for the registration and sign-in pickers. */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }

        try {
            $rows = Database::pdo()->query(
                "SELECT id, code, name, short_name, logo_file, accent, code_prefix
                 FROM sbu WHERE status = 'ACTIVE' ORDER BY sort_order, name"
            )->fetchAll();
        } catch (Throwable $e) {
            /* Before the migration has run there is no sbu table. The
               app still has to open. */
            $rows = [self::FALLBACK];
        }

        return self::$all = $rows ?: [self::FALLBACK];
    }

    public static function name(): string
    {
        return (string)self::current()['name'];
    }

    /** The Anwar Group mark, shown beside every unit's own. */
    public const GROUP_LOGO = '/assets/img/anwars-logo.png';

    private static ?string $groupHash = null;
    private static array $isGroupCache = [];

    /**
     * Is this logo the Anwar Group mark itself?
     *
     * Head Office has no mark of its own: ho-logo.png and
     * anwars-logo.png are byte-for-byte the same file -- same MD5,
     * same 112,727 bytes. Every screen that draws the unit logo beside
     * the group logo therefore drew the same artwork twice for Head
     * Office, which reads as a mistake because it is one.
     *
     * The test is on the file's contents, not on the unit's id.
     * Hardcoding "hide it for Head Office" would be shorter and would
     * be wrong the day Head Office is given its own artwork -- it
     * would then hide a logo that should show. Comparing what is
     * actually in the two files keeps working either way, and catches
     * any other unit pointed at the group mark later.
     *
     * Size is checked before hashing, so a unit with its own artwork
     * costs one stat() and no read.
     */
    public static function isGroupMark(string $webPath): bool
    {
        if ($webPath === '' || $webPath === self::GROUP_LOGO) {
            return $webPath === self::GROUP_LOGO;
        }

        if (isset(self::$isGroupCache[$webPath])) {
            return self::$isGroupCache[$webPath];
        }

        $root  = Paths::webroot();
        $group = $root . self::GROUP_LOGO;
        $file  = $root . $webPath;

        if (!is_file($group) || !is_file($file)) {
            return self::$isGroupCache[$webPath] = false;
        }

        if (filesize($file) !== filesize($group)) {
            return self::$isGroupCache[$webPath] = false;
        }

        self::$groupHash ??= md5_file($group);

        return self::$isGroupCache[$webPath] = (md5_file($file) === self::$groupHash);
    }

    /**
     * Should this unit's own mark be drawn beside the group mark?
     *
     * False only when the two would be the same picture.
     */
    public static function hasOwnMark(): bool
    {
        return !self::isGroupMark(self::logo());
    }

    /**
     * The web path to this unit's mark.
     *
     * The stored filename and the file on disk have drifted apart
     * before: the sbu table said cement-logo.png while the file was
     * cement-logo.jpeg, and three of five units rendered a broken
     * image with nothing anywhere to say why. Concatenating a column
     * onto a directory assumes the two were kept in step by hand, and
     * they were not.
     *
     * So the name is treated as a stem, and the extension is whatever
     * is actually there. If nothing is, the group mark stands in --
     * a wrong logo is a smaller failure than a broken one, and the
     * mismatch is written to the error log so it gets fixed rather
     * than hidden.
     */
    private const LOGO_DIR = '/assets/img/units/';

    /** Tried in order. Put the ones we actually ship first. */
    private const LOGO_EXTENSIONS = ['png', 'jpeg', 'jpg', 'webp', 'svg', 'gif'];

    /** The mark used when a unit's own file cannot be found at all. */
    private const LOGO_FALLBACK = '/assets/img/a1-logo.png';

    private static array $logoCache = [];

    public static function logo(): string
    {
        return self::logoFor(self::current());
    }

    /** The same resolution for any unit row, not just the current one. */
    public static function logoFor(array $unit): string
    {
        $stored = trim((string)($unit['logo_file'] ?? ''));

        if ($stored === '') {
            return self::LOGO_FALLBACK;
        }

        if (isset(self::$logoCache[$stored])) {
            return self::$logoCache[$stored];
        }

        /* public/ is the document root; this file is app/Core/. */
        $root = Paths::webroot();
        $dir  = $root . self::LOGO_DIR;

        /* Reject anything that could climb out of the logo folder. A
           filename comes from the database rather than a request, but
           a path traversal in a column is still a path traversal. */
        $name = basename($stored);

        if ($name !== $stored) {
            return self::$logoCache[$stored] = self::LOGO_FALLBACK;
        }

        /* 1. Exactly what the column says. */
        if (is_file($dir . $name)) {
            return self::$logoCache[$stored] = self::LOGO_DIR . $name;
        }

        /* 2. The same stem with whatever extension is really there. */
        $stem = pathinfo($name, PATHINFO_FILENAME);

        foreach (self::LOGO_EXTENSIONS as $extension) {
            if (is_file($dir . $stem . '.' . $extension)) {
                error_log(
                    "sbu.logo_file says '{$name}' but the file on disk is "
                    . "'{$stem}.{$extension}'. Serving the real file; fix the "
                    . 'column so the two agree.'
                );

                return self::$logoCache[$stored] = self::LOGO_DIR . $stem . '.' . $extension;
            }
        }

        error_log("No logo file found for '{$name}' in public" . self::LOGO_DIR);

        return self::$logoCache[$stored] = self::LOGO_FALLBACK;
    }

    public static function accent(): string
    {
        return (string)self::current()['accent'];
    }

    /** AP-RET-001 rather than a RET-001 that exists four times. */
    public static function prefix(): string
    {
        return (string)self::current()['code_prefix'];
    }

    /* ============================================================
       SCOPING QUERIES

       Reads have to carry the filter themselves. These two helpers
       exist so it is written the same way everywhere and shows up in
       a grep as one word.
    ============================================================ */

    /**
     * A fragment for a WHERE list, with its parameter appended.
     *
     *   $where[] = Sbu::where('a', $params);
     */
    public static function where(string $alias, array &$params): string
    {
        /* Head Office reads every unit, so there is no unit to bind.
           The clause still has to be returned -- callers rely on the
           position -- but it must not consume a parameter, or every
           bound value after it lands one place to the left. */
        if (self::isGroup()) {
            return '1=1';
        }

        $params[] = self::id();

        return $alias === ''
            ? 'sbu_id = ?'
            : "{$alias}.sbu_id = ?";
    }

    /**
     * The same filter as a literal fragment, for queries built by
     * concatenation rather than by binding. The value is an integer
     * held in the session, never anything from a request.
     */
    public static function sql(string $alias = ''): string
    {
        if (self::isGroup()) {
            return '1=1';
        }

        return ($alias === '' ? 'sbu_id' : "{$alias}.sbu_id") . ' = ' . self::id();
    }

    /**
     * A Head Office session: one that reads across all four operating
     * units.
     *
     * Reads only. An HO session still carries its own id in
     * @app_sbu_id, so the guard triggers refuse every write against a
     * row owned by units 1-4. Head Office cannot alter another unit's
     * data even if a page were written that tried to.
     */
    public static function isGroup(): bool
    {
        return self::$id === self::HEAD_OFFICE;
    }

    /** The four operating units, for the group reports. */
    public static function operating(): array
    {
        return array_values(array_filter(
            self::all(),
            static fn(array $unit): bool => (int)$unit['id'] !== self::HEAD_OFFICE
        ));
    }

    /**
     * The same thing for a query that is being concatenated rather
     * than built from an array:
     *
     *   $sql .= Sbu::and('a', $params);
     */
    public static function and(string $alias, array &$params): string
    {
        return ' AND ' . self::where($alias, $params);
    }

    /**
     * The check that belongs on everything fetched by id.
     *
     * A list page filters; a detail page usually does not, and
     * /activity.php?id=812 is the shortest path there is to another
     * unit's record. Anything loaded by primary key goes through here.
     */
    public static function own(mixed $row, string $what = 'record'): array
    {
        if (self::isGroup() && is_array($row) && isset($row['sbu_id'])) {
            return $row;
        }

        if (!is_array($row) || !isset($row['sbu_id'])
            || (int)$row['sbu_id'] !== self::id()) {
            throw new RuntimeException("That {$what} was not found.");
        }

        return $row;
    }

    /** For tests and for the sign-out path. */
    public static function reset(): void
    {
        self::$id   = null;
        self::$row  = null;
        self::$lens = false;
    }
}