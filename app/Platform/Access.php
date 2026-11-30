<?php
declare(strict_types=1);

/**
 * Who can see and do what. One place decides it.
 *
 * The system is cut into SECTIONS -- a page, or one part of a big page.
 * For each section a person has a level:
 *
 *    0 Hidden   not in their menu; the page and its data refuse them
 *    1 View     they can open it and read it
 *    2 Edit     they can add, change, import and delete
 *    3 Approve  edit, plus the approvals in that section
 *
 * Where the level comes from, in order:
 *
 *    1. A super admin has the top level everywhere in their own unit.
 *    2. Otherwise their ROLE says (Admin, Viewer, Sales admin, ...).
 *       The super admin makes and edits roles on the Roles & access page.
 *    3. A person can be given more or less than their role in any
 *       section ("extras"). That wins over the role.
 *
 * Designers, Head Office and market intelligence logins are not on the
 * grid: each is its own kind of account with fixed access, exactly as
 * before.
 *
 * Adding a page later: one line in SECTIONS, one Access::page('key') at
 * the top of the page, and its API paths in route(). Built-in roles fill
 * a section nobody has set from TEMPLATES, so Admin gets Edit and Viewer
 * gets View on a new page the day it ships; roles a super admin made
 * start Hidden there until they open it.
 */
final class Access
{
    public const NONE = 0;
    public const VIEW = 1;
    public const EDIT = 2;
    public const APPROVE = 3;

    public const LEVELS = [0 => 'Hidden', 1 => 'View', 2 => 'Edit', 3 => 'Approve'];

    /**
     * key => [label, group, highest level it has, what Edit / Approve mean there, page]
     *
     * The order here is the order on the roles page and in the menu.
     */
    public const SECTIONS = [
        'dashboard'     => ['Dashboard', 'Management', 1, '', 'dashboard.php'],
        'activities'    => ['Activities register', 'Register', 2, 'Edit: add, change, import and delete activities', 'activities.php'],
        'effectiveness' => ['Effectiveness & ROI', 'Register', 3, 'Edit: cohorts and margins · Approve: finance sign-off and the decision', 'effectiveness.php'],
        'assets'        => ['Assets', 'Register', 2, 'Edit: add, change, import and delete assets', 'assets.php'],
        'ooh'           => ['OOH & Signs', 'Register', 1, '', 'ooh.php'],
        'posm'          => ['POSM & Printed Material', 'Register', 1, '', 'posm.php'],
        'market_visit'  => ['Market Visit', 'Register', 2, 'Edit: write market visits and change your own', 'market-visit.php'],
        'map'           => ['Regional Map', 'Register', 2, 'Edit: pin territories to districts', 'map.php'],
        'calendar'      => ['Calendar', 'Planning and spend', 1, '', 'calendar.php'],
        'budget'        => ['Budget & Cost', 'Planning and spend', 2, 'Edit: the plan and budget grids, budget imports', 'budget.php'],
        'media_buying'  => ['Media Buying', 'Planning and spend', 2, 'Edit: add and change media records', 'media.php'],
        'digital'       => ['Plan & results', 'Digital Marketing', 2, 'Edit: the monthly plan, imports, linking Facebook posts', 'digital.php'],
        'digital_post'  => ['Create & Post', 'Digital Marketing', 3, 'Edit: write posts, use the AI, send for approval · Approve: approve and publish', 'digital.php#studio'],
        'digital_media' => ['Media library', 'Digital Marketing', 2, 'Edit: upload, link and delete pictures and videos', 'digital.php#media'],
        'digital_setup' => ['Setup', 'Digital Marketing', 2, 'Edit: Facebook Pages and the brand notes the AI writes from', 'digital.php#setup'],
        'sales'         => ['Sales Data', 'Sales', 2, 'Edit: add, import and map sales figures', 'sales.php'],
        'sales_feed'    => ['Sales feed & integration', 'Sales', 2, 'Edit: the keys and feeds that load sales automatically', 'sales-integration.php'],
        'gifts'         => ['Gifts & Stock', 'Operations', 2, 'Edit: items, stock moves, imports', 'gifts.php'],
        'designs'       => ['Design Approvals', 'Operations', 3, 'Edit: request, assign, upload, pay · Approve: approve or reject designs', 'designs.php'],
        'market_intel'  => ['Market Intelligence', 'Intelligence', 2, 'Edit: upload and correct market share', 'market-intel.php'],
        'copilot'       => ['Data Copilot', 'Intelligence', 2, 'View: ask questions · Edit: pin answers for everyone', 'copilot.php'],
        'templates'     => ['Upload Templates', 'Intelligence', 1, '', 'templates.php'],
        'admin_data'    => ['Data quality & imports', 'Admin & Data', 2, 'Edit: repairs, import history clean-up, aliases', 'admin.php'],
        'masters'       => ['Master data', 'Admin & Data', 2, 'Edit: divisions, territories, dealers, staff, vendors, heads', 'admin.php#masters'],
        'users'         => ['New registrations', 'Admin & Data', 3, 'View: see who is waiting · Approve: let them in', 'admin.php#users'],
        'exceptions'    => ['Exception Queue', 'Admin & Data', 2, 'Edit: confirm or dismiss flagged rows', 'exceptions.php'],
    ];

    /**
     * What a built-in role has in a section nobody has set.
     * '*' is every section; the section's own ceiling still applies.
     */
    public const TEMPLATES = [
        'ADMIN'       => ['*' => self::EDIT, 'users' => self::VIEW],
        'VIEWER'      => ['*' => self::VIEW, 'admin_data' => 0, 'masters' => 0, 'users' => 0, 'exceptions' => 0, 'sales_feed' => 0, 'digital_setup' => 0],
        'SALES_ADMIN' => ['sales' => self::EDIT, 'sales_feed' => self::EDIT, 'effectiveness' => self::VIEW, 'templates' => self::VIEW],
        'DIGITAL'     => ['dashboard' => self::VIEW, 'calendar' => self::VIEW, 'digital' => self::EDIT, 'digital_post' => self::EDIT,
                          'digital_media' => self::EDIT, 'digital_setup' => self::VIEW, 'designs' => self::EDIT, 'media_buying' => self::VIEW,
                          'templates' => self::VIEW],
        /* Before 022 has been run: an HOD keeps everything, approvals
           included, exactly as the system behaved until now. */
        'LEGACY_ADMIN' => ['*' => self::APPROVE],
    ];

    /** Pages, for the menu and the command palette. File => section(s). */
    public const PAGES = [
        'dashboard.php' => 'dashboard', 'activities.php' => 'activities', 'activity.php' => 'activities',
        'effectiveness.php' => 'effectiveness', 'assets.php' => 'assets', 'ooh.php' => 'ooh', 'posm.php' => 'posm', 'market-visit.php' => 'market_visit', 'map.php' => 'map',
        'calendar.php' => 'calendar', 'budget.php' => 'budget', 'media.php' => 'media_buying',
        'digital.php' => ['digital', 'digital_post', 'digital_media', 'digital_setup'],
        'sales.php' => 'sales', 'sales-integration.php' => 'sales_feed', 'gifts.php' => 'gifts', 'designs.php' => 'designs',
        'market-intel.php' => 'market_intel', 'copilot.php' => 'copilot', 'templates.php' => 'templates',
        'admin.php' => ['admin_data', 'masters', 'users'], 'exceptions.php' => 'exceptions',
    ];

    private static ?array $mine = null;
    private static ?bool $installed = null;
    private static array $roleCache = [];

    /* ============================================================
       WHAT KIND OF ACCOUNT
    ============================================================ */

    /** STAFF (on the grid), HO, DESIGNER or MARKET_INTEL. */
    public static function kind(?array $u = null): string
    {
        $u ??= Auth::user();
        return match ((string)($u['role_code'] ?? '')) {
            'HO' => 'HO',
            'DESIGNER' => 'DESIGNER',
            'MARKET_INTEL' => 'MARKET_INTEL',
            default => 'STAFF',
        };
    }

    /** A super admin of the unit this session is in. */
    public static function isSuper(?array $u = null): bool
    {
        $u ??= Auth::user();
        return $u && self::kind($u) === 'STAFF' && (int)($u['sbu_id'] ?? 0) !== Sbu::HEAD_OFFICE && !empty($u['is_super_admin']);
    }

    /** Head Office proper -- not a market intelligence login reading as it. */
    public static function isHeadOffice(): bool
    {
        return Sbu::isGroup() && (Auth::user()['role_code'] ?? '') === 'HO';
    }

    /** Whether 022 has been run. Until then everything works as it used to. */
    public static function installed(): bool
    {
        if (self::$installed === null) {
            try {
                self::$installed = (bool)Database::pdo()->query("SHOW TABLES LIKE 'access_roles'")->fetchColumn();
            } catch (Throwable) {
                self::$installed = false;
            }
        }
        return self::$installed;
    }

    /* ============================================================
       LEVELS
    ============================================================ */

    /** Every section at 0. */
    public static function none(): array
    {
        return array_fill_keys(array_keys(self::SECTIONS), self::NONE);
    }

    /** Every section at its ceiling. */
    public static function all(): array
    {
        return array_map(static fn($s) => $s[2], self::SECTIONS);
    }

    /** A built-in role's levels where nobody has set them. NULL code = all hidden. */
    public static function template(?string $code): array
    {
        if ($code === 'SUPER_ADMIN') return self::all();
        $t = self::TEMPLATES[$code ?? ''] ?? [];
        $out = [];
        foreach (self::SECTIONS as $k => $s) {
            $out[$k] = min($s[2], (int)($t[$k] ?? $t['*'] ?? 0));
        }
        /* Market Visit is for everybody in the unit: each person writes the
           markets they went to. Open (Edit) in every role unless the role
           says otherwise; a super admin can lower it on Roles & access. */
        if (!isset($t['market_visit'])) {
            $out['market_visit'] = self::SECTIONS['market_visit'][2];
        }
        return $out;
    }

    /** A role's levels: what was saved, the template for the rest. */
    public static function roleLevels(?string $code, array $saved): array
    {
        if ($code === 'SUPER_ADMIN') return self::all();
        $out = self::template($code);
        foreach ($saved as $k => $lvl) {
            if (isset($out[$k])) $out[$k] = max(0, min(self::SECTIONS[$k][2], (int)$lvl));
        }
        return $out;
    }

    /** The current person's levels, worked out once per request. */
    public static function levels(): array
    {
        if (self::$mine !== null) return self::$mine;
        $u = Auth::user();
        return self::$mine = $u ? self::levelsFor($u) : self::none();
    }

    /** Anybody's levels, from their users row (u.* plus role_code). */
    public static function levelsFor(array $u, ?array $role = null, ?array $extras = null): array
    {
        $kind = self::kind($u);
        $group = (int)($u['sbu_id'] ?? 0) === Sbu::HEAD_OFFICE;

        if ($kind === 'DESIGNER') return self::none();

        /* Head Office looking at one unit (Sbu::view) reads that unit as
           a viewer inside it would: every page and report, nothing to
           change. Two sections stay shut -- new registrations, which
           Head Office decides on its own People page, and the sales
           feed, which is where a unit's connection keys are made. */
        if (($kind === 'HO' || ($kind === 'MARKET_INTEL' && $group)) && Sbu::isLens()
            && (int)($u['id'] ?? 0) === (int)(Auth::user()['id'] ?? -1)) {
            $out = array_fill_keys(array_keys(self::SECTIONS), self::VIEW);
            $out['users'] = $out['sales_feed'] = self::NONE;
            return $out;
        }

        if ($kind === 'HO' || ($kind === 'MARKET_INTEL' && $group)) {
            /* Head Office reaches two unit pages, read-only, and sets up
               every unit's Facebook Pages. Its own pages are separate. */
            $out = self::none();
            foreach (['digital', 'digital_post', 'digital_media', 'market_intel'] as $k) $out[$k] = self::VIEW;
            $out['digital_setup'] = $kind === 'HO' ? self::EDIT : self::VIEW;
            if ($kind === 'MARKET_INTEL') $out['market_intel'] = self::EDIT;
            return $out;
        }

        if ($kind === 'MARKET_INTEL') {
            $out = self::template('VIEWER');
            $out['market_intel'] = self::EDIT;
            return $out;
        }

        if (!empty($u['is_super_admin'])) return self::all();

        if (!self::installed()) {
            return self::template(in_array($u['role_code'] ?? '', ['ADMIN', 'DIVISION'], true) ? 'LEGACY_ADMIN' : 'VIEWER');
        }

        $role ??= self::roleOf($u);
        $out = self::roleLevels($role['code'] ?? null, $role['perms'] ?? []);
        foreach ($extras ?? self::extras((int)$u['id']) as $k => $lvl) {
            if (isset($out[$k])) $out[$k] = max(0, min(self::SECTIONS[$k][2], (int)$lvl));
        }
        return $out;
    }

    public static function level(string $key): int
    {
        return self::levels()[$key] ?? self::NONE;
    }

    /** At least $min in this section -- or in any of them, for a list. */
    public static function can(string|array $keys, int $min = self::VIEW): bool
    {
        foreach ((array)$keys as $k) {
            if (self::level($k) >= $min) return true;
        }
        return false;
    }

    /** Refuse unless can(). An API call gets JSON; a page gets a plain refusal. */
    public static function need(string|array $keys, int $min = self::VIEW): void
    {
        if (self::can($keys, $min)) return;
        self::refuse(self::refusal($keys, $min));
    }

    public static function refusal(string|array $keys, int $min): string
    {
        $k = ((array)$keys)[0];
        $what = self::name($k);
        $has = max(array_map(static fn($x) => self::level($x), (array)$keys));
        if (Sbu::isLens()) {
            return $has === self::NONE
                ? "Head Office does not open $what from inside a unit."
                : 'Head Office sees ' . Sbu::name() . ' read-only, so nothing can be changed from here.';
        }
        return match (true) {
            $has === self::NONE => "You don't have access to $what. Ask your unit's super admin if you need it.",
            $min >= self::APPROVE => "You can't approve in $what. Ask your unit's super admin if you should.",
            $min >= self::EDIT => "You can view $what but not change it. Ask your unit's super admin if you need to.",
            default => "You don't have access to $what. Ask your unit's super admin if you need it.",
        };
    }

    /** A section's name as people know it: "Digital Marketing → Setup". */
    public static function name(string $k): string
    {
        [$label, $group] = self::SECTIONS[$k] ?? [$k, ''];
        return in_array($group, ['Digital Marketing', 'Admin & Data'], true) ? "$group → $label" : $label;
    }

    public static function refuse(string $message): never
    {
        $api = str_ends_with((string)($_SERVER['SCRIPT_NAME'] ?? ''), 'api.php')
            || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if ($api) {
            Response::error($message, 403);
        }
        http_response_code(403);
        exit(e($message));
    }

    /* ============================================================
       PAGES AND THE MENU
    ============================================================ */

    /**
     * The top of every unit page. Signs the person in, sends designers
     * and Head Office where they belong, and sends anyone who may not
     * open this page to the first page they may.
     */
    public static function page(string|array $keys, bool $groupToo = false): void
    {
        Auth::requireLogin();
        $kind = self::kind();

        if ($kind === 'DESIGNER') {
            header('Location: /designer.php');
            exit;
        }
        if (Sbu::isGroup() && !$groupToo) {
            header('Location: /head-office/dashboard.php');
            exit;
        }
        if (self::can($keys, self::VIEW)) return;

        $home = self::home();
        if ($home !== null && basename(parse_url($home, PHP_URL_PATH) ?: '') !== basename((string)($_SERVER['SCRIPT_NAME'] ?? ''))) {
            header('Location: ' . $home);
            exit;
        }

        http_response_code(403);
        $name = e((string)(Auth::user()['full_name'] ?? ''));
        exit('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>No access yet</title><body style="font-family:system-ui,sans-serif;max-width:520px;margin:12vh auto;padding:0 16px;color:#1f2937">'
            . "<h1 style=\"font-size:1.3rem\">No pages yet, $name</h1>"
            . '<p>Your account is approved, but your role does not open any page yet. Ask your unit\'s super admin to give you access on the Roles &amp; access page.</p>'
            . '<p><a href="/logout.php">Sign out</a></p></body>');
    }

    /** May open this page file. */
    public static function pageAllowed(string $file): bool
    {
        $file = basename($file);
        if ($file === 'roles.php') return self::canManage();
        if (!isset(self::PAGES[$file])) return true;
        return self::can(self::PAGES[$file], self::VIEW);
    }

    /** The first page this person may open, or NULL for none. */
    public static function home(): ?string
    {
        $kind = self::kind();
        if ($kind === 'DESIGNER') return '/designer.php';
        if (Sbu::isGroup()) return $kind === 'MARKET_INTEL' ? '/market-intel.php' : '/head-office/dashboard.php';
        /* The dashboard if they have it; else where they work (the first
           page they can change); else the first page they can read. */
        if (self::can('dashboard')) return '/dashboard.php';
        foreach ([self::EDIT, self::VIEW] as $min) {
            foreach (self::PAGES as $file => $keys) {
                if ($file !== 'activity.php' && self::can($keys, $min)) return '/' . $file;
            }
        }
        return null;
    }

    /**
     * For a Head Office account: which unit it is looking at (0 = the
     * group) and the units it can switch to. NULL for everyone else.
     * The browser uses it to keep every link and request in that unit
     * and to draw the bar that says so.
     */
    public static function lens(): ?array
    {
        $u = Auth::user();
        if (!$u || !in_array(self::kind($u), ['HO', 'MARKET_INTEL'], true)
            || (int)($u['sbu_id'] ?? 0) !== Sbu::HEAD_OFFICE) {
            return null;
        }
        return [
            'unit'  => Sbu::isLens() ? Sbu::id() : 0,
            'units' => array_map(static fn(array $s): array => [
                'id'     => (int)$s['id'],
                'name'   => (string)$s['name'],
                'short'  => (string)($s['short_name'] ?: $s['name']),
                'accent' => (string)$s['accent'],
            ], Sbu::operating()),
        ];
    }

    /** What the browser needs to hide what the person cannot use. */
    public static function forJs(): array
    {
        $pages = [];
        foreach (array_keys(self::PAGES) as $file) {
            if (self::pageAllowed($file)) $pages[] = '/' . $file;
        }
        if (self::canManage()) $pages[] = '/roles.php';
        return ['levels' => self::levels(), 'super' => self::isSuper(), 'pages' => $pages, 'lens' => self::lens()];
    }

    /* ============================================================
       API ROUTES

       Every API path belongs to a section. A read needs View there, a
       write needs Edit, and the approvals need Approve. A path used by
       several pages lists every section it serves: any one is enough.
       NULL = anyone signed in (the session itself, shared lists such as
       divisions and dealers, the downloadable templates).
    ============================================================ */

    /** @return array{0: array, 1: int}|null|false  false = not mapped */
    public static function route(string $method, string $path, array $body = []): array|null|false
    {
        $read = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
        $s = explode('/', $path);
        $a = $s[0] ?? '';
        $b = $s[1] ?? '';
        $c = $s[2] ?? '';
        $L = $read ? self::VIEW : self::EDIT;
        $id = ctype_digit($b);

        /* Inline "add a new one" from the operational pages. */
        $inline = ['masters', 'activities', 'assets', 'designs', 'gifts', 'media_buying', 'budget', 'sales'];
        $imports = ['activity' => 'activities', 'asset' => 'assets', 'plan_target' => 'budget',
                    'design' => 'designs', 'gift' => 'gifts', 'sales' => 'sales'];
        $importAny = ['admin_data', 'activities', 'assets', 'budget', 'designs', 'gifts', 'sales'];

        switch ($a) {
            case 'me': case 'meta': case 'template': case 'templates': case 'access':
                return null;   /* access/* checks canManage() itself */

            case 'master':
                if ($read) return $path === 'master/divisions/all' ? [['masters'], self::VIEW] : null;
                return match (true) {
                    in_array($b, ['vendors'], true) && $c === '' => [['masters', 'media_buying', 'activities'], self::EDIT],
                    in_array($b, ['trade-partners', 'territories', 'staff'], true) && $c === '' => [$inline, self::EDIT],
                    $b === 'design-heads' && $c === '' => [['masters', 'designs'], self::EDIT],
                    $b === 'activity-types' && $c === '' => [['masters', 'media_buying', 'budget'], self::EDIT],
                    $b === 'asset-types' && $c === '' => [['masters', 'assets'], self::EDIT],
                    default => [['masters'], self::EDIT],
                };

            case 'activities':
            case 'activities.csv':
                if ($a === 'activities.csv') return [['activities'], self::VIEW];
                if ($read && $b === 'deleted') return [['activities'], self::EDIT];
                if ($read && $id && $c !== '') return [['activities', 'effectiveness', 'sales'], self::VIEW];
                if ($read) return [['activities', 'gifts', 'media_buying', 'ooh', 'calendar', 'budget', 'dashboard', 'effectiveness'], self::VIEW];
                return [['activities', 'media_buying'], self::EDIT];

            case 'assets':
                return $read ? [['assets', 'ooh', 'dashboard'], self::VIEW] : [['assets'], self::EDIT];

            case 'metrics':
                return [match ($b) {
                    'overview' => ['dashboard', 'budget'],
                    'years' => ['dashboard', 'copilot'],
                    'map-districts' => ['map', 'dashboard'],
                    'budget-heads' => ['budget', 'media_buying'],
                    'ooh-split' => ['ooh'],
                    'budget' => ['budget', 'dashboard'],
                    'trend' => ['dashboard', 'media_buying'],
                    'calendar-months', 'calendar' => ['calendar'],
                    'assets' => ['assets', 'dashboard'],
                    'boost', 'media' => ['media_buying'],
                    'elements' => ['dashboard', 'gifts', 'ooh'],
                    default => ['dashboard'],
                }, self::VIEW];

            case 'map':
                return [['map'], $L];
            case 'media':
                return [['media_buying'], $L];
            case 'data-quality':
                return [['admin_data', 'dashboard', 'exceptions'], self::VIEW];
            case 'repairs':
            case 'aliases':
                return [['admin_data'], $L];

            case 'exceptions':
                if (in_array($b, ['confirm', 'candidates'], true)) return [['exceptions', 'activities', 'assets'], $L];
                return [['exceptions'], $L];

            case 'imports':
                if (in_array($b, ['analyse', 'preview', 'commit'], true) && !$read) {
                    $k = $imports[(string)($body['target_entity'] ?? 'activity')] ?? null;
                    return [$k ? [$k] : ['admin_data'], self::EDIT];
                }
                if ($b === 'read' || $b === 'shapes' || $b === 'options') return [$importAny, $L];
                if ($id && !$read) return [['admin_data'], self::EDIT];
                return [$importAny, self::VIEW];

            case 'summary':
                return [[$b === 'assets' ? 'assets' : 'activities'], self::VIEW];

            case 'users':
                if ($b === 'approve') return [['users'], self::APPROVE];
                return [['users'], self::VIEW];   /* users/super checks SuperAdmins itself */

            case 'gifts':
                return [['gifts'], $L];

            case 'designs':
                /* A comment or "please change it" is ordinary work; only
                   approving or rejecting a design is an approval. */
                if ($id && $c === 'decide') {
                    return [['designs'], in_array((string)($body['decision'] ?? ''), ['APPROVED', 'REJECTED'], true) ? self::APPROVE : self::EDIT];
                }
                return [['designs'], $L];

            case 'sales-feed':
            case 'sales-integration':
                return [['sales_feed'], $L];

            case 'sales':
                if ($b === 'bases') return [['sales', 'sales_feed'], $L];
                if ($b === 'vs-spend') return [['sales', 'dashboard'], self::VIEW];
                return [['sales'], $L];

            case 'sales-daily':
                if ($b === 'bases') return [['sales', 'sales_feed'], $L];
                return [['sales', 'dashboard', 'effectiveness'], self::VIEW];

            case 'plan':
            case 'budget':
                return [['budget'], $L];

            case 'copilot':
                return [['copilot'], ($read || $b === 'ask') ? self::VIEW : self::EDIT];

            case 'roi':
                if ($id && in_array($c, ['approve', 'decision'], true)) return [['effectiveness'], self::APPROVE];
                return [['effectiveness'], $L];

            case 'mi':
                return [['market_intel'], $L];

            case 'dm':
                return self::dmRoute($read, $b, $c);
        }

        return false;
    }

    /** Digital Marketing: four parts of one page. */
    private static function dmRoute(bool $read, string $b, string $c): array
    {
        $all = ['digital', 'digital_post', 'digital_media', 'digital_setup'];
        $L = $read ? self::VIEW : self::EDIT;

        if ($b === 'meta') return [$all, self::VIEW];
        if ($b === 'studio') {
            if (!$read && $c === 'decide') return [['digital_post'], self::APPROVE];
            return [['digital_post'], $L];
        }
        if ($b === 'ai') {
            return in_array($c, ['caption', 'image'], true) ? [['digital_post'], self::EDIT] : [['digital'], self::EDIT];
        }
        if ($b === 'media') {
            if ($read) return [['digital_media', 'digital_post'], self::VIEW];
            if ($c === 'delete') return [['digital_media'], self::EDIT];
            return [['digital_media', 'digital_post'], self::EDIT];
        }
        if ($b === 'fb' && in_array($c, ['connect', 'disconnect', 'sync'], true)) return [['digital_setup'], self::EDIT];
        if ($b === 'fb' && $c === 'tick') return [$all, self::VIEW];   /* posts what is due, re-reads stale numbers */
        if ($b === 'setup') {
            if ($read && $c === 'studio') return [['digital_setup', 'digital_post'], self::VIEW];
            return [['digital_setup'], $L];
        }
        return [['digital'], $L];
    }

    /** The gate at the top of api.php. */
    public static function gate(string $method, string $path, array $body = []): void
    {
        $kind = self::kind();
        if ($kind === 'DESIGNER') return;   /* api.php sends designers to their own routes first */

        $r = self::route($method, $path, $body);
        if ($r === null) return;
        if ($r === false) {
            error_log("Access: API path '$method $path' belongs to no section -- add it to Access::route().");
            if (self::isSuper() || self::isHeadOffice()) return;
            Response::error('That action is not open to your role.', 403);
        }
        self::need($r[0], $r[1]);
    }

    /* ============================================================
       ROLES, PEOPLE, EXTRAS -- reading
    ============================================================ */

    /** A person's role: from access_role_id, else the default for their account. */
    public static function roleOf(array $u): array
    {
        $rid = (int)($u['access_role_id'] ?? 0);
        $key = $rid ? "id:$rid" : 'code:' . (int)$u['sbu_id'] . ':' . self::defaultCode($u);
        if (isset(self::$roleCache[$key])) return self::$roleCache[$key];

        $pdo = Database::pdo();
        if ($rid) {
            $st = $pdo->prepare('SELECT id, code, name FROM access_roles WHERE id = ? AND sbu_id = ?');
            $st->execute([$rid, (int)$u['sbu_id']]);
        } else {
            $st = $pdo->prepare('SELECT id, code, name FROM access_roles WHERE sbu_id = ? AND code = ?');
            $st->execute([(int)$u['sbu_id'], self::defaultCode($u)]);
        }
        $role = $st->fetch() ?: ['id' => null, 'code' => self::defaultCode($u), 'name' => ''];
        $role['perms'] = $role['id'] ? self::savedPerms((int)$role['id']) : [];
        return self::$roleCache[$key] = $role;
    }

    /** Where a person lands with no role picked: Admin for an HOD login, else Viewer. */
    public static function defaultCode(array $u): string
    {
        if (!empty($u['is_super_admin'])) return 'SUPER_ADMIN';
        return in_array($u['role_code'] ?? '', ['ADMIN', 'DIVISION'], true) ? 'ADMIN' : 'VIEWER';
    }

    public static function savedPerms(int $roleId): array
    {
        $st = Database::pdo()->prepare('SELECT section, level FROM access_role_perms WHERE role_id = ?');
        $st->execute([$roleId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    public static function extras(int $userId): array
    {
        if (!self::installed()) return [];
        $st = Database::pdo()->prepare('SELECT section, level FROM access_user_perms WHERE user_id = ?');
        $st->execute([$userId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * People in a unit with at least $min in a section -- for example
     * who approves Facebook posts. Approved, active staff logins only.
     */
    public static function peopleWith(int $sbu, string $key, int $min): array
    {
        $out = [];
        foreach (self::staff($sbu) as $u) {
            $lv = self::levelsFor($u);
            if (($lv[$key] ?? 0) >= $min) $out[] = $u;
        }
        return $out;
    }

    /** A unit's approved, active staff (the people on the grid). */
    public static function staff(int $sbu): array
    {
        $st = Database::pdo()->prepare(
            "SELECT u.*, r.role_code, r.role_name
               FROM users u JOIN roles r ON r.id = u.role_id
              WHERE u.sbu_id = ? AND u.status = 'ACTIVE' AND u.approval_status = 'APPROVED'
                AND r.role_code IN ('ADMIN', 'DIVISION', 'VIEWER')
              ORDER BY u.full_name");
        $st->execute([$sbu]);
        return $st->fetchAll();
    }

    /* ============================================================
       WHO MANAGES ROLES
    ============================================================ */

    /** May manage roles and people: Head Office for any unit, a super admin for their own. */
    public static function canManage(?int $sbu = null): bool
    {
        if (!self::installed() || !Auth::user()) return false;
        if (self::isHeadOffice()) return $sbu === null || ($sbu !== Sbu::HEAD_OFFICE && Sbu::find($sbu) !== null);
        return self::isSuper() && ($sbu === null || $sbu === Sbu::id());
    }

    /** Forget what was worked out this request (after a change). */
    public static function flush(): void
    {
        self::$mine = null;
        self::$roleCache = [];
    }
}