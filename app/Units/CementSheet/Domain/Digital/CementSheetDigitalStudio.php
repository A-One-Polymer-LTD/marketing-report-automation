<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of DigitalStudio.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Digital\DigitalStudio.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetDigitalStudio by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to DigitalStudio, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Create & Post: write a post, get it approved, and n8n publishes it.
 *
 *   Draft ──submit──► Waiting approval ──approve──► Approved ──n8n──► Posted
 *     ▲                     │                          │                 │
 *     └──── edit ◄─ Rejected (with a reason)     Cancelled         Failed / Partly posted
 *                                                                         └─ retry
 *
 * One post can go to several of the unit's Pages. Each Page's post is
 * its own plan row -- one Facebook post, one row, as the rest of the
 * system counts them. The first Page uses the plan row picked (or a new
 * one); each further Page gets its own row, named after the Page.
 *
 * Who approves: the unit's super admin, and anyone listed in Setup ->
 * Post approvers. An approver can approve their own post.
 *
 * The Facebook token never comes here. n8n asks automation.php for the
 * posts that are due (route=publish-due), posts them with the token it
 * holds, and reports back (route=publish-result).
 *
 * Everything that happens is a line in dm_events: the history panel.
 */
final class CementSheetDigitalStudio
{
    public const LABEL = [
        'DRAFT' => 'Draft', 'SUBMITTED' => 'Waiting approval', 'APPROVED' => 'Approved', 'REJECTED' => 'Sent back',
        'POSTING' => 'Posting', 'POSTED' => 'Posted', 'PARTIAL' => 'Partly posted', 'FAILED' => 'Failed', 'CANCELLED' => 'Cancelled',
    ];
    private const MAX_IMAGES = 10;
    private const STUCK_MINUTES = 15;
    private const MAX_ATTEMPTS = 3;

    private static ?bool $installed = null;

    /** Is 021_digital_studio.sql in? Asked once a request. */
    public static function installed(): bool
    {
        if (self::$installed === null) {
            try { self::$installed = (bool)Database::pdo()->query("SHOW TABLES LIKE 'dm_compose'")->fetch(); }
            catch (Throwable $e) { self::$installed = false; }
        }
        return self::$installed;
    }

    private static function need(): void
    {
        if (!self::installed()) throw new RuntimeException('Run database/021_digital_studio.sql in phpMyAdmin first.');
    }

    /* ============================================================
       WHO
    ============================================================ */

    /**
     * Who approves posts: anyone with Approve on Create & Post in their
     * own unit (Roles & access). Before 022 runs, the unit's super admin
     * and the people ticked in Setup, as it was.
     */
    public static function canApprove(int $sbu): bool
    {
        if (!self::installed() || Sbu::isGroup() || $sbu !== Sbu::id()) return false;
        if (Access::installed()) return Access::can('digital_post', Access::APPROVE);
        if (!CementSheetDigitalService::canEdit($sbu, 'digital_post')) return false;
        if (super_admin()) return true;
        $st = Database::pdo()->prepare('SELECT 1 FROM dm_approvers WHERE sbu_id = ? AND user_id = ?');
        $st->execute([$sbu, (int)($_SESSION['user_id'] ?? 0)]);
        return (bool)$st->fetchColumn();
    }

    /** The unit's people, and who may approve posts. */
    public static function approvers(int $sbu): array
    {
        self::need();
        if (Access::installed()) {
            return array_map(static fn($u) => ['id' => (int)$u['id'], 'staff_id' => $u['staff_id'], 'name' => $u['full_name'],
                'super' => (bool)$u['is_super_admin'], 'approver' => true], Access::peopleWith($sbu, 'digital_post', Access::APPROVE));
        }
        $st = Database::pdo()->prepare(
            "SELECT u.id, u.staff_id, u.full_name, u.is_super_admin, (a.user_id IS NOT NULL) AS listed
               FROM users u JOIN roles r ON r.id = u.role_id
               LEFT JOIN dm_approvers a ON a.sbu_id = u.sbu_id AND a.user_id = u.id
              WHERE u.sbu_id = ? AND u.status = 'ACTIVE' AND u.approval_status = 'APPROVED' AND r.role_code = 'ADMIN'
              ORDER BY u.is_super_admin DESC, u.full_name");
        $st->execute([$sbu]);
        return array_map(static fn($u) => ['id' => (int)$u['id'], 'staff_id' => $u['staff_id'], 'name' => $u['full_name'],
            'super' => (bool)$u['is_super_admin'], 'approver' => (bool)$u['is_super_admin'] || (bool)$u['listed']], $st->fetchAll());
    }

    public static function setApprovers(int $sbu, array $ids): array
    {
        self::need();
        if (Access::installed()) throw new RuntimeException('Who approves posts is set on Roles & access now: give a role, or one person, Approve on "Create & Post".');
        if (!CementSheetDigitalService::canEdit($sbu, 'digital_post') || !super_admin()) throw new RuntimeException('Only the unit\'s super admin chooses who approves posts.');
        $valid = array_column(self::approvers($sbu), 'id');
        $ids = array_values(array_intersect(array_map('intval', $ids), $valid));
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM dm_approvers WHERE sbu_id = ?')->execute([$sbu]);
        $ins = $pdo->prepare('INSERT INTO dm_approvers (sbu_id, user_id, created_by) VALUES (?,?,?)');
        foreach ($ids as $id) $ins->execute([$sbu, $id, $_SESSION['user_id'] ?? null]);
        return self::approvers($sbu);
    }

    /* ============================================================
       THE TAB
    ============================================================ */

    /** Everything the Create & Post tab opens with. */
    public static function board(int $sbu, array $f = []): array
    {
        self::need();
        $pages = array_values(array_map(static fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'page_id' => $p['page_id'],
            'synced' => (bool)$p['last_sync_at'], 'direct' => !empty($p['direct']['connected']) && empty($p['direct']['error']),
            'broken' => !empty($p['direct']['connected']) && !empty($p['direct']['error'])],
            array_filter(CementSheetDigitalSync::pages($sbu), static fn($p) => $p['active'])));
        $approvers = array_values(array_filter(self::approvers($sbu), static fn($u) => $u['approver']));
        return [
            'pages' => $pages,
            'can_edit' => CementSheetDigitalService::canEdit($sbu, 'digital_post'), 'can_approve' => self::canApprove($sbu),
            'approvers' => array_map(static fn($u) => $u['name'], $approvers),
            'items' => self::items($sbu, $f),
            'counts' => self::counts($sbu),
            'ai' => CementSheetDigitalAI::status(),
            'brand' => CementSheetDigitalAI::brand($sbu),
            'lists' => ['tones' => CementSheetDigitalAI::TONES, 'langs' => CementSheetDigitalAI::LANGS, 'lengths' => CementSheetDigitalAI::LENGTHS,
                        'styles' => array_keys(CementSheetDigitalAI::STYLES), 'pillars' => CementSheetDigitalService::PILLARS, 'objectives' => CementSheetDigitalService::OBJECTIVES],
            'publisher' => self::publisherStatus() + ['direct' => class_exists('CementSheetFacebookGraph') ? CementSheetFacebookGraph::connectedCount($sbu) : 0],
            'kit' => (static function () use ($sbu) {
                $u = Sbu::find($sbu) ?? [];
                return ['name' => (string)($u['name'] ?? ''), 'logo' => $u ? Sbu::logoFor($u) : null, 'accent' => (string)($u['accent'] ?? '#2563EB')];
            })(),
        ];
    }

    /** Is n8n picking posts up? The last time it asked. */
    private static function publisherStatus(): array
    {
        $file = CementSheetDigitalMedia::root() . '/.publisher-seen';
        $seen = is_file($file) ? (int)@file_get_contents($file) : 0;
        return ['last_seen' => $seen ? date('Y-m-d H:i:s', $seen) : null, 'instant' => trim((string)Env::get('N8N_PUBLISH_WEBHOOK', '')) !== ''];
    }

    private static function counts(int $sbu): array
    {
        $st = Database::pdo()->prepare('SELECT status, COUNT(*) n FROM dm_compose WHERE sbu_id = ? GROUP BY status');
        $st->execute([$sbu]);
        $out = array_fill_keys(array_keys(self::LABEL), 0);
        foreach ($st->fetchAll() as $r) $out[$r['status']] = (int)$r['n'];
        return $out;
    }

    /** Posts in the studio, newest first. */
    public static function items(int $sbu, array $f = []): array
    {
        self::need();
        $where = ['c.sbu_id = ?']; $p = [$sbu];
        $groups = ['drafts' => ['DRAFT', 'REJECTED'], 'waiting' => ['SUBMITTED'], 'scheduled' => ['APPROVED', 'POSTING'],
                   'posted' => ['POSTED', 'PARTIAL'], 'failed' => ['FAILED', 'PARTIAL'], 'cancelled' => ['CANCELLED']];
        if (isset($groups[$f['status'] ?? ''])) {
            $where[] = 'c.status IN (' . implode(',', array_fill(0, count($groups[$f['status']]), '?')) . ')';
            array_push($p, ...$groups[$f['status']]);
        }
        if (!empty($f['id'])) { $where[] = 'c.id = ?'; $p[] = (int)$f['id']; }
        $limit = max(10, min(100, (int)($f['limit'] ?? 40)));
        $st = Database::pdo()->prepare(
            'SELECT c.*, a.title AS plan_title, a.planned_date AS plan_date, a.status AS plan_status,
                    cu.full_name AS created_name, su.full_name AS submitted_name, du.full_name AS decided_name
               FROM dm_compose c
               LEFT JOIN activities a ON a.id = c.activity_id AND a.deleted_at IS NULL
               LEFT JOIN users cu ON cu.id = c.created_by
               LEFT JOIN users su ON su.id = c.submitted_by
               LEFT JOIN users du ON du.id = c.decided_by
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY FIELD(c.status, \'SUBMITTED\') DESC, c.updated_at DESC, c.id DESC LIMIT ' . $limit);
        $st->execute($p);
        $rows = $st->fetchAll();
        if (!$rows) return [];
        $ids = array_column($rows, 'id');
        $t = Database::pdo()->prepare('SELECT t.*, pg.name AS page_name, a.title AS row_title FROM dm_compose_targets t
                                         JOIN dm_pages pg ON pg.id = t.page_ref LEFT JOIN activities a ON a.id = t.activity_id
                                        WHERE t.compose_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY t.id');
        $t->execute($ids);
        $targets = [];
        foreach ($t->fetchAll() as $r) $targets[(int)$r['compose_id']][] = $r;
        $pageNames = array_column(CementSheetDigitalSync::pages($sbu), 'name', 'id');
        $canEdit = CementSheetDigitalService::canEdit($sbu, 'digital_post');
        $canApprove = self::canApprove($sbu);
        return array_map(static fn($c) => self::shape($c, $targets[(int)$c['id']] ?? [], $pageNames, $canEdit, $canApprove), $rows);
    }

    private static function shape(array $c, array $targets, array $pageNames, bool $canEdit, bool $canApprove): array
    {
        $media = [];
        foreach (self::ids($c['media_ids']) as $mid) {
            $m = CementSheetDigitalMedia::row($mid);
            if ($m) $media[] = ['id' => $mid, 'kind' => $m['kind'], 'thumb' => $m['thumb_key'] ? 'media-file.php?id=' . $mid . '&thumb=1' : null,
                                'url' => 'media-file.php?id=' . $mid, 'name' => $m['file_name'], 'width' => $m['width'] ? (int)$m['width'] : null,
                                'height' => $m['height'] ? (int)$m['height'] : null];
        }
        $pages = self::ids($c['page_refs']);
        $s = $c['status'];
        $posted = array_filter($targets, static fn($t) => $t['status'] === 'POSTED');
        return [
            'id' => (int)$c['id'], 'status' => $s, 'label' => self::LABEL[$s] ?? $s,
            'message' => (string)$c['message'], 'link' => $c['link_url'], 'media' => $media, 'kind' => self::kindOf($media, (string)$c['link_url']),
            'pages' => array_values(array_map(static fn($id) => ['id' => $id, 'name' => $pageNames[$id] ?? 'Removed Page'], $pages)),
            'targets' => array_map(static fn($t) => ['page' => $t['page_name'], 'status' => $t['status'], 'permalink' => $t['permalink'],
                'error' => $t['error'], 'posted_at' => $t['posted_at'], 'activity_id' => $t['activity_id'] ? (int)$t['activity_id'] : null,
                'row_title' => $t['row_title']], $targets),
            'schedule_at' => $c['schedule_at'], 'pillar' => $c['pillar'], 'objective' => $c['objective'],
            'activity' => $c['activity_id'] ? ['id' => (int)$c['activity_id'], 'title' => $c['plan_title'], 'date' => $c['plan_date']] : null,
            'ai_used' => (bool)$c['ai_used'],
            'created_by' => $c['created_name'], 'created_at' => $c['created_at'], 'updated_at' => $c['updated_at'],
            'submitted_by' => $c['submitted_name'], 'submitted_at' => $c['submitted_at'],
            'decided_by' => $c['decided_name'], 'decided_at' => $c['decided_at'], 'note' => $c['review_note'], 'posted_at' => $c['posted_at'],
            'permalink' => $posted ? (array_values($posted)[0]['permalink'] ?? null) : null,
            'can_edit' => $canEdit && in_array($s, ['DRAFT', 'REJECTED'], true),
            'can_submit' => $canEdit && in_array($s, ['DRAFT', 'REJECTED'], true),
            'can_decide' => $canApprove && $s === 'SUBMITTED',
            'can_cancel' => $canApprove && $s === 'APPROVED',
            'can_retry' => $canEdit && in_array($s, ['FAILED', 'PARTIAL'], true),
            'can_delete' => $canEdit && in_array($s, ['DRAFT', 'REJECTED', 'CANCELLED'], true),
            'can_copy' => $canEdit,
        ];
    }

    /* ============================================================
       WRITING A POST
    ============================================================ */

    /**
     * Create or update a draft. A post that was sent back becomes a draft again.
     *
     * @param array{id?:int,message?:string,link?:string,media?:list<int>,pages?:list<int>,schedule_at?:string,activity_id?:int,pillar?:string,objective?:string,ai_used?:bool} $d
     */
    public static function save(array $d): array
    {
        self::need();
        $sbu = self::editUnit();
        $id = (int)($d['id'] ?? 0);
        $c = self::clean($sbu, $d, false);
        $pdo = Database::pdo();
        $uid = $_SESSION['user_id'] ?? null;
        if ($id) {
            $old = self::own($id, $sbu);
            if (!in_array($old['status'], ['DRAFT', 'REJECTED'], true)) throw new RuntimeException('Only a draft or a post that was sent back can be changed. Make a copy instead.');
            $pdo->prepare('UPDATE dm_compose SET message = ?, link_url = ?, media_ids = ?, page_refs = ?, pillar = ?, objective = ?, schedule_at = ?,
                           activity_id = ?, ai_used = GREATEST(ai_used, ?), status = \'DRAFT\', updated_by = ? WHERE id = ?')
                ->execute([$c['message'], $c['link'], $c['media'], $c['pages'], $c['pillar'], $c['objective'], $c['schedule_at'], $c['activity_id'],
                           $c['ai_used'], $uid, $id]);
            self::event($sbu, 'edit', $id, null, $c['activity_id'], 'Edited the draft' . self::about($c['message']));
        } else {
            $pdo->prepare('INSERT INTO dm_compose (sbu_id, message, link_url, media_ids, page_refs, pillar, objective, schedule_at, activity_id, ai_used, created_by, updated_by)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$sbu, $c['message'], $c['link'], $c['media'], $c['pages'], $c['pillar'], $c['objective'], $c['schedule_at'], $c['activity_id'],
                           $c['ai_used'], $uid, $uid]);
            $id = (int)$pdo->lastInsertId();
            self::event($sbu, 'draft', $id, null, $c['activity_id'], 'Started a post' . self::about($c['message']) . ($c['ai_used'] ? ' (AI caption)' : ''));
        }
        return self::one($id);
    }

    /** Send for approval. An approver may approve in the same step. */
    public static function submit(int $id, bool $approveNow = false): array
    {
        self::need();
        $sbu = self::editUnit();
        $c = self::own($id, $sbu);
        if (!in_array($c['status'], ['DRAFT', 'REJECTED'], true)) throw new RuntimeException('This post was already sent.');
        self::clean($sbu, self::asInput($c), true);
        Database::pdo()->prepare("UPDATE dm_compose SET status = 'SUBMITTED', submitted_by = ?, submitted_at = NOW(), review_note = NULL WHERE id = ?")
            ->execute([$_SESSION['user_id'] ?? null, $id]);
        self::event($sbu, 'submit', $id, null, $c['activity_id'] ? (int)$c['activity_id'] : null, 'Sent for approval' . self::about((string)$c['message']));
        if ($approveNow) return self::decide($id, 'APPROVE', '');
        return self::one($id);
    }

    /**
     * Approve or send back. Approving makes the plan rows, files the
     * pictures on them, and queues one post per Page for n8n.
     */
    public static function decide(int $id, string $decision, string $note): array
    {
        self::need();
        $sbu = self::editUnit();
        if (!self::canApprove($sbu)) throw new RuntimeException('Only the unit\'s post approvers can approve. Setup -> Post approvers lists them.');
        $c = self::own($id, $sbu);
        if ($c['status'] !== 'SUBMITTED') throw new RuntimeException('This post is not waiting for approval.');
        $note = mb_substr(trim(clean_text($note)), 0, 500);
        $uid = $_SESSION['user_id'] ?? null;
        $pdo = Database::pdo();

        if (strtoupper($decision) === 'REJECT') {
            if ($note === '') throw new InvalidArgumentException('Say what to change, so the team can fix it.');
            $pdo->prepare("UPDATE dm_compose SET status = 'REJECTED', decided_by = ?, decided_at = NOW(), review_note = ? WHERE id = ?")->execute([$uid, $note, $id]);
            self::event($sbu, 'reject', $id, null, $c['activity_id'] ? (int)$c['activity_id'] : null, 'Sent back: ' . $note);
            return self::one($id);
        }

        $in = self::clean($sbu, self::asInput($c), true);
        $pages = self::ids($in['pages']);
        $media = self::ids($in['media']);
        $kind = self::kindOf(array_map(static fn($m) => ['kind' => (CementSheetDigitalMedia::row($m) ?? [])['kind'] ?? 'IMAGE'], $media), (string)$in['link']);
        $when = $in['schedule_at'] ?: date('Y-m-d H:i:s');
        $names = array_column(CementSheetDigitalSync::pages($sbu), 'name', 'id');
        /* Each plan row goes to the product line of the Page it is posted on. */
        $lineOf = array_column(CementSheetDigitalSync::pages($sbu), 'line_id', 'id');

        /* One plan row per Page: the one picked (or a new one) for the first, a new one for each other. */
        $rows = [];
        foreach ($pages as $i => $pageRef) {
            if ($i === 0 && $in['activity_id']) {
                $rows[$pageRef] = (int)$in['activity_id'];
                CementSheetDigitalService::save(['id' => $rows[$pageRef], 'caption' => $in['message'] ?? '', 'format' => self::formatOf($kind)]);
            } else {
                $rows[$pageRef] = CementSheetDigitalService::save([
                    'title' => self::titleOf((string)$in['message'], $c, count($pages) > 1 ? ($names[$pageRef] ?? '') : ''),
                    'pillar' => $in['pillar'] ?: 'Brand awareness', 'brief' => self::briefOf((string)$in['message']),
                    'format' => self::formatOf($kind), 'channel' => 'Facebook', 'date' => substr($when, 0, 10),
                    'time' => substr($when, 11, 5), 'owner' => mb_substr((string)(current_user()['full_name'] ?? 'Digital team'), 0, 60),
                    'objective' => $in['objective'] ?: 'Engagement', 'caption' => $in['message'] ?? '', 'stage' => 'SCHEDULED',
                    'line_id' => $lineOf[$pageRef] ?? null,
                ]);
            }
            $row = CementSheetDigitalService::find($rows[$pageRef]);
            if ($row && !in_array($row['stage'], ['PUBLISHED', 'SCHEDULED'], true)) CementSheetDigitalService::setStage($rows[$pageRef], 'SCHEDULED');
        }
        $first = $rows[$pages[0]];
        /* The pictures go on the first row, unless they are already on another post. */
        foreach ($media as $n => $mid) {
            $pdo->prepare('UPDATE dm_media SET activity_id = ?, sort_order = ? WHERE id = ? AND sbu_id = ? AND (activity_id IS NULL OR activity_id = ?)')
                ->execute([$first, $n, $mid, $sbu, $first]);
        }
        $pdo->prepare("UPDATE dm_compose SET status = 'APPROVED', activity_id = ?, decided_by = ?, decided_at = NOW(), review_note = ? WHERE id = ?")
            ->execute([$first, $uid, $note !== '' ? $note : null, $id]);
        $pdo->prepare('DELETE FROM dm_compose_targets WHERE compose_id = ?')->execute([$id]);
        $ins = $pdo->prepare('INSERT INTO dm_compose_targets (compose_id, page_ref, activity_id) VALUES (?,?,?)');
        foreach ($pages as $pageRef) $ins->execute([$id, $pageRef, $rows[$pageRef]]);
        self::event($sbu, 'approve', $id, null, $first, 'Approved' . ($in['schedule_at'] ? ' for ' . date('d M, H:i', strtotime($in['schedule_at'])) : ' to post now')
            . ' on ' . implode(', ', array_map(static fn($p) => $names[$p] ?? 'a Page', $pages)) . ($note !== '' ? ' -- ' . $note : ''));
        if (!$in['schedule_at'] || strtotime($in['schedule_at']) <= time() + 60) { self::ping(); self::postNow(); }
        return self::one($id);
    }

    /** Stop an approved post before n8n takes it. */
    public static function cancel(int $id): array
    {
        self::need();
        $sbu = self::editUnit();
        if (!self::canApprove($sbu)) throw new RuntimeException('Only a post approver can cancel an approved post.');
        $c = self::own($id, $sbu);
        if ($c['status'] !== 'APPROVED') throw new RuntimeException('Only an approved post that has not gone out can be cancelled.');
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT COUNT(*) FROM dm_compose_targets WHERE compose_id = ? AND status <> 'WAITING'");
        $st->execute([$id]);
        if ((int)$st->fetchColumn() > 0) throw new RuntimeException('n8n is already posting this. Wait for the result.');
        $rows = $pdo->prepare('SELECT activity_id FROM dm_compose_targets WHERE compose_id = ?');
        $rows->execute([$id]);
        foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $r = $aid ? CementSheetDigitalService::find((int)$aid) : null;
            if ($r && $r['stage'] === 'SCHEDULED') CementSheetDigitalService::setStage((int)$aid, 'DRAFT');
        }
        $pdo->prepare('DELETE FROM dm_compose_targets WHERE compose_id = ?')->execute([$id]);
        $pdo->prepare("UPDATE dm_compose SET status = 'CANCELLED', updated_by = ? WHERE id = ?")->execute([$_SESSION['user_id'] ?? null, $id]);
        self::event($sbu, 'cancel', $id, null, $c['activity_id'] ? (int)$c['activity_id'] : null, 'Cancelled before it went out');
        return self::one($id);
    }

    /** Try the Pages that failed again. */
    public static function retry(int $id): array
    {
        self::need();
        $sbu = self::editUnit();
        $c = self::own($id, $sbu);
        if (!in_array($c['status'], ['FAILED', 'PARTIAL'], true)) throw new RuntimeException('Only a failed post can be tried again.');
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE dm_compose_targets SET status = 'WAITING', attempts = 0, claimed_at = NULL, error = NULL WHERE compose_id = ? AND status = 'FAILED'")->execute([$id]);
        $pdo->prepare("UPDATE dm_compose SET status = 'APPROVED', schedule_at = NULL, updated_by = ? WHERE id = ?")->execute([$_SESSION['user_id'] ?? null, $id]);
        self::event($sbu, 'retry', $id, null, $c['activity_id'] ? (int)$c['activity_id'] : null, 'Trying the failed Pages again');
        self::ping();
        self::postNow();
        return self::one($id);
    }

    public static function remove(int $id): void
    {
        self::need();
        $sbu = self::editUnit();
        $c = self::own($id, $sbu);
        if (!in_array($c['status'], ['DRAFT', 'REJECTED', 'CANCELLED'], true)) throw new RuntimeException('Only drafts and cancelled posts can be deleted.');
        Database::pdo()->prepare('DELETE FROM dm_compose WHERE id = ?')->execute([$id]);
        self::event($sbu, 'delete', null, null, null, 'Deleted a ' . strtolower(self::LABEL[$c['status']]) . self::about((string)$c['message']));
    }

    /** A new draft from any post: to post it again, or fix one that was cancelled. */
    public static function copy(int $id): array
    {
        self::need();
        $sbu = self::editUnit();
        $c = self::own($id, $sbu);
        return self::save(['message' => $c['message'], 'link' => $c['link_url'], 'media' => self::ids($c['media_ids']),
            'pages' => self::ids($c['page_refs']), 'pillar' => $c['pillar'], 'objective' => $c['objective']]);
    }

    public static function one(int $id): array
    {
        $sbu = (int)self::row($id)['sbu_id'];
        $items = self::items($sbu, ['id' => $id]);
        if (!$items) throw new RuntimeException('That post was not found.');
        return $items[0];
    }

    /* ============================================================
       CHECKS
    ============================================================ */

    /**
     * What a post holds, checked. $final = the rules for sending, which a
     * draft may still be missing.
     */
    private static function clean(int $sbu, array $d, bool $final): array
    {
        $message = trim(str_replace("\r\n", "\n", (string)($d['message'] ?? '')));
        if (mb_strlen($message) > 60000) throw new InvalidArgumentException('The post text is too long for Facebook.');
        $link = trim((string)($d['link'] ?? ''));
        if ($link !== '' && !preg_match('~^https?://[^\s]+$~i', $link)) throw new InvalidArgumentException('The link must start with http:// or https://');

        $mediaIds = array_values(array_unique(array_map('intval', (array)($d['media'] ?? []))));
        $images = 0; $videos = 0;
        foreach ($mediaIds as $mid) {
            $m = CementSheetDigitalMedia::row($mid);
            if (!$m || (int)$m['sbu_id'] !== $sbu) throw new InvalidArgumentException('A picture or video is no longer in the library. Remove it and add it again.');
            $m['kind'] === 'VIDEO' ? $videos++ : $images++;
        }
        if ($videos > 1 || ($videos && $images)) throw new InvalidArgumentException('A post can carry one video, or up to 10 pictures -- not both.');
        if ($images > self::MAX_IMAGES) throw new InvalidArgumentException('Facebook takes up to 10 pictures in one post.');
        if ($link !== '' && $mediaIds) { $message = rtrim($message . "\n\n" . $link); $link = ''; }

        $own = array_column(array_filter(CementSheetDigitalSync::pages($sbu), static fn($p) => $p['active']), 'id');
        $pages = array_values(array_unique(array_map('intval', (array)($d['pages'] ?? []))));
        foreach ($pages as $p) if (!in_array($p, $own, true)) throw new InvalidArgumentException('A chosen Page is not one of this unit\'s active Pages.');

        $schedule = null;
        if (trim((string)($d['schedule_at'] ?? '')) !== '') {
            $t = strtotime(str_replace('T', ' ', (string)$d['schedule_at']));
            if (!$t) throw new InvalidArgumentException('The schedule time is not a date and time.');
            if ($t > time() + 180 * 86400) throw new InvalidArgumentException('Schedule within the next six months.');
            $schedule = date('Y-m-d H:i:00', $t);
        }
        $activity = !empty($d['activity_id']) ? (int)$d['activity_id'] : null;
        if ($activity) {
            $r = CementSheetDigitalService::find($activity);
            if (!$r || (int)$r['sbu_id'] !== $sbu || $r['stage'] === 'CANCELLED') throw new InvalidArgumentException('The plan row picked is not one of this unit\'s posts.');
            if ($r['stage'] === 'PUBLISHED' && $final) throw new InvalidArgumentException('The plan row picked is already published. Pick another, or leave it empty to make a new one.');
        }
        $pillar = trim((string)($d['pillar'] ?? ''));
        $pillar = in_array($pillar, CementSheetDigitalService::PILLARS, true) ? $pillar : null;
        $objective = trim((string)($d['objective'] ?? ''));
        $objective = in_array($objective, CementSheetDigitalService::OBJECTIVES, true) ? $objective : null;

        if ($final) {
            if ($message === '' && !$mediaIds) throw new InvalidArgumentException('Write something or add a picture or video.');
            if (!$pages) throw new InvalidArgumentException('Pick at least one Facebook Page.');
            if ($schedule && strtotime($schedule) < time() - 300 && ($d['status'] ?? '') !== 'SUBMITTED') {
                throw new InvalidArgumentException('The schedule time has passed. Change it, or clear it to post as soon as it is approved.');
            }
        }
        return ['message' => $message !== '' ? $message : null, 'link' => $link !== '' ? mb_substr($link, 0, 500) : null,
                'media' => $mediaIds ? json_encode($mediaIds) : null, 'pages' => $pages ? json_encode($pages) : null,
                'schedule_at' => $schedule, 'activity_id' => $activity, 'pillar' => $pillar, 'objective' => $objective,
                'ai_used' => !empty($d['ai_used']) ? 1 : 0];
    }

    private static function asInput(array $c): array
    {
        return ['message' => $c['message'], 'link' => $c['link_url'], 'media' => self::ids($c['media_ids']), 'pages' => self::ids($c['page_refs']),
                'schedule_at' => $c['schedule_at'], 'activity_id' => $c['activity_id'], 'pillar' => $c['pillar'], 'objective' => $c['objective'],
                'status' => $c['status']];
    }

    private static function editUnit(): int
    {
        $sbu = Sbu::idOrNull() ?? 0;
        if (!CementSheetDigitalService::canEdit($sbu, 'digital_post')) throw new RuntimeException('Only the unit\'s own team can write posts. Head Office sees them read-only.');
        return $sbu;
    }

    private static function row(int $id): array
    {
        $st = Database::pdo()->prepare('SELECT * FROM dm_compose WHERE id = ?');
        $st->execute([$id]);
        $c = $st->fetch();
        if (!$c || (!Sbu::isGroup() && (int)$c['sbu_id'] !== Sbu::id())) throw new RuntimeException('That post was not found.');
        return $c;
    }

    private static function own(int $id, int $sbu): array
    {
        $c = self::row($id);
        if ((int)$c['sbu_id'] !== $sbu) throw new RuntimeException('That post was not found.');
        return $c;
    }

    /** @return list<int> */
    private static function ids(mixed $json): array
    {
        $a = is_array($json) ? $json : json_decode((string)$json, true);
        return is_array($a) ? array_values(array_map('intval', $a)) : [];
    }

    private static function kindOf(array $media, string $link): string
    {
        if (!$media) return $link !== '' ? 'LINK' : 'TEXT';
        if (($media[0]['kind'] ?? '') === 'VIDEO') return 'VIDEO';
        return count($media) > 1 ? 'ALBUM' : 'PHOTO';
    }

    private static function formatOf(string $kind): string
    {
        return ['TEXT' => 'Text post', 'LINK' => 'Text post', 'PHOTO' => 'Static image', 'ALBUM' => 'Carousel', 'VIDEO' => 'Video'][$kind] ?? 'Other';
    }

    private static function titleOf(string $message, array $c, string $page): string
    {
        $first = trim((string)(preg_split('/\R/', $message)[0] ?? ''));
        $first = trim(preg_replace('/#\S+/u', '', $first));
        $t = $first !== '' ? mb_substr($first, 0, 90) : 'Facebook post ' . date('d M');
        return $page !== '' ? mb_substr($t . ' · ' . $page, 0, 200) : $t;
    }

    private static function briefOf(string $message): string
    {
        $m = trim(preg_replace('/\s+/u', ' ', $message));
        return $m !== '' ? mb_substr($m, 0, 400) : 'Posted from Create & Post.';
    }

    private static function about(?string $message): string
    {
        $m = trim(preg_replace('/\s+/u', ' ', (string)$message));
        return $m !== '' ? ': "' . mb_substr($m, 0, 70) . (mb_strlen($m) > 70 ? '…' : '') . '"' : '';
    }

    /* ============================================================
       HISTORY
    ============================================================ */

    public static function event(int $sbu, string $kind, ?int $composeId, ?int $mediaId, ?int $activityId, string $text, ?int $userId = null): void
    {
        if (!self::installed()) return;
        try {
            Database::pdo()->prepare('INSERT INTO dm_events (sbu_id, kind, compose_id, media_id, activity_id, user_id, text) VALUES (?,?,?,?,?,?,?)')
                ->execute([$sbu, mb_substr($kind, 0, 30), $composeId, $mediaId, $activityId, $userId ?? ($_SESSION['user_id'] ?? null), mb_substr($text, 0, 600)]);
        } catch (Throwable $e) { /* history never stops the work */ }
    }

    /** The history panel: newest first, filterable. */
    public static function history(int $sbu, array $f = []): array
    {
        self::need();
        $groups = ['posts' => ['draft', 'edit', 'submit', 'approve', 'reject', 'cancel', 'retry', 'delete', 'post', 'fail'],
                   'published' => ['post', 'fail'], 'files' => ['upload', 'design', 'ai_image'], 'ai' => ['ai_image', 'ai_plan'],
                   'approvals' => ['submit', 'approve', 'reject', 'cancel']];
        $where = ['e.sbu_id = ?']; $p = [$sbu];
        if (isset($groups[$f['group'] ?? ''])) {
            $where[] = 'e.kind IN (' . implode(',', array_fill(0, count($groups[$f['group']]), '?')) . ')';
            array_push($p, ...$groups[$f['group']]);
        }
        $limit = max(10, min(100, (int)($f['limit'] ?? 30)));
        $offset = max(0, (int)($f['offset'] ?? 0));
        $st = Database::pdo()->prepare('SELECT e.*, u.full_name, m.thumb_key, m.kind AS media_kind, m.deleted_at AS media_gone
                                          FROM dm_events e LEFT JOIN users u ON u.id = e.user_id LEFT JOIN dm_media m ON m.id = e.media_id
                                         WHERE ' . implode(' AND ', $where) . " ORDER BY e.id DESC LIMIT $limit OFFSET $offset");
        $st->execute($p);
        $rows = $st->fetchAll();
        $more = Database::pdo()->prepare('SELECT COUNT(*) FROM dm_events e WHERE ' . implode(' AND ', $where));
        $more->execute($p);
        return ['total' => (int)$more->fetchColumn(), 'items' => array_map(static fn($e) => [
            'id' => (int)$e['id'], 'kind' => $e['kind'], 'text' => $e['text'], 'at' => $e['created_at'],
            'user' => $e['full_name'] ?: ($e['user_id'] ? null : 'System'),
            'compose_id' => $e['compose_id'] ? (int)$e['compose_id'] : null, 'activity_id' => $e['activity_id'] ? (int)$e['activity_id'] : null,
            'media' => $e['media_id'] && !$e['media_gone'] ? ['id' => (int)$e['media_id'], 'kind' => $e['media_kind'],
                'thumb' => $e['thumb_key'] ? 'media-file.php?id=' . (int)$e['media_id'] . '&thumb=1' : null] : null,
        ], $rows)];
    }

    /** AI-planned rows the team kept: added to the Monthly plan as drafts. */
    public static function addPlanRows(array $rows): array
    {
        $sbu = self::editUnit();
        $owner = mb_substr((string)(current_user()['full_name'] ?? 'Digital team'), 0, 60);
        /* AI-planned rows go to the product line being shown. With both
           showing there is no way to tell which line they are for. */
        $line = CementSheetProductLine::current();
        if (CementSheetProductLine::enabled() && $line === null) {
            throw new InvalidArgumentException('Choose Cement Sheet or Dura Roof at the top of the page, then add these to the plan.');
        }
        $ids = [];
        foreach (array_slice($rows, 0, 40) as $r) {
            if (!is_array($r)) continue;
            $ids[] = CementSheetDigitalService::save([
                'title' => (string)($r['title'] ?? ''), 'pillar' => (string)($r['pillar'] ?? ''), 'brief' => (string)($r['brief'] ?? ''),
                'format' => (string)($r['format'] ?? ''), 'channel' => 'Facebook', 'date' => (string)($r['date'] ?? ''),
                'owner' => $owner, 'objective' => (string)($r['objective'] ?? ''), 'caption' => (string)($r['caption'] ?? ''), 'stage' => 'DRAFT',
                'line_id' => $line,
            ]);
        }
        if ($ids) self::event($sbu, 'ai_plan', null, null, $ids[0], 'AI planned ' . count($ids) . ' post' . (count($ids) === 1 ? '' : 's') . ' into the Monthly plan');
        return $ids;
    }

    /* ============================================================
       n8n: WHAT IS DUE, AND WHAT HAPPENED
    ============================================================ */

    /**
     * Hand n8n the posts that are due, each claimed so two runs never post
     * the same thing. A claim with no answer in 15 minutes is handed out
     * again, three times at most.
     */
    /**
     * $direct: true = only Pages the system posts to itself (a token in
     * Setup), false = only the others (n8n's), null = all.
     */
    public static function due(string $base, int $max = 5, ?bool $direct = null): array
    {
        $only = $direct === null ? '' : ' AND t.page_ref IN (SELECT id FROM dm_pages WHERE token_enc IS ' . ($direct ? 'NOT ' : '') . 'NULL)';
        self::need();
        @file_put_contents(CementSheetDigitalMedia::root() . '/.publisher-seen', (string)time());
        $pdo = Database::pdo();
        $jobs = [];
        $pdo->beginTransaction();
        try {
            /* Gave up on: three claims, never an answer. */
            $dead = $pdo->prepare("SELECT t.id FROM dm_compose_targets t WHERE t.status = 'POSTING' AND t.attempts >= ? AND t.claimed_at < NOW() - INTERVAL " . self::STUCK_MINUTES . ' MINUTE FOR UPDATE');
            $dead->execute([self::MAX_ATTEMPTS]);
            foreach ($dead->fetchAll(PDO::FETCH_COLUMN) as $tid) {
                self::finishTarget((int)$tid, false, null, null, 'This post was taken for posting ' . self::MAX_ATTEMPTS . ' times with no answer from Facebook. Check the connection in Setup, then Try again.');
            }
            $st = $pdo->prepare(
                "SELECT t.id FROM dm_compose_targets t JOIN dm_compose c ON c.id = t.compose_id
                  WHERE c.status IN ('APPROVED','POSTING') AND (c.schedule_at IS NULL OR c.schedule_at <= NOW())" . $only . "
                    AND (t.status = 'WAITING' OR (t.status = 'POSTING' AND t.claimed_at < NOW() - INTERVAL " . self::STUCK_MINUTES . " MINUTE AND t.attempts < ?))
                  ORDER BY COALESCE(c.schedule_at, c.decided_at), t.id LIMIT " . max(1, min(20, $max)) . ' FOR UPDATE');
            $st->execute([self::MAX_ATTEMPTS]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            if ($ids) {
                $in = implode(',', array_map('intval', $ids));
                $pdo->exec("UPDATE dm_compose_targets SET status = 'POSTING', claimed_at = NOW(), attempts = attempts + 1, error = NULL WHERE id IN ($in)");
                $pdo->exec("UPDATE dm_compose SET status = 'POSTING' WHERE id IN (SELECT compose_id FROM dm_compose_targets WHERE id IN ($in))");
                $rows = $pdo->query("SELECT t.id, t.compose_id, pg.page_id, pg.name AS page_name, c.message, c.link_url, c.media_ids, c.sbu_id
                                       FROM dm_compose_targets t JOIN dm_compose c ON c.id = t.compose_id JOIN dm_pages pg ON pg.id = t.page_ref
                                      WHERE t.id IN ($in)")->fetchAll();
                foreach ($rows as $r) {
                    $media = [];
                    foreach (self::ids($r['media_ids']) as $mid) {
                        $m = CementSheetDigitalMedia::row($mid);
                        if ($m) $media[] = ['kind' => $m['kind'], 'mime' => $m['mime_type'], 'url' => CementSheetDigitalMedia::signFor($mid, $base)];
                    }
                    $jobs[] = ['target_id' => (int)$r['id'], 'compose_id' => (int)$r['compose_id'], 'page_id' => $r['page_id'], 'page_name' => $r['page_name'],
                               'kind' => self::kindOf($media, (string)$r['link_url']), 'message' => (string)$r['message'], 'link' => $r['link_url'], 'media' => $media];
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return ['graph_version' => CementSheetDigitalSync::GRAPH_VERSION, 'jobs' => $jobs];
    }

    /** What Facebook said about one Page's post. */
    public static function result(array $b): array
    {
        self::need();
        $tid = (int)($b['target_id'] ?? 0);
        $ok = !empty($b['ok']);
        $postId = trim((string)($b['fb_post_id'] ?? '')) ?: null;
        if ($postId !== null && !preg_match('/^\d+(_\d+)?$/', $postId)) $postId = null;
        $permalink = trim((string)($b['permalink'] ?? '')) ?: null;
        if ($permalink !== null && !preg_match('~^https://([a-z0-9-]+\.)*facebook\.com/~i', $permalink)) $permalink = null;
        $error = $ok ? null : mb_substr(trim((string)($b['error'] ?? 'Facebook refused the post.')), 0, 1000);
        return self::finishTarget($tid, $ok, $postId, $permalink, $error);
    }

    private static function finishTarget(int $tid, bool $ok, ?string $postId, ?string $permalink, ?string $error): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT t.*, c.sbu_id, c.message, c.media_ids, c.link_url, pg.name AS page_name, pg.page_id AS fb_page
                               FROM dm_compose_targets t JOIN dm_compose c ON c.id = t.compose_id JOIN dm_pages pg ON pg.id = t.page_ref WHERE t.id = ?');
        $st->execute([$tid]);
        $t = $st->fetch();
        if (!$t) throw new InvalidArgumentException('Unknown target_id.');
        if ($t['status'] === 'POSTED') return ['already' => true];
        $sbu = (int)$t['sbu_id'];
        if ($ok && !$permalink && $postId) $permalink = 'https://www.facebook.com/' . $postId;
        $pdo->prepare('UPDATE dm_compose_targets SET status = ?, fb_post_id = ?, permalink = ?, error = ?, posted_at = ? WHERE id = ?')
            ->execute([$ok ? 'POSTED' : 'FAILED', $postId, $permalink, $error, $ok ? date('Y-m-d H:i:s') : null, $tid]);

        if ($ok && $t['activity_id']) {
            Sbu::apply($sbu);
            $media = self::ids($t['media_ids']);
            $kind = $media ? ((CementSheetDigitalMedia::row($media[0]) ?? [])['kind'] === 'VIDEO' ? 'video' : (count($media) > 1 ? 'album' : 'photo')) : 'text';
            if ($postId && str_contains($postId, '_')) {
                /* A post id: the post goes in now, linked to its row, so results and the plan show it before the next sync. */
                $pdo->prepare('INSERT INTO dm_posts (sbu_id, page_ref, fb_post_id, created_time, message, permalink, status_type, media_type)
                               VALUES (?,?,?,NOW(),?,?,?,?) ON DUPLICATE KEY UPDATE permalink = COALESCE(VALUES(permalink), permalink)')
                    ->execute([$sbu, $t['page_ref'], $postId, $t['message'], $permalink, 'published_by_studio', $kind]);
                $pid = (int)$pdo->query('SELECT id FROM dm_posts WHERE fb_post_id = ' . $pdo->quote($postId))->fetchColumn();
                try { CementSheetDigitalSync::link($pid, (int)$t['activity_id'], 'MANUAL'); }
                catch (Throwable $e) { error_log('studio link: ' . $e->getMessage()); }
            } else {
                /* A video: Facebook gives the video id now and the post id later; the next sync matches it by the link. */
                $r = $pdo->prepare('SELECT status, proof_link FROM activities WHERE id = ?');
                $r->execute([$t['activity_id']]);
                $a = $r->fetch();
                $up = [];
                if ($a && !in_array($a['status'], ['PUBLISHED', 'COMPLETED'], true)) $up += ['status' => 'PUBLISHED', 'executed_date' => date('Y-m-d'), 'actual_quantity' => 1];
                if ($a && !$a['proof_link'] && $permalink) $up['proof_link'] = $permalink;
                if ($up) { try { CementSheetActivityService::update((int)$t['activity_id'], $up); } catch (Throwable $e) { error_log('studio video row: ' . $e->getMessage()); } }
            }
        }
        self::event($sbu, $ok ? 'post' : 'fail', (int)$t['compose_id'], null, $t['activity_id'] ? (int)$t['activity_id'] : null,
            $ok ? 'Posted on ' . $t['page_name'] : 'Could not post on ' . $t['page_name'] . ': ' . $error, 0);

        /* The post's own status, from its Pages. */
        $all = $pdo->prepare('SELECT status FROM dm_compose_targets WHERE compose_id = ?');
        $all->execute([$t['compose_id']]);
        $s = $all->fetchAll(PDO::FETCH_COLUMN);
        $status = in_array('WAITING', $s, true) || in_array('POSTING', $s, true) ? 'POSTING'
                : (count(array_filter($s, static fn($x) => $x === 'POSTED')) === count($s) ? 'POSTED'
                : (in_array('POSTED', $s, true) ? 'PARTIAL' : 'FAILED'));
        $pdo->prepare('UPDATE dm_compose SET status = ?, posted_at = CASE WHEN ? IN (\'POSTED\',\'PARTIAL\') THEN COALESCE(posted_at, NOW()) ELSE posted_at END WHERE id = ?')
            ->execute([$status, $status, $t['compose_id']]);
        return ['status' => $status];
    }

    /** Tell n8n there is something to post now, if a webhook is set; otherwise its 5-minute run finds it. */
    /** Pages connected in Setup: post what is due now, in this request. */
    private static function postNow(): void
    {
        if (!class_exists('CementSheetFacebookGraph') || !CementSheetFacebookGraph::installed()) return;
        try {
            CementSheetFacebookGraph::publishDue(5);
        } catch (Throwable $e) {
            error_log('Create & Post, posting straight away: ' . $e->getMessage());
        }
    }

    public static function ping(): void
    {
        $url = trim((string)Env::get('N8N_PUBLISH_WEBHOOK', ''));
        if ($url === '' || !preg_match('~^https://~i', $url) || !function_exists('curl_init')) return;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{"reason":"approved"}', CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3, CURLOPT_CONNECTTIMEOUT => 2]);
        @curl_exec($ch);
        curl_close($ch);
    }
}