<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of DesignerService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Design\DesignerService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetDesignerService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to DesignerService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Designers: their own dashboard, their work, and the money.
 *
 *   Designer registers under a business unit  ->  Head Office approves
 *   A design is assigned, with an agreed fee  ->  it appears here
 *   Designer starts, submits the Drive / proof link  ->  the team reviews,
 *     sends it back for changes or on to the HOD     ->  the HOD approves
 *   Payments are recorded against the design  ->  paid / outstanding
 *
 * A designer only ever sees designs assigned to them, in their own unit.
 * Everything a designer does is appended to the design's review trail,
 * so the HOD sees the same timeline the designer does.
 */
final class CementSheetDesignerService
{
    public const METHODS = ['CASH', 'BANK', 'BKASH', 'NAGAD', 'CHEQUE', 'OTHER'];

    /* ============================================================
       WHO IS ASKING
    ============================================================ */

    public static function isDesigner(): bool
    {
        return (Auth::user()['role_code'] ?? '') === 'DESIGNER';
    }

    private static function me(): int
    {
        return (int)(Auth::user()['id'] ?? 0);
    }

    /** A design assigned to the signed-in designer, or an exception. */
    private static function mine(int $id): array
    {
        $design = CementSheetDesignService::find($id);

        if (!$design || (int)$design['assigned_to'] !== self::me()) {
            throw new RuntimeException('That design is not assigned to you.');
        }

        return $design;
    }

    /* ============================================================
       THE DESIGNER'S DASHBOARD
    ============================================================ */

    public static function dashboard(?int $designerId = null): array
    {
        $designerId = $designerId ?? self::me();
        $pdo = Database::pdo();

        $stmt = $pdo->prepare(
            "SELECT r.*, h.name AS design_for_name,
                    req.full_name AS requested_by_name,
                    asb.full_name AS assigned_by_name,
                    d.name AS division_name,
                    (SELECT COALESCE(SUM(p.amount), 0) FROM design_payments p
                      WHERE p.design_request_id = r.id AND p.sbu_id = r.sbu_id AND p.designer_id = ?) AS paid_amount,
                    (SELECT v.feedback FROM design_reviews v
                      WHERE v.design_request_id = r.id AND v.feedback IS NOT NULL
                        AND v.decision IN ('CHANGES_REQUESTED','REJECTED','APPROVED')
                      ORDER BY v.created_at DESC, v.id DESC LIMIT 1) AS last_feedback,
                    (r.needed_by IS NOT NULL AND r.needed_by < CURDATE()
                     AND r.status NOT IN ('APPROVED','REJECTED','CANCELLED')) AS is_overdue,
                    DATEDIFF(r.needed_by, CURDATE()) AS days_left
               FROM design_requests r
               LEFT JOIN design_heads h ON h.sbu_id = r.sbu_id AND h.code = r.design_for
               LEFT JOIN users req ON req.id = r.requested_by
               LEFT JOIN users asb ON asb.id = r.assigned_by
               LEFT JOIN divisions d ON d.id = r.division_id
              WHERE r.sbu_id = ? AND r.assigned_to = ?
              ORDER BY FIELD(r.status,'CHANGES_REQUESTED','REVISION_REQUIRED','IN_DESIGN','REQUESTED','NOT_STARTED',
                             'BRIEF_PENDING','BLOCKED','SUBMITTED','HOD_REVIEW','APPROVED','REJECTED','CANCELLED'),
                       r.needed_by IS NULL, r.needed_by, r.id DESC"
        );
        $stmt->execute([$designerId, Sbu::id(), $designerId]);
        $designs = $stmt->fetchAll();

        $open = ['NOT_STARTED', 'BRIEF_PENDING', 'REQUESTED', 'IN_DESIGN', 'CHANGES_REQUESTED', 'REVISION_REQUIRED', 'BLOCKED'];
        $k = ['assigned' => count($designs), 'to_do' => 0, 'awaiting_review' => 0, 'changes' => 0,
              'approved' => 0, 'overdue' => 0, 'due_7' => 0,
              'fee_total' => 0.0, 'paid_total' => 0.0, 'outstanding' => 0.0, 'unpriced' => 0];

        foreach ($designs as &$r) {
            $fee  = $r['fee_amount'] !== null ? (float)$r['fee_amount'] : null;
            $paid = (float)$r['paid_amount'];
            $r['due_amount'] = $fee !== null ? round(max(0, $fee - $paid), 2) : null;

            if (in_array($r['status'], $open, true)) {
                $k['to_do']++;
            }
            /* Handed in and not yet decided: with the team, or with the HOD. */
            if (in_array($r['status'], ['SUBMITTED', 'HOD_REVIEW'], true)) {
                $k['awaiting_review']++;
            }
            if (in_array($r['status'], ['CHANGES_REQUESTED', 'REVISION_REQUIRED'], true)) {
                $k['changes']++;
            }
            if ($r['status'] === 'APPROVED') {
                $k['approved']++;
            }
            if ((int)$r['is_overdue']) {
                $k['overdue']++;
            } elseif ($r['days_left'] !== null && (int)$r['days_left'] >= 0 && (int)$r['days_left'] <= 7
                      && !in_array($r['status'], ['APPROVED', 'REJECTED', 'CANCELLED'], true)) {
                $k['due_7']++;
            }
            if ($r['status'] !== 'CANCELLED') {
                if ($fee !== null) {
                    $k['fee_total'] += $fee;
                } else {
                    $k['unpriced']++;
                }
            }
            $k['paid_total'] += $paid;
        }
        unset($r);

        $k['outstanding'] = round(array_sum(array_map(
            static fn($r) => $r['status'] === 'CANCELLED' ? 0 : (float)($r['due_amount'] ?? 0), $designs)), 2);

        return [
            'kpi'      => $k,
            'designs'  => $designs,
            'payments' => self::payments(null, $designerId),
            'monthly'  => self::monthly($designerId),
            'heads'    => CementSheetDesignService::heads(),
        ];
    }

    /** Paid per month, last twelve months that have any payment. */
    private static function monthly(int $designerId): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT DATE_FORMAT(paid_on, '%Y-%m') AS month, SUM(amount) AS paid, COUNT(*) AS payments
               FROM design_payments
              WHERE sbu_id = ? AND designer_id = ?
              GROUP BY month ORDER BY month DESC LIMIT 12"
        );
        $stmt->execute([Sbu::id(), $designerId]);

        return array_reverse($stmt->fetchAll());
    }

    /* ============================================================
       WHAT THE DESIGNER DOES
    ============================================================ */

    /** "I have started": the clock the HOD sees starts here. */
    public static function start(int $id): void
    {
        $d = self::mine($id);

        if (in_array($d['status'], ['APPROVED', 'CANCELLED', 'REJECTED'], true)) {
            throw new RuntimeException('That design is closed.');
        }

        Database::pdo()->prepare(
            "UPDATE design_requests
                SET started_at = COALESCE(started_at, NOW()),
                    status = CASE WHEN status IN ('REQUESTED','NOT_STARTED','BRIEF_PENDING') THEN 'IN_DESIGN' ELSE status END
              WHERE id = ? AND sbu_id = ?"
        )->execute([$id, Sbu::id()]);

        CementSheetDesignService::event($id, 'STARTED', '', (int)($d['current_stage'] ?? 1), (int)($d['version_no'] ?? 1));
        Audit::log('DESIGNER_START', 'design_request', $id);
    }

    /**
     * Hand the work in: the Drive link, a proof / preview link, and a
     * note. Each hand-in after "changes requested" is a new version.
     */
    public static function submit(int $id, array $body): void
    {
        $d = self::mine($id);

        if (in_array($d['status'], ['APPROVED', 'CANCELLED', 'REJECTED'], true)) {
            throw new RuntimeException('That design is closed.');
        }

        /* Once the team has passed it to the HOD, the version the HOD is
           looking at must not change underneath them. */
        if ($d['status'] === 'HOD_REVIEW') {
            throw new RuntimeException('This design is with the HOD for approval. If something must change, ask the team to send it back to you.');
        }

        if ($d['status'] === 'BLOCKED') {
            throw new RuntimeException('This design is on hold' . (!empty($d['blocker']) ? ' (' . $d['blocker'] . ')' : '') . '. It will come back to you when it is resumed.');
        }

        $file  = self::link($body['file_link'] ?? null, 'Drive / file link');
        $proof = self::link($body['proof_link'] ?? null, 'Proof link');
        $note  = trim((string)($body['note'] ?? ''));

        if (!$file && !$proof && !$d['file_link'] && !$d['proof_link']) {
            throw new InvalidArgumentException('Add the Drive link or a proof link, so the reviewer can see the work.');
        }

        $again = in_array($d['status'], ['CHANGES_REQUESTED', 'REVISION_REQUIRED'], true);

        Database::pdo()->prepare(
            "UPDATE design_requests
                SET status = 'SUBMITTED',
                    submitted_at = NOW(),
                    started_at = COALESCE(started_at, NOW()),
                    file_link = COALESCE(?, file_link),
                    proof_link = COALESCE(?, proof_link),
                    designer_note = ?,
                    current_stage = 1,
                    version_no = version_no + ?
              WHERE id = ? AND sbu_id = ?"
        )->execute([
            $file, $proof, $note !== '' ? clean_text($note) : null,
            $again ? 1 : 0,
            $id, Sbu::id(),
        ]);

        CementSheetDesignService::event($id, 'SUBMITTED', $note, 1, (int)$d['version_no'] + ($again ? 1 : 0));
        Audit::log('DESIGNER_SUBMIT', 'design_request', $id);
    }

    /** A note on the trail, without changing the status. */
    public static function comment(int $id, string $text): void
    {
        self::mine($id);
        if (trim($text) === '') {
            throw new InvalidArgumentException('Write something first.');
        }
        self::note($id, $text);
    }

    private static function note(int $id, string $text): void
    {
        $d = CementSheetDesignService::find($id);
        Database::pdo()->prepare(
            "INSERT INTO design_reviews (design_request_id, stage, version_no, decision, feedback, reviewer_id)
             VALUES (?,?,?,'COMMENT',?,?)"
        )->execute([$id, (int)($d['current_stage'] ?? 1), (int)($d['version_no'] ?? 1),
                    clean_text($text), self::me() ?: null]);
    }

    private static function link(mixed $v, string $label): ?string
    {
        $v = trim((string)($v ?? ''));
        if ($v === '') {
            return null;
        }
        if (!preg_match('~^https?://~i', $v)) {
            $v = 'https://' . $v;
        }
        if (!filter_var($v, FILTER_VALIDATE_URL) || strlen($v) > 500) {
            throw new InvalidArgumentException($label . ' is not a web link.');
        }
        return $v;
    }

    /* ============================================================
       ONE DESIGN, WITH ITS WHOLE STORY
    ============================================================ */

    public static function detail(int $id, bool $asDesigner = false): array
    {
        $design = $asDesigner ? self::mine($id) : CementSheetDesignService::find($id);

        if (!$design) {
            throw new RuntimeException('Design request not found.');
        }

        /* A designer sees what was paid to them, not what a designer
           before them on the same job was paid. */
        $mine = $asDesigner ? self::me() : null;
        if ($asDesigner) {
            $design['paid_amount'] = array_sum(array_map('floatval', array_column(self::payments($id, $mine), 'amount')));
        }

        $reviews = CementSheetDesignService::reviews($id);

        return [
            'design'   => $design,
            'timeline' => self::timeline($design, $mine, $reviews),
            'journey'  => CementSheetDesignService::journey($design, $reviews),
            'payments' => self::payments($id, $mine),
            'reviews'  => $reviews,
        ];
    }

    /**
     * The whole story, oldest first: every step, who took it, when, and
     * what they wrote -- the request, each assignment, the start, every
     * hand-in and every send-back, the hand-over to the HOD, holds, the
     * decision, and the payments.
     */
    public static function timeline(array $d, ?int $paidTo = null, ?array $reviews = null): array
    {
        $reviews ??= CementSheetDesignService::reviews((int)$d['id']);

        $ev = [];
        $add = static function (?string $at, string $kind, string $title, ?string $by = null, ?string $text = null, ?float $amount = null) use (&$ev): void {
            if ($at) {
                $ev[] = ['at' => $at, 'kind' => $kind, 'title' => $title, 'by' => $by, 'text' => $text, 'amount' => $amount];
            }
        };

        $add($d['created_at'], 'requested', 'Requested', $d['requested_by_name'] ?? $d['requested_name'] ?? null, $d['purpose'] ?? null);

        /* Each assignment is on the trail since 026; before it, only the
           latest one is known, from the request itself. */
        if (!in_array('ASSIGNED', array_column($reviews, 'decision'), true)) {
            $add($d['assigned_at'] ?? null, 'assigned',
                 'Assigned to ' . ($d['assigned_to_name'] ?? $d['designer_name'] ?? 'designer')
                 . ($d['fee_amount'] !== null ? ' · fee Tk ' . number_format((float)$d['fee_amount']) : ''),
                 $d['assigned_by_name'] ?? null);
        }
        if ($d['needed_by']) {
            $add($d['needed_by'] . ' 23:59:59', 'deadline', 'Needed by', null, null);
        }

        foreach ($reviews as $v) {
            $text = $v['feedback'];
            $kind = strtolower((string)$v['decision']);
            $ver  = ' · v' . $v['version_no'];

            /* Before 026 a start and a hand-in were written as comments. */
            if ($v['decision'] === 'COMMENT' && $text !== null) {
                if (str_starts_with($text, 'Started work')) {
                    [$kind, $text] = ['started', null];
                } elseif (str_starts_with($text, 'Submitted for review')) {
                    $rest = trim((string)preg_replace('/^Submitted for review[.:]?\s*/', '', $text));
                    [$kind, $text] = ['submitted', $rest !== '' ? $rest : null];
                }
            }

            $title = match ($kind) {
                'assigned'          => (string)($text ?: 'Assigned'),
                'started'           => 'Started work',
                'submitted'         => 'Submitted for review' . $ver,
                'changes_requested' => ((int)$v['stage'] >= 2 ? 'Sent back by the HOD' : 'Sent back for changes') . $ver,
                'sent_to_hod'       => 'Sent to the HOD for approval' . $ver,
                'approved'          => 'Approved' . $ver,
                'rejected'          => 'Rejected' . $ver,
                'on_hold'           => 'Put on hold',
                'resumed'           => 'Resumed',
                default             => 'Comment',
            };
            if ($kind === 'assigned') {
                $text = null;
            }

            $add($v['created_at'], $kind, $title, $v['reviewer_name'] ?? null, $text);
        }

        foreach (self::payments((int)$d['id'], $paidTo) as $p) {
            $add($p['paid_on'] . ' ' . substr((string)$p['created_at'], 11, 8), 'payment', 'Paid Tk ' . number_format((float)$p['amount'])
                 . ($p['method'] ? ' · ' . strtolower($p['method']) : ''), $p['created_by_name'] ?? null,
                 trim(($p['reference'] ? 'Ref ' . $p['reference'] . '. ' : '') . ($p['note'] ?? '')) ?: null, (float)$p['amount']);
        }

        usort($ev, static fn($a, $b) => strcmp($a['at'], $b['at']));

        return $ev;
    }

    /* ============================================================
       PAYMENTS -- recorded by the HOD, seen by the designer
    ============================================================ */

    public static function payments(?int $designId = null, ?int $designerId = null): array
    {
        $sql = "SELECT p.*, r.request_code, r.title, u.full_name AS created_by_name,
                       dz.full_name AS designer_full_name
                  FROM design_payments p
                  JOIN design_requests r ON r.id = p.design_request_id AND r.sbu_id = p.sbu_id
                  LEFT JOIN users u  ON u.id = p.created_by
                  LEFT JOIN users dz ON dz.id = p.designer_id
                 WHERE p.sbu_id = ? AND " . CementSheetProductLine::sql('r');
        $params = [Sbu::id()];

        if ($designId !== null) {
            $sql .= ' AND p.design_request_id = ?';
            $params[] = $designId;
        }
        if ($designerId !== null) {
            $sql .= ' AND p.designer_id = ?';
            $params[] = $designerId;
        }

        /* A user narrowed to one division sees that division's money only. */
        if (!self::isDesigner() && ($scope = Auth::divisionScope()) !== null) {
            $sql .= ' AND (r.division_id = ? OR r.division_id IS NULL)';
            $params[] = $scope;
        }

        $stmt = Database::pdo()->prepare($sql . ' ORDER BY p.paid_on DESC, p.id DESC LIMIT 500');
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public static function addPayment(int $designId, array $b): int
    {
        $design = CementSheetDesignService::find($designId);

        if (!$design) {
            throw new RuntimeException('Design request not found.');
        }
        if (!$design['assigned_to'] && !$design['designer_name']) {
            throw new InvalidArgumentException('Assign a designer before recording a payment.');
        }

        $amount = CementSheetDesignService::fee($b['amount'] ?? null);
        if ($amount === null || $amount <= 0) {
            throw new InvalidArgumentException('Enter the amount paid.');
        }

        $paidOn = Validator::optionalDate($b['paid_on'] ?? null, 'Paid on') ?? date('Y-m-d');
        $method = ($b['method'] ?? '') !== ''
            ? Validator::inSet(strtoupper((string)$b['method']), self::METHODS, 'Method') : null;

        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO design_payments
             (design_request_id, designer_id, designer_name, amount, paid_on, method, reference, note, created_by)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([
            $designId,
            $design['assigned_to'] ? (int)$design['assigned_to'] : null,
            $design['assigned_to'] ? null : $design['designer_name'],
            $amount, $paidOn, $method,
            ($b['reference'] ?? '') !== '' ? clean_text((string)$b['reference']) : null,
            ($b['note'] ?? '') !== '' ? clean_text((string)$b['note']) : null,
            self::me() ?: null,
        ]);

        $id = (int)$pdo->lastInsertId();
        Audit::log('DESIGN_PAYMENT', 'design_request', $designId, ['payment' => $id, 'amount' => $amount]);

        return $id;
    }

    public static function deletePayment(int $designId, int $paymentId): void
    {
        $stmt = Database::pdo()->prepare(
            'DELETE FROM design_payments WHERE id = ? AND design_request_id = ? AND sbu_id = ?'
        );
        $stmt->execute([$paymentId, $designId, Sbu::id()]);

        if (!$stmt->rowCount()) {
            throw new RuntimeException('That payment was not found.');
        }

        Audit::log('DESIGN_PAYMENT_DELETE', 'design_request', $designId, ['payment' => $paymentId]);
    }

    /* ============================================================
       THE HOD'S VIEW OF EVERY DESIGNER
    ============================================================ */

    public static function roster(): array
    {
        $pdo = Database::pdo();

        $scopeSql = '';
        $scopeParams = [Sbu::id()];
        if (($scope = Auth::divisionScope()) !== null) {
            $scopeSql = ' AND (r.division_id = ? OR r.division_id IS NULL)';
            $scopeParams[] = $scope;
        }

        /* Registered designers (and anyone else a design is assigned to),
           plus typed-in names for agencies with no login. */
        $stmt = $pdo->prepare(
            "SELECT COALESCE(CONCAT('u', r.assigned_to), CONCAT('n', r.designer_name)) AS k,
                    r.assigned_to AS user_id,
                    COALESCE(u.full_name, r.designer_name) AS name,
                    u.staff_id, ro.role_code,
                    COUNT(*) AS assigned,
                    SUM(r.status IN ('NOT_STARTED','BRIEF_PENDING','REQUESTED','IN_DESIGN','CHANGES_REQUESTED','REVISION_REQUIRED','BLOCKED')) AS in_work,
                    SUM(r.status IN ('SUBMITTED','HOD_REVIEW')) AS awaiting_review,
                    SUM(r.status = 'APPROVED') AS approved,
                    SUM(r.needed_by IS NOT NULL AND r.needed_by < CURDATE()
                        AND r.status NOT IN ('APPROVED','REJECTED','CANCELLED')) AS overdue,
                    COALESCE(SUM(CASE WHEN r.status <> 'CANCELLED' THEN r.fee_amount END), 0) AS fee_total,
                    ROUND(AVG(CASE WHEN r.status = 'APPROVED' AND r.approved_date IS NOT NULL AND r.assigned_at IS NOT NULL
                                    AND r.approved_date >= DATE(r.assigned_at)
                                   THEN DATEDIFF(r.approved_date, r.assigned_at) END), 1) AS avg_days,
                    MAX(r.assigned_at) AS last_assigned
               FROM design_requests r
               LEFT JOIN users u  ON u.id = r.assigned_to
               LEFT JOIN roles ro ON ro.id = u.role_id
              WHERE r.sbu_id = ? AND " . CementSheetProductLine::sql('r') . " AND (r.assigned_to IS NOT NULL OR r.designer_name IS NOT NULL) $scopeSql
              GROUP BY k, r.assigned_to, name, u.staff_id, ro.role_code"
        );
        $stmt->execute($scopeParams);
        $rows = [];
        foreach ($stmt->fetchAll() as $r) {
            $rows[$r['k']] = $r;
        }

        $blank = static fn(string $k, ?int $uid, string $name, ?string $staff, ?string $role): array => [
            'k' => $k, 'user_id' => $uid, 'name' => $name, 'staff_id' => $staff, 'role_code' => $role,
            'assigned' => 0, 'in_work' => 0, 'awaiting_review' => 0, 'approved' => 0, 'overdue' => 0,
            'fee_total' => 0, 'avg_days' => null, 'last_assigned' => null];

        /* Designers who registered but have nothing assigned yet. */
        $idle = $pdo->prepare(
            "SELECT u.id, u.full_name, u.staff_id FROM users u JOIN roles ro ON ro.id = u.role_id
              WHERE u.sbu_id = ? AND ro.role_code = 'DESIGNER' AND u.status = 'ACTIVE' AND u.approval_status = 'APPROVED'"
        );
        $idle->execute([Sbu::id()]);
        foreach ($idle->fetchAll() as $u) {
            $rows['u' . $u['id']] ??= $blank('u' . $u['id'], (int)$u['id'], (string)$u['full_name'], $u['staff_id'], 'DESIGNER');
        }

        /* Payments go to whoever was paid, even if the design has since
           moved to someone else. */
        $paid = $pdo->prepare(
            "SELECT COALESCE(CONCAT('u', p.designer_id), CONCAT('n', p.designer_name)) AS k,
                    p.designer_id, MAX(COALESCE(u.full_name, p.designer_name)) AS name, MAX(u.staff_id) AS staff_id,
                    MAX(ro.role_code) AS role_code, SUM(p.amount) AS paid
               FROM design_payments p
               JOIN design_requests r ON r.id = p.design_request_id AND r.sbu_id = p.sbu_id
               LEFT JOIN users u  ON u.id = p.designer_id
               LEFT JOIN roles ro ON ro.id = u.role_id
              WHERE p.sbu_id = ? AND " . CementSheetProductLine::sql('r') . " $scopeSql
              GROUP BY k, p.designer_id"
        );
        $paid->execute($scopeParams);
        foreach ($paid->fetchAll() as $p) {
            $rows[$p['k']] ??= $blank((string)$p['k'], $p['designer_id'] !== null ? (int)$p['designer_id'] : null,
                (string)$p['name'], $p['staff_id'], $p['role_code']);
            $rows[$p['k']]['paid'] = (float)$p['paid'];
        }

        $out = [];
        foreach ($rows as $r) {
            $r['paid'] = (float)($r['paid'] ?? 0);
            $r['fee_total'] = (float)$r['fee_total'];
            $r['outstanding'] = round(max(0, $r['fee_total'] - $r['paid']), 2);
            $r['has_login'] = $r['user_id'] !== null;
            $out[] = $r;
        }
        usort($out, static fn($a, $b) => ($b['role_code'] === 'DESIGNER') <=> ($a['role_code'] === 'DESIGNER')
            ?: (int)$b['in_work'] <=> (int)$a['in_work'] ?: strcmp((string)$a['name'], (string)$b['name']));

        return [
            'designers' => $out,
            'totals'    => [
                'fee_total'   => array_sum(array_column($out, 'fee_total')),
                'paid'        => array_sum(array_column($out, 'paid')),
                'outstanding' => array_sum(array_column($out, 'outstanding')),
            ],
        ];
    }
}