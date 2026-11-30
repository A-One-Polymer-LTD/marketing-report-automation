<?php
declare(strict_types=1);

/**
 * Where things are on disk.
 *
 * Every file that needed the project root used to count directories
 * up from itself -- dirname(__DIR__, 2) from app/Services, one level
 * fewer from app/Core. That works exactly as long as nothing moves,
 * and it fails silently when something does: the count still resolves
 * to a real directory, just the wrong one, so a storage path quietly
 * becomes app/storage and the file is written where nobody looks for
 * it. There is no error to see. ReportRunner's attempt markers and
 * report-log.json, DigitalMedia's uploads and FacebookGraph's
 * encryption key were all pinned to app/Services' depth this way.
 *
 * So the count lives here, once. This is the only file in the project
 * whose own location is load-bearing, and it is in Core next to the
 * other things that do not move. Everything else asks.
 *
 * That is what makes the domain folders possible: a service can sit at
 * app/Domain/Reporting/ or app/Domain/Digital/Media/ or anywhere else
 * without its paths caring how deep it has ended up.
 */
final class Paths
{
    private static ?string $root = null;

    /**
     * The project root -- the folder holding app/, public/ and storage/.
     *
     * Resolved from this file: app/Core/Paths.php, so two levels up.
     * Cached because realpath-style resolution on every call is a
     * syscall for an answer that cannot change mid-request.
     */
    public static function root(): string
    {
        return self::$root ??= dirname(__DIR__, 2);
    }

    /**
     * Join a relative path onto a base, tolerating a leading slash.
     *
     * Callers write both 'media' and '/media' depending on what read
     * naturally where they were writing it, and neither should produce
     * a doubled separator.
     */
    private static function join(string $base, string $rel): string
    {
        $rel = ltrim($rel, '/\\');

        return $rel === '' ? $base : $base . '/' . $rel;
    }

    /** Inside app/: Data/bd_places.php, Units/Polymer/Config.php. */
    public static function app(string $rel = ''): string
    {
        return self::join(self::root() . '/app', $rel);
    }

    /** Inside storage/: uploads, keys, the report log, attempt markers. */
    public static function storage(string $rel = ''): string
    {
        return self::join(self::root() . '/storage', $rel);
    }

    /** Inside logs/, which sits beside app/ and outside the document root. */
    public static function logs(string $rel = ''): string
    {
        return self::join(self::root() . '/logs', $rel);
    }

    /**
     * Inside public/, the document root.
     *
     * Named webroot() rather than public() because a method called
     * public() reads as a visibility keyword at every call site even
     * though PHP allows it.
     */
    public static function webroot(string $rel = ''): string
    {
        return self::join(self::root() . '/public', $rel);
    }

    /** Inside database/: the numbered migrations and the schema. */
    public static function database(string $rel = ''): string
    {
        return self::join(self::root() . '/database', $rel);
    }

    /* ============================================================
       WHERE CLASSES LIVE

       The autoloader needs this, and so does the System check page,
       which lists what is installed against what the application
       expects. Two implementations of "search the domain folders"
       would drift the first time a folder was added -- the check page
       would report a class missing that the application loads
       perfectly well. So it is written once, here.
    ============================================================ */

    private static ?array $classRoots = null;
    private static ?array $classMap   = null;

    /**
     * Every folder a class file may sit in.
     *
     * Core and Platform hold the cross-cutting pieces; each folder
     * under Domain/ holds one business area; each folder under Units/
     * holds a single unit's own overrides. Discovered rather than
     * listed, so a new domain -- or a fifth business unit -- is found
     * without editing anything.
     */
    public static function classRoots(): array
    {
        return self::$classRoots ??= array_merge(
            [self::app('Core'), self::app('Platform')],
            glob(self::app('Domain') . '/*', GLOB_ONLYDIR) ?: [],
            glob(self::app('Units') . '/*', GLOB_ONLYDIR) ?: [],
            /* Each unit's own copies of the domain classes, which mirror
               the shared tree one level down: app/Units/Polymer/Domain/
               Activity/PolymerActivityService.php. */
            glob(self::app('Units') . '/*/Domain/*', GLOB_ONLYDIR) ?: []
        );
    }

    /**
     * Where one class lives, or null if it is not installed.
     *
     * Stat-per-root rather than a directory scan: this is the hot path
     * the autoloader takes for every unknown class name in a request,
     * including names that are not ours at all.
     */
    public static function classFile(string $class): ?string
    {
        foreach (self::classRoots() as $dir) {
            $path = $dir . '/' . $class . '.php';

            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * class name => absolute file, for everything installed.
     *
     * The scan the hot path above avoids. Only the check page asks for
     * it, and it asks once.
     *
     * $prefix is a unit's class prefix, and giving it matters: without
     * it this walks the roots in order and app/Domain comes before
     * app/Units, so it answers "ActivityService lives in app/Domain" --
     * which is false for a session whose autoloader resolved
     * PolymerActivityService and aliased it. A check page that reports
     * a file the application did not load is worse than no check page,
     * and it is the exact disagreement this helper exists to stop.
     * Pass Unit::current()?->classPrefix() to be told what the session
     * is really running.
     */
    public static function classMap(?string $prefix = null): array
    {
        if ($prefix === null && self::$classMap !== null) {
            return self::$classMap;
        }

        $map = [];

        foreach (self::classRoots() as $dir) {
            foreach (glob($dir . '/*.php') ?: [] as $file) {
                $name = basename($file, '.php');

                if (!isset($map[$name])) {
                    $map[$name] = $file;
                }
            }
        }

        /* The unit's own copy wins for the bare name, in the same order
           of preference the autoloader applies. */
        if ($prefix !== null && $prefix !== '') {
            foreach (array_keys($map) as $name) {
                if (str_starts_with($name, $prefix)) {
                    continue;
                }

                $own = self::classFile($prefix . $name);

                if ($own !== null) {
                    $map[$name] = $own;
                }
            }
        }

        ksort($map);

        return $prefix === null ? (self::$classMap = $map) : $map;
    }
}
