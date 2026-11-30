<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of DesignService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Design\DesignService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetDesignService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to DesignService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Design approval.
 *
 * "We should be able to accept or reject, add feedback to any designs.
 * The in-house designer team should upload and classify what they are
 * designing for. This should go through an approval chain. Analysts can
 * also request designs on the module, give description and reason."
 *
 * Every decision is appended to design_reviews and never overwritten, so
 * "who approved this artwork, and what did the first reviewer object
 * to?" stays answerable after the fact. The request row carries only the
 * current state; the reviews carry how it got there.
 *
 * THE CHAIN (database/026_design_approval.sql)
 *
 *   requested -> assigned -> in design -> SUBMITTED   the designer hands it in
 *   SUBMITTED  -> CHANGES_REQUESTED                   the team sends it back, with why
 *              -> HOD_REVIEW                          the team is satisfied: "send to HOD"
 *              -> APPROVED / REJECTED                 (an HOD reviewing it themselves)
 *   HOD_REVIEW -> APPROVED                            the HOD's button
 *              -> CHANGES_REQUESTED / REJECTED        the HOD sends it back, with why
 *   any open stage -> BLOCKED ("on hold", with the reason) -> back where it was
 *
 * Who may do what: commenting, sending back, sending to the HOD and
 * holding need Edit on Design Approvals; approving and rejecting need
 * Approve -- that is what "the HOD" means here -- and while a design
 * sits with the HOD only the HOD moves it.
 *
 * Every one of those steps is one row in design_reviews (who, when,
 * what they wrote), which is what the history and "where the time
 * went" are built from.
 */
final class CementSheetDesignService
{
    /* Every status the table can hold. Imported trackers use the
       longer set, and a filter or edit that refused them made those
       rows impossible to find or correct. */
    public const STATUSES = [
        'NOT_STARTED', 'BRIEF_PENDING', 'REQUESTED', 'IN_DESIGN', 'SUBMITTED',
        'CHANGES_REQUESTED', 'REVISION_REQUIRED', 'HOD_REVIEW', 'APPROVED', 'REJECTED',
        'CANCELLED', 'BLOCKED',
    ];

    /** Finished one way or another: nothing more is expected of anyone. */
    public const CLOSED = ['APPROVED', 'REJECTED', 'CANCELLED'];

    /** What a person can ask for on a design. */
    public const DECISIONS = ['APPROVED', 'REJECTED', 'CHANGES_REQUESTED', 'COMMENT',
                              'SEND_TO_HOD', 'HOLD', 'RESUME'];

    private static ?bool $flow = null;

    /**
     * Has 026 been run? Until it has, the table cannot hold "with the
     * HOD" or "on hold", so those steps say so plainly instead of
     * failing inside the database, and everything older keeps working.
     */
    public static function flowInstalled(): bool
    {
        if (self::$flow !== null) {
            return self::$flow;
        }

        try {
            $col = Database::pdo()->query("SHOW COLUMNS FROM design_requests LIKE 'held_from'")->fetch();
            self::$flow = (bool)$col;
        } catch (Throwable $e) {
            self::$flow = false;
        }

        return self::$flow;
    }

    private static function needFlow(): void
    {
        if (!self::flowInstalled()) {
            throw new RuntimeException(
                'Run database/026_design_approval.sql first (phpMyAdmin -> Import). '
                . 'It adds the "with HOD" and "on hold" stages.'
            );
        }
    }

    public const PRIORITIES = ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'];

    /** What a design is being made for — drives classification. */
    /**
     * The design heads that used to live here as a constant.
     *
     * Kept only as the seed list for migration 006 and as a fallback
     * for a database that has not run it yet. The live list is
     * design_heads, a master table a person can add to under Admin --
     * because "we cannot add a design head" was a real limitation and
     * the answer to it should not be "edit a PHP file and redeploy".
     *
     * Nothing should read this to decide what is valid. Use heads()
     * or codes().
     */
    public const DESIGN_FOR = [
        'POSM', 'BILLBOARD', 'SHOP_SIGN', 'DIGITAL_POST', 'VIDEO',
        'PRINT_AD', 'GIFT', 'MERCHANDISE', 'PACKAGING', 'OTHER',
    ];

    /**
     * The heads this unit can raise a request against: id, code, name.
     *
     * Falls back to the seeded list if design_heads is not there yet,
     * so a server part-way through the migrations still shows a
     * working form rather than an empty required dropdown.
     */
    public static function heads(): array
    {
        try {
            $rows = CementSheetMasterService::designHeads();
        } catch (Throwable $e) {
            $rows = [];
        }

        if ($rows) {
            return $rows;
        }

        return array_map(
            static fn(string $code): array => [
                'id'   => null,
                'code' => $code,
                'name' => ucfirst(strtolower(str_replace('_', ' ', $code))),
            ],
            self::DESIGN_FOR
        );
    }

    /** Just the codes, for validation. */
    public static function codes(): array
    {
        return array_column(self::heads(), 'code');
    }

    /* ============================================================
       REQUEST
    ============================================================ */

    public static function request(array $d): int
    {
        Validator::required($d, ['title', 'design_for']);

        $designFor = Validator::inSet($d['design_for'], self::codes(), 'Design for');

        /* Cement Sheet or Dura Roof: required in a unit with lines. */
        $lineId = CementSheetProductLine::forWrite($d['line_id'] ?? null, 'design request');

        if (trim((string)($d['purpose'] ?? '')) === '') {
            throw new InvalidArgumentException(
                'A reason is required. A design request with no stated purpose cannot be prioritised.'
            );
        }

        return Database::tx(function (PDO $pdo) use ($d, $designFor, $lineId): int {
            $code = next_sequence($pdo, 'design_requests', 'request_code', 'DSN-' . date('Y'));

            /* The form always sent a priority; it was never written, so
               every request landed on the column default of MEDIUM and
               stayed there. */
            $priority = ($d['priority'] ?? '') !== ''
                ? Validator::inSet(strtoupper((string)$d['priority']), self::PRIORITIES, 'Priority')
                : 'MEDIUM';

            $assignedTo   = self::designerId($d['assigned_to'] ?? null);
            $designerName = ($d['designer_name'] ?? '') !== '' ? clean_text((string)$d['designer_name']) : null;

            $assigned = $assignedTo || $designerName;

            $pdo->prepare(
                'INSERT INTO design_requests
                 (request_code, title, design_for, purpose, brief, activity_id, asset_id,
                  division_id, requested_by, assigned_to, designer_name, needed_by, priority, status,
                  assigned_by, assigned_at, fee_amount, line_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $code,
                clean_text((string)$d['title']),
                $designFor,
                clean_text((string)$d['purpose']),
                ($d['brief'] ?? '') !== '' ? clean_text((string)$d['brief']) : null,
                Validator::optionalId($d['activity_id'] ?? null),
                Validator::optionalId($d['asset_id']    ?? null),
                Validator::optionalId($d['division_id'] ?? null),
                $_SESSION['user_id'] ?? null,
                $assignedTo,
                $designerName,
                Validator::optionalDate($d['needed_by'] ?? null, 'Needed by'),
                $priority,
                $assigned ? 'IN_DESIGN' : 'REQUESTED',
                $assigned ? ($_SESSION['user_id'] ?? null) : null,
                $assigned ? date('Y-m-d H:i:s') : null,
                self::fee($d['fee_amount'] ?? null),
                $lineId,
            ]);

            $id = (int)$pdo->lastInsertId();

            if ($assigned) {
                $made = self::find($id);
                self::event($id, 'ASSIGNED', self::assignedText($made ?: []), 1, 1);
            }

            Audit::log('DESIGN_REQUEST', 'design_request', $id, ['code' => $code]);

            return $id;
        });
    }

    private static function assignedText(array $d): string
    {
        $who = $d['assigned_to_name'] ?? $d['designer_name'] ?? null;

        return $who
            ? 'Assigned to ' . $who . (($d['fee_amount'] ?? null) !== null
                ? ' · fee Tk ' . number_format((float)$d['fee_amount']) : '')
            : 'Designer removed';
    }

    /**
     * Record a hand-in on the designer's behalf.
     *
     * A designer with a login submits from their own page. An agency or
     * freelancer has none: the work arrives by WhatsApp or email and
     * somebody here marks it submitted. Each hand-in after "changes
     * requested" is a new version.
     */
    public static function submit(int $id, array $d = []): void
    {
        $request = self::find($id);

        if (!$request) {
            throw new RuntimeException('Design request not found.');
        }

        if (in_array($request['status'], self::CLOSED, true)) {
            throw new RuntimeException('That request is closed.');
        }

        if (in_array($request['status'], ['SUBMITTED', 'HOD_REVIEW'], true)) {
            throw new RuntimeException('This design is already submitted and waiting for a decision.');
        }

        if ($request['status'] === 'BLOCKED') {
            throw new RuntimeException('This design is on hold. Resume it first.');
        }

        $again = in_array($request['status'], ['CHANGES_REQUESTED', 'REVISION_REQUIRED'], true);

        Database::tx(function (PDO $pdo) use ($id, $request, $again, $d): void {
            $pdo->prepare(
                "UPDATE design_requests
                 SET status = 'SUBMITTED',
                     submitted_at = NOW(),
                     started_at = COALESCE(started_at, NOW()),
                     current_stage = 1,
                     version_no = version_no + ?
                 WHERE id = ? AND sbu_id = ?"
            )->execute([$again ? 1 : 0, $id, Sbu::id()]);

            $note = trim((string)($d['note'] ?? ''));
            self::event($id, 'SUBMITTED',
                $note !== '' ? $note : 'Recorded on the designer\'s behalf.',
                1, (int)$request['version_no'] + ($again ? 1 : 0));
        });

        Audit::log('DESIGN_SUBMIT', 'design_request', $id);
    }

    /* ============================================================
       DECISION
    ============================================================ */

    /**
     * Move a design along the chain, or say something about it.
     *
     *   COMMENT             a remark; changes nothing else
     *   CHANGES_REQUESTED   back to the designer, with what to change
     *   SEND_TO_HOD         the review is done; over to the HOD
     *   APPROVED / REJECTED the HOD's decision
     *   HOLD / RESUME       park it, with the reason; pick it up again
     *
     * Each step is only possible from the stage it belongs to -- a
     * design nobody has submitted cannot be approved, and one already
     * with the HOD is not sent back by anyone else. A rejection, a
     * change request and a hold must say why: the designer cannot act
     * on "no", and a chain that does not say why is just a delay.
     */
    public static function decide(int $id, string $decision, string $feedback = ''): void
    {
        $request = self::find($id);

        if (!$request) {
            throw new RuntimeException('Design request not found.');
        }

        $decision = Validator::inSet($decision, self::DECISIONS, 'Decision');
        $feedback = trim($feedback);
        $status   = (string)$request['status'];
        $isHod    = Access::can('designs', Access::APPROVE);
        $stage    = (int)$request['current_stage'];
        $version  = (int)$request['version_no'];

        $waiting  = in_array($status, ['SUBMITTED', 'HOD_REVIEW'], true);
        $why      = static function (string $what) use ($feedback): void {
            if ($feedback === '') {
                throw new InvalidArgumentException($what);
            }
        };
        $notWaiting = static fn(): RuntimeException => new RuntimeException(match (true) {
            in_array($status, self::CLOSED, true) => 'That request is closed.',
            $status === 'BLOCKED'                 => 'This design is on hold. Resume it first.',
            default => 'Nothing has been submitted for this design yet. The designer submits it, '
                     . 'or use "Mark submitted" if the work arrived another way.',
        });

        /* [new status, event kind, new stage, extra SET, extra params] */
        switch ($decision) {
            case 'COMMENT':
                $why('Write the comment first.');
                $move = [$status, 'COMMENT', $stage, '', []];
                break;

            case 'CHANGES_REQUESTED':
                if (!$waiting) {
                    throw $notWaiting();
                }
                if ($status === 'HOD_REVIEW' && !$isHod) {
                    throw new RuntimeException('This design is with the HOD now; only the HOD can send it back.');
                }
                $why('Say what should change, so the designer can act on it.');
                $move = ['CHANGES_REQUESTED', 'CHANGES_REQUESTED', 1, '', []];
                break;

            case 'SEND_TO_HOD':
                self::needFlow();
                if ($status !== 'SUBMITTED') {
                    throw $status === 'HOD_REVIEW'
                        ? new RuntimeException('This design is already with the HOD.')
                        : $notWaiting();
                }
                /* A design sent to an HOD who does not exist would wait for ever. */
                if (!self::approvers()) {
                    throw new RuntimeException(
                        'Nobody in this unit can approve designs yet. On Roles & access, give the HOD '
                        . '"Approve" on Design Approvals (a super admin has it already), then send it.'
                    );
                }
                $move = ['HOD_REVIEW', 'SENT_TO_HOD', 2, '', []];
                break;

            case 'APPROVED':
                if (!$waiting) {
                    throw $notWaiting();
                }
                $move = ['APPROVED', 'APPROVED', max($stage, 2), ', approved_date = CURDATE()', []];
                break;

            case 'REJECTED':
                if (!$waiting) {
                    throw $notWaiting();
                }
                $why('Say why it is rejected.');
                $move = ['REJECTED', 'REJECTED', $stage, '', []];
                break;

            case 'HOLD':
                self::needFlow();
                if (in_array($status, self::CLOSED, true)) {
                    throw new RuntimeException('That request is closed.');
                }
                if ($status === 'BLOCKED') {
                    throw new RuntimeException('This design is already on hold.');
                }
                if ($status === 'HOD_REVIEW' && !$isHod) {
                    throw new RuntimeException('This design is with the HOD now; only the HOD can put it on hold.');
                }
                $why('Say why it is being put on hold.');
                $move = ['BLOCKED', 'ON_HOLD', $stage, ', held_from = ?, blocker = ?',
                         [$status, mb_substr(clean_text($feedback), 0, 255)]];
                break;

            default: /* RESUME */
                self::needFlow();
                if ($status !== 'BLOCKED') {
                    throw new RuntimeException('This design is not on hold.');
                }
                $back = (string)($request['held_from'] ?? '');
                if (!in_array($back, self::STATUSES, true) || $back === 'BLOCKED' || in_array($back, self::CLOSED, true)) {
                    /* Held before this existed (an imported "blocked" row):
                       back to the designer, or to the queue if there is none. */
                    $back = ($request['assigned_to'] || $request['designer_name']) ? 'IN_DESIGN' : 'REQUESTED';
                }
                $move = [$back, 'RESUMED', $stage, ', held_from = NULL, blocker = NULL', []];
        }

        [$to, $kind, $toStage, $extraSql, $extra] = $move;

        Database::tx(function (PDO $pdo) use ($id, $to, $kind, $toStage, $extraSql, $extra, $feedback, $stage, $version): void {
            self::event($id, $kind, $feedback, $kind === 'SENT_TO_HOD' ? 1 : $stage, $version);

            $pdo->prepare(
                "UPDATE design_requests SET status = ?, current_stage = ? $extraSql
                  WHERE id = ? AND sbu_id = ?"
            )->execute(array_merge([$to, $toStage], $extra, [$id, Sbu::id()]));
        });

        Audit::log('DESIGN_DECISION', 'design_request', $id, ['decision' => $decision, 'from' => $status, 'to' => $to]);
    }

    /**
     * One line on the trail: who did what, when, and what they wrote.
     *
     * The newer kinds (ASSIGNED, STARTED, SUBMITTED) need 026. Before
     * it, a start and a hand-in are written the way they always were --
     * as a comment the timeline recognises -- and an assignment is read
     * off the request itself.
     */
    public static function event(int $id, string $kind, string $text = '', int $stage = 1, int $version = 1): void
    {
        if (!self::flowInstalled()) {
            if ($kind === 'STARTED') {
                [$kind, $text] = ['COMMENT', 'Started work.'];
            } elseif ($kind === 'SUBMITTED') {
                [$kind, $text] = ['COMMENT', 'Submitted for review' . (trim($text) !== '' ? ': ' . $text : '.')];
            } elseif (!in_array($kind, ['APPROVED', 'REJECTED', 'CHANGES_REQUESTED', 'COMMENT'], true)) {
                return;
            }
        }

        self::addReview($id, $kind, $text, $stage, $version);
    }

    private static function addReview(
        int $id,
        string $decision,
        string $feedback,
        int $stage = 1,
        int $version = 1
    ): void {
        Database::pdo()->prepare(
            'INSERT INTO design_reviews
             (design_request_id, stage, version_no, decision, feedback, reviewer_id)
             VALUES (?,?,?,?,?,?)'
        )->execute([
            $id, $stage, $version, $decision,
            trim($feedback) !== '' ? clean_text($feedback) : null,
            $_SESSION['user_id'] ?? null,
        ]);
    }

    /**
     * Put a designer on a request.
     *
     * Either a user of this unit (they then see it under "Assigned to
     * me") or a typed name, for the agency or freelance designers who
     * have no login. Passing neither unassigns it.
     */
    public static function assign(int $id, ?int $designerId, ?string $designerName = null, mixed $fee = false): void
    {
        $current = self::find($id);

        if (!$current) {
            throw new RuntimeException('Design request not found.');
        }

        $designerId   = self::designerId($designerId);
        $designerName = $designerName !== null && trim($designerName) !== ''
            ? clean_text($designerName) : null;

        /* A new designer starts a new assignment: who put them on it and
           when is what the designer's own timeline starts from. */
        $changed = (int)($current['assigned_to'] ?? 0) !== (int)$designerId
            || (string)($current['designer_name'] ?? '') !== (string)$designerName;

        if ($changed) {
            Database::pdo()->prepare(
                'UPDATE design_requests SET assigned_by = ?, assigned_at = ?, started_at = NULL
                  WHERE id = ? AND sbu_id = ?'
            )->execute([
                ($designerId || $designerName) ? ($_SESSION['user_id'] ?? null) : null,
                ($designerId || $designerName) ? date('Y-m-d H:i:s') : null,
                $id, Sbu::id(),
            ]);
        }

        if ($fee !== false) {
            Database::pdo()->prepare('UPDATE design_requests SET fee_amount = ? WHERE id = ? AND sbu_id = ?')
                ->execute([self::fee($fee), $id, Sbu::id()]);
        }

        Database::pdo()->prepare(
            "UPDATE design_requests
             SET assigned_to = ?, designer_name = ?,
                 status = CASE
                   WHEN (? IS NOT NULL OR ? IS NOT NULL) AND status IN ('REQUESTED','NOT_STARTED')
                     THEN 'IN_DESIGN'
                   WHEN ? IS NULL AND ? IS NULL AND status = 'IN_DESIGN'
                     THEN 'REQUESTED'
                   ELSE status END
             WHERE id = ? AND sbu_id = ?"
        )->execute([
            $designerId, $designerName,
            $designerId, $designerName,
            $designerId, $designerName,
            $id, Sbu::id(),
        ]);

        if ($changed) {
            $now = self::find($id) ?: [];
            self::event($id, 'ASSIGNED', self::assignedText($now),
                        (int)($current['current_stage'] ?? 1), (int)($current['version_no'] ?? 1));
        }

        Audit::log('DESIGN_ASSIGN', 'design_request', $id, [
            'to' => $designerId, 'name' => $designerName,
        ]);
    }

    /** A designer id must be an active, approved user of this unit. */
    private static function designerId(mixed $value): ?int
    {
        $id = Validator::optionalId($value);

        if ($id === null) {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT id FROM users
             WHERE id = ? AND sbu_id = ? AND status = 'ACTIVE' AND approval_status = 'APPROVED'"
        );
        $stmt->execute([$id, Sbu::id()]);

        if (!$stmt->fetchColumn()) {
            throw new InvalidArgumentException('That designer is not an active user of this unit.');
        }

        return $id;
    }

    /** An agreed fee: blank is "not agreed yet", never zero. */
    public static function fee(mixed $v): ?float
    {
        if ($v === null || trim((string)$v) === '') {
            return null;
        }
        $n = (float)str_replace([',', 'Tk', 'BDT', '৳', ' '], '', (string)$v);
        if ($n < 0) {
            throw new InvalidArgumentException('A fee cannot be negative.');
        }
        return round($n, 2);
    }

    /** People who can be picked as the designer: registered designers first. */
    public static function designers(): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT u.id, u.full_name, u.staff_id, r.role_name, r.role_code
             FROM users u
             LEFT JOIN roles r ON r.id = u.role_id
             WHERE u.sbu_id = ? AND u.status = 'ACTIVE' AND u.approval_status = 'APPROVED'
             ORDER BY r.role_code = 'DESIGNER' DESC, u.full_name"
        );
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }

    /* ============================================================
       EDIT AND DELETE
    ============================================================ */

    /**
     * Change a request after it was raised. Partial: only keys sent.
     *
     * The approval history is not touched -- a correction to the brief
     * does not rewrite what reviewers already said about it.
     */
    public static function update(int $id, array $d): void
    {
        $request = self::find($id);

        if (!$request) {
            throw new RuntimeException('Design request not found.');
        }

        $columns = [];
        $params  = [];

        $set = static function (string $column, mixed $value) use (&$columns, &$params): void {
            $columns[] = "$column = ?";
            $params[]  = $value;
        };

        /* Moving the request to the other product line. */
        if (array_key_exists('line_id', $d) && CementSheetProductLine::enabled()) {
            $set('line_id', CementSheetProductLine::forWrite($d['line_id'], 'design request'));
        }

        if (array_key_exists('title', $d)) {
            if (trim((string)$d['title']) === '') {
                throw new InvalidArgumentException('A design request needs a title.');
            }
            $set('title', clean_text((string)$d['title']));
        }

        if (array_key_exists('design_for', $d)) {
            $set('design_for', Validator::inSet($d['design_for'], self::codes(), 'Design for'));
        }

        if (array_key_exists('purpose', $d)) {
            if (trim((string)$d['purpose']) === '') {
                throw new InvalidArgumentException('A reason is required.');
            }
            $set('purpose', clean_text((string)$d['purpose']));
        }

        if (array_key_exists('fee_amount', $d)) {
            $set('fee_amount', self::fee($d['fee_amount']));
        }

        /* A link is a web link or nothing: a javascript: value would run
           in the browser of whoever opens the design. */
        foreach (['file_link', 'proof_link'] as $link) {
            if (array_key_exists($link, $d) && trim((string)$d[$link]) !== ''
                && !preg_match('~^https?://~i', trim((string)$d[$link]))) {
                throw new InvalidArgumentException('Links must start with https:// (or http://).');
            }
        }

        foreach (['brief', 'file_link', 'proof_link', 'blocker'] as $text) {
            if (array_key_exists($text, $d)) {
                $set($text, trim((string)$d[$text]) !== '' ? clean_text((string)$d[$text]) : null);
            }
        }

        if (array_key_exists('division_id', $d)) {
            $set('division_id', Validator::optionalId($d['division_id']));
        }

        if (array_key_exists('needed_by', $d)) {
            $set('needed_by', Validator::optionalDate($d['needed_by'], 'Needed by'));
        }

        if (array_key_exists('priority', $d)) {
            $set('priority', Validator::inSet(strtoupper((string)$d['priority']), self::PRIORITIES, 'Priority'));
        }

        if (array_key_exists('status', $d) && $d['status'] !== '') {
            $status = Validator::inSet($d['status'], self::STATUSES, 'Status');

            /* Approval goes through a recorded decision, never a field
               edit, so "who approved this" always has an answer. */
            if ($status !== $request['status']) {
                if ($status === 'APPROVED') {
                    throw new InvalidArgumentException('Approve a design with the Approve button, not by editing it.');
                }
                if ($status === 'HOD_REVIEW') {
                    throw new InvalidArgumentException('Send a design to the HOD with the "Send to HOD" button, not by editing it.');
                }
                if ($status === 'BLOCKED' || $request['status'] === 'BLOCKED') {
                    throw new InvalidArgumentException('Use "Put on hold" and "Resume" on the design, so the reason and the dates are kept.');
                }
                $statusNote = 'Status changed from ' . strtolower(str_replace('_', ' ', (string)$request['status']))
                            . ' to ' . strtolower(str_replace('_', ' ', $status)) . ' by editing the request.';
            }

            $set('status', $status);
        }

        $statusNote = $statusNote ?? null;

        Database::tx(function (PDO $pdo) use ($columns, $params, $id, $d, $statusNote, $request): void {
            if ($columns) {
                $params[] = $id;
                $params[] = Sbu::id();
                $pdo->prepare('UPDATE design_requests SET ' . implode(', ', $columns)
                              . ' WHERE id = ? AND sbu_id = ?')->execute($params);
            }

            /* A status moved by hand is still part of the story. */
            if ($statusNote !== null) {
                self::event($id, 'COMMENT', $statusNote, (int)$request['current_stage'], (int)$request['version_no']);
            }

            if (array_key_exists('assigned_to', $d) || array_key_exists('designer_name', $d)) {
                $current = self::find($id);
                self::assign(
                    $id,
                    array_key_exists('assigned_to', $d)
                        ? Validator::optionalId($d['assigned_to'])
                        : ($current['assigned_to'] ? (int)$current['assigned_to'] : null),
                    array_key_exists('designer_name', $d)
                        ? (string)$d['designer_name']
                        : $current['designer_name']
                );
            }
        });

        Audit::log('DESIGN_UPDATE', 'design_request', $id, ['fields' => array_keys($d)]);
    }

    /**
     * Remove a request and its review trail.
     *
     * Hard delete: a request raised by mistake has nothing worth
     * keeping, and the audit log records that it existed and who
     * removed it.
     */
    public static function delete(int $id): void
    {
        $request = self::find($id);

        if (!$request) {
            throw new RuntimeException('Design request not found.');
        }

        Database::tx(function (PDO $pdo) use ($id): void {
            $pdo->prepare('DELETE FROM design_reviews WHERE design_request_id = ? AND sbu_id = ?')
                ->execute([$id, Sbu::id()]);
            $pdo->prepare('DELETE FROM design_payments WHERE design_request_id = ? AND sbu_id = ?')
                ->execute([$id, Sbu::id()]);
            $pdo->prepare("DELETE FROM attachments WHERE entity_type = 'DESIGN' AND entity_id = ? AND sbu_id = ?")
                ->execute([$id, Sbu::id()]);
            $pdo->prepare('DELETE FROM design_requests WHERE id = ? AND sbu_id = ?')
                ->execute([$id, Sbu::id()]);
        });

        Audit::log('DESIGN_DELETE', 'design_request', $id, [
            'code' => $request['request_code'], 'title' => $request['title'],
        ]);
    }

    /* ============================================================
       READS
    ============================================================ */

    public static function find(int $id): ?array
    {
        $stmt = Database::pdo()->prepare(
            self::selectSql() . ' WHERE r.id = ? AND ' . Sbu::sql('r') . ' LIMIT 1'
        );
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    public static function search(array $f = []): array
    {
        $where  = ['1=1'];
        $params = [];

        $where[] = Sbu::where('r', $params);
        $where[] = CementSheetProductLine::sql('r');

        $scope = Auth::divisionScope();

        if ($scope !== null) {
            $where[]  = '(r.division_id = ? OR r.division_id IS NULL)';
            $params[] = $scope;
        } elseif (!empty($f['division_id'])) {
            $where[]  = 'r.division_id = ?';
            $params[] = (int)$f['division_id'];
        }

        if (!empty($f['status'])) {
            $where[]  = 'r.status = ?';
            $params[] = Validator::inSet($f['status'], self::STATUSES, 'Status');
        }

        if (!empty($f['design_for'])) {
            $where[]  = 'r.design_for = ?';
            $params[] = Validator::inSet($f['design_for'], self::codes(), 'Design for');
        }

        if (!empty($f['priority'])) {
            $where[]  = 'r.priority = ?';
            $params[] = Validator::inSet(strtoupper((string)$f['priority']), self::PRIORITIES, 'Priority');
        }

        if (!empty($f['assigned_me'])) {
            $where[]  = 'r.assigned_to = ?';
            $params[] = (int)($_SESSION['user_id'] ?? 0);
        }

        if (!empty($f['assigned_to'])) {
            $where[]  = 'r.assigned_to = ?';
            $params[] = (int)$f['assigned_to'];
        }

        if (!empty($f['mine'])) {
            $where[]  = '(r.requested_by = ? OR r.assigned_to = ?)';
            $params[] = (int)($_SESSION['user_id'] ?? 0);
            $params[] = (int)($_SESSION['user_id'] ?? 0);
        }

        /* "Waiting for me": what this person is the next to act on. */
        if (!empty($f['needs_me'])) {
            $mine = self::myQueue();
            $where[] = $mine
                ? "r.status IN ('" . implode("','", $mine) . "')"
                : '1=0';
        }

        /* What is waiting on a decision first: with the HOD, then with the
           team, then back with the designer; finished work last. */
        $stmt = Database::pdo()->prepare(
            self::selectSql()
            . ' WHERE ' . implode(' AND ', $where)
            . " ORDER BY FIELD(r.status,'HOD_REVIEW','SUBMITTED','CHANGES_REQUESTED','REVISION_REQUIRED','IN_DESIGN',
                              'REQUESTED','NOT_STARTED','BRIEF_PENDING','BLOCKED','APPROVED','REJECTED','CANCELLED'),
                        r.needed_by IS NULL, r.needed_by, r.id DESC
               LIMIT 300"
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public static function reviews(int $id): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT v.*, u.full_name AS reviewer_name
             FROM design_reviews v
             LEFT JOIN users u ON u.id = v.reviewer_id
             WHERE v.design_request_id = ? AND ' . Sbu::sql('v') . '
             ORDER BY v.created_at, v.id'
        );
        $stmt->execute([$id]);

        return $stmt->fetchAll();
    }

    public static function summary(): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT status, COUNT(*) AS n,
                    SUM(needed_by IS NOT NULL AND needed_by < CURDATE()
                        AND status NOT IN ('APPROVED','REJECTED','CANCELLED')) AS overdue
             FROM design_requests
             WHERE sbu_id = ? AND " . CementSheetProductLine::sql() . "
             GROUP BY status"
        );
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }

    /* ============================================================
       WHO IS IT WAITING FOR
    ============================================================ */

    /** The stages the signed-in person is the next to act on. */
    public static function myQueue(): array
    {
        $out = [];
        if (Access::can('designs', Access::EDIT)) {
            $out[] = 'SUBMITTED';          /* a hand-in to review */
        }
        if (Access::can('designs', Access::APPROVE)) {
            $out[] = 'HOD_REVIEW';         /* reviewed, waiting for approval */
        }
        return $out;
    }

    /** The people who can approve a design in this unit -- "the HOD". */
    public static function approvers(): array
    {
        static $names = null;
        if ($names !== null) {
            return $names;
        }

        try {
            $names = array_values(array_unique(array_map(
                static fn(array $u): string => (string)$u['full_name'],
                Access::peopleWith(Sbu::id(), 'designs', Access::APPROVE)
            )));
        } catch (Throwable $e) {
            $names = [];
        }

        return $names;
    }

    /**
     * What is waiting, for the dashboard and the menu badge.
     *
     *   review   handed in by a designer, waiting for the team's review
     *   hod      reviewed, waiting for the HOD's approval
     *   changes  sent back, with the designer
     *   needs_me how many of those the signed-in person must act on
     *   latest   the newest few of what they must act on, to name them
     */
    public static function inbox(): array
    {
        $params = [Sbu::id()];
        $scope  = '';
        if (($div = Auth::divisionScope()) !== null) {
            $scope    = ' AND (r.division_id = ? OR r.division_id IS NULL)';
            $params[] = $div;
        }

        $st = Database::pdo()->prepare(
            "SELECT r.status, COUNT(*) AS n FROM design_requests r
              WHERE r.sbu_id = ? AND " . CementSheetProductLine::sql('r') . " AND r.status IN ('SUBMITTED','HOD_REVIEW','CHANGES_REQUESTED','REVISION_REQUIRED') $scope
              GROUP BY r.status"
        );
        $st->execute($params);
        $by = array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));

        $mine  = self::myQueue();
        $needs = 0;
        foreach ($mine as $status) {
            $needs += $by[$status] ?? 0;
        }

        $latest = [];
        if ($mine && $needs) {
            $in = "'" . implode("','", $mine) . "'";
            $st = Database::pdo()->prepare(
                "SELECT r.id, r.request_code, r.title, r.status, r.submitted_at, r.version_no, r.needed_by,
                        COALESCE(u.full_name, r.designer_name) AS designer
                   FROM design_requests r LEFT JOIN users u ON u.id = r.assigned_to
                  WHERE r.sbu_id = ? AND " . CementSheetProductLine::sql('r') . " AND r.status IN ($in) $scope
                  ORDER BY r.submitted_at DESC, r.id DESC LIMIT 5"
            );
            $st->execute($params);
            $latest = $st->fetchAll();
        }

        return [
            'review'      => $by['SUBMITTED'] ?? 0,
            'hod'         => $by['HOD_REVIEW'] ?? 0,
            'changes'     => ($by['CHANGES_REQUESTED'] ?? 0) + ($by['REVISION_REQUIRED'] ?? 0),
            'needs_me'    => $needs,
            'can_review'  => in_array('SUBMITTED', $mine, true),
            'can_approve' => in_array('HOD_REVIEW', $mine, true),
            'latest'      => $latest,
        ];
    }

    /* ============================================================
       WHERE IT HAS BEEN, AND FOR HOW LONG
    ============================================================ */

    /** Which part of the chain a status belongs to: [key, what it is called, who holds it]. */
    private static function stageOf(string $status, array $d): array
    {
        $designer = $d['assigned_to_name'] ?? $d['designer_name'] ?? null;
        $hod      = self::approvers();

        return match (true) {
            in_array($status, ['REQUESTED', 'NOT_STARTED', 'BRIEF_PENDING'], true)
                => ['queue', 'Waiting for a designer', 'Marketing team'],
            $status === 'IN_DESIGN'
                => ['design', 'In design', $designer ?: 'The designer'],
            in_array($status, ['CHANGES_REQUESTED', 'REVISION_REQUIRED'], true)
                => ['changes', 'Changes being made', $designer ?: 'The designer'],
            $status === 'SUBMITTED'
                => ['review', 'Waiting for review', 'Marketing team'],
            $status === 'HOD_REVIEW'
                => ['hod', 'With the HOD for approval', $hod ? implode(', ', array_slice($hod, 0, 3)) : 'The HOD'],
            $status === 'BLOCKED'
                => ['hold', 'On hold', null],
            $status === 'APPROVED'  => ['done', 'Approved', null],
            $status === 'REJECTED'  => ['done', 'Rejected', null],
            default                 => ['done', 'Cancelled', null],
        };
    }

    /**
     * The design's journey: every stage it has been in, who had it, from
     * when to when -- so "where did this sit for a week?" has an answer.
     *
     * Built from the review trail (one row per step). A design from
     * before the trail recorded every step -- an imported tracker row,
     * say -- is filled in from the dates on the request itself.
     *
     * @return array{steps:array, stages:array, now:array, totals:array}
     */
    public static function journey(array $d, ?array $reviews = null): array
    {
        $reviews ??= self::reviews((int)$d['id']);

        /* 1. Every moment the stage could have changed, in order. */
        $points = [['at' => (string)$d['created_at'], 'kind' => 'REQUESTED', 'text' => '']];
        $seen   = [];

        foreach ($reviews as $v) {
            $kind = (string)$v['decision'];
            $text = (string)($v['feedback'] ?? '');

            /* Before 026 a start and a hand-in were written as comments. */
            if ($kind === 'COMMENT') {
                if (str_starts_with($text, 'Started work')) {
                    $kind = 'STARTED';
                } elseif (str_starts_with($text, 'Submitted for review')) {
                    $kind = 'SUBMITTED';
                } else {
                    continue;
                }
            }

            $seen[$kind] = true;
            $points[] = ['at' => (string)$v['created_at'], 'kind' => $kind, 'text' => $text];
        }

        if (empty($seen['ASSIGNED']) && !empty($d['assigned_at'])) {
            $points[] = ['at' => (string)$d['assigned_at'], 'kind' => 'ASSIGNED', 'text' => 'Assigned'];
        }
        if (empty($seen['STARTED']) && !empty($d['started_at'])) {
            $points[] = ['at' => (string)$d['started_at'], 'kind' => 'STARTED', 'text' => ''];
        }
        if (empty($seen['SUBMITTED']) && !empty($d['submitted_at'])) {
            $points[] = ['at' => (string)$d['submitted_at'], 'kind' => 'SUBMITTED', 'text' => ''];
        }
        if (empty($seen['APPROVED']) && $d['status'] === 'APPROVED' && !empty($d['approved_date'])) {
            $points[] = ['at' => max((string)$d['approved_date'] . ' 00:00:00', (string)($d['submitted_at'] ?? '')),
                         'kind' => 'APPROVED', 'text' => ''];
        }

        usort($points, static fn($a, $b) => strcmp($a['at'], $b['at']));

        /* 2. Walk them: what stage was it in after each one? */
        $early  = ['REQUESTED', 'NOT_STARTED', 'BRIEF_PENDING', 'IN_DESIGN'];
        $status = 'REQUESTED';
        $held   = null;
        $moves  = [];

        foreach ($points as $pt) {
            $next = match ($pt['kind']) {
                'REQUESTED'         => 'REQUESTED',
                'ASSIGNED'          => in_array($status, $early, true)
                                        ? (str_starts_with($pt['text'], 'Designer removed') ? 'REQUESTED' : 'IN_DESIGN')
                                        : $status,
                'STARTED'           => in_array($status, $early, true) ? 'IN_DESIGN' : $status,
                'SUBMITTED'         => 'SUBMITTED',
                'CHANGES_REQUESTED' => 'CHANGES_REQUESTED',
                'SENT_TO_HOD'       => 'HOD_REVIEW',
                'APPROVED'          => 'APPROVED',
                'REJECTED'          => 'REJECTED',
                'ON_HOLD'           => 'BLOCKED',
                'RESUMED'           => $held ?? 'IN_DESIGN',
                default             => $status,
            };

            if ($pt['kind'] === 'ON_HOLD') {
                $held = $status;
            }
            if ($next !== $status || !$moves) {
                $moves[] = ['at' => $pt['at'], 'status' => $next, 'why' => $pt['kind'] === 'ON_HOLD' ? $pt['text'] : null];
                $status  = $next;
            }
        }

        /* The request itself has the last word on where it is now (it may
           have been cancelled, or its status corrected by hand). */
        if ($status !== (string)$d['status']) {
            $moves[] = ['at' => max((string)($d['updated_at'] ?? ''), end($moves)['at']),
                        'status' => (string)$d['status'],
                        'why' => $d['status'] === 'BLOCKED' ? ($d['blocker'] ?? null) : null];
        }

        /* 3. Stages, each with its length. Two moves in a row inside the
              same stage are one stretch of time. */
        $nowTs  = time();
        $stages = [];

        foreach ($moves as $i => $m) {
            [$key, $label, $who] = self::stageOf($m['status'], $d);
            $from = strtotime($m['at']) ?: $nowTs;
            $to   = isset($moves[$i + 1]) ? (strtotime($moves[$i + 1]['at']) ?: $nowTs) : null;
            $open = $to === null && $key !== 'done';

            $last = $stages ? count($stages) - 1 : -1;
            if ($last >= 0 && $stages[$last]['key'] === $key && $stages[$last]['label'] === $label) {
                $stages[$last]['to']      = $to !== null ? date('Y-m-d H:i:s', $to) : null;
                $stages[$last]['seconds'] = max(0, ($to ?? $nowTs) - strtotime($stages[$last]['from']));
                $stages[$last]['open']    = $open;
                continue;
            }

            $stages[] = [
                'key'     => $key,
                'label'   => $label,
                'who'     => $who,
                'why'     => $m['why'],
                'from'    => date('Y-m-d H:i:s', $from),
                'to'      => $to !== null ? date('Y-m-d H:i:s', $to) : null,
                'seconds' => $key === 'done' ? 0 : max(0, ($to ?? $nowTs) - $from),
                'open'    => $open,
            ];
        }

        /* A stage it only passed through within the same minute (assigned
           the moment it was requested, say) is not a place it waited. */
        $n = count($stages);
        $stages = array_values(array_filter($stages, static fn(array $st, int $i): bool =>
            $i === $n - 1 || $st['key'] === 'hold' || $st['seconds'] >= 60, ARRAY_FILTER_USE_BOTH));

        /* 4. Time by who had it, and the five steps for the tracker. */
        $totals = ['queue' => 0, 'design' => 0, 'changes' => 0, 'review' => 0, 'hod' => 0, 'hold' => 0];
        foreach ($stages as $st) {
            if (isset($totals[$st['key']])) {
                $totals[$st['key']] += $st['seconds'];
            }
        }
        $totals['all'] = array_sum($totals);

        $now  = end($stages) ?: ['key' => 'queue', 'label' => 'Requested', 'who' => null, 'from' => (string)$d['created_at'], 'seconds' => 0];
        $at   = $now['key'] === 'hold'
            ? self::stageOf((string)($d['held_from'] ?? '') ?: 'IN_DESIGN', $d)[0]
            : $now['key'];
        $pos  = match ($at) {
            'queue' => 0, 'design', 'changes' => 1, 'review' => 2, 'hod' => 3,
            default => $d['status'] === 'APPROVED' ? 5 : -1,
        };
        $visited = array_column($stages, 'key');

        $steps = [];
        foreach ([['queue', 'Requested'], ['design', 'In design'], ['review', 'Review'], ['hod', 'HOD approval'], ['done', 'Approved']] as $i => [$key, $label]) {
            $steps[] = [
                'key'   => $key,
                'label' => $label,
                'state' => $pos === 5 ? 'done'
                         : ($pos === -1 ? (in_array($key, $visited, true) && $key !== 'done' ? 'done' : 'todo')
                         : ($i < $pos ? 'done' : ($i === $pos ? 'now' : 'todo'))),
            ];
        }

        return [
            'steps'  => $steps,
            'stages' => $stages,
            'now'    => [
                'key' => $now['key'], 'label' => $now['label'], 'who' => $now['who'] ?? null,
                'since' => $now['from'], 'seconds' => $now['seconds'], 'why' => $now['why'] ?? null,
                'closed' => in_array((string)$d['status'], self::CLOSED, true),
            ],
            'totals' => $totals,
        ];
    }

    private static function selectSql(): string
    {
        return "SELECT r.*,
                       d.name AS division_name,
                       req.full_name AS requested_by_name,
                       asg.full_name AS assigned_to_name,
                       asb.full_name AS assigned_by_name,
                       a.activity_code,
                       (SELECT COALESCE(SUM(p.amount), 0) FROM design_payments p
                         WHERE p.design_request_id = r.id AND p.sbu_id = r.sbu_id) AS paid_amount,
                       (r.needed_by IS NOT NULL AND r.needed_by < CURDATE()
                        AND r.status NOT IN ('APPROVED','REJECTED','CANCELLED')) AS is_overdue,
                       (SELECT COUNT(*) FROM design_reviews v
                         WHERE v.design_request_id = r.id) AS review_count
                FROM design_requests r
                LEFT JOIN divisions d  ON d.id = r.division_id
                LEFT JOIN users req    ON req.id = r.requested_by
                LEFT JOIN users asg    ON asg.id = r.assigned_to
                LEFT JOIN users asb    ON asb.id = r.assigned_by
                LEFT JOIN activities a ON a.id = r.activity_id";
    }
}