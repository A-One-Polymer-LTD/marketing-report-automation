<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of FacebookGraph.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Digital\FacebookGraph.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetFacebookGraph by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to FacebookGraph, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Facebook, spoken to directly -- no n8n in between.
 *
 * Each Page keeps its own access token (dm_pages.token_enc), pasted once
 * in Digital Marketing -> Setup -> Connect Facebook. With it the system:
 *
 *   posts      approved posts from Create & Post -- straight away when
 *              approved, and on time when scheduled (the cron job, or
 *              the next time anyone opens Digital Marketing)
 *   reads      every post of the last 35 days with its reach, views,
 *              reactions, comments, shares and clicks, and the Page's
 *              day-by-day numbers -- into the same tables n8n used to
 *              fill, so every screen shows them unchanged
 *
 * Connecting: the person pastes a token from Graph API Explorer. It can
 * be their own (user) token or a Page token. A user token is first made
 * long-lived (when FB_APP_ID and FB_APP_SECRET are in .env), then every
 * Page set up in Setup is looked up with it; each Page's own token is
 * kept. A Page token made from a long-lived user token does not expire.
 * Partial access is enough: "Content" lets it post, "Insights" lets it
 * read the numbers. Full admin is not needed.
 *
 * The token is stored encrypted (AES-256-GCM). The key is
 * storage/keys/facebook.key, made on first use -- or FB_TOKEN_KEY in
 * .env. Lose the key and the saved tokens cannot be read: connect again.
 * A token never goes to the browser, to n8n, or into a log.
 *
 * For tests, FB_GRAPH_BASE points at a stand-in for graph.facebook.com.
 */
final class CementSheetFacebookGraph
{
    public const POST_METRICS = ['post_total_media_view_unique', 'post_media_view', 'post_clicks', 'post_video_views'];
    public const PAGE_METRICS = ['page_total_media_view_unique', 'page_media_view', 'page_post_engagements',
                                 'page_daily_follows_unique', 'page_daily_unfollows_unique'];
    private const POST_FIELDS = 'id,created_time,message,permalink_url,full_picture,status_type,attachments{media_type},shares,'
                              . 'comments.summary(true).limit(0),reactions.summary(true).limit(0)';
    private const WINDOW_DAYS = 35;

    /** What the token must carry, and what each one is for. */
    public const NEEDED = [
        'pages_manage_posts' => 'posting',
        'pages_read_engagement' => 'likes, comments and shares',
        'pages_read_user_content' => 'reading the Page\'s posts',
        'read_insights' => 'reach and views',
        'pages_show_list' => 'finding the Pages',
    ];

    private static ?bool $installed = null;

    /** Whether 023 has been run. */
    public static function installed(): bool
    {
        if (self::$installed === null) {
            try {
                self::$installed = (bool)Database::pdo()->query("SHOW COLUMNS FROM dm_pages LIKE 'token_enc'")->fetchColumn();
            } catch (Throwable) {
                self::$installed = false;
            }
        }
        return self::$installed;
    }

    private static function need(): void
    {
        if (!self::installed()) throw new RuntimeException('Run database/023_facebook_direct.sql in phpMyAdmin first.');
    }

    /* ============================================================
       TALKING TO FACEBOOK
    ============================================================ */

    public static function graph(): string
    {
        return rtrim((string)(Env::get('FB_GRAPH_BASE', '') ?: 'https://graph.facebook.com'), '/') . '/' . CementSheetDigitalSync::GRAPH_VERSION;
    }

    /**
     * One Graph API call. $path is relative ("123/feed") or a full "next"
     * link Facebook handed back. Throws FacebookError with Meta's words.
     */
    public static function call(string $method, string $path, array $params = [], ?string $token = null, int $timeout = 60): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('This server has no curl, so it cannot reach Facebook. Ask the host to enable the PHP curl extension.');
        $full = preg_match('~^https?://~i', $path) === 1;
        $url = $full ? $path : self::graph() . '/' . ltrim($path, '/');
        if ($token !== null && !($full && str_contains($url, 'access_token='))) $params['access_token'] = $token;

        $ch = curl_init();
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15,
                 CURLOPT_HTTPHEADER => ['Accept: application/json']];
        if ($method === 'GET') {
            $opts[CURLOPT_URL] = $params ? $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params) : $url;
        } else {
            $opts[CURLOPT_URL] = $url;
            $opts[CURLOPT_CUSTOMREQUEST] = $method;
            $opts[CURLOPT_POSTFIELDS] = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) throw new FacebookError('Could not reach Facebook: ' . $err, 0);
        $j = json_decode((string)$raw, true);
        if (!is_array($j)) throw new FacebookError('Facebook answered with something that is not JSON (HTTP ' . $http . ').', 0);
        if (isset($j['error'])) {
            $e = $j['error'];
            throw new FacebookError(self::explain((string)($e['message'] ?? 'Facebook refused the request'), (int)($e['code'] ?? 0)),
                (int)($e['code'] ?? 0), (int)($e['error_subcode'] ?? 0));
        }
        return $j;
    }

    /** Meta's message, with what to do about it. */
    private static function explain(string $msg, int $code): string
    {
        $appLacks = (bool)preg_match('/are not available|requires the \'?[a-z_]+\'? permission/i', $msg);
        $hint = match (true) {
            $appLacks => ' -- the Meta app does not give this permission yet. developers.facebook.com -> your app -> Dashboard -> "Manage everything on your Page" -> Customize -> Add it (pages_manage_posts, pages_read_engagement, pages_read_user_content, read_insights). Then make the token again in Graph API Explorer with them ticked, and connect again in Setup.',
            $code === 190 => ' -- Facebook no longer accepts this token (it expired, the person changed their password, or lost access to the Page). Connect again in Setup.',
            in_array($code, [10, 200, 3], true) || ($code >= 200 && $code < 300) => ' -- the token is missing a permission or a Page task. Make the token again with every permission ticked, and check the person has Content and Insights on the Page.',
            $code === 368 => ' -- Facebook has temporarily blocked posting from this account.',
            $code === 4 || $code === 17 || $code === 32 || $code === 613 => ' -- Facebook\'s rate limit. It clears by itself; the next run tries again.',
            default => '',
        };
        return mb_substr($msg . ($code ? " (code $code)" : '') . $hint, 0, 900);
    }

    /** Every item of a list call, following Facebook's "next" links. */
    private static function all(string $path, array $params, string $token, int $maxPages = 10): array
    {
        $out = [];
        $r = self::call('GET', $path, $params, $token, 120);
        $out = array_merge($out, (array)($r['data'] ?? []));
        for ($i = 1; $i < $maxPages && !empty($r['paging']['next']); $i++) {
            $r = self::call('GET', (string)$r['paging']['next'], [], $token, 120);
            $out = array_merge($out, (array)($r['data'] ?? []));
        }
        return $out;
    }

    /* ============================================================
       KEEPING THE TOKEN LOCKED
    ============================================================ */

    private static function key(): string
    {
        /* Both sealing and unsealing come through here, so one test
           covers connecting, posting and syncing alike. Without it the
           miss surfaces as "Call to undefined function openssl_decrypt()"
           in the sync log -- true, but it reads like a bug in this file
           rather than a PHP build missing an extension. */
        if (!function_exists('openssl_encrypt')) {
            throw new RuntimeException('This server\'s PHP has no openssl, so a Facebook token cannot be locked away or read back. '
                . 'Ask the host to enable the PHP openssl extension for the version this site runs on -- and for the one the cron job '
                . 'runs on too, which is often a different build.');
        }
        $env = trim((string)Env::get('FB_TOKEN_KEY', ''));
        if ($env !== '') {
            $k = base64_decode($env, true);
            return ($k !== false && strlen($k) === 32) ? $k : hash('sha256', $env, true);
        }
        $dir = Paths::storage('keys');
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        $file = $dir . '/facebook.key';
        if (!is_file($file)) {
            @file_put_contents($file, base64_encode(random_bytes(32)));
            @chmod($file, 0600);
        }
        $k = base64_decode(trim((string)@file_get_contents($file)), true);
        if ($k === false || strlen($k) !== 32) {
            throw new RuntimeException('No key to lock Facebook tokens with. Make the storage/ folder writable, or set FB_TOKEN_KEY in .env.');
        }
        return $k;
    }

    private static function seal(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $c = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($c === false) throw new RuntimeException('Could not lock the token (openssl).');
        return 'v1:' . base64_encode($iv . $tag . $c);
    }

    private static function unseal(?string $enc): ?string
    {
        if (!$enc || !str_starts_with($enc, 'v1:')) return null;
        $b = base64_decode(substr($enc, 3), true);
        if ($b === false || strlen($b) < 29) return null;
        $p = openssl_decrypt(substr($b, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
        return $p === false ? null : $p;
    }

    private static function tokenOf(array $page): string
    {
        $t = self::unseal($page['token_enc'] ?? null);
        if ($t === null) throw new FacebookError('The saved token for ' . $page['name'] . ' cannot be read (the key in storage/keys changed). Connect Facebook again in Setup.', 190);
        return $t;
    }

    /* ============================================================
       CONNECTING
    ============================================================ */

    /** The Pages this person may connect: their unit's, or (Head Office) every unit's or one unit's. */
    private static function scopePages(?int $asked): array
    {
        $sql = "SELECT * FROM dm_pages WHERE platform = 'FACEBOOK'";
        $args = [];
        if (!Sbu::isGroup()) { $sql .= ' AND sbu_id = ?'; $args[] = Sbu::id(); }
        elseif ($asked) { $sql .= ' AND sbu_id = ?'; $args[] = $asked; }
        $st = Database::pdo()->prepare($sql . ' ORDER BY sbu_id, name');
        $st->execute($args);
        $out = [];
        foreach ($st->fetchAll() as $p) {
            if (CementSheetDigitalSync::canManagePages((int)$p['sbu_id'])) $out[(string)$p['page_id']] = $p;
        }
        return $out;
    }

    /** A user token made long-lived, when the app's ID and secret are in .env. */
    private static function extend(string $token): array
    {
        $id = trim((string)Env::get('FB_APP_ID', ''));
        $secret = trim((string)Env::get('FB_APP_SECRET', ''));
        if ($id === '' || $secret === '') return [$token, false];
        try {
            $r = self::call('GET', 'oauth/access_token', ['grant_type' => 'fb_exchange_token', 'client_id' => $id,
                'client_secret' => $secret, 'fb_exchange_token' => $token], null, 30);
            if (!empty($r['access_token'])) return [(string)$r['access_token'], true];
        } catch (FacebookError) {
            /* A Page token, or a token from another app: use it as it is. */
        }
        return [$token, false];
    }

    /** When a token expires: [unix time or 0 for never or null for unknown, scopes]. */
    private static function expiry(string $token): array
    {
        $id = trim((string)Env::get('FB_APP_ID', ''));
        $secret = trim((string)Env::get('FB_APP_SECRET', ''));
        try {
            $r = self::call('GET', 'debug_token', ['input_token' => $token], $id && $secret ? $id . '|' . $secret : $token, 30);
            $d = (array)($r['data'] ?? []);
            return [isset($d['expires_at']) ? (int)$d['expires_at'] : null, (array)($d['scopes'] ?? [])];
        } catch (FacebookError) {
            return [null, []];
        }
    }

    /**
     * Paste a token, connect every Page it reaches.
     *
     * @return array{who:string, long_lived:bool, pages:array, warning:?string}
     */
    public static function connect(?int $asked, string $token): array
    {
        self::need();
        $token = preg_replace('/\s+/', '', $token) ?? '';
        if (!preg_match('/^[A-Za-z0-9_\-|.]{40,2000}$/', $token)) {
            throw new InvalidArgumentException('That does not look like a Facebook token. Copy the whole token from Graph API Explorer -- it starts with EAA.');
        }
        $pages = self::scopePages($asked);
        if (!$pages) throw new RuntimeException('Add the Facebook Pages first (name and Page ID, under Facebook Pages below), then connect.');

        [$token, $long] = self::extend($token);
        /* Which permissions the token really carries: a permission the Meta
           app does not have is left out silently when the token is made, and
           only shows up later as a refused post. Say so now instead. */
        [, $scopes] = self::expiry($token);
        $missing = $scopes ? array_values(array_diff(array_keys(self::NEEDED), $scopes)) : [];
        $me = self::call('GET', 'me', ['fields' => 'id,name'], $token, 30);
        $meId = (string)($me['id'] ?? '');

        $found = [];
        $why = [];
        if (isset($pages[$meId])) {
            /* A Page's own token. */
            $found[$meId] = ['token' => $token, 'tasks' => null];
            $who = 'the Page token of ' . ($me['name'] ?? $meId);
        } else {
            $who = (string)($me['name'] ?? 'this account');
            foreach (self::all('me/accounts', ['fields' => 'id,name,access_token,tasks', 'limit' => 100], $token) as $a) {
                $pid = (string)($a['id'] ?? '');
                if (isset($pages[$pid]) && !empty($a['access_token'])) $found[$pid] = ['token' => (string)$a['access_token'], 'tasks' => $a['tasks'] ?? null];
            }
            /* Pages reached through a business portfolio are not always in me/accounts: ask each one. */
            foreach ($pages as $pid => $row) {
                $pid = (string)$pid;   /* a numeric key comes back as an int */
                if (isset($found[$pid])) continue;
                try {
                    $r = self::call('GET', $pid, ['fields' => 'id,name,access_token,tasks'], $token, 30);
                    if (!empty($r['access_token'])) $found[$pid] = ['token' => (string)$r['access_token'], 'tasks' => $r['tasks'] ?? null];
                    else $why[$pid] = 'This account has no task on the Page.';
                } catch (FacebookError $e) {
                    $why[$pid] = 'This account cannot reach the Page -- ask whoever manages it for Content and Insights access, then connect again. Facebook said: ' . $e->getMessage();
                }
            }
        }

        $pdo = Database::pdo();
        $save = $pdo->prepare('UPDATE dm_pages SET token_enc = ?, token_set_by = ?, token_set_at = NOW(), token_tasks = ?,
                                      token_expires_at = ?, token_error = NULL, last_error = NULL WHERE id = ?');
        $soon = false;
        $report = [];
        foreach ($pages as $pid => $row) {
            $pid = (string)$pid;
            if (!isset($found[$pid])) {
                $report[] = ['id' => (int)$row['id'], 'name' => $row['name'], 'page_id' => (string)$pid, 'connected' => !empty($row['token_enc']),
                             'now' => false, 'note' => $why[$pid] ?? 'This account cannot reach the Page. Ask its manager for Content and Insights access.'];
                continue;
            }
            [$exp] = self::expiry($found[$pid]['token']);
            if ($exp && $exp < time() + 7 * 86400) $soon = true;
            $tasks = is_array($found[$pid]['tasks']) ? implode(',', array_map('strval', $found[$pid]['tasks'])) : null;
            $save->execute([self::seal($found[$pid]['token']), $_SESSION['user_id'] ?? null, $tasks,
                            $exp ? date('Y-m-d H:i:s', $exp) : null, (int)$row['id']]);
            $report[] = ['id' => (int)$row['id'], 'name' => $row['name'], 'page_id' => (string)$pid, 'connected' => true, 'now' => true,
                         'can_post' => self::can($tasks, 'post'), 'can_read' => self::can($tasks, 'read'),
                         'expires' => $exp === null ? null : ($exp === 0 ? 'never' : date('Y-m-d H:i', $exp))];
        }
        Audit::log('FB_CONNECT', 'dm_pages', null, ['by' => $who, 'pages' => array_keys($found), 'long_lived' => $long]);

        $warning = null;
        if ($soon) {
            $warning = $long ? 'Facebook says some of these tokens expire within a week.'
                : 'These tokens expire soon. Put FB_APP_ID and FB_APP_SECRET (Meta app -> App settings -> Basic) in the server .env and connect again -- the tokens are then permanent. Or extend the token first in Meta\'s Access Token Debugger.';
        }
        if ($missing) {
            $warning = trim(($warning ? $warning . ' ' : '') . 'The token is missing ' . implode(', ', array_map(
                static fn($p) => $p . ' (' . self::NEEDED[$p] . ')', $missing)) . '. In the Meta app: Dashboard -> "Manage everything on your Page" -> Customize -> Add each one. Then make the token again in Graph API Explorer with them ticked, and connect again.');
        }
        return ['who' => $who, 'long_lived' => $long, 'pages' => $report, 'warning' => $warning, 'missing' => $missing];
    }

    /** CREATE_CONTENT / MANAGE posts; ANALYZE / MANAGE reads numbers. NULL tasks = not known, assume yes. */
    private static function can(?string $tasks, string $what): bool
    {
        if ($tasks === null || $tasks === '') return true;
        $t = explode(',', $tasks);
        return in_array('MANAGE', $t, true) || in_array($what === 'post' ? 'CREATE_CONTENT' : 'ANALYZE', $t, true);
    }

    public static function disconnect(int $pageRef): void
    {
        self::need();
        $st = Database::pdo()->prepare('SELECT sbu_id, name FROM dm_pages WHERE id = ?');
        $st->execute([$pageRef]);
        $p = $st->fetch();
        if (!$p || !CementSheetDigitalSync::canManagePages((int)$p['sbu_id'])) throw new RuntimeException('That Page was not found.');
        Database::pdo()->prepare('UPDATE dm_pages SET token_enc = NULL, token_set_by = NULL, token_set_at = NULL, token_tasks = NULL,
                                         token_expires_at = NULL, token_error = NULL WHERE id = ?')->execute([$pageRef]);
        Audit::log('FB_DISCONNECT', 'dm_pages', $pageRef, ['page' => $p['name']]);
    }

    /** What Setup shows about one Page's connection (never the token). */
    public static function status(array $p): array
    {
        if (!self::installed() || empty($p['token_enc'])) return ['connected' => false];
        $by = null;
        if (!empty($p['token_set_by'])) {
            $st = Database::pdo()->prepare('SELECT full_name FROM users WHERE id = ?');
            $st->execute([(int)$p['token_set_by']]);
            $by = $st->fetchColumn() ?: null;
        }
        $tasks = $p['token_tasks'] ?? null;
        return ['connected' => true, 'by' => $by, 'at' => $p['token_set_at'], 'expires' => $p['token_expires_at'],
                'can_post' => self::can($tasks, 'post'), 'can_read' => self::can($tasks, 'read'), 'error' => $p['token_error'] ?: null];
    }

    /** How many of a unit's active Pages are connected. */
    public static function connectedCount(?int $sbu): int
    {
        if (!self::installed()) return 0;
        $sql = "SELECT COUNT(*) FROM dm_pages WHERE platform = 'FACEBOOK' AND is_active = 1 AND token_enc IS NOT NULL";
        $st = Database::pdo()->prepare($sql . ($sbu ? ' AND sbu_id = ?' : ''));
        $st->execute($sbu ? [$sbu] : []);
        return (int)$st->fetchColumn();
    }

    /* ============================================================
       POSTING
    ============================================================ */

    /**
     * The address Facebook fetches pictures and videos from. APP_URL in
     * .env if set; else this site as the browser reached it (kept, so the
     * cron job knows it too).
     */
    public static function siteUrl(): string
    {
        $env = rtrim((string)Env::get('APP_URL', ''), '/');
        if ($env !== '') return $env;
        $file = CementSheetDigitalMedia::root() . '/.site-url';
        if (PHP_SAPI !== 'cli' && !empty($_SERVER['HTTP_HOST'])) {
            $https = Env::bool('APP_HTTPS', false) || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                  || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
            $url = ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
            @file_put_contents($file, $url);
            return $url;
        }
        $saved = trim((string)@file_get_contents($file));
        if ($saved !== '') return $saved;
        throw new RuntimeException('Set APP_URL (for example https://mkt.a1polymer.net) in .env, so Facebook can fetch the pictures.');
    }

    /**
     * Post what is due on connected Pages. Each target is claimed first
     * (CementSheetDigitalStudio::due), so the cron job, a page load and an approval
     * running at once never post the same thing twice.
     */
    public static function publishDue(int $max = 10): array
    {
        if (!self::installed() || !CementSheetDigitalStudio::installed()) return ['posted' => 0, 'failed' => 0];
        $orig = Sbu::idOrNull();
        $done = ['posted' => 0, 'failed' => 0];
        try {
            $jobs = CementSheetDigitalStudio::due(self::siteUrl(), $max, true)['jobs'] ?? [];
            foreach ($jobs as $job) {
                $res = self::postJob($job);
                CementSheetDigitalStudio::result($res);
                $done[$res['ok'] ? 'posted' : 'failed']++;
            }
        } finally {
            if ($orig) Sbu::apply($orig);
        }
        return $done;
    }

    /** One approved post on one Page: what n8n's "Post to Facebook" step did. */
    private static function postJob(array $job): array
    {
        try {
            $st = Database::pdo()->prepare("SELECT * FROM dm_pages WHERE platform = 'FACEBOOK' AND page_id = ?");
            $st->execute([(string)$job['page_id']]);
            $page = $st->fetch();
            if (!$page) throw new FacebookError('The Page is no longer set up.', 0);
            $token = self::tokenOf($page);
            $pid = (string)$job['page_id'];
            $media = (array)($job['media'] ?? []);
            $text = (string)($job['message'] ?? '');
            $postId = null;
            $permalink = null;

            switch ($job['kind']) {
                case 'TEXT':
                case 'LINK':
                    $r = self::call('POST', "$pid/feed", !empty($job['link']) ? ['message' => $text, 'link' => $job['link']] : ['message' => $text], $token, 120);
                    $postId = $r['id'] ?? null;
                    break;
                case 'PHOTO':
                    $r = self::call('POST', "$pid/photos", ['url' => $media[0]['url'], 'message' => $text], $token, 180);
                    $postId = $r['post_id'] ?? ($pid . '_' . ($r['id'] ?? ''));
                    break;
                case 'ALBUM':
                    /* Each picture goes up unpublished, then one post carries them all. */
                    $ids = [];
                    foreach ($media as $m) {
                        $r = self::call('POST', "$pid/photos", ['url' => $m['url'], 'published' => false], $token, 180);
                        $ids[] = ['media_fbid' => (string)$r['id']];
                    }
                    $r = self::call('POST', "$pid/feed", ['message' => $text, 'attached_media' => $ids], $token, 120);
                    $postId = $r['id'] ?? null;
                    break;
                case 'VIDEO':
                    $r = self::call('POST', "$pid/videos", ['file_url' => $media[0]['url'], 'description' => $text], $token, 300);
                    $postId = $r['id'] ?? null;   /* the video's id; the next sync matches the post itself */
                    $permalink = 'https://www.facebook.com/' . $pid . '/videos/' . $postId;
                    break;
                default:
                    throw new FacebookError('Unknown kind of post: ' . $job['kind'], 0);
            }
            if (!$postId) throw new FacebookError('Facebook did not say which post it made.', 0);
            if (!$permalink) {
                try { $permalink = self::call('GET', (string)$postId, ['fields' => 'permalink_url'], $token, 30)['permalink_url'] ?? null; }
                catch (Throwable) { /* the link is a nicety */ }
            }
            return ['target_id' => $job['target_id'], 'ok' => true, 'fb_post_id' => (string)$postId, 'permalink' => $permalink];
        } catch (Throwable $e) {
            if ($e instanceof FacebookError && $e->getCode() === 190) self::markBroken((string)$job['page_id'], $e->getMessage());
            return ['target_id' => $job['target_id'], 'ok' => false, 'error' => mb_substr($e->getMessage(), 0, 900)];
        }
    }

    private static function markBroken(string $pageId, string $msg): void
    {
        Database::pdo()->prepare("UPDATE dm_pages SET token_error = ? WHERE platform = 'FACEBOOK' AND page_id = ?")
            ->execute([mb_substr($msg, 0, 500), $pageId]);
    }

    /* ============================================================
       READING THE NUMBERS
    ============================================================ */

    /**
     * Read connected Pages: posts of the last 35 days with their numbers,
     * and the Page's day-by-day numbers. A Page read within $staleMinutes
     * is skipped unless $force.
     */
    public static function sync(?int $sbu = null, bool $force = false, int $staleMinutes = 55, int $maxPages = 50): array
    {
        if (!self::installed()) return ['pages' => 0, 'errors' => 0, 'skipped' => 0];
        $sql = "SELECT * FROM dm_pages WHERE platform = 'FACEBOOK' AND is_active = 1 AND token_enc IS NOT NULL";
        $args = [];
        if ($sbu) { $sql .= ' AND sbu_id = ?'; $args[] = $sbu; }
        $st = Database::pdo()->prepare($sql . ' ORDER BY last_sync_at IS NOT NULL, last_sync_at');
        $st->execute($args);

        $orig = Sbu::idOrNull();
        $out = ['pages' => 0, 'errors' => 0, 'skipped' => 0, 'details' => []];
        try {
            foreach ($st->fetchAll() as $p) {
                if (!$force && $p['last_sync_at'] && strtotime((string)$p['last_sync_at']) > time() - $staleMinutes * 60) { $out['skipped']++; continue; }
                if ($out['pages'] + $out['errors'] >= $maxPages) break;
                try {
                    $out['details'][$p['name']] = self::syncPage($p);
                    $out['pages']++;
                } catch (Throwable $e) {
                    $out['errors']++;
                    $out['details'][$p['name']] = ['error' => $e->getMessage()];
                    if ($e instanceof FacebookError && $e->getCode() === 190) self::markBroken((string)$p['page_id'], $e->getMessage());
                    CementSheetDigitalSync::report(['page_id' => $p['page_id'], 'kind' => 'facebook', 'status' => 'ERROR', 'message' => $e->getMessage()]);
                }
            }
            /* Monitor (024): sort the new comments -- the AI, or keyword rules. */
            if ($out['pages'] && class_exists('CementSheetDigitalMonitor') && CementSheetDigitalMonitor::installed()) {
                try {
                    $out['sorted'] = CementSheetDigitalMonitor::sortPending($sbu, $maxPages <= 2 ? 1 : 4)['sorted'];
                } catch (Throwable $e) {
                    error_log('Monitor sorting: ' . $e->getMessage());
                }
            }
        } finally {
            if ($orig) Sbu::apply($orig);
        }
        return $out;
    }

    private static function syncPage(array $p): array
    {
        $token = self::tokenOf($p);
        $pid = (string)$p['page_id'];
        $since = strtotime('-' . self::WINDOW_DAYS . ' days 00:00:00');
        $until = time();
        $notes = [];

        /* Posts and their numbers. If Meta refuses the insights (no
           Insights task, or a renamed metric), the posts still come with
           reactions, comments and shares. */
        try {
            $data = self::all("$pid/posts", ['fields' => self::POST_FIELDS . ',insights.metric(' . implode(',', self::POST_METRICS) . ')',
                                             'since' => $since, 'limit' => 100], $token);
        } catch (FacebookError $e) {
            if ($e->getCode() === 190) throw $e;
            $notes[] = 'Post reach and views not readable: ' . $e->getMessage();
            $data = self::all("$pid/posts", ['fields' => self::POST_FIELDS, 'since' => $since, 'limit' => 100], $token);
        }
        $posts = array_map(static fn(array $x) => [
            'id' => $x['id'] ?? null,
            'created_time' => $x['created_time'] ?? null,
            'message' => $x['message'] ?? '',
            'permalink' => $x['permalink_url'] ?? null,
            'picture' => $x['full_picture'] ?? null,
            'status_type' => $x['status_type'] ?? null,
            'media_type' => $x['attachments']['data'][0]['media_type'] ?? null,
            'reach' => self::metric($x, 'post_total_media_view_unique'),
            'views' => self::metric($x, 'post_media_view'),
            'clicks' => self::metric($x, 'post_clicks'),
            'video_views' => self::metric($x, 'post_video_views'),
            'reactions' => $x['reactions']['summary']['total_count'] ?? null,
            'comments' => $x['comments']['summary']['total_count'] ?? null,
            'shares' => isset($x['shares']) ? (int)($x['shares']['count'] ?? 0) : 0,
            'raw' => $x['insights']['data'] ?? null,
        ], $data);
        $postsDone = CementSheetDigitalSync::ingestPosts(['page_id' => $pid, 'posts' => $posts]);

        /* Monitor (024): the comments of recent posts whose count moved. */
        $commentsDone = null;
        if (class_exists('CementSheetDigitalMonitor') && CementSheetDigitalMonitor::installed()) {
            try {
                $commentsDone = CementSheetDigitalMonitor::fetchComments($p, $token);
            } catch (FacebookError $e) {
                if ($e->getCode() === 190) throw $e;
                $notes[] = 'Comments not readable: ' . $e->getMessage();
            }
        }

        /* The Page itself: name, followers, and day-by-day numbers. */
        $info = self::call('GET', $pid, ['fields' => 'name,followers_count'], $token, 30);
        $days = [];
        try {
            $ins = self::call('GET', "$pid/insights", ['metric' => implode(',', self::PAGE_METRICS), 'period' => 'day',
                                                       'since' => $since, 'until' => $until], $token, 60);
            $field = ['page_total_media_view_unique' => 'reach', 'page_media_view' => 'views', 'page_post_engagements' => 'engagements',
                      'page_daily_follows_unique' => 'follows', 'page_daily_unfollows_unique' => 'unfollows'];
            foreach ((array)($ins['data'] ?? []) as $m) {
                $k = $field[$m['name'] ?? ''] ?? null;
                if (!$k || ($m['period'] ?? '') !== 'day') continue;
                foreach ((array)($m['values'] ?? []) as $v) {
                    /* Meta stamps each day with the moment it ended, so the day is the one before. */
                    $end = strtotime((string)($v['end_time'] ?? ''));
                    if (!$end) continue;
                    $date = gmdate('Y-m-d', $end - 86400);
                    $days[$date]['date'] = $date;
                    $days[$date][$k] = is_numeric($v['value'] ?? null) ? (int)$v['value'] : null;
                }
            }
        } catch (FacebookError $e) {
            if ($e->getCode() === 190) throw $e;
            $notes[] = 'Page numbers not readable: ' . $e->getMessage();
        }
        ksort($days);
        $statsDone = CementSheetDigitalSync::ingestPageStats(['page_id' => $pid, 'name' => $info['name'] ?? null,
            'followers' => $info['followers_count'] ?? null, 'days' => array_values($days)]);

        Database::pdo()->prepare('UPDATE dm_pages SET token_error = NULL WHERE id = ?')->execute([(int)$p['id']]);
        if ($notes) CementSheetDigitalSync::report(['page_id' => $pid, 'kind' => 'facebook', 'status' => 'ERROR', 'message' => implode(' | ', $notes)]);
        return ['posts' => $postsDone, 'page' => $statsDone, 'comments' => $commentsDone, 'notes' => $notes];
    }

    /** A post metric's latest value; an object value (by type) is summed. */
    private static function metric(array $post, string $name): ?int
    {
        foreach ((array)($post['insights']['data'] ?? []) as $m) {
            if (($m['name'] ?? '') !== $name || empty($m['values'])) continue;
            $v = end($m['values'])['value'] ?? null;
            if (is_numeric($v)) return (int)$v;
            if (is_array($v)) return (int)array_sum(array_map('intval', $v));
            return null;
        }
        return null;
    }

    /* ============================================================
       WITHOUT A CRON JOB

       Opening Digital Marketing nudges the system: anything due goes out,
       and this unit's Pages are re-read if their numbers are more than a
       few hours old. The cron job does the same every few minutes, so
       nothing waits for someone to open the page.
    ============================================================ */

    public static function tick(): array
    {
        if (!self::installed() || self::connectedCount(Sbu::isGroup() ? null : Sbu::id()) === 0) return ['connected' => false];
        $out = ['connected' => true, 'publish' => self::publishDue(5)];
        $out['sync'] = self::sync(Sbu::isGroup() ? null : Sbu::id(), false, 360, 2);
        unset($out['sync']['details']);
        return $out;
    }
}

/** Meta's refusal, with its code (190 = the token is no good any more). */
final class FacebookError extends RuntimeException
{
    public function __construct(string $message, int $code = 0, public readonly int $subcode = 0)
    {
        parent::__construct($message, $code);
    }
}