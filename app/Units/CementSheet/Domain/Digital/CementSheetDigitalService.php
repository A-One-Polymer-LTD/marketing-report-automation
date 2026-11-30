<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of DigitalService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Digital\DigitalService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetDigitalService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to DigitalService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Digital Marketing: the monthly content plan, its pipeline, what the
 * posts achieved and what the boosts cost.
 *
 * A content row IS an activity -- the digital posts already in the
 * register (DIG_CONTENT / DIGITAL_CONTENT). Nothing is copied into a
 * second list, so Budget, Effectiveness & ROI and the calendar keep
 * counting the same posts. dm_content holds only what the register has
 * no column for (format, extra channels, publish time, objective,
 * caption, the Facebook post it became).
 *
 * The pipeline stage is the activity's status -- one source of truth:
 *
 *   Draft PLANNED · Briefing INITIATED · In production IN_DESIGN ·
 *   Review IN_PROGRESS · Scheduled SCHEDULED · Published PUBLISHED ·
 *   Cancelled CANCELLED
 *
 * Head Office reads every unit and changes none (the register's guard
 * triggers refuse it anyway); a unit's HOD edits their own unit.
 */
final class CementSheetDigitalService
{
    public const PILLARS = ['Product education', 'Engineer knowledge', 'Plumber education', 'Customer story',
        'Brand trust', 'Brand awareness', 'Campaign / offer', 'Festival / seasonal', 'Corporate', 'Other'];
    public const FORMATS = ['Short video / Reel', 'Video', 'Carousel', 'Static image', 'Story', 'Live', 'Text post', 'Other'];
    public const CHANNELS = ['Facebook', 'Instagram', 'YouTube', 'LinkedIn', 'TikTok', 'Website'];
    public const OBJECTIVES = ['Awareness', 'Reach', 'Engagement', 'Video views', 'Traffic', 'Leads', 'Messages'];

    /** stage => [label, register status] */
    public const STAGES = [
        'DRAFT'      => ['Draft', 'PLANNED'],
        'BRIEFING'   => ['Briefing', 'INITIATED'],
        'PRODUCTION' => ['In production', 'IN_DESIGN'],
        'REVIEW'     => ['Review', 'IN_PROGRESS'],
        'SCHEDULED'  => ['Scheduled', 'SCHEDULED'],
        'PUBLISHED'  => ['Published', 'PUBLISHED'],
        'CANCELLED'  => ['Cancelled', 'CANCELLED'],
    ];

    /** Every register status, read as a stage. */
    private const STATUS_STAGE = [
        'PLANNED' => 'DRAFT', 'ON_HOLD' => 'DRAFT', 'INITIATED' => 'BRIEFING',
        'IN_DESIGN' => 'PRODUCTION', 'BLOCKED' => 'PRODUCTION', 'IN_PROGRESS' => 'REVIEW',
        'APPROVED' => 'SCHEDULED', 'SCHEDULED' => 'SCHEDULED',
        'PUBLISHED' => 'PUBLISHED', 'COMPLETED' => 'PUBLISHED', 'INSTALLED' => 'PUBLISHED',
        'CANCELLED' => 'CANCELLED',
    ];

    /** The register's old "content type" words that are really a format. */
    private const FORMAT_WORDS = [
        'reel' => 'Short video / Reel', 'reels' => 'Short video / Reel', 'short video' => 'Short video / Reel',
        'video' => 'Video', 'static' => 'Static image', 'static image' => 'Static image', 'static creative' => 'Static image',
        'image' => 'Static image', 'photo' => 'Static image', 'carousel' => 'Carousel', 'story' => 'Story',
        'live' => 'Live', 'dynamic' => 'Other',
    ];

    /* ============================================================
       ACCESS
    ============================================================ */

    /** The units this person can look at: their own, or all four from Head Office. */
    public static function units(): array
    {
        $list = Sbu::isGroup() ? Sbu::operating() : [Sbu::current()];
        return array_map(static fn(array $u): array => [
            'id' => (int)$u['id'], 'name' => (string)($u['short_name'] ?? $u['name']),
            'can_edit' => self::canEdit((int)$u['id']),
            'can_media' => self::canEdit((int)$u['id'], 'digital_media'),
            'can_post' => self::canEdit((int)$u['id'], 'digital_post'),
        ], $list);
    }

    /**
     * May change this unit's digital work. $part is the part of the page
     * (Access sections): 'digital' the plan, 'digital_post' Create & Post,
     * 'digital_media' the library, 'digital_setup' Setup -- or a list,
     * any one of which is enough.
     */
    public static function canEdit(int $sbu, string|array $part = 'digital'): bool
    {
        return !Sbu::isGroup() && $sbu === Sbu::id() && Access::can($part, Access::EDIT);
    }

    /** The unit a read is for, checked. */
    public static function unit(mixed $requested): int
    {
        $sbu = (int)($requested ?: 0);
        if (!Sbu::isGroup()) return Sbu::id();
        $ids = array_map(static fn($u) => (int)$u['id'], Sbu::operating());
        if (!$sbu) $sbu = $ids[0] ?? 1;
        if (!in_array($sbu, $ids, true)) throw new InvalidArgumentException('No such company.');
        return $sbu;
    }

    private static function needEdit(): int
    {
        /* Create & Post writes plan rows when a post is approved, so its
           people pass here too; the API gate keeps the plan's own routes
           (save, stage, delete, import) to people who edit the plan. */
        if (!self::canEdit(Sbu::idOrNull() ?? 0, ['digital', 'digital_post'])) {
            throw new RuntimeException('Only the unit\'s own team can change its digital plan. Head Office sees it read-only.');
        }
        return Sbu::id();
    }

    public static function meta(): array
    {
        return [
            'units' => self::units(),
            'pillars' => self::PILLARS, 'formats' => self::FORMATS, 'channels' => self::CHANNELS,
            'objectives' => self::OBJECTIVES,
            'stages' => array_map(static fn($k, $v) => ['key' => $k, 'label' => $v[0]], array_keys(self::STAGES), self::STAGES),
            'upload' => CementSheetDigitalMedia::limits(),
            'fb' => self::hasFb() ? array_map(static fn($u) => ['sbu' => $u['id']] + CementSheetDigitalSync::status($u['id']), self::units()) : [],
            'can_setup' => self::hasFb() && Access::can('digital_setup'),
            /* Which parts of the page this person opens (Roles & access). */
            'parts' => ['digital' => Access::level('digital'), 'digital_post' => Access::level('digital_post'),
                        'digital_media' => Access::level('digital_media'), 'digital_setup' => Access::level('digital_setup')],
            'today' => date('Y-m-d'),
            /* Create & Post (021): is it installed, and how many posts wait for each unit's approvers. */
            'studio' => CementSheetDigitalStudio::installed() ? array_map(static function ($u) {
                $st = Database::pdo()->prepare("SELECT COUNT(*) FROM dm_compose WHERE sbu_id = ? AND status = 'SUBMITTED'");
                $st->execute([$u['id']]);
                return ['sbu' => $u['id'], 'waiting' => (int)$st->fetchColumn(), 'can_approve' => CementSheetDigitalStudio::canApprove($u['id'])];
            }, self::units()) : null,
        ];
    }

    /* ============================================================
       READING THE PLAN
    ============================================================ */

    /** 'YYYY-MM' -> [first day, last day]. */
    public static function month(?string $m): array
    {
        $m = (string)$m;
        if (!preg_match('/^(\d{4})-(\d{2})$/', $m, $x) || (int)$x[2] < 1 || (int)$x[2] > 12) $m = date('Y-m');
        $from = $m . '-01';
        return [$m, $from, date('Y-m-t', strtotime($from))];
    }

    /** Is phase 2 (020_digital_facebook.sql) installed? Asked once a request. */
    public static function hasFb(): bool
    {
        static $has = null;
        if ($has === null) {
            try { $has = (bool)Database::pdo()->query("SHOW TABLES LIKE 'dm_post_stats'")->fetchColumn(); } catch (Throwable) { $has = false; }
        }
        return $has;
    }

    private static function baseSql(): string
    {
        $fb = self::hasFb();
        return "SELECT a.id, a.sbu_id, a.activity_code, a.legacy_id, a.title, a.topic, a.description, a.content_type,
                       a.platform, a.owner_role, a.planned_date, a.executed_date, a.status, a.boost_amount, a.boost_reach,
                       a.proof_link, a.planned_cost, a.actual_cost, a.division_id, a.line_id,
                       c.format, c.channels, c.publish_time, c.objective, c.caption, c.fb_post_id, c.published_at, c.boost_spent,"
             . ($fb ? "
                       fp.id AS fb_ref, fp.permalink AS fb_permalink, fp.link_method AS fb_link_method,
                       fs.reach AS fb_reach, fs.views AS fb_views, fs.reactions AS fb_reactions, fs.comments AS fb_comments,
                       fs.shares AS fb_shares, fs.clicks AS fb_clicks, fs.video_views AS fb_video_views, fs.snap_date AS fb_as_of," : "") . "
                       (SELECT COUNT(*) FROM dm_media m WHERE m.activity_id = a.id AND m.deleted_at IS NULL) AS media_n,
                       (SELECT COUNT(*) FROM dm_media m WHERE m.activity_id = a.id AND m.deleted_at IS NULL) AS media_n,
                       (SELECT m.id FROM dm_media m WHERE m.activity_id = a.id AND m.deleted_at IS NULL
                         ORDER BY m.sort_order, m.id LIMIT 1) AS media_first,
                       (SELECT m.kind FROM dm_media m WHERE m.activity_id = a.id AND m.deleted_at IS NULL
                         ORDER BY m.sort_order, m.id LIMIT 1) AS media_kind
                  FROM activities a
                  JOIN activity_types t ON t.id = a.activity_type_id AND t.category = 'DIGITAL' AND t.code <> 'WEBSITE'
                  LEFT JOIN dm_content c ON c.activity_id = a.id"
             . ($fb ? "
                  LEFT JOIN dm_posts fp ON fp.activity_id = a.id
                  LEFT JOIN dm_post_stats fs ON fs.fb_post_id = fp.fb_post_id
                        AND fs.snap_date = (SELECT MAX(x.snap_date) FROM dm_post_stats x WHERE x.fb_post_id = fp.fb_post_id)" : "") . "
                 WHERE a.deleted_at IS NULL AND a.sbu_id = ?";
    }

    /** @return list<array> the unit's posts planned between two dates */
    public static function rows(int $sbu, string $from, string $to): array
    {
        $params = [$sbu, $from, $to];
        /* Cement Sheet / Dura Roof, as the header switch shows -- only for
           the unit being viewed (Head Office's group view has no line). */
        $line = Sbu::idOrNull() === $sbu ? ' AND ' . CementSheetProductLine::sql('a') : '';
        $sql = self::baseSql() . $line . ' AND a.planned_date BETWEEN ? AND ?';
        if (($scope = Auth::divisionScope()) !== null) { $sql .= ' AND a.division_id = ?'; $params[] = $scope; }
        $sql .= ' ORDER BY a.planned_date, c.publish_time IS NULL, c.publish_time, a.id';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return array_map([self::class, 'shape'], $st->fetchAll());
    }

    public static function find(int $id, bool $raw = false): ?array
    {
        $st = Database::pdo()->prepare(self::baseSql() . ' AND a.id = ?');
        $st->execute([self::rowUnit($id), $id]);
        $r = $st->fetch();
        return $r ? ($raw ? $r : self::shape($r)) : null;
    }

    /** The unit a post belongs to, if this session may see it. */
    private static function rowUnit(int $id): int
    {
        $st = Database::pdo()->prepare('SELECT sbu_id FROM activities WHERE id = ? AND deleted_at IS NULL');
        $st->execute([$id]);
        $sbu = (int)($st->fetchColumn() ?: 0);
        if (!$sbu || (!Sbu::isGroup() && $sbu !== Sbu::id())) throw new RuntimeException('That post was not found.');
        return $sbu;
    }

    /** One register row as the panel shows it. */
    private static function shape(array $r): array
    {
        $ct = trim((string)$r['content_type']);
        $formatWord = self::FORMAT_WORDS[strtolower($ct)] ?? null;
        $pillar = $formatWord ? null : self::canon($ct, self::PILLARS);
        $format = $r['format'] ? (string)$r['format'] : $formatWord;
        $stage = self::STATUS_STAGE[$r['status']] ?? 'DRAFT';
        $today = date('Y-m-d');
        $open = !in_array($stage, ['PUBLISHED', 'CANCELLED'], true);
        $spent = $r['boost_spent'] !== null ? (float)$r['boost_spent']
            : ($stage === 'PUBLISHED' && $r['boost_amount'] !== null ? (float)$r['boost_amount'] : null);
        return [
            'id' => (int)$r['id'], 'sbu_id' => (int)$r['sbu_id'],
            'line_id' => isset($r['line_id']) && $r['line_id'] !== null ? (int)$r['line_id'] : null,
            'content_id' => (string)($r['legacy_id'] ?: $r['activity_code']),
            'title' => (string)($r['title'] ?: $r['topic'] ?: $r['activity_code']),
            'brief' => (string)($r['description'] ?? ''),
            'pillar' => $pillar, 'format' => $format,
            'channel' => $r['platform'] ? (string)$r['platform'] : null,
            'channels' => array_values(array_filter(array_map('trim', explode(',', (string)$r['channels'])))),
            'date' => (string)$r['planned_date'],
            'time' => $r['publish_time'] ? substr((string)$r['publish_time'], 0, 5) : null,
            'published_on' => $r['executed_date'] ? (string)$r['executed_date'] : null,
            'owner' => $r['owner_role'] ? (string)$r['owner_role'] : null,
            'objective' => $r['objective'] ? (string)$r['objective'] : null,
            'caption' => $r['caption'] ? (string)$r['caption'] : null,
            'boost' => $r['boost_amount'] !== null ? (float)$r['boost_amount'] : null,
            'boost_spent' => $spent,
            'reach' => $r['boost_reach'] !== null ? (int)$r['boost_reach'] : null,
            'link' => $r['proof_link'] ? (string)$r['proof_link'] : null,
            'fb_post_id' => $r['fb_post_id'] ? (string)$r['fb_post_id'] : null,
            'status' => (string)$r['status'], 'stage' => $stage, 'stage_label' => self::STAGES[$stage][0],
            'on_hold' => in_array($r['status'], ['ON_HOLD', 'BLOCKED'], true),
            'overdue' => $open && (string)$r['planned_date'] < $today,
            'media_n' => (int)$r['media_n'],
            'media_first' => $r['media_first'] ? (int)$r['media_first'] : null,
            'media_kind' => $r['media_kind'] ? (string)$r['media_kind'] : null,
            'fb' => !empty($r['fb_ref']) ? self::fbOf($r) : null,
        ];
    }

    /** The Facebook post a row became, with its latest numbers. */
    private static function fbOf(array $r): array
    {
        $n = static fn($v) => $v === null ? null : (int)$v;
        $eng = $r['fb_reactions'] === null && $r['fb_comments'] === null && $r['fb_shares'] === null ? null
            : (int)$r['fb_reactions'] + (int)$r['fb_comments'] + (int)$r['fb_shares'];
        $reach = $n($r['fb_reach']);
        return ['post_ref' => (int)$r['fb_ref'], 'permalink' => $r['fb_permalink'], 'linked' => $r['fb_link_method'],
                'reach' => $reach, 'views' => $n($r['fb_views']), 'reactions' => $n($r['fb_reactions']), 'comments' => $n($r['fb_comments']),
                'shares' => $n($r['fb_shares']), 'clicks' => $n($r['fb_clicks']), 'video_views' => $n($r['fb_video_views']),
                'engagement' => $eng, 'er' => $reach && $eng !== null ? $eng / $reach : null, 'as_of' => $r['fb_as_of']];
    }

    /** A typed value matched to its list spelling ("product EDUCATION" -> "Product education"). */
    public static function canon(?string $v, array $list): ?string
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        $k = self::key($v);
        foreach ($list as $item) if (self::key($item) === $k) return $item;
        return $v;
    }

    private static function key(string $v): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($v)) ?? '';
    }

    /* ============================================================
       SAVING
    ============================================================ */

    /** The unit's own digital content type: new posts are filed under it. */
    public static function contentType(int $sbu): int
    {
        $st = Database::pdo()->prepare(
            "SELECT t.id FROM activity_types t
              WHERE t.sbu_id = ? AND t.category = 'DIGITAL' AND t.code <> 'WEBSITE' AND COALESCE(t.status, 'ACTIVE') = 'ACTIVE'
              ORDER BY t.code IN ('DIG_CONTENT', 'DIGITAL_CONTENT') DESC,
                       (SELECT COUNT(*) FROM activities a WHERE a.activity_type_id = t.id AND a.deleted_at IS NULL) DESC, t.id
              LIMIT 1");
        $st->execute([$sbu]);
        $id = (int)($st->fetchColumn() ?: 0);
        if (!$id) throw new RuntimeException('This unit has no Digital Content activity type. Add one in Admin -> Activity types.');
        return $id;
    }

    /**
     * Create or update one post from the plan form (or one upload row).
     *
     * @return int the activity id
     */
    public static function save(array $d, bool $fromImport = false): int
    {
        $sbu = self::needEdit();
        $id = (int)($d['id'] ?? 0);
        $clean = self::clean($d, $id === 0);

        if ($id) {
            $old = self::find($id, true);
            if (!$old || (int)$old['sbu_id'] !== $sbu) throw new RuntimeException('That post was not found.');
            $up = [];
            foreach (['title' => 'title', 'description' => 'brief', 'content_type' => 'pillar', 'platform' => 'channel',
                      'owner_role' => 'owner', 'boost_amount' => 'boost', 'proof_link' => 'link'] as $col => $f) {
                if (array_key_exists($f, $clean)) $up[$col] = $clean[$f] ?? '';
            }
            if (array_key_exists('boost', $clean) && $clean['boost'] === null) $up['boost_amount'] = null;
            if (!empty($clean['date']) && $clean['date'] !== $old['planned_date']) {
                $up['planned_date'] = $clean['date'];
                $up['planned_date_reason'] = $fromImport ? 'Rescheduled in the digital plan upload' : 'Rescheduled in the digital content plan';
            }
            if (array_key_exists('line_id', $d) && $d['line_id'] !== null && $d['line_id'] !== '') $up['line_id'] = $d['line_id'];
            if ($up) CementSheetActivityService::update($id, $up);
        } else {
            $status = self::STAGES[$clean['stage'] ?? 'DRAFT'][1];
            $id = CementSheetActivityService::create([
                'activity_type_id' => self::contentType($sbu),
                'planned_date' => $clean['date'],
                'title' => $clean['title'], 'topic' => $clean['title'], 'description' => $clean['brief'] ?? '',
                'content_type' => $clean['pillar'] ?? '', 'platform' => $clean['channel'] ?? '',
                'owner_role' => $clean['owner'] ?? '', 'boost_amount' => $clean['boost'] ?? null,
                'proof_link' => $clean['link'] ?? '', 'planned_quantity' => 1,
                'status' => $status,
                'executed_date' => $status === 'PUBLISHED' ? min($clean['date'], date('Y-m-d')) : null,
                'actual_quantity' => $status === 'PUBLISHED' ? 1 : null,
                /* Cement Sheet or Dura Roof: required in a unit with lines. */
                'line_id' => $d['line_id'] ?? null,
            ]);
            /* The Content ID from the file (or a new one): what the next upload matches on. */
            $cid = $clean['content_id'] ?? null;
            if ($cid) {
                for ($try = 1; $try <= 5; $try++) {
                    try {
                        Database::pdo()->prepare("UPDATE activities SET legacy_id = ?, source_sheet = 'Digital plan', source_channel = ? WHERE id = ?")
                            ->execute([$try === 1 ? $cid : $cid . '-' . $try, $fromImport ? 'EXCEL' : 'FORM', $id]);
                        break;
                    } catch (PDOException $e) {
                        if ($e->getCode() !== '23000' || $try === 5) throw $e;
                    }
                }
            }
        }

        self::saveExtra($id, $sbu, $clean);
        if ($id && isset($clean['stage']) && !empty($d['id'])) {
            self::setStage($id, $clean['stage'], $fromImport ? min($clean['date'] ?? date('Y-m-d'), date('Y-m-d')) : null);
        }
        return $id;
    }

    /** Checked, list-matched values. On create the plan form's starred fields are required. */
    private static function clean(array $d, bool $create): array
    {
        $out = [];
        $txt = static fn($v, int $max) => mb_substr(clean_text((string)$v), 0, $max);
        $has = static fn(string $k) => array_key_exists($k, $d);
        if ($has('title')) $out['title'] = $txt($d['title'], 255);
        if ($has('brief')) $out['brief'] = $txt($d['brief'], 5000);
        if ($has('pillar')) $out['pillar'] = self::canon($txt($d['pillar'], 80), self::PILLARS);
        if ($has('format')) $out['format'] = self::canon($txt($d['format'], 60), self::FORMATS);
        if ($has('channel')) $out['channel'] = self::canon($txt($d['channel'], 60), self::CHANNELS);
        if ($has('channels')) {
            $list = is_array($d['channels']) ? $d['channels'] : preg_split('/[,;\/|]+/', (string)$d['channels']);
            $list = array_values(array_unique(array_filter(array_map(fn($c) => self::canon($txt($c, 30), self::CHANNELS), $list))));
            if (!empty($out['channel'])) $list = array_values(array_filter($list, fn($c) => $c !== $out['channel']));
            $out['channels'] = $list ? implode(', ', $list) : null;
        }
        if ($has('objective')) $out['objective'] = self::canon($txt($d['objective'], 60), self::OBJECTIVES);
        if ($has('owner')) $out['owner'] = $txt($d['owner'], 60);
        if ($has('caption')) $out['caption'] = trim((string)$d['caption']) === '' ? null : mb_substr(trim((string)$d['caption']), 0, 63000);
        if ($has('date') && trim((string)$d['date']) !== '') $out['date'] = Validator::date($d['date'], 'Planned publish date');
        if ($has('time')) $out['time'] = self::time($d['time']);
        if ($has('boost')) {
            $b = trim(str_replace([',', 'Tk', 'tk', '৳'], '', (string)$d['boost']));
            if ($b !== '' && (!is_numeric($b) || (float)$b < 0)) throw new InvalidArgumentException('Planned boost budget must be a number in Taka.');
            $out['boost'] = $b === '' ? null : round((float)$b, 2);
        }
        if ($has('link')) {
            $l = trim((string)$d['link']);
            if ($l !== '' && !preg_match('~^https?://~i', $l)) throw new InvalidArgumentException('The post link must start with http:// or https://');
            $out['link'] = $l === '' ? null : mb_substr($l, 0, 500);
        }
        if ($has('stage') && (string)$d['stage'] !== '') {
            $s = strtoupper(trim((string)$d['stage']));
            if (!isset(self::STAGES[$s])) {
                foreach (self::STAGES as $k => $v) if (self::key($v[0]) === self::key((string)$d['stage'])) $s = $k;
            }
            if (!isset(self::STAGES[$s])) throw new InvalidArgumentException('Unknown stage "' . $d['stage'] . '".');
            $out['stage'] = $s;
        }
        if ($has('content_id')) $out['content_id'] = mb_substr(trim((string)$d['content_id']), 0, 80) ?: null;

        if ($create) {
            $need = ['title' => 'Content title', 'pillar' => 'Content pillar', 'brief' => 'Content description / creative brief',
                     'format' => 'Format', 'channel' => 'Primary channel', 'date' => 'Planned publish date',
                     'owner' => 'Owner', 'objective' => 'Objective'];
            $miss = array_values(array_filter($need, fn($label, $k) => empty($out[$k]), ARRAY_FILTER_USE_BOTH));
            if ($miss) throw new InvalidArgumentException('Fill in: ' . implode(', ', $miss) . '.');
        } elseif (array_key_exists('title', $out) && $out['title'] === '') {
            throw new InvalidArgumentException('A post needs a title.');
        }
        return $out;
    }

    /** "10:30", "10.30", "10:30 AM" or Excel's fraction of a day -> "HH:MM:00". */
    public static function time(mixed $v): ?string
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        if (is_numeric($v) && (float)$v >= 0 && (float)$v < 1) {
            $m = (int)round((float)$v * 1440);
            return sprintf('%02d:%02d:00', intdiv($m, 60) % 24, $m % 60);
        }
        if (preg_match('/^(\d{1,2})[:.](\d{2})(?::\d{2})?\s*([ap]\.?m\.?)?$/i', $v, $x)) {
            $h = (int)$x[1]; $mi = (int)$x[2];
            if (!empty($x[3])) { $pm = stripos($x[3], 'p') === 0; if ($h === 12) $h = 0; if ($pm) $h += 12; }
            if ($h < 24 && $mi < 60) return sprintf('%02d:%02d:00', $h, $mi);
        }
        throw new InvalidArgumentException('Publish time "' . $v . '" is not a time. Use 24-hour HH:MM, e.g. 18:30.');
    }

    private static function saveExtra(int $id, int $sbu, array $c): void
    {
        $map = ['format' => 'format', 'channels' => 'channels', 'time' => 'publish_time', 'objective' => 'objective', 'caption' => 'caption'];
        $cols = []; $vals = [];
        foreach ($map as $k => $col) if (array_key_exists($k, $c)) { $cols[] = $col; $vals[] = $c[$k]; }
        if (!$cols) return;
        $uid = $_SESSION['user_id'] ?? null;
        $sql = 'INSERT INTO dm_content (activity_id, sbu_id, updated_by, ' . implode(', ', $cols) . ') VALUES (?, ?, ?, '
             . implode(', ', array_fill(0, count($cols), '?')) . ') ON DUPLICATE KEY UPDATE updated_by = VALUES(updated_by), '
             . implode(', ', array_map(static fn($c) => "$c = VALUES($c)", $cols));
        Database::pdo()->prepare($sql)->execute(array_merge([$id, $sbu, $uid], $vals));
    }

    /** Move a post to a stage: the register status follows, and Published stamps the day it went out. */
    public static function setStage(int $id, string $stage, ?string $publishedOn = null): array
    {
        $sbu = self::needEdit();
        $stage = strtoupper($stage);
        if (!isset(self::STAGES[$stage])) throw new InvalidArgumentException('Unknown stage.');
        $row = self::find($id, true);
        if (!$row || (int)$row['sbu_id'] !== $sbu) throw new RuntimeException('That post was not found.');
        $status = self::STAGES[$stage][1];
        if ($row['status'] === $status) return self::find($id);
        $up = ['status' => $status];
        if ($stage === 'PUBLISHED') {
            $up['executed_date'] = $row['executed_date'] ?: ($publishedOn ? Validator::date($publishedOn) : date('Y-m-d'));
            $up['actual_quantity'] = 1;
        } elseif ($row['executed_date'] && in_array($row['status'], ['PUBLISHED', 'COMPLETED'], true)) {
            $up['executed_date'] = null;
            $up['actual_quantity'] = null;
        }
        CementSheetActivityService::update($id, $up);
        return self::find($id);
    }

    public static function remove(int $id, string $reason): void
    {
        $sbu = self::needEdit();
        $row = self::find($id, true);
        if (!$row || (int)$row['sbu_id'] !== $sbu) throw new RuntimeException('That post was not found.');
        CementSheetActivityService::remove($id, trim($reason) !== '' ? $reason : 'Removed from the digital content plan');
    }

    /* ============================================================
       EXCEL: TEMPLATE AND BULK UPLOAD
    ============================================================ */

    /** The plan workbook: blank, or with the month's posts in it to edit. */
    public static function template(int $sbu, ?string $m, bool $prefill): array
    {
        [$month, $from, $to] = self::month($m);
        $rows = $prefill ? array_values(array_filter(self::rows($sbu, $from, $to), static fn($r) => $r['stage'] !== 'CANCELLED')) : [];
        $unit = Sbu::find($sbu) ?? ['name' => 'Unit', 'short_name' => 'Unit', 'code' => ''];
        $code = CementSheetDigitalTemplate::listCode();
        $name = strtoupper(substr((string)preg_replace('/[^A-Z]/i', '', (string)($unit['code'] ?? '')), 0, 4)) ?: 'DM';
        return ['binary' => CementSheetDigitalTemplate::build((string)($unit['short_name'] ?? $unit['name']), $prefill ? date('F Y', strtotime($from)) : '', $code, $rows),
                'name' => $name . '-digital-plan-' . ($prefill ? $month : 'template') . '-' . substr($code, -4) . '.xlsx'];
    }

    private const FIELD_LABEL = ['title' => 'Content title', 'pillar' => 'Content pillar', 'brief' => 'Content description / creative brief',
        'format' => 'Format', 'channel' => 'Primary channel', 'date' => 'Planned publish date', 'owner' => 'Owner',
        'objective' => 'Objective', 'boost' => 'Planned boost budget', 'time' => 'Publish time', 'channels' => 'Also post on',
        'caption' => 'Caption', 'stage' => 'Stage', 'link' => 'Post link'];

    /**
     * What an upload would do, row by row: new, changed (and which
     * fields), the same, or an error -- before anything is saved.
     *
     * A column the file has, left empty, clears that field; a column the
     * file does not have leaves it alone.
     */
    public static function importPreview(int $sbu, array $parsed): array
    {
        $fields = array_values(array_intersect((array)($parsed['fields'] ?? []), array_merge(array_keys(self::FIELD_LABEL), ['content_id'])));
        $pdo = Database::pdo();
        $find = $pdo->prepare(self::baseSql() . ' AND (a.legacy_id = ? OR a.activity_code = ?) ORDER BY a.id LIMIT 1');
        $out = []; $seen = [];
        $counts = ['new' => 0, 'changed' => 0, 'same' => 0, 'error' => 0];
        foreach ((array)($parsed['rows'] ?? []) as $raw) {
            $v = (array)($raw['values'] ?? []);
            $row = ['row' => (int)($raw['row'] ?? 0), 'content_id' => trim((string)($v['content_id'] ?? '')) ?: null,
                    'errors' => [], 'notes' => [], 'changes' => [], 'values' => [], 'match' => null];
            /* Every column the file has, typed or empty. */
            $in = [];
            foreach ($fields as $f) if ($f !== 'content_id') $in[$f] = trim((string)($v[$f] ?? ''));
            if (isset($in['date']) && $in['date'] !== '') $in['date'] = CementSheetDigitalTemplate::date($in['date']);
            foreach (['pillar' => self::PILLARS, 'format' => self::FORMATS, 'channel' => self::CHANNELS, 'objective' => self::OBJECTIVES] as $f => $list) {
                if (!empty($in[$f])) {
                    $c = self::canon($in[$f], $list);
                    if (!in_array($c, $list, true)) $row['notes'][] = self::FIELD_LABEL[$f] . ' "' . $in[$f] . '" is not on the list -- kept as typed.';
                    $in[$f] = $c;
                }
            }
            try {
                $clean = self::clean($in + ($row['content_id'] ? ['content_id' => $row['content_id']] : []), false);
            } catch (InvalidArgumentException $e) {
                $row['errors'][] = $e->getMessage();
                $clean = [];
            }
            if (!empty($in['date']) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $in['date'])) $row['errors'][] = 'Planned publish date "' . $in['date'] . '" is not a date.';

            $existing = null;
            if ($row['content_id']) {
                if (isset($seen[$row['content_id']])) $row['errors'][] = 'The same Content ID is on row ' . $seen[$row['content_id']] . ' too.';
                $seen[$row['content_id']] = $row['row'];
                $find->execute([$sbu, $row['content_id'], $row['content_id']]);
                $existing = $find->fetch() ?: null;
            }
            if ($existing) {
                $old = self::shape($existing);
                $row['match'] = $old['id'];
                $row['title'] = $clean['title'] ?? $old['title'];
                foreach (['title', 'pillar', 'brief', 'format', 'channel', 'date', 'owner', 'objective'] as $f) {
                    if (array_key_exists($f, $in) && $in[$f] === '' && !empty($old[$f])) $row['errors'][] = self::FIELD_LABEL[$f] . ' cannot be emptied.';
                }
                $changes = [];
                foreach ($clean as $f => $val) {
                    if ($f === 'content_id') continue;
                    $was = match ($f) {
                        'channels' => $old['channels'] ? implode(', ', $old['channels']) : null,
                        'time' => $old['time'] ? $old['time'] . ':00' : null,
                        'stage' => $old['stage'],
                        default => $old[$f] ?? null,
                    };
                    $same = is_numeric($val) && is_numeric($was) ? abs((float)$val - (float)$was) < 0.005 : (string)$val === (string)$was;
                    if (!$same && !($val === null && ($was === null || $was === ''))) $changes[$f] = $val;
                }
                $row['changes'] = array_map(static fn($f) => self::FIELD_LABEL[$f], array_keys($changes));
                $row['values'] = $changes;
                $row['status'] = $row['errors'] ? 'error' : ($changes ? 'changed' : 'same');
            } else {
                $row['title'] = $clean['title'] ?? ($in['title'] ?? '');
                foreach (['title', 'pillar', 'brief', 'format', 'channel', 'date', 'owner', 'objective'] as $f) {
                    if (empty($clean[$f])) $row['errors'][] = self::FIELD_LABEL[$f] . ' is required for a new post.';
                }
                $row['values'] = $clean;
                $row['status'] = $row['errors'] ? 'error' : 'new';
            }
            $row['date'] = $clean['date'] ?? ($existing ? (string)$existing['planned_date'] : null);
            $row['channel'] = $clean['channel'] ?? ($existing['platform'] ?? null);
            $row['stage'] = self::STAGES[$clean['stage'] ?? ($existing ? (self::STATUS_STAGE[$existing['status']] ?? 'DRAFT') : 'DRAFT')][0];
            $row['errors'] = array_values(array_unique($row['errors']));
            $counts[$row['status']]++;
            $out[] = $row;
        }
        return ['rows' => $out, 'counts' => $counts, 'code' => $parsed['code'] ?? null];
    }

    /**
     * Save an upload. The file is read again here rather than trusting
     * the preview the browser sends back; the browser only says which
     * rows to leave out.
     */
    public static function importCommit(array $parsed, array $skip, mixed $line = null): array
    {
        $sbu = self::needEdit();
        /* One plan file is one product line's plan. Checked before any row. */
        $lineId = CementSheetProductLine::forWrite($line, 'content plan upload');
        $prev = self::importPreview($sbu, $parsed);
        $skip = array_map('intval', $skip);
        $done = ['new' => 0, 'changed' => 0, 'same' => 0, 'skipped' => 0, 'failed' => []];
        $batch = CementSheetDigitalTemplate::listCode();   /* for rows that came with no Content ID at all */
        foreach ($prev['rows'] as $r) {
            if (in_array($r['row'], $skip, true) || $r['status'] === 'error') { $done['skipped']++; continue; }
            if ($r['status'] === 'same') { $done['same']++; continue; }
            try {
                if ($r['status'] === 'new') {
                    self::save($r['values'] + ['content_id' => $r['content_id'] ?: $batch . '-' . sprintf('%04d', $r['row']), 'line_id' => $lineId], true);
                    $done['new']++;
                } else {
                    self::save(['id' => $r['match']] + $r['values'] + ($lineId ? ['line_id' => $lineId] : []), true);
                    $done['changed']++;
                }
            } catch (Throwable $e) {
                $done['failed'][] = ['row' => $r['row'], 'title' => $r['title'], 'error' => $e->getMessage()];
            }
        }
        Audit::log('DIGITAL_PLAN_UPLOAD', 'activity', null, ['file' => (string)($parsed['file'] ?? ''), 'new' => $done['new'], 'changed' => $done['changed']]);
        return $done;
    }

    /* ============================================================
       OVERVIEW
    ============================================================ */

    public static function overview(int $sbu, ?string $m): array
    {
        [$month, $from, $to] = self::month($m);
        $rows = self::rows($sbu, $from, $to);
        $live = array_values(array_filter($rows, static fn($r) => $r['stage'] !== 'CANCELLED'));
        $today = date('Y-m-d');
        $pub = array_values(array_filter($live, static fn($r) => $r['stage'] === 'PUBLISHED'));
        $n = count($live);

        /* Against the plan as of today: what should have gone out by now. */
        $dueNow = array_values(array_filter($live, static fn($r) => $r['date'] <= $today));
        $behind = max(0, count($dueNow) - count(array_filter($dueNow, static fn($r) => $r['stage'] === 'PUBLISHED')));
        $overdue = array_values(array_filter($live, static fn($r) => $r['overdue']));
        $bottleneck = null;
        if ($overdue) {
            $by = [];
            foreach ($overdue as $r) $by[$r['stage_label']] = ($by[$r['stage_label']] ?? 0) + 1;
            arsort($by);
            $bottleneck = array_key_first($by);
            $fm = [];
            foreach ($overdue as $r) if ($r['format']) $fm[$r['format']] = ($fm[$r['format']] ?? 0) + 1;
            arsort($fm);
            $bottleneckFormat = $fm ? array_key_first($fm) : null;
        }

        $stages = [];
        foreach (self::STAGES as $k => $v) $stages[$k] = 0;
        foreach ($rows as $r) $stages[$r['stage']]++;
        $soon = date('Y-m-d', strtotime('+3 days'));
        $atRisk = array_values(array_filter($live, static fn($r) =>
            in_array($r['stage'], ['DRAFT', 'BRIEFING'], true) && $r['date'] <= $soon));

        /* Weeks of the month: 1-7, 8-14, 15-21, 22-28, 29-end. */
        $weeks = [];
        $last = (int)date('t', strtotime($from));
        for ($w = 0; $w * 7 < $last; $w++) {
            $a = $w * 7 + 1; $b = min($last, $a + 6);
            $in = array_filter($live, static fn($r) => (int)substr($r['date'], 8, 2) >= $a && (int)substr($r['date'], 8, 2) <= $b);
            $weeks[] = ['label' => 'W' . ($w + 1), 'range' => $a . '–' . $b, 'planned' => count($in),
                        'published' => count(array_filter($in, static fn($r) => $r['stage'] === 'PUBLISHED'))];
        }

        /* The month's mix by pillar and by format; posts with neither set are counted, not shown. */
        $mixOf = static function (string $f) use ($live): array {
            $c = [];
            foreach ($live as $r) if (!empty($r[$f])) $c[$r[$f]] = ($c[$r[$f]] ?? 0) + 1;
            arsort($c);
            $t = array_sum($c);
            return ['items' => array_map(static fn($k, $v) => ['name' => $k, 'n' => $v, 'share' => $v / $t], array_keys($c), $c),
                    'unset' => count($live) - $t];
        };
        $mix = ['pillar' => $mixOf('pillar'), 'format' => $mixOf('format')];

        $reach = array_sum(array_map(static fn($r) => $r['reach'] ?? 0, $pub));
        $spent = array_sum(array_map(static fn($r) => $r['boost_spent'] ?? 0, $pub));
        $planBoost = array_sum(array_map(static fn($r) => $r['boost'] ?? 0, $live));
        $prev = self::month(date('Y-m', strtotime($from . ' -1 month')));
        $prevRows = array_filter(self::rows($sbu, $prev[1], $prev[2]), static fn($r) => $r['stage'] === 'PUBLISHED');
        $prevReach = array_sum(array_map(static fn($r) => $r['reach'] ?? 0, $prevRows));
        $budget = self::budget($sbu, $from);

        $attention = [];
        if ($overdue) $attention[] = ['tone' => 'bad', 'title' => count($overdue) . ' post' . (count($overdue) === 1 ? '' : 's') . ' overdue',
            'text' => self::list(array_map(static fn($r) => $r['title'], $overdue)) . ' missed the planned publish date.'];
        $noMedia = array_values(array_filter($live, static fn($r) =>
            !in_array($r['stage'], ['PUBLISHED'], true) && $r['date'] >= $today && $r['date'] <= $soon && !$r['media_n']));
        if ($noMedia) $attention[] = ['tone' => 'watch', 'title' => count($noMedia) . ' due in 3 days with no image or video',
            'text' => self::list(array_map(static fn($r) => $r['title'], $noMedia)) . ' -- attach the creative so it can be scheduled.'];
        $cap = $budget ?: $planBoost;
        $committed = array_sum(array_map(static fn($r) => $r['stage'] !== 'PUBLISHED' ? ($r['boost'] ?? 0) : 0, $live));
        if ($cap > 0 && ($spent + $committed) > $cap) $attention[] = ['tone' => 'bad', 'title' => 'Boost over budget',
            'text' => 'Boost spent and planned is ' . self::tk($spent + $committed) . ' against a ' . self::tk($cap) . ' '
                . ($budget ? 'digital budget' : 'plan') . ' -- ' . self::tk($spent + $committed - $cap) . ' over. Trim or re-phase boosts before they go live.'];
        elseif ($cap > 0 && ($spent + $committed) / $cap >= 0.8) $attention[] = ['tone' => 'watch', 'title' => 'Boost pacing high',
            'text' => round(($spent + $committed) / $cap * 100) . '% of the month\'s ' . ($budget ? 'digital budget' : 'planned boost') . ' is spent or committed.'];
        $best = self::bestFormat($sbu, $to);
        if ($best) $attention[] = ['tone' => 'good', 'title' => 'Winning format', 'text' => $best];

        /* Facebook's own numbers for the month, when the Pages are connected. */
        $fbk = null;
        if (self::hasFb() && CementSheetDigitalSync::status($sbu)['pages']) {
            $sumOf = static function (array $posts): array {
                $r = 0; $e = 0; $n = 0;
                foreach ($posts as $p) if ($p['reach'] !== null) { $r += $p['reach']; $e += (int)$p['engagement']; $n++; }
                return [$r, $e, $n];
            };
            $mine = CementSheetDigitalSync::monthPosts($sbu, $from, $to);
            [$fr, $fe, $fn] = $sumOf($mine);
            /* Last month only compares when the sync saw all of it. */
            $cov = CementSheetDigitalSync::coveredFrom($sbu);
            [$pr] = $cov && $cov <= $prev[1] ? $sumOf(CementSheetDigitalSync::monthPosts($sbu, $prev[1], $prev[2])) : [0];
            $fbk = ['posts' => count($mine), 'reach' => $fr ?: null, 'reach_prev' => $pr ?: null,
                    'er' => $fr > 0 ? $fe / $fr : null, 'with_numbers' => $fn];
            $st2 = CementSheetDigitalSync::status($sbu);
            if ($st2['error']) array_unshift($attention, ['tone' => 'bad', 'title' => 'Facebook sync failed', 'text' => $st2['error']]);
            elseif ($st2['last_sync_at'] && strtotime($st2['last_sync_at']) < time() - 36 * 3600) {
                array_unshift($attention, ['tone' => 'watch', 'title' => 'Facebook numbers are stale', 'text' => 'Last read ' . date('d M H:i', strtotime($st2['last_sync_at'])) . '. Check the n8n workflow is running.']);
            }
        }

        return [
            'month' => $month, 'label' => date('F Y', strtotime($from)),
            'kpi' => [
                'planned' => $n, 'published' => count($pub), 'execution' => $n ? count($pub) / $n : null,
                'reach' => $reach ?: null, 'reach_prev' => $prevReach ?: null,
                'spent' => $spent ?: null, 'cpm' => $reach > 0 && $spent > 0 ? $spent / $reach * 1000 : null,
                'plan_boost' => $planBoost ?: null, 'budget' => $budget, 'fb' => $fbk,
            ],
            'status' => ['published' => count($pub), 'queue' => $stages['REVIEW'] + $stages['SCHEDULED'],
                         'production' => $stages['BRIEFING'] + $stages['PRODUCTION'], 'draft' => $stages['DRAFT'],
                         'overdue' => count($overdue), 'at_risk' => count($atRisk)],
            'signal' => $behind > 0 ? 'Execution is ' . $behind . ' post' . ($behind === 1 ? '' : 's') . ' behind the plan as of today'
                . ($bottleneck ? '; most of the late ones are stuck in ' . $bottleneck . (($bottleneckFormat ?? null) ? ' (' . $bottleneckFormat . ')' : '') : '') . '.'
                : (!$n ? null : ($dueNow ? 'Everything due so far has gone out.'
                    : 'Nothing is due yet. The first post goes out on ' . date('d M', strtotime(min(array_column($live, 'date')))) . '; '
                      . ($stages['REVIEW'] + $stages['SCHEDULED']) . ' of ' . $n . ' are through production.')),
            'weeks' => $weeks, 'mix' => $mix, 'attention' => $attention,
        ];
    }

    /** Money as the team reads it: Tk 96,850 · Tk 4.80 lakh · Tk 1.25 cr. */
    private static function tk(float $v): string
    {
        $a = abs($v);
        if ($a >= 1e7) return 'Tk ' . number_format($v / 1e7, 2) . ' cr';
        if ($a >= 1e5) return 'Tk ' . number_format($v / 1e5, 2) . ' lakh';
        return 'Tk ' . number_format($v, 0);
    }

    /** "A, B and 3 more" */
    private static function list(array $names): string
    {
        $names = array_values(array_unique($names));
        $head = array_slice($names, 0, 2);
        $more = count($names) - count($head);
        return '"' . implode('", "', $head) . '"' . ($more > 0 ? ' and ' . $more . ' more' : '');
    }

    /** The unit's digital budget for the month, from Budget & Cost. */
    public static function budget(int $sbu, string $from): ?float
    {
        try {
            $st = Database::pdo()->prepare(
                "SELECT SUM(l.amount) FROM budget_lines l JOIN budget_heads h ON h.id = l.budget_head_id
                  WHERE l.sbu_id = ? AND " . (Sbu::idOrNull() === $sbu ? CementSheetProductLine::sql('l') : '1=1') . "
                    AND l.plan_year = ? AND l.month_no = ?
                    AND (h.name LIKE '%digital%' OR h.type_codes LIKE '%DIG%')");
            $st->execute([$sbu, (int)substr($from, 0, 4), (int)substr($from, 5, 2)]);
            $v = $st->fetchColumn();
            return $v !== null && (float)$v > 0 ? (float)$v : null;
        } catch (PDOException) {
            return null;
        }
    }

    /** The format that bought reach most cheaply over the last 90 days, in words. */
    private static function bestFormat(int $sbu, string $to): ?string
    {
        $rows = array_filter(self::rows($sbu, date('Y-m-d', strtotime($to . ' -90 days')), $to),
            static fn($r) => $r['stage'] === 'PUBLISHED' && $r['reach'] > 0 && $r['boost_spent'] > 0);
        $g = self::groupCost($rows, 'format');
        if (count($g) < 2) return null;
        $b = $g[0];
        return $b['name'] . ' posts bought reach at Tk ' . number_format($b['cpm'], 0) . ' per 1,000 people over the last 90 days -- '
            . ($g[count($g) - 1]['cpm'] > 0 ? round($g[count($g) - 1]['cpm'] / $b['cpm'], 1) . '× cheaper than ' . $g[count($g) - 1]['name'] . '.' : 'the cheapest format.');
    }

    /** Cost per 1,000 reach by a field, cheapest first; groups of 2+ posts only. */
    private static function groupCost(array $rows, string $field): array
    {
        $g = [];
        foreach ($rows as $r) {
            $k = $r[$field] ?? null;
            if (!$k) continue;
            $g[$k] ??= ['name' => $k, 'n' => 0, 'reach' => 0, 'spent' => 0.0];
            $g[$k]['n']++; $g[$k]['reach'] += $r['reach']; $g[$k]['spent'] += $r['boost_spent'];
        }
        $g = array_values(array_filter($g, static fn($x) => $x['n'] >= 2 && $x['reach'] > 0));
        foreach ($g as &$x) $x['cpm'] = $x['spent'] / $x['reach'] * 1000;
        unset($x);
        usort($g, static fn($a, $b) => $a['cpm'] <=> $b['cpm']);
        return $g;
    }

    /* ============================================================
       SOCIAL: what the published posts did
    ============================================================ */

    public static function social(int $sbu, ?string $m): array
    {
        [$month, $from, $to] = self::month($m);
        $rows = array_values(array_filter(self::rows($sbu, $from, $to), static fn($r) => $r['stage'] === 'PUBLISHED'));
        $channels = [];
        foreach ($rows as $r) {
            foreach (array_merge([$r['channel'] ?: 'Not set'], $r['channels']) as $i => $c) {
                $channels[$c] ??= ['name' => $c, 'posts' => 0, 'reach' => 0, 'spent' => 0.0, 'primary' => 0];
                $channels[$c]['posts']++;
                if ($i === 0) { $channels[$c]['primary']++; $channels[$c]['reach'] += $r['reach'] ?? 0; $channels[$c]['spent'] += $r['boost_spent'] ?? 0; }
            }
        }
        foreach ($channels as &$c) $c['cpm'] = $c['reach'] > 0 && $c['spent'] > 0 ? $c['spent'] / $c['reach'] * 1000 : null;
        unset($c);
        usort($channels, static fn($a, $b) => $b['posts'] <=> $a['posts']);

        $perf = array_map(static fn($r) => $r + ['cpm' => $r['reach'] > 0 && $r['boost_spent'] > 0 ? $r['boost_spent'] / $r['reach'] * 1000 : null], $rows);
        usort($perf, static fn($a, $b) => ($b['reach'] ?? -1) <=> ($a['reach'] ?? -1));

        /* The 90 days to the month's end: enough posts to say something. */
        $win = array_values(array_filter(self::rows($sbu, date('Y-m-d', strtotime($to . ' -90 days')), $to),
            static fn($r) => $r['stage'] === 'PUBLISHED'));
        $paid = array_values(array_filter($win, static fn($r) => $r['reach'] > 0 && $r['boost_spent'] > 0));
        $ins = [];
        $byPillar = self::groupCost($paid, 'pillar');
        if (count($byPillar) >= 2) {
            $a = $byPillar[0]; $z = $byPillar[count($byPillar) - 1];
            $ins[] = ['tone' => 'good', 'title' => 'Scale ' . $a['name'],
                'text' => $a['name'] . ' reached people at Tk ' . number_format($a['cpm'], 0) . ' per 1,000 across ' . $a['n'] . ' boosted posts, against Tk '
                    . number_format($z['cpm'], 0) . ' for ' . $z['name'] . '.'];
        }
        $byFormat = self::groupCost($paid, 'format');
        if (count($byFormat) >= 2) {
            $a = $byFormat[0];
            $ins[] = ['tone' => 'idea', 'title' => 'Lead with ' . $a['name'],
                'text' => 'Cheapest reach by format over 90 days: ' . implode(', ', array_map(static fn($x) => $x['name'] . ' Tk ' . number_format($x['cpm'], 0), array_slice($byFormat, 0, 3))) . ' per 1,000.'];
        }
        $late = array_filter($win, static fn($r) => $r['published_on'] && $r['published_on'] > $r['date']);
        if (count($win) >= 5) {
            $gap = array_map(static fn($r) => (strtotime($r['published_on']) - strtotime($r['date'])) / 86400, $late);
            $ins[] = ['tone' => count($late) / count($win) > 0.3 ? 'watch' : 'good', 'title' => 'On-time publishing ' . round((1 - count($late) / count($win)) * 100) . '%',
                'text' => count($late) . ' of ' . count($win) . ' posts in the last 90 days went out after their planned date'
                    . ($gap ? ', on average ' . round(array_sum($gap) / count($gap), 1) . ' days late.' : '.')];
        }
        if ($paid) {
            $top = $paid;
            usort($top, static fn($a, $b) => $b['reach'] <=> $a['reach']);
            $t = $top[0];
            $ins[] = ['tone' => 'info', 'title' => 'Biggest reach: ' . $t['title'],
                'text' => number_format($t['reach']) . ' people for ' . self::tk((float)$t['boost_spent']) . ' on ' . date('d M', strtotime($t['published_on'] ?: $t['date']))
                    . ($t['format'] ? ' (' . $t['format'] . ')' : '') . '. Repeat the angle, test a new hook.'];
        }
        $wd = [];
        foreach ($paid as $r) { $d = date('l', strtotime($r['published_on'] ?: $r['date'])); $wd[$d] ??= [0, 0.0, 0]; $wd[$d][0] += $r['reach']; $wd[$d][1] += $r['boost_spent']; $wd[$d][2]++; }
        $wd = array_filter($wd, static fn($x) => $x[2] >= 2);
        if (count($wd) >= 3) {
            uasort($wd, static fn($a, $b) => ($a[1] / max(1, $a[0])) <=> ($b[1] / max(1, $b[0])));
            $day = array_key_first($wd);
            $ins[] = ['tone' => 'idea', 'title' => 'Best day to post: ' . $day,
                'text' => 'Posts that went out on ' . $day . ' bought reach at Tk ' . number_format($wd[$day][1] / $wd[$day][0] * 1000, 0) . ' per 1,000, the cheapest day of the week.'];
        }

        /* Facebook, once n8n is sending it: the Pages, every post of the month, and what the numbers say. */
        $fb = ['connected' => false];
        if (self::hasFb()) {
            $status = CementSheetDigitalSync::status($sbu);
            $fb = ['connected' => $status['pages'] > 0, 'status' => $status];
            if ($status['pages']) {
                $posts = self::withPlan($sbu, CementSheetDigitalSync::monthPosts($sbu, $from, $to));
                $fb['pages'] = CementSheetDigitalSync::pageMonth($sbu, $from, $to);
                $fb['posts'] = $posts;
                $fb['unlinked'] = count(array_filter($posts, static fn($p) => !$p['activity_id'] && $p['link_method'] !== 'NONE'));
                $ins = array_merge(self::fbInsights($sbu, $from, $to, $posts, $fb['pages']), $ins);
            }
        }

        return ['month' => $month, 'label' => date('F Y', strtotime($from)), 'channels' => array_values($channels),
                'posts' => $perf, 'insights' => $ins, 'window_posts' => count($win), 'facebook' => $fb];
    }

    /** Facebook posts with the plan row each one is (title, pillar, format, picture). */
    public static function withPlan(int $sbu, array $posts): array
    {
        $ids = array_values(array_unique(array_filter(array_column($posts, 'activity_id'))));
        $plan = [];
        if ($ids) {
            $st = Database::pdo()->prepare(self::baseSql() . ' AND a.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute(array_merge([$sbu], $ids));
            foreach ($st->fetchAll() as $r) $plan[(int)$r['id']] = self::shape($r);
        }
        return array_map(static function ($p) use ($plan) {
            $r = $p['activity_id'] ? ($plan[$p['activity_id']] ?? null) : null;
            $firstLine = trim((string)preg_split('/\R/', (string)$p['message'])[0]);
            return $p + [
                'title' => $r ? $r['title'] : (mb_substr($firstLine, 0, 90) ?: 'Post of ' . date('d M', strtotime($p['created']))),
                'pillar' => $r['pillar'] ?? null, 'format' => $r['format'] ?? null, 'content_id' => $r['content_id'] ?? null,
                'media_first' => $r['media_first'] ?? null, 'media_kind' => $r['media_kind'] ?? null, 'media_n' => $r['media_n'] ?? 0,
                'boost_spent' => $r['boost_spent'] ?? null, 'paid_reach' => $r['reach'] ?? null, 'link' => $p['permalink'],
                'id' => $r['id'] ?? null,
            ];
        }, $posts);
    }

    /** What the organic numbers say: pillars, formats, times of day, followers, posts nobody planned. */
    private static function fbInsights(int $sbu, string $from, string $to, array $month, array $pages): array
    {
        $ins = [];
        $win = array_values(array_filter(self::withPlan($sbu, CementSheetDigitalSync::monthPosts($sbu, date('Y-m-d', strtotime($to . ' -90 days')), $to)),
            static fn($p) => $p['reach'] > 0 && $p['engagement'] !== null));
        $er = static function (array $rows, callable $key): array {
            $g = [];
            foreach ($rows as $r) {
                $k = $key($r);
                if (!$k) continue;
                $g[$k] ??= ['name' => $k, 'n' => 0, 'reach' => 0, 'eng' => 0];
                $g[$k]['n']++; $g[$k]['reach'] += $r['reach']; $g[$k]['eng'] += $r['engagement'];
            }
            $g = array_values(array_filter($g, static fn($x) => $x['n'] >= 2 && $x['reach'] > 0));
            foreach ($g as &$x) $x['er'] = $x['eng'] / $x['reach'];
            unset($x);
            usort($g, static fn($a, $b) => $b['er'] <=> $a['er']);
            return $g;
        };
        $pct = static fn(float $v) => number_format($v * 100, 1) . '%';
        $byPillar = $er($win, static fn($r) => $r['pillar']);
        if (count($byPillar) >= 2) {
            $a = $byPillar[0]; $z = $byPillar[count($byPillar) - 1];
            $ins[] = ['tone' => 'good', 'title' => 'Scale ' . $a['name'],
                'text' => $a['name'] . ' posts drew ' . $pct($a['er']) . ' engagement over ' . $a['n'] . ' posts in 90 days, against ' . $pct($z['er']) . ' for ' . $z['name'] . '.'];
        }
        $byFormat = $er($win, static fn($r) => $r['format'] ?: ($r['media_type'] ? ucfirst((string)$r['media_type']) : null));
        if (count($byFormat) >= 2) {
            $ins[] = ['tone' => 'idea', 'title' => 'Winning format: ' . $byFormat[0]['name'],
                'text' => 'Engagement by format over 90 days: ' . implode(', ', array_map(static fn($x) => $x['name'] . ' ' . $pct($x['er']), array_slice($byFormat, 0, 3))) . '.'];
        }
        $slot = static function ($r) {
            $h = (int)date('G', strtotime($r['created']));
            return $h >= 6 && $h < 11 ? 'Morning (6-11)' : ($h < 15 && $h >= 11 ? 'Midday (11-15)' : ($h >= 15 && $h < 18 ? 'Afternoon (15-18)' : ($h >= 18 && $h < 22 ? 'Evening (18-22)' : 'Late night')));
        };
        $bySlot = $er($win, $slot);
        if (count($bySlot) >= 2) {
            $ins[] = ['tone' => 'idea', 'title' => 'Best time to post: ' . $bySlot[0]['name'],
                'text' => 'Posts that went out in the ' . strtolower(preg_replace('/ \(.*$/', '', $bySlot[0]['name'])) . ' averaged ' . $pct($bySlot[0]['er'])
                    . ' engagement, against ' . $pct($bySlot[count($bySlot) - 1]['er']) . ' ' . strtolower(preg_replace('/ \(.*$/', '', $bySlot[count($bySlot) - 1]['name'])) . '.'];
        }
        $top = array_values(array_filter($month, static fn($p) => $p['engagement'] !== null));
        if ($top) {
            usort($top, static fn($a, $b) => $b['engagement'] <=> $a['engagement']);
            $t = $top[0];
            $ins[] = ['tone' => 'info', 'title' => 'Top post: ' . $t['title'],
                'text' => number_format($t['engagement']) . ' reactions, comments and shares' . ($t['reach'] ? ' from ' . number_format($t['reach']) . ' people (' . $pct((float)$t['er']) . ')' : '')
                    . ' on ' . date('d M', strtotime($t['created'])) . '. Repeat the angle, test a new hook.'];
        }
        foreach ($pages as $p) {
            if ($p['net_follows'] !== null && $p['followers']) {
                $ins[] = ['tone' => $p['net_follows'] >= 0 ? 'good' : 'watch', 'title' => $p['name'] . ': ' . ($p['net_follows'] >= 0 ? '+' : '') . number_format($p['net_follows']) . ' followers',
                    'text' => 'Now ' . number_format($p['followers']) . ' followers. ' . ($p['net_follows'] >= 0 ? 'Keep the posting rhythm.' : 'More people left than joined this month -- check what went out.')];
            }
        }
        $un = array_filter($month, static fn($p) => !$p['activity_id'] && $p['link_method'] !== 'NONE');
        if ($un) $ins[] = ['tone' => 'watch', 'title' => count($un) . ' Facebook post' . (count($un) === 1 ? '' : 's') . ' not in the plan',
            'text' => 'Link each to its plan row, or add it to the plan, so its numbers count for the right content.'];
        return $ins;
    }

    /* ============================================================
       BOOST & SPEND
    ============================================================ */

    public static function boost(int $sbu, ?string $m): array
    {
        [$month, $from, $to] = self::month($m);
        $rows = array_values(array_filter(self::rows($sbu, $from, $to),
            static fn($r) => $r['stage'] !== 'CANCELLED' && ($r['boost'] || $r['boost_spent'])));
        $live = array_values(array_filter(self::rows($sbu, $from, $to), static fn($r) => $r['stage'] !== 'CANCELLED'));
        $planned = array_sum(array_map(static fn($r) => $r['boost'] ?? 0, $live));
        $spent = array_sum(array_map(static fn($r) => $r['stage'] === 'PUBLISHED' ? ($r['boost_spent'] ?? 0) : 0, $live));
        $committed = array_sum(array_map(static fn($r) => $r['stage'] !== 'PUBLISHED' ? ($r['boost'] ?? 0) : 0, $live));
        $reach = array_sum(array_map(static fn($r) => $r['stage'] === 'PUBLISHED' ? ($r['reach'] ?? 0) : 0, $live));
        $budget = self::budget($sbu, $from);
        $cap = $budget ?: $planned;
        foreach ($rows as &$r) $r['cpm'] = $r['reach'] > 0 && $r['boost_spent'] > 0 ? $r['boost_spent'] / $r['reach'] * 1000 : null;
        unset($r);
        return [
            'month' => $month, 'label' => date('F Y', strtotime($from)),
            'kpi' => ['budget' => $budget, 'planned' => $planned ?: null, 'spent' => $spent ?: null,
                      'reach' => $reach ?: null, 'cpm' => $reach > 0 && $spent > 0 ? $spent / $reach * 1000 : null,
                      'committed' => $committed ?: null, 'cap' => $cap ?: null,
                      'available' => $cap > 0 ? max(0, $cap - $spent - $committed) : null,
                      'utilised' => $cap > 0 ? $spent / $cap : null],
            'rows' => $rows,
        ];
    }
}