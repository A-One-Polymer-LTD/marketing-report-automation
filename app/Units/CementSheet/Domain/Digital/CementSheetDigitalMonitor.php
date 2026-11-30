<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of DigitalMonitor.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Digital\DigitalMonitor.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetDigitalMonitor by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to DigitalMonitor, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Digital Marketing -> Monitor: watching what the posts do after they go out.
 *
 *   reads      every time a post's numbers are read (each hour with the
 *              cron job), kept in dm_post_reads -- so the page can say how
 *              fast a post is growing and what changed since last time
 *   comments   the comments themselves, read from Facebook for posts of
 *              the last 30 days whenever their count moves, and sorted --
 *              by the AI, or by keyword rules when the AI is off -- into
 *              questions, people who want to buy (LEAD), complaints,
 *              praise, spam and the rest
 *   alerts     what needs someone: complaints and buyers nobody has
 *              answered, a post far above or below the Page's usual, a
 *              burst of negative comments, numbers that stopped arriving
 *
 * Nothing here talks to Facebook except fetchComments(), which the sync
 * (FacebookGraph) calls with the Page's own token.
 */
final class CementSheetDigitalMonitor
{
    public const TAGS = ['QUESTION', 'LEAD', 'COMPLAINT', 'PRAISE', 'OTHER', 'SPAM'];
    private const COMMENT_DAYS = 30;
    private const READS_KEEP_DAYS = 120;
    private const BATCH = 25;

    private static ?bool $installed = null;

    public static function installed(): bool
    {
        if (self::$installed === null) {
            try {
                self::$installed = (bool)Database::pdo()->query("SHOW TABLES LIKE 'dm_comments'")->fetchColumn();
            } catch (Throwable) {
                self::$installed = false;
            }
        }
        return self::$installed;
    }

    private static function need(): void
    {
        if (!self::installed()) throw new RuntimeException('Run database/024_digital_monitor.sql in phpMyAdmin first.');
    }

    /* ============================================================
       READS -- called for every post each time numbers arrive
    ============================================================ */

    /** Keep this read if the numbers moved, or the last kept read is 6 hours old. */
    public static function recordRead(string $postId, array $v): void
    {
        if (!self::installed()) return;
        $keys = ['reach', 'views', 'reactions', 'comments', 'shares', 'clicks', 'video_views'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT read_at, ' . implode(', ', $keys) . ' FROM dm_post_reads WHERE fb_post_id = ? ORDER BY read_at DESC LIMIT 1');
        $st->execute([$postId]);
        if ($last = $st->fetch()) {
            $same = true;
            foreach ($keys as $k) {
                if ((string)($last[$k] ?? '') !== (string)($v[$k] ?? '')) { $same = false; break; }
            }
            if ($same && strtotime((string)$last['read_at']) > time() - 6 * 3600) return;
        }
        $pdo->prepare('INSERT INTO dm_post_reads (fb_post_id, read_at, ' . implode(', ', $keys) . ') VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, ?)')
            ->execute(array_merge([$postId], array_map(static fn($k) => $v[$k] ?? null, $keys)));
    }

    public static function prune(): void
    {
        if (!self::installed()) return;
        Database::pdo()->exec('DELETE FROM dm_post_reads WHERE read_at < NOW() - INTERVAL ' . self::READS_KEEP_DAYS . ' DAY');
    }

    /* ============================================================
       COMMENTS -- read from Facebook
    ============================================================ */

    /**
     * Read the comments of a Page's recent posts: those never read, those
     * whose count changed, and those with a comment still waiting for the
     * Page's answer (to notice when it has been answered).
     */
    public static function fetchComments(array $page, string $token, int $maxPosts = 30): array
    {
        if (!self::installed()) return ['posts' => 0, 'new' => 0];
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            "SELECT p.fb_post_id, p.comments_read_at,
                    (SELECT s.comments FROM dm_post_stats s WHERE s.fb_post_id = p.fb_post_id ORDER BY s.snap_date DESC LIMIT 1) AS fb_count,
                    (SELECT COUNT(*) FROM dm_comments c WHERE c.fb_post_id = p.fb_post_id AND c.parent_id IS NULL) AS have_top,
                    (SELECT COUNT(*) FROM dm_comments c WHERE c.fb_post_id = p.fb_post_id AND c.by_page = 0 AND c.page_replied = 0
                        AND c.handled_at IS NULL AND c.tag IN ('QUESTION','LEAD','COMPLAINT')) AS waiting
               FROM dm_posts p
              WHERE p.page_ref = ? AND p.created_time >= NOW() - INTERVAL " . self::COMMENT_DAYS . " DAY
              ORDER BY p.created_time DESC LIMIT 80");
        $st->execute([(int)$page['id']]);
        $due = [];
        foreach ($st->fetchAll() as $r) {
            $never = $r['comments_read_at'] === null;
            $moved = $r['fb_count'] !== null && (int)$r['fb_count'] !== (int)$r['have_top'];
            $stale = (int)$r['waiting'] > 0 && strtotime((string)$r['comments_read_at']) < time() - 3600;
            if (($never && ($r['fb_count'] === null || (int)$r['fb_count'] > 0)) || $moved || $stale) $due[] = $r['fb_post_id'];
            if ($never && $r['fb_count'] !== null && (int)$r['fb_count'] === 0) {
                $pdo->prepare('UPDATE dm_posts SET comments_read_at = NOW() WHERE fb_post_id = ?')->execute([$r['fb_post_id']]);
            }
            if (count($due) >= $maxPosts) break;
        }

        $ins = $pdo->prepare(
            'INSERT INTO dm_comments (sbu_id, page_ref, fb_post_id, fb_comment_id, parent_id, from_id, from_name, by_page, message, created_time,
                                      like_count, reply_count, permalink)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE message = VALUES(message), like_count = VALUES(like_count), reply_count = VALUES(reply_count),
               permalink = COALESCE(VALUES(permalink), permalink), from_name = COALESCE(VALUES(from_name), from_name)');
        $new = 0;
        foreach ($due as $postId) {
            $before = (int)$pdo->query('SELECT COUNT(*) FROM dm_comments WHERE fb_post_id = ' . $pdo->quote($postId))->fetchColumn();
            try {
                $r = CementSheetFacebookGraph::call('GET', "$postId/comments", ['filter' => 'stream', 'order' => 'reverse_chronological', 'limit' => 100,
                    'fields' => 'id,message,created_time,from{id,name},like_count,comment_count,parent{id},permalink_url'], $token, 60);
                $rows = (array)($r['data'] ?? []);
                for ($i = 0; $i < 4 && !empty($r['paging']['next']); $i++) {
                    $r = CementSheetFacebookGraph::call('GET', (string)$r['paging']['next'], [], $token, 60);
                    $rows = array_merge($rows, (array)($r['data'] ?? []));
                }
            } catch (FacebookError $e) {
                /* A post deleted on Facebook (code 100) is skipped; a missing
                   permission, a dead token or a rate limit stops the reading. */
                if ($e->getCode() !== 100) throw $e;
                $pdo->prepare('UPDATE dm_posts SET comments_read_at = NOW() WHERE fb_post_id = ?')->execute([$postId]);
                continue;
            }
            foreach ($rows as $c) {
                if (empty($c['id'])) continue;
                $t = strtotime((string)($c['created_time'] ?? '')) ?: time();
                $fromId = isset($c['from']['id']) ? (string)$c['from']['id'] : null;
                $ins->execute([(int)$page['sbu_id'], (int)$page['id'], $postId, (string)$c['id'], $c['parent']['id'] ?? null,
                    $fromId, isset($c['from']['name']) ? mb_substr((string)$c['from']['name'], 0, 160) : null,
                    $fromId !== null && $fromId === (string)$page['page_id'] ? 1 : 0,
                    mb_substr((string)($c['message'] ?? ''), 0, 8000), date('Y-m-d H:i:s', $t),
                    isset($c['like_count']) ? (int)$c['like_count'] : null, isset($c['comment_count']) ? (int)$c['comment_count'] : null,
                    isset($c['permalink_url']) ? mb_substr((string)$c['permalink_url'], 0, 500) : null]);
            }
            $pdo->prepare('UPDATE dm_posts SET comments_read_at = NOW() WHERE fb_post_id = ?')->execute([$postId]);
            $new += max(0, (int)$pdo->query('SELECT COUNT(*) FROM dm_comments WHERE fb_post_id = ' . $pdo->quote($postId))->fetchColumn() - $before);
        }
        /* A comment the Page has answered no longer waits: one written on the
           post once the Page has replied under it; a reply inside a thread
           once the Page has written in that thread after it. */
        $pdo->prepare('UPDATE dm_comments c JOIN (SELECT DISTINCT parent_id FROM dm_comments WHERE by_page = 1 AND parent_id IS NOT NULL AND page_ref = ?) r
                          ON r.parent_id = c.fb_comment_id SET c.page_replied = 1 WHERE c.page_replied = 0')->execute([(int)$page['id']]);
        $pdo->prepare('UPDATE dm_comments c JOIN (SELECT parent_id, MAX(created_time) last_at FROM dm_comments
                                                   WHERE by_page = 1 AND parent_id IS NOT NULL AND page_ref = ? GROUP BY parent_id) r
                          ON r.parent_id = c.parent_id AND c.created_time <= r.last_at
                          SET c.page_replied = 1 WHERE c.page_replied = 0 AND c.by_page = 0')->execute([(int)$page['id']]);
        return ['posts' => count($due), 'new' => $new];
    }

    /* ============================================================
       SORTING -- what each person wants
    ============================================================ */

    /** Sort comments nobody has sorted yet: the AI when it is set up, keyword rules otherwise. */
    public static function sortPending(?int $sbu = null, int $maxBatches = 4): array
    {
        if (!self::installed()) return ['sorted' => 0];
        $pdo = Database::pdo();
        $sql = 'SELECT c.id, c.sbu_id, c.message, p.message AS post FROM dm_comments c LEFT JOIN dm_posts p ON p.fb_post_id = c.fb_post_id
                 WHERE c.tag IS NULL AND c.by_page = 0' . ($sbu ? ' AND c.sbu_id = ' . (int)$sbu : '') . '
                 ORDER BY c.created_time DESC LIMIT ' . ($maxBatches * self::BATCH);
        $rows = $pdo->query($sql)->fetchAll();
        if (!$rows) return ['sorted' => 0];

        $save = $pdo->prepare('UPDATE dm_comments SET tag = ?, sentiment = ?, urgent = ?, ai_note = ?, sorted_by = ? WHERE id = ?');
        $byUnit = [];
        foreach ($rows as $r) $byUnit[(int)$r['sbu_id']][] = $r;
        $n = 0; $byAi = 0;
        foreach ($byUnit as $unit => $list) {
            foreach (array_chunk($list, self::BATCH) as $chunk) {
                $ai = [];
                $provider = 'rules';
                if (CementSheetDigitalAI::status()['text'] && self::aiAllowance($unit) > 0) {
                    try {
                        [$ai, $provider] = CementSheetDigitalAI::sortComments($unit, array_map(static fn($r) => [
                            'id' => (int)$r['id'], 'text' => (string)$r['message'],
                            'post' => trim((string)preg_split('/\R/', (string)$r['post'])[0])], $chunk));
                    } catch (Throwable $e) {
                        error_log('Monitor: the AI could not sort comments -- ' . $e->getMessage());
                    }
                }
                foreach ($chunk as $r) {
                    $id = (int)$r['id'];
                    $res = $ai[$id] ?? self::rules((string)$r['message']);
                    $save->execute([$res['tag'], $res['sentiment'], $res['urgent'] ? 1 : 0, $res['note'], isset($ai[$id]) ? $provider : 'rules', $id]);
                    $n++;
                    if (isset($ai[$id])) $byAi++;
                }
            }
        }
        return ['sorted' => $n, 'by_ai' => $byAi];
    }

    /** Sorting batches still allowed today for a unit (AI_DAILY_COMMENT_BATCHES, default 40). */
    private static function aiAllowance(int $sbu): int
    {
        $cap = max(0, (int)(Env::get('AI_DAILY_COMMENT_BATCHES', '') ?: 40));
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM dm_ai_log WHERE sbu_id = ? AND kind = 'COMMENTS' AND created_at >= CURDATE()");
        $st->execute([$sbu]);
        return $cap - (int)$st->fetchColumn();
    }

    /**
     * Keyword rules, Bangla and English: the fallback when the AI is off
     * or busy. Coarser than the AI, but never empty-handed.
     */
    public static function rules(string $text): array
    {
        $t = mb_strtolower($text);
        $has = static fn(string $re) => preg_match('~' . $re . '~u', $t) === 1;
        $complaint = $has('খারাপ|বাজে|ভাঙ|ফাট|লিক|সমস্যা|প্রতারণা|ভুয়া|নষ্ট|অভিযোগ|বিরক্ত|ফেরত|ঠকা|leak|problem|fake|fraud|complain|damage|broken|crack|poor|worst|bad quality|refund|cheat');
        $lead = $has('দাম|প্রাইস|কত টাকা|কতো টাকা|রেট|ডিলার|কোথায় পা|কিভাবে কিন|কীভাবে কিন|অর্ডার|কিনতে|ডেলিভারি|পাওয়া যাবে|পাওয়া যাবে|ইনবক্স|নাম্বার|নম্বর|যোগাযোগ|শোরুম|price|rate|dealer|order|buy|delivery|available|inbox|number|contact|whatsapp|showroom|\bcall\b');
        $question = $has('\?|？|কি\s|কী|কেন|কিভাবে|কীভাবে|কবে|কোন|জানতে|how|what|when|where|which|why|can i|do you');
        $praise = $has('ধন্যবাদ|ভালো|ভাল\b|চমৎকার|সুন্দর|অসাধারণ|দারুণ|great|good|nice|best|love|excellent|awesome|thanks|thank you|👍|❤|😍|🔥|👏');
        $spam = $has('https?://') && $has('earn|income|crypto|bitcoin|loan|ইনকাম|আয় করুন|bet|casino');
        $tag = match (true) {
            $spam => 'SPAM',
            $complaint => 'COMPLAINT',
            $lead => 'LEAD',
            $question => 'QUESTION',
            $praise => 'PRAISE',
            default => 'OTHER',
        };
        return ['tag' => $tag, 'sentiment' => $tag === 'COMPLAINT' ? 'NEGATIVE' : ($tag === 'PRAISE' ? 'POSITIVE' : 'NEUTRAL'),
                'urgent' => $tag === 'COMPLAINT', 'note' => null];
    }

    /* ============================================================
       THE MONITOR TAB
    ============================================================ */

    public static function board(int $sbu, int $days = 30): array
    {
        self::need();
        $pdo = Database::pdo();
        $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $posts = CementSheetDigitalService::withPlan($sbu, CementSheetDigitalSync::monthPosts($sbu, $from, date('Y-m-d')));
        $ids = array_column($posts, 'fb_post_id');

        /* Reads of the last 8 days: growth since the last read, over 24 hours, and the curve. */
        $reads = [];
        if ($ids) {
            $st = $pdo->prepare('SELECT fb_post_id, read_at, views, reach, reactions, comments, shares FROM dm_post_reads
                                  WHERE fb_post_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND read_at >= NOW() - INTERVAL 8 DAY
                                  ORDER BY read_at');
            $st->execute($ids);
            foreach ($st->fetchAll() as $r) $reads[$r['fb_post_id']][] = $r;
        }

        /* The Page's usual: the median views (else reach) of its posts at least two days old, last 60 days. */
        $usual = [];
        $st = $pdo->prepare("SELECT p.page_ref, COALESCE(s.views, s.reach) AS v FROM dm_posts p
                               JOIN dm_post_stats s ON s.fb_post_id = p.fb_post_id
                                AND s.snap_date = (SELECT MAX(s2.snap_date) FROM dm_post_stats s2 WHERE s2.fb_post_id = p.fb_post_id)
                              WHERE p.sbu_id = ? AND p.created_time BETWEEN NOW() - INTERVAL 60 DAY AND NOW() - INTERVAL 2 DAY
                                AND COALESCE(s.views, s.reach) IS NOT NULL");
        $st->execute([$sbu]);
        $vals = [];
        foreach ($st->fetchAll() as $r) $vals[(int)$r['page_ref']][] = (int)$r['v'];
        foreach ($vals as $pg => $list) if (count($list) >= 3) $usual[$pg] = self::median($list);

        /* Waiting comments per post. */
        $waiting = [];
        $st = $pdo->prepare("SELECT fb_post_id, COUNT(*) n FROM dm_comments WHERE sbu_id = ? AND by_page = 0 AND page_replied = 0
                                AND handled_at IS NULL AND tag IN ('QUESTION','LEAD','COMPLAINT') GROUP BY fb_post_id");
        $st->execute([$sbu]);
        foreach ($st->fetchAll() as $r) $waiting[$r['fb_post_id']] = (int)$r['n'];

        $out = [];
        foreach ($posts as $p) {
            $rs = $reads[$p['fb_post_id']] ?? [];
            $last = $rs ? $rs[count($rs) - 1] : null;
            $prev = count($rs) > 1 ? $rs[count($rs) - 2] : null;
            $dayAgo = null;
            foreach ($rs as $r) if (strtotime((string)$r['read_at']) <= time() - 86400) $dayAgo = $r;
            $delta = static fn(?array $a, ?array $b, string $k) => ($a && $b && $a[$k] !== null && $b[$k] !== null) ? (int)$a[$k] - (int)$b[$k] : null;
            $v = $p['views'] ?? $p['reach'];
            $base = $usual[$p['page_ref']] ?? null;
            $age = max(1, (time() - strtotime((string)$p['created'])) / 3600);
            $badge = null;
            if ($base && $v !== null) {
                if ($v >= 2 * $base) $badge = ['k' => 'top', 'text' => round($v / $base, 1) . '× the usual'];
                elseif ($age <= 72 && $v >= $base) $badge = ['k' => 'rising', 'text' => 'Beat the usual in ' . self::hours($age)];
                elseif ($age >= 48 && $v < 0.5 * $base) $badge = ['k' => 'low', 'text' => round($v / $base * 100) . '% of the usual'];
            }
            /* The growth curve: views (else reach) at the end of each of the last 7 days. */
            $curve = [];
            foreach ($rs as $r) $curve[substr((string)$r['read_at'], 0, 10)] = $r['views'] ?? $r['reach'];
            $out[] = [
                'post_ref' => $p['post_ref'], 'title' => $p['title'], 'created' => $p['created'], 'page' => $p['page_name'],
                'permalink' => $p['permalink'], 'picture' => $p['media_first'], 'media_type' => $p['media_type'],
                'views' => $p['views'], 'reach' => $p['reach'], 'reactions' => $p['reactions'], 'comments' => $p['comments'],
                'shares' => $p['shares'], 'clicks' => $p['clicks'], 'er' => $p['er'],
                'since_last' => $prev ? ['views' => $delta($last, $prev, 'views'), 'reactions' => $delta($last, $prev, 'reactions'),
                                         'comments' => $delta($last, $prev, 'comments'), 'shares' => $delta($last, $prev, 'shares'),
                                         'at' => $prev['read_at']] : null,
                'last_24h' => $dayAgo ? ['views' => $delta($last, $dayAgo, 'views'), 'comments' => $delta($last, $dayAgo, 'comments'),
                                         'shares' => $delta($last, $dayAgo, 'shares')] : null,
                'curve' => array_values(array_slice($curve, -7)),
                'badge' => $badge, 'usual' => $base, 'waiting' => $waiting[$p['fb_post_id']] ?? 0,
            ];
        }

        $kpis = self::kpis($sbu);
        $summary = self::summary($sbu);
        $lastRead = $ids ? $pdo->query('SELECT MAX(read_at) FROM dm_post_reads WHERE fb_post_id IN (' . implode(',', array_map([$pdo, 'quote'], $ids)) . ')')->fetchColumn() : null;
        return [
            'days' => $days, 'posts' => $out, 'kpis' => $kpis, 'comments' => $summary,
            'alerts' => self::alerts($sbu, $out, $summary, $kpis, $lastRead ?: null),
            'last_read' => $lastRead ?: null, 'can_edit' => CementSheetDigitalService::canEdit($sbu),
            'ai' => CementSheetDigitalAI::status()['text'],
            'connected' => class_exists('CementSheetFacebookGraph') ? CementSheetFacebookGraph::connectedCount($sbu) : 0,
        ];
    }

    /** This week against last week: the Page's own numbers, and the comments. */
    private static function kpis(int $sbu): array
    {
        $pdo = Database::pdo();
        $sum = static function (string $from, string $to) use ($pdo, $sbu): array {
            $st = $pdo->prepare('SELECT SUM(s.views) views, SUM(s.reach) reach, SUM(s.engagements) eng, SUM(s.follows) f, SUM(s.unfollows) u
                                   FROM dm_page_stats s JOIN dm_pages p ON p.id = s.page_ref WHERE p.sbu_id = ?' . self::linePages($sbu, 'p.id') . ' AND s.snap_date BETWEEN ? AND ?');
            $st->execute([$sbu, $from, $to]);
            $a = $st->fetch() ?: [];
            $c = $pdo->prepare('SELECT COUNT(*) FROM dm_comments WHERE sbu_id = ?' . self::linePages($sbu, 'page_ref') . ' AND by_page = 0 AND created_time BETWEEN ? AND ?');
            $c->execute([$sbu, $from . ' 00:00:00', $to . ' 23:59:59']);
            $p = $pdo->prepare('SELECT COUNT(*) n, SUM((SELECT s.shares FROM dm_post_stats s WHERE s.fb_post_id = x.fb_post_id ORDER BY s.snap_date DESC LIMIT 1)) sh
                                  FROM dm_posts x WHERE x.sbu_id = ?' . self::linePages($sbu, 'x.page_ref') . ' AND x.created_time BETWEEN ? AND ?');
            $p->execute([$sbu, $from . ' 00:00:00', $to . ' 23:59:59']);
            $pp = $p->fetch() ?: [];
            $n = static fn($v) => $v === null ? null : (int)$v;
            return ['views' => $n($a['views'] ?? null), 'reach' => $n($a['reach'] ?? null), 'engagements' => $n($a['eng'] ?? null),
                    'followers' => ($a['f'] ?? null) === null && ($a['u'] ?? null) === null ? null : (int)$a['f'] - (int)$a['u'],
                    'comments' => (int)$c->fetchColumn(), 'posts' => (int)($pp['n'] ?? 0), 'shares' => $n($pp['sh'] ?? null)];
        };
        $now = $sum(date('Y-m-d', strtotime('-6 days')), date('Y-m-d'));
        $before = $sum(date('Y-m-d', strtotime('-13 days')), date('Y-m-d', strtotime('-7 days')));
        $out = [];
        foreach ($now as $k => $v) {
            $b = $before[$k];
            $out[$k] = ['now' => $v, 'before' => $b, 'change' => ($v !== null && $b) ? ($v - $b) / abs($b) : null];
        }
        return $out;
    }

    /** Comments waiting, by kind, and the mood of the week. */
    private static function summary(int $sbu): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT tag, COUNT(*) n, SUM(urgent) u FROM dm_comments WHERE sbu_id = ? AND by_page = 0 AND page_replied = 0
                                AND handled_at IS NULL AND tag IN ('QUESTION','LEAD','COMPLAINT')
                                AND created_time >= NOW() - INTERVAL " . self::COMMENT_DAYS . ' DAY GROUP BY tag');
        $st->execute([$sbu]);
        $wait = ['QUESTION' => 0, 'LEAD' => 0, 'COMPLAINT' => 0];
        $urgent = 0;
        foreach ($st->fetchAll() as $r) { $wait[$r['tag']] = (int)$r['n']; $urgent += (int)$r['u']; }
        $m = $pdo->prepare("SELECT sentiment, COUNT(*) n FROM dm_comments WHERE sbu_id = ? AND by_page = 0 AND created_time >= NOW() - INTERVAL 7 DAY
                              AND sentiment IS NOT NULL GROUP BY sentiment");
        $m->execute([$sbu]);
        $mood = ['POSITIVE' => 0, 'NEUTRAL' => 0, 'NEGATIVE' => 0];
        foreach ($m->fetchAll() as $r) $mood[$r['sentiment']] = (int)$r['n'];
        $d = $pdo->prepare('SELECT COUNT(*) FROM dm_comments WHERE sbu_id = ? AND by_page = 0 AND first_seen_at >= NOW() - INTERVAL 1 DAY');
        $d->execute([$sbu]);
        $u = $pdo->prepare('SELECT COUNT(*) FROM dm_comments WHERE sbu_id = ? AND by_page = 0 AND tag IS NULL');
        $u->execute([$sbu]);
        return ['waiting' => $wait, 'waiting_total' => array_sum($wait), 'urgent' => $urgent, 'mood_7d' => $mood,
                'new_24h' => (int)$d->fetchColumn(), 'unsorted' => (int)$u->fetchColumn()];
    }

    /** What needs someone, most pressing first. */
    private static function alerts(int $sbu, array $posts, array $sum, array $kpis, ?string $lastRead): array
    {
        $a = [];
        $pdo = Database::pdo();
        $w = $sum['waiting'];
        if ($w['COMPLAINT']) {
            $a[] = ['tone' => 'bad', 'title' => $w['COMPLAINT'] . ' complaint' . ($w['COMPLAINT'] === 1 ? '' : 's') . ' with no answer yet',
                    'text' => 'Answer on Facebook, then mark them done here.', 'go' => 'COMPLAINT'];
        }
        if ($w['LEAD']) {
            $a[] = ['tone' => 'warn', 'title' => $w['LEAD'] . ' ' . ($w['LEAD'] === 1 ? 'person wants' : 'people want') . ' to buy',
                    'text' => 'They asked for a price, a dealer, delivery or a contact. A quick answer is a sale.', 'go' => 'LEAD'];
        }
        if ($w['QUESTION']) {
            $a[] = ['tone' => 'info', 'title' => $w['QUESTION'] . ' question' . ($w['QUESTION'] === 1 ? '' : 's') . ' waiting',
                    'text' => 'Nobody from the Page has answered yet.', 'go' => 'QUESTION'];
        }
        /* A burst of negative comments on one post in a day. */
        $titles = array_column($posts, 'title', 'post_ref');
        $st = $pdo->prepare("SELECT c.fb_post_id, COUNT(*) n, MAX(p.id) ref, MAX(p.message) msg FROM dm_comments c JOIN dm_posts p ON p.fb_post_id = c.fb_post_id
                              WHERE c.sbu_id = ? AND c.by_page = 0 AND c.sentiment = 'NEGATIVE' AND c.created_time >= NOW() - INTERVAL 1 DAY
                              GROUP BY c.fb_post_id HAVING n >= 3");
        $st->execute([$sbu]);
        foreach ($st->fetchAll() as $r) {
            $t = $titles[(int)$r['ref']] ?? trim((string)preg_split('/\R/', (string)$r['msg'])[0]);
            $a[] = ['tone' => 'bad', 'title' => $r['n'] . ' negative comments in a day',
                    'text' => 'On "' . mb_substr($t, 0, 60) . '". Worth a look before it spreads.', 'post' => (int)$r['ref']];
        }
        /* Posts far above or below the usual: the three best and the two weakest, newest first. */
        $good = 0; $weak = 0;
        foreach ($posts as $p) {
            if (!$p['badge']) continue;
            if ($p['badge']['k'] === 'top' && $good < 3 && strtotime($p['created']) >= time() - 14 * 86400) {
                $good++;
                $a[] = ['tone' => 'good', 'title' => 'Doing very well: ' . mb_substr($p['title'], 0, 60),
                        'text' => self::num($p['views'] ?? $p['reach']) . ' views, ' . $p['badge']['text'] . ' for ' . $p['page'] . '. Boost it, or post more like it.', 'post' => $p['post_ref']];
            } elseif ($p['badge']['k'] === 'rising' && $good < 3) {
                $good++;
                $a[] = ['tone' => 'good', 'title' => 'Rising: ' . mb_substr($p['title'], 0, 60), 'text' => $p['badge']['text'] . '.', 'post' => $p['post_ref']];
            } elseif ($p['badge']['k'] === 'low' && $weak < 2 && strtotime($p['created']) >= time() - 7 * 86400) {
                $weak++;
                $a[] = ['tone' => 'watch', 'title' => 'Below the usual: ' . mb_substr($p['title'], 0, 60),
                        'text' => $p['badge']['text'] . ' after ' . self::hours((time() - strtotime($p['created'])) / 3600) . '. Try a different picture or time next.', 'post' => $p['post_ref']];
            }
        }
        $v = $kpis['views'];
        if ($v['change'] !== null && $v['before'] >= 100) {
            if ($v['change'] <= -0.3) $a[] = ['tone' => 'watch', 'title' => 'Page views down ' . round(-$v['change'] * 100) . '% this week',
                'text' => self::num($v['now']) . ' against ' . self::num($v['before']) . ' the week before.'];
            elseif ($v['change'] >= 0.3) $a[] = ['tone' => 'good', 'title' => 'Page views up ' . round($v['change'] * 100) . '% this week',
                'text' => self::num($v['now']) . ' against ' . self::num($v['before']) . ' the week before.'];
        }
        $conn = class_exists('CementSheetFacebookGraph') ? CementSheetFacebookGraph::connectedCount($sbu) : 0;
        if ($conn && $lastRead && strtotime($lastRead) < time() - 3 * 3600) {
            $a[] = ['tone' => 'watch', 'title' => 'Numbers last read ' . self::hours((time() - strtotime($lastRead)) / 3600) . ' ago',
                    'text' => 'They should arrive every hour. Check the cron job in cPanel, or press Read the Pages now in Setup.'];
        }
        return $a;
    }

    /**
     * " AND <col> IN (the Pages of the line being shown)" -- Cement Sheet
     * or Dura Roof, as the header switch says, for the unit being viewed.
     * Empty when every Page counts.
     */
    private static function linePages(int $sbu, string $col): string
    {
        $line = Sbu::idOrNull() === $sbu ? CementSheetProductLine::current() : null;
        if ($line === null) return '';
        $ids = array_column(array_filter(CementSheetDigitalSync::pages($sbu), static fn($p) => $p['line_id'] === $line), 'id');
        return ' AND ' . $col . ' IN (' . ($ids ? implode(',', array_map('intval', $ids)) : '0') . ')';
    }

    /** The comments inbox. $filter: WAITING, LEAD, QUESTION, COMPLAINT, NEGATIVE, PRAISE, DONE, ALL. */
    public static function comments(int $sbu, string $filter = 'WAITING', int $offset = 0, int $limit = 40): array
    {
        self::need();
        $where = ['c.sbu_id = ?' . self::linePages($sbu, 'c.page_ref'), 'c.by_page = 0'];
        $args = [$sbu];
        $open = "c.page_replied = 0 AND c.handled_at IS NULL";
        switch ($filter) {
            case 'WAITING': $where[] = "$open AND c.tag IN ('QUESTION','LEAD','COMPLAINT')"; break;
            case 'LEAD': case 'QUESTION': case 'COMPLAINT': case 'PRAISE': $where[] = 'c.tag = ?'; $args[] = $filter; break;
            case 'NEGATIVE': $where[] = "c.sentiment = 'NEGATIVE'"; break;
            case 'DONE': $where[] = '(c.handled_at IS NOT NULL OR c.page_replied = 1)'; break;
            default: break;
        }
        $pdo = Database::pdo();
        $sql = 'SELECT c.*, p.id AS post_ref, p.message AS post_message, p.permalink AS post_link, pg.name AS page_name, u.full_name AS handled_name,
                       a.title AS plan_title
                  FROM dm_comments c JOIN dm_posts p ON p.fb_post_id = c.fb_post_id JOIN dm_pages pg ON pg.id = c.page_ref
                  LEFT JOIN activities a ON a.id = p.activity_id AND a.deleted_at IS NULL
                  LEFT JOIN users u ON u.id = c.handled_by
                 WHERE ' . implode(' AND ', $where);
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM (' . $sql . ') x');
        $cnt->execute($args);
        $st = $pdo->prepare($sql . ' ORDER BY c.urgent DESC, c.created_time DESC LIMIT ' . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset));
        $st->execute($args);
        return ['total' => (int)$cnt->fetchColumn(), 'items' => array_map([self::class, 'shapeComment'], $st->fetchAll())];
    }

    private static function shapeComment(array $c): array
    {
        return [
            'id' => (int)$c['id'], 'from' => $c['from_name'], 'text' => $c['message'], 'at' => $c['created_time'],
            'tag' => $c['tag'], 'sentiment' => $c['sentiment'], 'urgent' => (bool)$c['urgent'], 'note' => $c['ai_note'],
            'sorted_by' => $c['sorted_by'], 'likes' => $c['like_count'] !== null ? (int)$c['like_count'] : null,
            'replied' => (bool)$c['page_replied'], 'by_page' => (bool)$c['by_page'],
            'done' => $c['handled_at'] ? ['by' => $c['handled_name'] ?? null, 'at' => $c['handled_at']] : null,
            'link' => $c['permalink'] ?: ($c['post_link'] ?? null),
            'post' => isset($c['post_ref']) ? ['ref' => (int)$c['post_ref'], 'page' => $c['page_name'] ?? null, 'link' => $c['post_link'] ?? null,
                'title' => mb_substr(($c['plan_title'] ?? '') !== '' ? (string)$c['plan_title'] : trim((string)preg_split('/\R/', (string)($c['post_message'] ?? ''))[0]), 0, 90)] : null,
            'parent' => $c['parent_id'],
        ];
    }

    /** One post: its numbers read by read, and its comments with the Page's answers under them. */
    public static function post(int $sbu, int $postRef): array
    {
        self::need();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT p.*, pg.name AS page_name FROM dm_posts p JOIN dm_pages pg ON pg.id = p.page_ref WHERE p.id = ? AND p.sbu_id = ?');
        $st->execute([$postRef, $sbu]);
        $p = $st->fetch();
        if (!$p) throw new RuntimeException('That post was not found.');
        $shaped = CementSheetDigitalService::withPlan($sbu, CementSheetDigitalSync::monthPosts($sbu, substr((string)$p['created_time'], 0, 10), substr((string)$p['created_time'], 0, 10)));
        $shaped = array_values(array_filter($shaped, static fn($x) => $x['post_ref'] === $postRef))[0] ?? null;
        $r = $pdo->prepare('SELECT read_at, views, reach, reactions, comments, shares, clicks FROM dm_post_reads WHERE fb_post_id = ? ORDER BY read_at');
        $r->execute([$p['fb_post_id']]);
        $c = $pdo->prepare('SELECT c.*, u.full_name AS handled_name FROM dm_comments c LEFT JOIN users u ON u.id = c.handled_by WHERE c.fb_post_id = ? ORDER BY c.created_time');
        $c->execute([$p['fb_post_id']]);
        $all = array_map([self::class, 'shapeComment'], $c->fetchAll());
        $rawIds = [];
        $st2 = $pdo->prepare('SELECT id, fb_comment_id FROM dm_comments WHERE fb_post_id = ?');
        $st2->execute([$p['fb_post_id']]);
        foreach ($st2->fetchAll() as $x) $rawIds[(int)$x['id']] = $x['fb_comment_id'];
        $top = [];
        $replies = [];
        foreach ($all as $x) {
            if ($x['parent']) $replies[$x['parent']][] = $x;
            else $top[] = $x;
        }
        foreach ($top as &$t) $t['replies'] = $replies[$rawIds[$t['id']] ?? ''] ?? [];
        unset($t);
        return ['post' => $shaped, 'reads' => array_map(static fn($x) => [
                    'at' => $x['read_at'], 'views' => $x['views'] !== null ? (int)$x['views'] : null, 'reach' => $x['reach'] !== null ? (int)$x['reach'] : null,
                    'reactions' => $x['reactions'] !== null ? (int)$x['reactions'] : null, 'comments' => $x['comments'] !== null ? (int)$x['comments'] : null,
                    'shares' => $x['shares'] !== null ? (int)$x['shares'] : null], $r->fetchAll()),
                'comments' => array_reverse($top), 'can_edit' => CementSheetDigitalService::canEdit($sbu)];
    }

    /** Mark a comment dealt with (or not). */
    public static function handle(int $id, bool $done): array
    {
        self::need();
        $st = Database::pdo()->prepare('SELECT sbu_id FROM dm_comments WHERE id = ?');
        $st->execute([$id]);
        $sbu = (int)$st->fetchColumn();
        if (!$sbu || !CementSheetDigitalService::canEdit($sbu)) throw new RuntimeException('That comment was not found.');
        Database::pdo()->prepare('UPDATE dm_comments SET handled_by = ?, handled_at = ? WHERE id = ?')
            ->execute([$done ? ($_SESSION['user_id'] ?? null) : null, $done ? date('Y-m-d H:i:s') : null, $id]);
        return ['done' => $done];
    }

    /** Re-sort one comment by hand (the AI or the rules got it wrong). */
    public static function retag(int $id, string $tag): array
    {
        self::need();
        $tag = strtoupper($tag);
        if (!in_array($tag, self::TAGS, true)) throw new InvalidArgumentException('Unknown kind of comment.');
        $st = Database::pdo()->prepare('SELECT sbu_id FROM dm_comments WHERE id = ?');
        $st->execute([$id]);
        $sbu = (int)$st->fetchColumn();
        if (!$sbu || !CementSheetDigitalService::canEdit($sbu)) throw new RuntimeException('That comment was not found.');
        Database::pdo()->prepare("UPDATE dm_comments SET tag = ?, sorted_by = 'person',
                                         sentiment = CASE WHEN ? = 'COMPLAINT' THEN 'NEGATIVE' WHEN ? = 'PRAISE' THEN 'POSITIVE' ELSE sentiment END WHERE id = ?")
            ->execute([$tag, $tag, $tag, $id]);
        return ['tag' => $tag];
    }

    /* ---------------- small helpers ---------------- */

    private static function median(array $v): float
    {
        sort($v);
        $n = count($v);
        return $n % 2 ? (float)$v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }

    private static function hours(float $h): string
    {
        return $h < 48 ? round($h) . ' h' : round($h / 24) . ' days';
    }

    private static function num(?int $n): string
    {
        if ($n === null) return '—';
        return $n >= 1000000 ? round($n / 1000000, 1) . 'M' : ($n >= 1000 ? round($n / 1000, 1) . 'K' : (string)$n);
    }
}