<?php
declare(strict_types=1);

require_once __DIR__ . '/Core/Paths.php';
require_once __DIR__ . '/Core/Env.php';

Env::load(Paths::root() . '/.env');


/* ============================================================
   TIMEZONE
============================================================ */

date_default_timezone_set((string)Env::get('APP_TIMEZONE', 'Asia/Dhaka'));


/* ============================================================
   ERROR DISPLAY
   Always report; only ever display in debug.
============================================================ */

error_reporting(E_ALL);
ini_set('display_errors', Env::bool('APP_DEBUG', false) ? '1' : '0');

/*
 * Where PHP writes its warnings and notices.
 *
 * cPanel's default drops an `error_log` file next to the script that
 * warned -- inside public/, where the web server serves it. 6,000
 * lines of file paths, user ids and stack traces were downloadable by
 * anyone who guessed the name. Everything goes to logs/ instead, which
 * sits beside app/ and outside the document root. .htaccess also
 * refuses to serve any file called error_log, in case a host resets
 * this.
 */
ini_set('log_errors', '1');
$logDir = Paths::logs();
/* Made on first use, so a fresh install -- or a server where the folder
   was never created -- does not quietly fall back to public/error_log. */
if (!is_dir($logDir)) {
    @mkdir($logDir, 0750, true);
}
if (is_dir($logDir) && is_writable($logDir)) {
    ini_set('error_log', $logDir . '/php-error.log');
}


/* ============================================================
   SESSION
============================================================ */

$https = Env::bool('APP_HTTPS', false)
    || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

$sessionCookieDays = max(1, Env::int('SESSION_COOKIE_DAYS', 365));
$sessionLifetime   = $sessionCookieDays * 86400;

ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

session_name((string)Env::get('SESSION_NAME', 'seminar_mgmt_session'));

session_set_cookie_params([
    'lifetime' => $sessionLifetime,
    'path'     => '/',
    'domain'   => '',
    'secure'   => $https,
    'httponly' => true,
    'samesite' => 'Lax',
]);

/* The sales feed authenticates with a key, not a login, and cron runs
   from the command line: neither needs (or should create) a session. */
if (session_status() !== PHP_SESSION_ACTIVE && !defined('SALES_FEED_REQUEST') && !defined('NO_SESSION_REQUEST') && PHP_SAPI !== 'cli') {
    session_start();
}


/* ============================================================
   LIBRARIES

   Bootstrap, the icons, the chart library, the Excel reader and the
   fonts. Each is served from this site's own public/assets/vendor
   folder when the file is there, and from its public CDN when it is
   not. So:

     - uploading the vendor folder makes pages load from one server
       (no extra connections to four other sites) and lets the
       security policy below stop trusting those sites;
     - a file that is missing, or was never uploaded, costs speed but
       breaks nothing.
============================================================ */

final class Lib
{
    /** name => [CDN address, other files our own copy needs beside it] */
    private const FILES = [
        'bootstrap.min.css'       => ['https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css', []],
        'bootstrap.bundle.min.js' => ['https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js', []],
        'bootstrap-icons.min.css' => ['https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css',
                                      ['fonts/bootstrap-icons.woff2']],
        'chart.umd.min.js'        => ['https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js', []],
        'xlsx.full.min.js'        => ['https://cdn.sheetjs.com/xlsx-0.20.3/package/dist/xlsx.full.min.js', []],
        'inter.css'               => ['https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap',
                                      ['fonts/inter-latin.woff2', 'fonts/inter-latin-ext.woff2']],
        'hind-siliguri.css'       => ['https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@500;700&display=swap',
                                      ['fonts/hind-siliguri-bengali-500.woff2', 'fonts/hind-siliguri-bengali-700.woff2',
                                       'fonts/hind-siliguri-latin-500.woff2', 'fonts/hind-siliguri-latin-700.woff2']],
    ];

    private static array $local = [];

    private static function dir(): string
    {
        return dirname(__DIR__) . '/public/assets/vendor/';
    }

    /** Is our own copy there, complete? */
    public static function local(string $name): bool
    {
        if (isset(self::$local[$name])) {
            return self::$local[$name];
        }

        $ok = isset(self::FILES[$name]);

        foreach ($ok ? array_merge([$name], self::FILES[$name][1]) : [] as $file) {
            /* An empty file is an upload that was cut short. */
            if (!is_file(self::dir() . $file) || filesize(self::dir() . $file) < 200) {
                $ok = false;
                break;
            }
        }

        return self::$local[$name] = $ok;
    }

    /** The address a page should load it from. */
    public static function url(string $name): string
    {
        if (self::local($name)) {
            return '/assets/vendor/' . $name . '?v=' . filemtime(self::dir() . $name);
        }

        return self::FILES[$name][0] ?? '';
    }

    /** The outside sites still needed, for the security policy: [site => true]. */
    public static function hosts(): array
    {
        $hosts = [];

        foreach (self::FILES as $name => [$cdn]) {
            if (self::local($name)) {
                continue;
            }

            $host = 'https://' . parse_url($cdn, PHP_URL_HOST);
            $hosts[$host] = true;

            /* Google's stylesheet pulls the font files from a second site. */
            if ($host === 'https://fonts.googleapis.com') {
                $hosts['https://fonts.gstatic.com'] = true;
            }
        }

        return $hosts;
    }
}


/* ============================================================
   SECURITY HEADERS
============================================================ */

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

/*
 * Once a browser has reached this site over HTTPS, it must never go
 * back to plain HTTP for it -- not for a typed address, not for an old
 * bookmark. Six months. Only sent on a secure request, and only when
 * .env says the site is HTTPS (APP_HTTPS=true), so a local copy on
 * http://localhost is left alone.
 */
if (Env::bool('APP_HTTPS', false) && !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=15552000');
}

/*
 * What a page may load, and from where.
 *
 * The outside sites are listed only while a library still comes from
 * them (Lib::hosts). With the vendor folder uploaded the list is empty
 * and the page trusts this server alone: a script injected from
 * anywhere else is refused by the browser.
 */
$cdn = Lib::hosts();
$on  = static fn(string ...$hosts): string => implode('', array_map(
    static fn(string $h): string => isset($cdn[$h]) ? ' ' . $h : '', $hosts
));

header(
    "Content-Security-Policy: "
    . "default-src 'self'; "
    . "script-src 'self' 'unsafe-inline'" . $on('https://cdn.jsdelivr.net', 'https://cdn.sheetjs.com') . "; "
    . "style-src 'self' 'unsafe-inline'" . $on('https://cdn.jsdelivr.net', 'https://fonts.googleapis.com') . "; "
    . "font-src 'self' data:" . $on('https://cdn.jsdelivr.net', 'https://fonts.gstatic.com') . "; "
    /* https: images so a designer's proof link (a Drive thumbnail, an
       uploaded JPG) can be shown as a picture, not just a link. */
    . "img-src 'self' data: blob: https:; "
    /* Videos from the media library, and blob: so a video picked for
       upload can be previewed (and its cover frame drawn) before it is sent. */
    . "media-src 'self' blob:; "
    /* Google Drive / Docs / Figma / Canva / YouTube previews of design
       work, embedded on the design pages. Nothing else can be framed. */
    . "frame-src https://drive.google.com https://docs.google.com https://www.figma.com https://www.canva.com https://www.youtube.com; "
    /* Dev tools fetch .map files from the CDNs when the console is open.
       Harmless, but blocking them fills the console with red lines that
       look like real errors and hide the ones that are. */
    . "connect-src 'self'" . $on('https://cdn.jsdelivr.net', 'https://cdn.sheetjs.com') . "; "
    /* No plug-ins, ever. */
    . "object-src 'none'; "
    . "frame-ancestors 'self'; "
    . "base-uri 'self'; "
    . "form-action 'self'"
);
unset($cdn, $on);


/* ============================================================
   CORE  —  load order matters: helpers before CSRF::field(),
   Database before Auth.
============================================================ */

foreach (['Database', 'Response', 'Validator', 'Audit'] as $file) {
    require_once __DIR__ . "/Core/{$file}.php";
}

require_once __DIR__ . '/Support/helpers.php';
require_once __DIR__ . '/Core/CSRF.php';
require_once __DIR__ . '/Core/Sbu.php';
require_once __DIR__ . '/Core/Auth.php';


/* ============================================================
   SERVICES  —  autoloaded on first use
============================================================ */

spl_autoload_register(function (string $class): void {
    /*
     * Where a class might live.
     *
     * This was one folder -- app/Services, 56 files flat -- and the
     * loader knew one path. The domain folders mean a class can now sit
     * under any of a dozen roots, so the loader is told the shape of the
     * tree instead: Core and Platform for the cross-cutting pieces,
     * every folder under Domain/ for the business ones, every folder
     * under Units/ for a unit's own overrides.
     *
     * The roots are discovered rather than listed, so adding a domain --
     * or a fifth business unit -- needs no edit here. Built once and
     * kept, because this function runs for every unknown class name in
     * the request, not only for ours.
     */
    /*
     * A unit's own copy comes first.
     *
     * Each operating unit keeps full copies of the domain classes in
     * its own folder, named for it: Polymer's activity logic is
     * PolymerActivityService in app/Units/Polymer/Domain/Activity. If
     * such a file exists for the unit this request belongs to, it is
     * loaded and aliased to the bare name, so the 522 call sites that
     * say ActivityService:: reach this unit's copy without one of them
     * being rewritten.
     *
     * Falling through to the shared class in app/Domain is deliberate
     * and is what a Head Office session gets: HO aggregates all four
     * units in one request, so it cannot be bound to any single one.
     * Aliasing is per-request and per-name, and the other units'
     * classes stay reachable by their own full names, which is how the
     * group pages read four units at once.
     *
     * The guard matters. This function is called for every unknown
     * class, including Unit and UnitProfile themselves -- and asking
     * Unit::current() while resolving Unit would call this function
     * again, for ever. It also keeps the whole mechanism out of the
     * way during bootstrap, before any session is bound.
     */
    static $resolving = false;

    if (!$resolving) {
        $resolving = true;

        try {
            $prefix = Unit::current()?->classPrefix();

            if ($prefix !== null && $prefix !== '') {
                $own = Paths::classFile($prefix . $class);

                if ($own !== null) {
                    require_once $own;
                    class_alias($prefix . $class, $class);

                    return;
                }
            }
        } catch (Throwable) {
            /* No session, no sbu table yet, no profile: all of them mean
               "no unit override", and none of them is a reason to fail
               to load a class the shared tree has. */
        } finally {
            $resolving = false;
        }
    }

    $path = Paths::classFile($class);

    if ($path !== null) {
        require_once $path;
        return;
    }

    /*
     * A missing file used to surface as PHP's own "Class not found",
     * which the API turned into "Unexpected server error." — a sentence
     * that tells nobody anything. So a class this autoloader is
     * responsible for says plainly that it is absent.
     *
     * The list is explicit, and has to be.
     *
     * An autoloader is asked about EVERY unknown class, including ones
     * it does not own. clean_text() probes class_exists('Normalizer')
     * to see whether the intl extension is present — a question that
     * expects "no" for an answer. Throwing on any capitalised name
     * turned that harmless probe into a fatal error and broke every
     * import on a server without intl.
     *
     * Guessing by name would repeat the same mistake in a subtler form.
     *
     * BaseChangeService is deliberately NOT on this list, even though it
     * is one of ours. Effectiveness & ROI asks for it with
     * class_exists('BaseChangeService') so that a server without the file
     * loses the base-change handling and keeps its ROI screen. Listing it
     * here would turn that question into a fatal error and take the whole
     * page down instead -- the opposite of what the guard is for.
     */
    $ours = [
        'ActivityService', 'AssetService', 'MasterService', 'MetricsService',
        'ResolveService', 'ImportService', 'ShapeService', 'PlanService',
        'SalesService', 'GiftService', 'DesignService', 'CopilotService', 'PosmService',
        'BudgetService', 'TemplateService', 'SummaryService', 'MapService', 'SalesFeedService', 'SalesAnalyticsService',
        'XlsxReader', 'XlsxWriter',
        'RoiService', 'RoiMath', 'MarginService', 'TerritoryRoiService', 'TerritoryRepairService',
        'DailySalesService', 'MediaService', 'SalesIntegrationService', 'SalesLinkService', 'SalesPullService',
        'DesignerService', 'MarketIntelService', 'MarketForecast', 'MarketTemplate',
        'DigitalService', 'DigitalMedia', 'DigitalTemplate', 'DigitalSync', 'DigitalAI', 'DigitalStudio',
        'SessionLog',
        'Mailer', 'ReportData', 'ReportMail', 'ReportRunner', 'ProductLine',
    ];

    if (in_array($class, $ours, true)) {
        throw new RuntimeException(
            "$class is missing. The loader looked for {$class}.php under "
            . 'app/Core, app/Platform, app/Domain/* and app/Units/* — '
            . 'put it in the folder for its domain and reload.'
        );
    }
});


/* ============================================================
   THE WEEKLY REPORT, WITHOUT A SCHEDULER

   BT-Panel would normally hold a Sunday task, but its port is not
   reachable from outside the building. So the application watches
   the clock itself: the first page load on or after Sunday 11:00,
   in a week that has not been sent, fires the run in a process of
   its own and carries on rendering the page it was asked for.

   And every day after, until it has gone. Checking only on Sunday
   made the whole thing depend on somebody opening the site that
   day; an empty Sunday meant the week was never reported, with
   nothing in any log, because nothing had failed.

   app/cron/facebook.php already works this way -- "catches up
   whenever someone opens Digital Marketing" -- so this is the house
   pattern rather than a new idea.

   On the other six and a half days it is two integer comparisons.
   The day and hour are checked before anything touches a file, and
   nothing here can stop a page rendering: a failure is logged and
   swallowed, because a report that did not send is not a reason to
   show somebody an error instead of their dashboard.
============================================================ */

if (PHP_SAPI !== 'cli' && ((int)date('w') !== 0 || (int)date('G') >= 11)) {
    try {
        ReportRunner::maybeRunOnSchedule();
    } catch (Throwable $e) {
        error_log('Weekly report self-trigger: ' . $e->getMessage());
    }
}