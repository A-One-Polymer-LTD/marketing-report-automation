<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of DigitalSync.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Digital\DigitalSync.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetDigitalSync by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to DigitalSync, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Facebook, phase 2: what n8n reads from Meta, received and filed.
 *
 * n8n (on Dokploy) holds the Facebook token and does the talking to
 * Meta; this side never sees the token. Every 6 hours n8n asks
 * automation.php which Pages to read, then sends back:
 *
 *   posts       every post of the last 35 days with its numbers
 *   page-stats  the Page's daily views, reach, engagements, follows
 *
 * A post is matched to its plan row automatically -- by the Facebook
 * post ID or link already on the row, or by date and title -- and the
 * matched row becomes Published, gets the link, and gets the post's
 * picture. What cannot be matched is listed on the Social tab for a
 * person to link or add to the plan.
 */
final class CementSheetDigitalSync
{
    public const GRAPH_VERSION = 'v24.0';
    private const WINDOW_DAYS = 35;

    /* ============================================================
       THE KEY n8n SIGNS IN WITH
    ============================================================ */

    public static function canManageKeys(): bool
    {
        return Sbu::isGroup() ? in_array((current_user()['role_code'] ?? ''), ['HO'], true) : Access::isSuper();
    }

    /** Pages of a unit: whoever edits its Digital Marketing Setup, or Head Office for any unit. */
    public static function canManagePages(int $sbu): bool
    {
        if (Sbu::isGroup()) return (current_user()['role_code'] ?? '') === 'HO';
        return CementSheetDigitalService::canEdit($sbu, 'digital_setup');
    }

    /** @return array{key:string, id:int} the key, shown once and never again */
    public static function createKey(string $name): array
    {
        if (!self::canManageKeys()) throw new RuntimeException('Only Head Office (or a super admin) can create the automation key.');
        $name = mb_substr(trim($name), 0, 120) ?: 'n8n';
        $key = 'a1dm_' . bin2hex(random_bytes(24));
        Database::pdo()->prepare('INSERT INTO dm_api_keys (name, key_prefix, key_hash, created_by) VALUES (?,?,?,?)')
            ->execute([$name, substr($key, 0, 12), hash('sha256', $key), $_SESSION['user_id'] ?? null]);
        $id = (int)Database::pdo()->lastInsertId();
        Audit::log('DM_KEY_CREATE', 'dm_api_key', $id, ['name' => $name]);
        return ['key' => $key, 'id' => $id];
    }

    public static function revokeKey(int $id): void
    {
        if (!self::canManageKeys()) throw new RuntimeException('Only Head Office (or a super admin) can revoke the automation key.');
        Database::pdo()->prepare('UPDATE dm_api_keys SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL')->execute([$id]);
        Audit::log('DM_KEY_REVOKE', 'dm_api_key', $id, []);
    }

    public static function keys(): array
    {
        if (!self::canManageKeys()) return [];
        return Database::pdo()->query('SELECT id, name, key_prefix, created_at, last_used_at, last_ip, revoked_at FROM dm_api_keys ORDER BY revoked_at IS NULL DESC, id DESC')->fetchAll();
    }

    /** The key on an automation request, checked. */
    public static function authenticate(string $presented, string $ip): bool
    {
        if (!preg_match('/^a1dm_[a-f0-9]{48}$/', $presented)) return false;
        $st = Database::pdo()->prepare('SELECT id FROM dm_api_keys WHERE key_hash = ? AND revoked_at IS NULL');
        $st->execute([hash('sha256', $presented)]);
        $id = $st->fetchColumn();
        if (!$id) return false;
        Database::pdo()->prepare('UPDATE dm_api_keys SET last_used_at = NOW(), last_ip = ? WHERE id = ?')->execute([mb_substr($ip, 0, 64), $id]);
        return true;
    }

    /* ============================================================
       PAGES
    ============================================================ */

    public static function pages(?int $sbu = null): array
    {
        $sql = 'SELECT p.*, (SELECT COUNT(*) FROM dm_posts x WHERE x.page_ref = p.id) AS posts FROM dm_pages p';
        $params = [];
        if ($sbu) { $sql .= ' WHERE p.sbu_id = ?'; $params[] = $sbu; }
        $st = Database::pdo()->prepare($sql . ' ORDER BY p.sbu_id, p.name');
        $st->execute($params);
        return array_map(static fn($p) => [
            'id' => (int)$p['id'], 'sbu_id' => (int)$p['sbu_id'], 'platform' => $p['platform'], 'page_id' => $p['page_id'],
            /* Cement Sheet or Dura Roof: the line this Page's posts count towards. */
            'line_id' => isset($p['line_id']) && $p['line_id'] !== null ? (int)$p['line_id'] : null,
            'name' => $p['name'], 'active' => (bool)$p['is_active'], 'followers' => $p['followers'] !== null ? (int)$p['followers'] : null,
            'last_sync_at' => $p['last_sync_at'], 'last_error' => $p['last_error'], 'last_error_at' => $p['last_error_at'],
            'error' => self::failing($p), 'posts' => (int)$p['posts'],
            /* Connected in Setup with its own token (023): the system posts and reads it itself. */
            'direct' => class_exists('CementSheetFacebookGraph') ? CementSheetFacebookGraph::status($p) : ['connected' => false],
        ], $st->fetchAll());
    }

    /**
     * The Page's error, while it still stands. One run reads posts and Page
     * numbers one after the other, so an error counts until a run that
     * starts more than 30 minutes after it succeeds.
     */
    private static function failing(array $p): ?string
    {
        if (empty($p['last_error']) || empty($p['last_error_at'])) return null;
        if (empty($p['last_sync_at'])) return (string)$p['last_error'];
        return strtotime((string)$p['last_error_at']) > strtotime((string)$p['last_sync_at']) - 1800 ? (string)$p['last_error'] : null;
    }

    public static function savePage(array $d): array
    {
        $sbu = (int)($d['sbu_id'] ?? 0);
        if (!Sbu::isGroup()) $sbu = Sbu::id();
        if (!self::canManagePages($sbu)) throw new RuntimeException('Only someone who can edit Digital Marketing -> Setup in this unit, or Head Office, can set up its Facebook Pages.');
        $pageId = preg_replace('/\D+/', '', (string)($d['page_id'] ?? ''));
        if (strlen($pageId) < 5) throw new InvalidArgumentException('The Page ID is the long number on the Page: Page -> About -> Page transparency, or in Meta Business Settings -> Pages.');
        $name = mb_substr(trim((string)($d['name'] ?? '')), 0, 160) ?: 'Facebook Page';
        $pdo = Database::pdo();

        /* In a unit with product lines every Page belongs to one of them
           (Anwar Cement Sheet's Page, Anwar Dura Roof's Page), so its
           posts count towards that line. Required for a new Page; kept
           as it is on an edit that does not send one. */
        $line = null;
        if (CementSheetProductLine::enabled($sbu)) {
            $sent = $d['line_id'] ?? null;
            if ($sent !== null && $sent !== '') {
                $line = CementSheetProductLine::find($sent, $sbu);
                if (!$line) throw new InvalidArgumentException('Unknown product line for this Page.');
            } elseif (empty($d['id'])) {
                throw new InvalidArgumentException('Choose which product line this Page is for.');
            }
        }
        if (!empty($d['id'])) {
            $st = $pdo->prepare('SELECT sbu_id FROM dm_pages WHERE id = ?');
            $st->execute([(int)$d['id']]);
            if ((int)$st->fetchColumn() !== $sbu) throw new RuntimeException('That Page was not found.');
            $pdo->prepare('UPDATE dm_pages SET page_id = ?, name = ?, is_active = ? WHERE id = ?')
                ->execute([$pageId, $name, !empty($d['active']) ? 1 : 0, (int)$d['id']]);
            if ($line) {
                $pdo->prepare('UPDATE dm_pages SET line_id = ? WHERE id = ?')->execute([$line['id'], (int)$d['id']]);
            }
        } else {
            $st = $pdo->prepare("SELECT sbu_id FROM dm_pages WHERE platform = 'FACEBOOK' AND page_id = ?");
            $st->execute([$pageId]);
            $owner = $st->fetchColumn();
            if ($owner !== false) throw new InvalidArgumentException('That Page is already set up' . ((int)$owner !== $sbu ? ' for another unit' : '') . '.');
            $pdo->prepare("INSERT INTO dm_pages (sbu_id, platform, page_id, name, created_by, line_id) VALUES (?, 'FACEBOOK', ?, ?, ?, ?)")
                ->execute([$sbu, $pageId, $name, $_SESSION['user_id'] ?? null, $line['id'] ?? null]);
        }
        return self::pages($sbu);
    }

    public static function removePage(int $id): void
    {
        $st = Database::pdo()->prepare('SELECT sbu_id FROM dm_pages WHERE id = ?');
        $st->execute([$id]);
        $sbu = (int)$st->fetchColumn();
        if (!$sbu || !self::canManagePages($sbu)) throw new RuntimeException('That Page was not found.');
        Database::pdo()->prepare('DELETE FROM dm_pages WHERE id = ?')->execute([$id]);
    }

    /** What n8n reads: the active Pages, and the window to read. */
    public static function pagesForSync(): array
    {
        $since = strtotime('-' . self::WINDOW_DAYS . ' days 00:00:00');
        $until = time();
        /* Pages connected in Setup are read by the system itself, not by n8n. */
        $direct = class_exists('CementSheetFacebookGraph') && CementSheetFacebookGraph::installed() ? ' AND token_enc IS NULL' : '';
        $rows = Database::pdo()->query("SELECT id, sbu_id, page_id, name FROM dm_pages WHERE is_active = 1 AND platform = 'FACEBOOK'" . $direct . " ORDER BY id")->fetchAll();
        return [
            'graph_version' => self::GRAPH_VERSION, 'since' => $since, 'until' => $until,
            'pages' => array_map(static fn($p) => ['page_id' => $p['page_id'], 'name' => $p['name'], 'sbu_id' => (int)$p['sbu_id'],
                'since' => $since, 'until' => $until, 'since_date' => date('Y-m-d', $since), 'until_date' => date('Y-m-d', $until)], $rows),
        ];
    }

    private static function page(string $pageId): array
    {
        $st = Database::pdo()->prepare("SELECT * FROM dm_pages WHERE platform = 'FACEBOOK' AND page_id = ?");
        $st->execute([preg_replace('/\D+/', '', $pageId)]);
        $p = $st->fetch();
        if (!$p) throw new InvalidArgumentException('Page ' . $pageId . ' is not set up in Digital Marketing -> Setup.');
        /* Writes below are for this unit; the register's guard triggers check them against it. */
        Sbu::apply((int)$p['sbu_id']);
        Database::actor(null);
        return $p;
    }

    /* ============================================================
       RECEIVING FROM n8n
    ============================================================ */

    /**
     * Posts from one Page, with their numbers so far.
     *
     * Each post: id, created_time, message, permalink, picture,
     * status_type, media_type, reach, views, reactions, comments,
     * shares, clicks, video_views, raw (anything else).
     */
    public static function ingestPosts(array $body): array
    {
        $page = self::page((string)($body['page_id'] ?? ''));
        $sbu = (int)$page['sbu_id'];
        $posts = (array)($body['posts'] ?? []);
        if (count($posts) > 2000) throw new InvalidArgumentException('Send at most 2,000 posts at a time.');
        $pdo = Database::pdo();
        $today = date('Y-m-d');
        $up = $pdo->prepare('INSERT INTO dm_posts (sbu_id, page_ref, fb_post_id, created_time, message, permalink, picture_url, status_type, media_type)
                             VALUES (?,?,?,?,?,?,?,?,?)
                             ON DUPLICATE KEY UPDATE message = VALUES(message), permalink = VALUES(permalink), picture_url = VALUES(picture_url),
                               status_type = VALUES(status_type), media_type = VALUES(media_type), created_time = VALUES(created_time)');
        $stat = $pdo->prepare('INSERT INTO dm_post_stats (fb_post_id, snap_date, reach, views, reactions, comments, shares, clicks, video_views, raw)
                               VALUES (?,?,?,?,?,?,?,?,?,?)
                               ON DUPLICATE KEY UPDATE reach = VALUES(reach), views = VALUES(views), reactions = VALUES(reactions), comments = VALUES(comments),
                                 shares = VALUES(shares), clicks = VALUES(clicks), video_views = VALUES(video_views), raw = VALUES(raw)');
        $n = 0; $withStats = 0;
        foreach ($posts as $p) {
            $id = trim((string)($p['id'] ?? ''));
            if (!preg_match('/^\d+_\d+$/', $id) && !preg_match('/^\d+$/', $id)) continue;
            $t = strtotime((string)($p['created_time'] ?? ''));
            if (!$t) continue;
            $up->execute([$sbu, (int)$page['id'], $id, date('Y-m-d H:i:s', $t),
                self::text($p['message'] ?? null, 20000), self::url($p['permalink'] ?? ($p['permalink_url'] ?? null)),
                self::url($p['picture'] ?? ($p['full_picture'] ?? null), 1000),
                self::text($p['status_type'] ?? null, 60), self::text($p['media_type'] ?? null, 30)]);
            $n++;
            $vals = [];
            foreach (['reach', 'views', 'reactions', 'comments', 'shares', 'clicks', 'video_views'] as $k) {
                $vals[$k] = isset($p[$k]) && is_numeric($p[$k]) ? max(0, (int)$p[$k]) : null;
            }
            if (array_filter($vals, static fn($v) => $v !== null)) {
                $stat->execute([$id, $today, $vals['reach'], $vals['views'], $vals['reactions'], $vals['comments'], $vals['shares'],
                    $vals['clicks'], $vals['video_views'], isset($p['raw']) ? mb_substr(json_encode($p['raw']), 0, 60000) : null]);
                $withStats++;
                /* Monitor (024): every read kept, so growth can be shown. */
                if (class_exists('CementSheetDigitalMonitor')) CementSheetDigitalMonitor::recordRead($id, $vals);
            }
        }
        if (class_exists('CementSheetDigitalMonitor')) CementSheetDigitalMonitor::prune();
        $linked = self::autoLink($sbu, (int)$page['id']);
        $pictures = self::pictures($sbu, 4);
        $pdo->prepare('UPDATE dm_pages SET last_sync_at = NOW() WHERE id = ?')->execute([$page['id']]);
        self::log($sbu, (int)$page['id'], 'posts', 'OK', $n, $n . ' posts, ' . $withStats . ' with numbers; ' . $linked . ' matched to the plan; ' . $pictures . ' pictures kept.');
        return ['posts' => $n, 'with_stats' => $withStats, 'linked' => $linked, 'pictures' => $pictures];
    }

    /** A Page's day-by-day numbers, and its follower count now. */
    public static function ingestPageStats(array $body): array
    {
        $page = self::page((string)($body['page_id'] ?? ''));
        $pdo = Database::pdo();
        $st = $pdo->prepare('INSERT INTO dm_page_stats (page_ref, snap_date, reach, views, engagements, follows, unfollows, followers) VALUES (?,?,?,?,?,?,?,?)
                             ON DUPLICATE KEY UPDATE reach = COALESCE(VALUES(reach), reach), views = COALESCE(VALUES(views), views),
                               engagements = COALESCE(VALUES(engagements), engagements), follows = COALESCE(VALUES(follows), follows),
                               unfollows = COALESCE(VALUES(unfollows), unfollows), followers = COALESCE(VALUES(followers), followers)');
        $num = static fn($v) => isset($v) && is_numeric($v) ? max(0, (int)$v) : null;
        $n = 0;
        foreach ((array)($body['days'] ?? []) as $d) {
            $date = (string)($d['date'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) continue;
            $st->execute([$page['id'], substr($date, 0, 10), $num($d['reach'] ?? null), $num($d['views'] ?? null), $num($d['engagements'] ?? null),
                $num($d['follows'] ?? null), $num($d['unfollows'] ?? null), null]);
            $n++;
        }
        $followers = $num($body['followers'] ?? null);
        if ($followers !== null) {
            $st->execute([$page['id'], date('Y-m-d'), null, null, null, null, null, $followers]);
            $pdo->prepare('UPDATE dm_pages SET followers = ? WHERE id = ?')->execute([$followers, $page['id']]);
        }
        if (!empty($body['name'])) $pdo->prepare('UPDATE dm_pages SET name = ? WHERE id = ?')->execute([mb_substr((string)$body['name'], 0, 160), $page['id']]);
        $pdo->prepare('UPDATE dm_pages SET last_sync_at = NOW() WHERE id = ?')->execute([$page['id']]);
        self::log((int)$page['sbu_id'], (int)$page['id'], 'page-stats', 'OK', $n, $n . ' days' . ($followers !== null ? ', ' . number_format($followers) . ' followers' : '') . '.');
        return ['days' => $n, 'followers' => $followers];
    }

    /** A failure n8n reports (a token expired, Meta refused a metric...). */
    public static function report(array $body): array
    {
        $msg = mb_substr(trim((string)($body['message'] ?? 'No message')), 0, 900);
        $ok = strtoupper((string)($body['status'] ?? 'ERROR')) === 'OK';
        $pageRef = null; $sbu = null;
        if (!empty($body['page_id'])) {
            $st = Database::pdo()->prepare("SELECT id, sbu_id FROM dm_pages WHERE platform = 'FACEBOOK' AND page_id = ?");
            $st->execute([preg_replace('/\D+/', '', (string)$body['page_id'])]);
            if ($p = $st->fetch()) {
                [$pageRef, $sbu] = [(int)$p['id'], (int)$p['sbu_id']];
                if (!$ok) Database::pdo()->prepare('UPDATE dm_pages SET last_error = ?, last_error_at = NOW() WHERE id = ?')->execute([mb_substr($msg, 0, 500), $pageRef]);
            }
        }
        self::log($sbu, $pageRef, mb_substr((string)($body['kind'] ?? 'n8n'), 0, 40), $ok ? 'OK' : 'ERROR', null, $msg);
        return ['logged' => true];
    }

    private static function log(?int $sbu, ?int $page, string $kind, string $status, ?int $items, string $message): void
    {
        Database::pdo()->prepare('INSERT INTO dm_sync_log (sbu_id, page_ref, kind, status, items, message) VALUES (?,?,?,?,?,?)')
            ->execute([$sbu, $page, $kind, $status, $items, mb_substr($message, 0, 1000)]);
        Database::pdo()->exec('DELETE FROM dm_sync_log WHERE created_at < NOW() - INTERVAL 90 DAY');
    }

    public static function syncLog(?int $sbu, int $limit = 25): array
    {
        $sql = 'SELECT l.*, p.name AS page_name FROM dm_sync_log l LEFT JOIN dm_pages p ON p.id = l.page_ref';
        $params = [];
        if ($sbu) { $sql .= ' WHERE l.sbu_id = ? OR l.sbu_id IS NULL'; $params[] = $sbu; }
        $st = Database::pdo()->prepare($sql . ' ORDER BY l.id DESC LIMIT ' . max(5, min(100, $limit)));
        $st->execute($params);
        return $st->fetchAll();
    }

    private static function text(mixed $v, int $max): ?string
    {
        $v = trim((string)$v);
        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    private static function url(mixed $v, int $max = 500): ?string
    {
        $v = trim((string)$v);
        return preg_match('~^https?://~i', $v) && strlen($v) <= $max ? $v : null;
    }

    /* ============================================================
       MATCHING POSTS TO THE PLAN
    ============================================================ */

    /**
     * Unmatched posts of a Page, matched to plan rows where it is clear:
     *
     *   1. the row already carries the post (its ID, or the post ID in its link);
     *   2. otherwise one post and one plan row within a day of each other
     *      whose title and text share words, or that stand alone that day.
     *
     * A row is never given two posts, and a post someone unlinked
     * (NONE) is left alone.
     */
    public static function autoLink(int $sbu, int $pageRef): int
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM dm_posts WHERE sbu_id = ? AND page_ref = ? AND activity_id IS NULL AND (link_method IS NULL) ORDER BY created_time');
        $st->execute([$sbu, $pageRef]);
        $posts = $st->fetchAll();
        if (!$posts) return 0;
        $from = date('Y-m-d', strtotime(min(array_column($posts, 'created_time')) . ' -4 days'));
        $to = date('Y-m-d', strtotime(max(array_column($posts, 'created_time')) . ' +4 days'));
        $rs = $pdo->prepare("SELECT a.id, a.title, a.topic, a.description, a.platform, a.planned_date, a.executed_date, a.proof_link, a.status, c.fb_post_id
                               FROM activities a JOIN activity_types t ON t.id = a.activity_type_id AND t.category = 'DIGITAL' AND t.code <> 'WEBSITE'
                               LEFT JOIN dm_content c ON c.activity_id = a.id
                              WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND a.status <> 'CANCELLED'
                                AND (a.planned_date BETWEEN ? AND ? OR a.executed_date BETWEEN ? AND ?)
                                AND (a.platform IS NULL OR a.platform = '' OR a.platform LIKE '%facebook%')
                                AND NOT EXISTS (SELECT 1 FROM dm_posts x WHERE x.activity_id = a.id)");
        $rs->execute([$sbu, $from, $to, $from, $to]);
        $rows = $rs->fetchAll();
        $taken = [];
        $linked = 0;
        foreach ($posts as $p) {
            $pid = $p['fb_post_id'];
            $short = str_contains($pid, '_') ? substr($pid, strpos($pid, '_') + 1) : $pid;
            $day = substr($p['created_time'], 0, 10);
            $best = null;
            /* 1. The row already says which post it is. */
            foreach ($rows as $r) {
                if (isset($taken[$r['id']])) continue;
                if ($r['fb_post_id'] === $pid
                    || ($r['proof_link'] && (str_contains($r['proof_link'], $short) || ($p['permalink'] && self::sameLink($r['proof_link'], $p['permalink']))))) {
                    $best = $r; break;
                }
            }
            /* 2. Date and words. */
            if (!$best) {
                $cands = [];
                foreach ($rows as $r) {
                    if (isset($taken[$r['id']]) || $r['fb_post_id']) continue;
                    $d = self::days($day, $r['executed_date'] ?: $r['planned_date']);
                    $d2 = self::days($day, $r['planned_date']);
                    $gap = min($d, $d2);
                    if ($gap > 1) continue;
                    $words = self::overlap((string)$p['message'], trim($r['title'] . ' ' . $r['topic'] . ' ' . $r['description']));
                    $cands[] = ['r' => $r, 'score' => ($gap === 0 ? 0.5 : 0.3) + $words, 'words' => $words];
                }
                usort($cands, static fn($a, $b) => $b['score'] <=> $a['score']);
                $sameDayPosts = count(array_filter($posts, static fn($x) => self::days(substr($x['created_time'], 0, 10), $day) <= 1));
                if ($cands && (
                        ($cands[0]['words'] >= 0.2 && (count($cands) === 1 || $cands[0]['score'] - $cands[1]['score'] >= 0.15))
                        || (count($cands) === 1 && $sameDayPosts === 1))) {
                    $best = $cands[0]['r'];
                }
            }
            if ($best) {
                self::link((int)$p['id'], (int)$best['id'], 'AUTO');
                $taken[$best['id']] = true;
                $linked++;
            }
        }
        return $linked;
    }

    private static function days(string $a, ?string $b): int
    {
        return $b ? (int)abs((strtotime($a) - strtotime(substr($b, 0, 10))) / 86400) : 99;
    }

    /** Share of the plan title's words found in the post text (Bangla or English). */
    private static function overlap(string $message, string $title): float
    {
        $tok = static function (string $s): array {
            $s = mb_strtolower($s);
            preg_match_all('/[\p{L}\p{M}\p{N}]{3,}/u', $s, $m);
            return array_unique($m[0]);
        };
        $t = array_diff($tok($title), ['the', 'and', 'for', 'with', 'post', 'pipe', 'a1', 'anwar']);
        if (!$t) return 0.0;
        $msg = $tok($message);
        return count(array_intersect($t, $msg)) / count($t);
    }

    private static function sameLink(string $a, string $b): bool
    {
        $n = static fn($u) => rtrim(preg_replace('~^https?://(www\.|m\.|web\.)?~i', '', strtok($u, '?') ?: $u), '/');
        return strcasecmp($n($a), $n($b)) === 0;
    }

    /**
     * Tie a post to a plan row: the row is Published on the day the
     * post went out, carries the post's link, and knows its post ID.
     */
    public static function link(int $postId, ?int $activityId, string $method): void
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT p.*, pg.page_id AS fb_page FROM dm_posts p JOIN dm_pages pg ON pg.id = p.page_ref WHERE p.id = ?');
        $st->execute([$postId]);
        $p = $st->fetch();
        if (!$p) throw new RuntimeException('That Facebook post was not found.');
        $sbu = (int)$p['sbu_id'];

        /* Taking the post off a row: whatever the link changed on the row (stage, done date, link) goes back. */
        if (!$activityId) {
            if ($p['activity_id']) {
                $pdo->prepare('UPDATE dm_content SET fb_post_id = NULL, published_at = NULL, fb_page_id = NULL WHERE activity_id = ? AND fb_post_id = ?')
                    ->execute([$p['activity_id'], $p['fb_post_id']]);
                self::putBack((int)$p['activity_id'], $sbu, $p);
            }
            $pdo->prepare("UPDATE dm_posts SET activity_id = NULL, link_method = 'NONE', row_before = NULL WHERE id = ?")->execute([$postId]);
            return;
        }
        $a = $pdo->prepare("SELECT a.id, a.status, a.executed_date, a.proof_link, a.actual_quantity FROM activities a JOIN activity_types t ON t.id = a.activity_type_id
                             WHERE a.id = ? AND a.sbu_id = ? AND a.deleted_at IS NULL AND t.category = 'DIGITAL'");
        $a->execute([$activityId, $sbu]);
        $row = $a->fetch();
        if (!$row) throw new InvalidArgumentException('That plan row is not a digital post of the same unit.');
        $other = $pdo->prepare('SELECT fb_post_id FROM dm_posts WHERE activity_id = ? AND id <> ?');
        $other->execute([$activityId, $postId]);
        if ($o = $other->fetchColumn()) throw new InvalidArgumentException('That plan row already has a Facebook post (' . $o . '). Unlink it first.');

        $up = [];
        if (!in_array($row['status'], ['PUBLISHED', 'COMPLETED'], true)) { $up['status'] = 'PUBLISHED'; $up['actual_quantity'] = 1; }
        if (!$row['executed_date'] || !in_array($row['status'], ['PUBLISHED', 'COMPLETED'], true)) $up['executed_date'] = substr($p['created_time'], 0, 10);
        if (!$row['proof_link'] && $p['permalink']) $up['proof_link'] = $p['permalink'];
        $before = $up ? json_encode(array_intersect_key($row, $up) + ['set' => $up]) : null;

        $pdo->prepare('UPDATE dm_posts SET activity_id = ?, link_method = ?, row_before = ? WHERE id = ?')->execute([$activityId, $method, $before, $postId]);
        $pdo->prepare('INSERT INTO dm_content (activity_id, sbu_id, fb_post_id, fb_page_id, published_at) VALUES (?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE fb_post_id = VALUES(fb_post_id), fb_page_id = VALUES(fb_page_id), published_at = VALUES(published_at)')
            ->execute([$activityId, $sbu, $p['fb_post_id'], $p['fb_page'], $p['created_time']]);
        if ($up) {
            Sbu::apply($sbu);
            CementSheetActivityService::update($activityId, $up);
        }
    }

    /**
     * Undo what linking a post changed on its plan row -- only the fields
     * nobody has touched since (a row someone moved on by hand stays as it is).
     */
    private static function putBack(int $activityId, int $sbu, array $post): void
    {
        $before = json_decode((string)($post['row_before'] ?? ''), true);
        if (!is_array($before) || empty($before['set'])) return;
        $st = Database::pdo()->prepare('SELECT status, executed_date, proof_link, actual_quantity FROM activities WHERE id = ? AND deleted_at IS NULL');
        $st->execute([$activityId]);
        $now = $st->fetch();
        if (!$now) return;
        $back = [];
        foreach ($before['set'] as $field => $value) {
            if (!array_key_exists($field, $now) || !array_key_exists($field, $before)) continue;
            $same = $field === 'actual_quantity' ? (float)$now[$field] === (float)$value : (string)$now[$field] === (string)$value;
            if ($same) $back[$field] = $before[$field] ?? '';
        }
        if (!$back) return;
        Sbu::apply($sbu);
        CementSheetActivityService::update($activityId, $back);
    }

    /** Pictures for matched posts that have none yet, from the picture Meta sent. */
    private static function pictures(int $sbu, int $max): int
    {
        $st = Database::pdo()->prepare('SELECT p.activity_id, p.picture_url FROM dm_posts p
                                         WHERE p.sbu_id = ? AND p.activity_id IS NOT NULL AND p.picture_url IS NOT NULL
                                           AND NOT EXISTS (SELECT 1 FROM dm_media m WHERE m.activity_id = p.activity_id AND m.deleted_at IS NULL)
                                         ORDER BY p.created_time DESC LIMIT ' . $max);
        $st->execute([$sbu]);
        $n = 0;
        foreach ($st->fetchAll() as $r) {
            try { CementSheetDigitalMedia::attachImageUrl($sbu, (int)$r['activity_id'], (string)$r['picture_url'], 'FACEBOOK'); $n++; } catch (Throwable $e) { /* next sync tries again */ }
        }
        return $n;
    }

    /* ============================================================
       FOR THE PAGE
    ============================================================ */

    /** Posts of the month on the unit's Pages, with their latest numbers and the plan row they belong to. */
    public static function monthPosts(int $sbu, string $from, string $to): array
    {
        $st = Database::pdo()->prepare(
            'SELECT p.id, p.fb_post_id, p.created_time, p.message, p.permalink, p.media_type, p.status_type, p.activity_id, p.link_method,
                    p.page_ref, pg.name AS page_name, s.reach, s.views, s.reactions, s.comments, s.shares, s.clicks, s.video_views, s.snap_date
               FROM dm_posts p JOIN dm_pages pg ON pg.id = p.page_ref
               LEFT JOIN dm_post_stats s ON s.fb_post_id = p.fb_post_id
                     AND s.snap_date = (SELECT MAX(s2.snap_date) FROM dm_post_stats s2 WHERE s2.fb_post_id = p.fb_post_id)
              WHERE p.sbu_id = ? AND ' . self::lineSql($sbu, 'pg') . ' AND p.created_time BETWEEN ? AND ?
              ORDER BY p.created_time DESC');
        $st->execute([$sbu, $from . ' 00:00:00', $to . ' 23:59:59']);
        return array_map([self::class, 'shapePost'], $st->fetchAll());
    }

    public static function shapePost(array $p): array
    {
        $num = static fn($v) => $v === null ? null : (int)$v;
        $eng = ($p['reactions'] ?? null) === null && ($p['comments'] ?? null) === null && ($p['shares'] ?? null) === null ? null
            : (int)$p['reactions'] + (int)$p['comments'] + (int)$p['shares'];
        $reach = $num($p['reach'] ?? null);
        return [
            'post_ref' => (int)$p['id'], 'fb_post_id' => $p['fb_post_id'], 'created' => $p['created_time'],
            'message' => $p['message'], 'permalink' => $p['permalink'], 'media_type' => $p['media_type'],
            'activity_id' => $p['activity_id'] ? (int)$p['activity_id'] : null, 'link_method' => $p['link_method'],
            'page_name' => $p['page_name'] ?? null, 'page_ref' => isset($p['page_ref']) ? (int)$p['page_ref'] : null,
            'reach' => $reach, 'views' => $num($p['views'] ?? null), 'reactions' => $num($p['reactions'] ?? null),
            'comments' => $num($p['comments'] ?? null), 'shares' => $num($p['shares'] ?? null), 'clicks' => $num($p['clicks'] ?? null),
            'video_views' => $num($p['video_views'] ?? null), 'engagement' => $eng,
            'er' => $reach && $eng !== null ? $eng / $reach : null, 'as_of' => $p['snap_date'] ?? null,
        ];
    }

    /**
     * The product-line filter for this unit's Pages: the line the header
     * switch shows, applied only when $sbu is the unit being viewed (Head
     * Office's group view reads every unit and has no line).
     */
    private static function lineSql(int $sbu, string $alias): string
    {
        return Sbu::idOrNull() === $sbu ? CementSheetProductLine::sql($alias) : '1=1';
    }

    /** Is this Page in the line being shown? */
    private static function inLine(int $sbu, array $p): bool
    {
        $line = Sbu::idOrNull() === $sbu ? CementSheetProductLine::current() : null;
        return $line === null || $p['line_id'] === null || $p['line_id'] === $line;
    }

    /** The unit's Pages over a month: followers, views, reach and engagements by day. */
    public static function pageMonth(int $sbu, string $from, string $to): array
    {
        $pages = array_values(array_filter(self::pages($sbu), static fn($p) => $p['active'] && self::inLine($sbu, $p)));
        $out = [];
        $st = Database::pdo()->prepare('SELECT * FROM dm_page_stats WHERE page_ref = ? AND snap_date BETWEEN ? AND ? ORDER BY snap_date');
        $prev = Database::pdo()->prepare('SELECT followers FROM dm_page_stats WHERE page_ref = ? AND snap_date < ? AND followers IS NOT NULL ORDER BY snap_date DESC LIMIT 1');
        foreach ($pages as $p) {
            $st->execute([$p['id'], $from, $to]);
            $days = $st->fetchAll();
            $prev->execute([$p['id'], $from]);
            $startFollowers = $prev->fetchColumn();
            $sum = static fn(string $k) => array_sum(array_map(static fn($d) => (int)$d[$k], $days)) ?: null;
            $follows = $sum('follows'); $unfollows = $sum('unfollows');
            $out[] = $p + [
                'days' => array_map(static fn($d) => ['date' => $d['snap_date'], 'reach' => $d['reach'] !== null ? (int)$d['reach'] : null,
                    'views' => $d['views'] !== null ? (int)$d['views'] : null, 'engagements' => $d['engagements'] !== null ? (int)$d['engagements'] : null], $days),
                'views_total' => $sum('views'), 'engagements_total' => $sum('engagements'), 'reach_days' => $sum('reach'),
                'net_follows' => $follows !== null || $unfollows !== null ? (int)$follows - (int)$unfollows : null,
                'followers_start' => $startFollowers !== false && $startFollowers !== null ? (int)$startFollowers : null,
            ];
        }
        return $out;
    }

    /**
     * Every company's Facebook for one month, side by side -- for Head
     * Office. A company with no Page yet still gets a row, so the gaps show.
     */
    public static function groupMonth(string $from, string $to): array
    {
        $rows = [];
        foreach (CementSheetDigitalService::units() as $u) {
            $pages = self::pageMonth($u['id'], $from, $to);
            $posts = self::monthPosts($u['id'], $from, $to);
            if (!$pages) { $rows[] = ['sbu' => $u['id'], 'unit' => $u['name'], 'page' => null]; continue; }
            foreach ($pages as $pg) {
                $mine = array_values(array_filter($posts, static fn($x) => $x['page_ref'] === $pg['id']));
                $read = array_values(array_filter($mine, static fn($x) => $x['reach'] !== null));
                $reach = array_sum(array_column($read, 'reach'));
                $eng = array_sum(array_map(static fn($x) => (int)$x['engagement'], $read));
                usort($read, static fn($a, $b) => $b['reach'] <=> $a['reach']);
                $top = $read[0] ?? null;
                $rows[] = [
                    'sbu' => $u['id'], 'unit' => $u['name'], 'page' => $pg['name'], 'page_id' => $pg['page_id'],
                    'followers' => $pg['followers'], 'net_follows' => $pg['net_follows'],
                    'posts' => count($mine), 'planned' => count(array_filter($mine, static fn($x) => $x['activity_id'])),
                    'reach' => $reach ?: null, 'engagement' => $read ? $eng : null, 'er' => $reach > 0 ? $eng / $reach : null,
                    'views' => $pg['views_total'],
                    'top' => $top ? ['title' => self::firstLine((string)$top['message']), 'reach' => $top['reach'], 'permalink' => $top['permalink']] : null,
                    'last_sync_at' => $pg['last_sync_at'], 'error' => $pg['error'],
                ];
            }
        }
        return $rows;
    }

    private static function firstLine(string $text): string
    {
        $line = trim((string)(preg_split('/\R/', $text)[0] ?? ''));
        return mb_strlen($line) > 70 ? mb_substr($line, 0, 70) . '…' : $line;
    }

    /** Connected? For the header pill. */
    public static function status(int $sbu): array
    {
        $pages = array_values(array_filter(self::pages($sbu), static fn($p) => $p['active'] && self::inLine($sbu, $p)));
        $last = null; $err = null;
        foreach ($pages as $p) {
            if ($p['last_sync_at'] && (!$last || $p['last_sync_at'] > $last)) $last = $p['last_sync_at'];
            if ($p['error']) $err = $p['name'] . ': ' . $p['error'];
        }
        return ['pages' => count($pages), 'last_sync_at' => $last, 'error' => $err,
                'names' => array_column($pages, 'name')];
    }

    /**
     * The first day the unit's Facebook numbers are complete from: the
     * first sync read back WINDOW_DAYS, so anything before that was never seen.
     */
    public static function coveredFrom(int $sbu): ?string
    {
        $st = Database::pdo()->prepare('SELECT MIN(first_seen_at) FROM dm_posts WHERE sbu_id = ?');
        $st->execute([$sbu]);
        $first = $st->fetchColumn();
        return $first ? date('Y-m-d', strtotime((string)$first) - self::WINDOW_DAYS * 86400) : null;
    }

    /** Make a plan row from a Facebook post nobody planned. */
    public static function adopt(int $postId): int
    {
        $st = Database::pdo()->prepare('SELECT * FROM dm_posts WHERE id = ?');
        $st->execute([$postId]);
        $p = $st->fetch();
        if (!$p || (int)$p['sbu_id'] !== Sbu::id() || !CementSheetDigitalService::canEdit(Sbu::id())) throw new RuntimeException('That Facebook post was not found.');
        if ($p['activity_id']) return (int)$p['activity_id'];
        $first = trim((string)preg_split('/\R/', (string)$p['message'])[0]);
        $title = mb_substr($first !== '' ? $first : 'Facebook post ' . date('d M', strtotime($p['created_time'])), 0, 120);
        $format = match (true) {
            str_contains((string)$p['media_type'], 'reel') => 'Short video / Reel',
            str_contains((string)$p['media_type'], 'video') => 'Video',
            str_contains((string)$p['media_type'], 'album') => 'Carousel',
            str_contains((string)$p['media_type'], 'photo') => 'Static image',
            default => null,
        };
        $day = substr($p['created_time'], 0, 10);
        /* The plan row belongs to the product line of the Page it was posted on. */
        $pl = Database::pdo()->prepare('SELECT line_id FROM dm_pages WHERE id = ?');
        $pl->execute([(int)$p['page_ref']]);
        $pageLine = $pl->fetchColumn() ?: null;
        $id = CementSheetActivityService::create([
            'line_id' => $pageLine,
            'activity_type_id' => CementSheetDigitalService::contentType((int)$p['sbu_id']), 'planned_date' => $day,
            'title' => $title, 'topic' => $title, 'description' => mb_substr((string)$p['message'], 0, 2000),
            'platform' => 'Facebook', 'status' => 'PUBLISHED', 'executed_date' => $day, 'planned_quantity' => 1, 'actual_quantity' => 1,
            'proof_link' => $p['permalink'] ?? '',
        ]);
        if ($format) {
            Database::pdo()->prepare('INSERT INTO dm_content (activity_id, sbu_id, format) VALUES (?,?,?) ON DUPLICATE KEY UPDATE format = VALUES(format)')
                ->execute([$id, (int)$p['sbu_id'], $format]);
        }
        self::link($postId, $id, 'MANUAL');
        return $id;
    }

    public static function manualLink(int $postId, ?int $activityId): void
    {
        $st = Database::pdo()->prepare('SELECT sbu_id FROM dm_posts WHERE id = ?');
        $st->execute([$postId]);
        if ((int)$st->fetchColumn() !== Sbu::id() || !CementSheetDigitalService::canEdit(Sbu::id())) throw new RuntimeException('That Facebook post was not found.');
        self::link($postId, $activityId, 'MANUAL');
    }
}