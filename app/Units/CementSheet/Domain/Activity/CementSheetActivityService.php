<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of ActivityService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Activity\ActivityService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetActivityService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to ActivityService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The activity register — one table replacing five spreadsheet tabs.
 *
 * Nothing in here computes a metric. days_late, is_late, cost_variance,
 * qty_realisation and cost_per_unit are GENERATED STORED columns; is_overdue
 * comes from v_activity_status. A metric computed in PHP would eventually
 * disagree with the same metric computed in SQL, and then no report could
 * be trusted.
 */
final class CementSheetActivityService
{
    /**
     * Size in square feet, added to activities on first use.
     *
     * A shop sign is ordered as an activity and ends up as an asset, and
     * the size is the same fact on both sides — but only assets had a
     * column for it, so whoever raised the activity had nowhere to write
     * it and the sync had nothing to carry. This adds the column once,
     * following the house pattern (BaseChangeService, MarketVisitService):
     * the application brings its own schema forward rather than waiting on
     * a migration someone has to remember to run.
     *
     * Written against information_schema rather than "ADD COLUMN IF NOT
     * EXISTS", which is MariaDB-only and would fail on MySQL.
     */
    private static ?bool $sizeReady = null;

    public static function ensureSizeColumn(): void
    {
        if (self::$sizeReady !== null) {
            return;
        }
        self::$sizeReady = true;
        try {
            $pdo = Database::pdo();
            $has = $pdo->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = 'activities'
                    AND COLUMN_NAME = 'size_sqft'"
            )->fetchColumn();
            if (!(int)$has) {
                $pdo->exec('ALTER TABLE activities ADD COLUMN size_sqft DECIMAL(10,2) NULL AFTER actual_quantity');
                Audit::log('SCHEMA_ADD_COLUMN', 'activities', null, ['column' => 'size_sqft']);
            }
        } catch (Throwable $e) {
            /* A read must never fail over this: without the column the
               size is simply absent, exactly as it was before. */
            error_log('CementSheetActivityService::ensureSizeColumn: ' . $e->getMessage());
        }
    }

    /*
     * The union of every workstream's status words. The tracker keeps a
     * different list per sheet — POSM has 'Installed', digital content
     * has 'Published', seminars have neither — and each activity_type
     * declares its own subset in status_set. One enum, many vocabularies.
     */
    public const STATUSES = [
        'PLANNED', 'INITIATED', 'IN_PROGRESS', 'IN_DESIGN', 'APPROVED',
        'SCHEDULED', 'PUBLISHED', 'INSTALLED', 'COMPLETED',
        'CANCELLED', 'ON_HOLD', 'BLOCKED',
    ];

    /** The statuses that mean the work actually happened. */
    public const DONE_STATUSES = ['COMPLETED', 'INSTALLED', 'PUBLISHED'];

    /** The statuses that mean the work is still to happen. */
    public const OPEN_STATUSES = ['PLANNED', 'INITIATED', 'IN_PROGRESS', 'IN_DESIGN', 'SCHEDULED'];

    /** "The work happened", as SQL. */
    public static function doneSql(string $alias = 'a'): string
    {
        return "$alias.status IN ('" . implode("','", self::DONE_STATUSES) . "')";
    }

    /**
     * "Its day has passed and nothing was done", as SQL: the one
     * definition of late, for every query that counts it.
     *
     * It was written out by hand wherever it was needed, and the weekly
     * report's "pulling it down" line was written differently -- as
     * anything not finished, with no date test at all. That swept in
     * work whose day had not come, and printed one head as 149 late
     * inside a section whose own total was 131. A figure bigger than
     * the total it is part of discredits the rest of the page.
     *
     * The planned date stands in when there is no deadline, for the
     * reason set out at length in CementSheetMetricsService::overview().
     */
    public static function overdueSql(string $alias = 'a'): string
    {
        return "($alias.executed_date IS NULL
                 AND $alias.status IN ('" . implode("','", self::OPEN_STATUSES) . "')
                 AND COALESCE($alias.deadline, $alias.planned_date) IS NOT NULL
                 AND COALESCE($alias.deadline, $alias.planned_date) < CURDATE())";
    }

    /* ============================================================
       CREATE
    ============================================================ */

    public static function create(array $d): int
    {
        self::ensureSizeColumn();
        Validator::required($d, ['activity_type_id', 'planned_date']);

        $typeId      = Validator::id($d['activity_type_id'], 'Activity type');
        $plannedDate = Validator::date($d['planned_date'], 'Planned date');
        $divisionId  = Validator::optionalId($d['division_id'] ?? null);

        $type = self::type($typeId);

        /* Cement Sheet or Dura Roof: required in a unit with lines. */
        $lineId = CementSheetProductLine::forWrite($d['line_id'] ?? null, 'activity');

        if ($type['requires_region'] && !$divisionId) {
            throw new InvalidArgumentException(
                "{$type['name']} requires a division. A region is never guessed."
            );
        }

        if (!Auth::canAccessDivision($divisionId)) {
            throw new RuntimeException('You can only create records in your own division.');
        }

        $status       = Validator::inSet($d['status'] ?? 'PLANNED', self::STATUSES, 'Status');
        $executedDate = Validator::optionalDate($d['executed_date'] ?? null, 'Executed date');

        if (in_array($status, self::DONE_STATUSES, true) && !$executedDate) {
            throw new InvalidArgumentException(
                'A completed activity needs an executed date — that date is what "late" is measured from.'
            );
        }

        /* A work order's planned date is when it is RAISED, not when it
           is due. Copying the type's rule onto the row is what stops
           every ident being reported late. */
        $basis = match ($type['lateness_mode'] ?? 'PLANNED_DATE') {
            'DUE_DATE' => 'DUE',
            'NONE'     => 'NONE',
            default    => 'PLANNED',
        };

        /*
         * The due date is NOT invented from the type's lead time.
         *
         * default_lead_days pre-fills the form so the person raising the
         * order sees a sensible date, but they have to accept it. Writing
         * it silently would recreate the reported defect in a subtler
         * form: work orders failing a deadline nobody agreed to, which is
         * harder to argue with than the obvious version.
         *
         * No due date means no deadline, so no lateness — only a
         * turnaround, which is always measurable.
         */
        $dueDate = Validator::optionalDate($d['due_date'] ?? null, 'Due date');

        $locations = is_array($d['locations'] ?? null) ? $d['locations'] : [];

        return Database::tx(function (PDO $pdo) use (
            $d, $typeId, $type, $plannedDate, $executedDate, $divisionId, $status,
            $basis, $dueDate, $locations, $lineId
        ): int {
            $code = self::nextCode($pdo, $type['code'], $divisionId, $plannedDate);

            $pdo->prepare(
                'INSERT INTO activities
                 (activity_code, activity_type_id, title, description,
                  division_id, territory_id, location,
                  owner_id, vendor_id, trade_partner_id, asset_id, parent_activity_id,
                  segment, owner_role, priority, proof_link, content_type, platform, topic,
                  initiated_date, initiated_quantity,
                  product_category, campaign, planned_date, due_date, executed_date,
                  lateness_basis,
                  planned_quantity, actual_quantity, size_sqft, planned_cost, actual_cost,
                  boost_amount, boost_reach,
                  status, next_action, remarks, attributes, source_channel, created_by, line_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $code,
                $typeId,
                ($d['title'] ?? '') !== '' ? clean_text((string)$d['title']) : null,
                ($d['description'] ?? '') !== '' ? clean_text((string)$d['description']) : null,
                $divisionId,
                Validator::optionalId($d['territory_id']       ?? null),
                ($d['location'] ?? '') ? clean_text((string)$d['location']) : null,
                Validator::optionalId($d['owner_id']           ?? null),
                Validator::optionalId($d['vendor_id']          ?? null),
                Validator::optionalId($d['trade_partner_id']   ?? null),
                Validator::optionalId($d['asset_id']           ?? null),
                Validator::optionalId($d['parent_activity_id'] ?? null),
                ($d['segment'] ?? '')      ?: null,
                ($d['owner_role'] ?? '')   ?: null,
                Validator::inSet($d['priority'] ?? 'MEDIUM',
                                 ['LOW','MEDIUM','HIGH','CRITICAL'], 'Priority'),
                ($d['proof_link'] ?? '')   ?: null,
                ($d['content_type'] ?? '') ?: null,
                ($d['platform'] ?? '')     ?: null,
                ($d['topic'] ?? '')        ?: null,
                Validator::optionalDate($d['initiated_date'] ?? null, 'Initiated date'),
                self::nullableAmount($d['initiated_quantity'] ?? null, 'Initiated quantity'),
                ($d['product_category'] ?? '') ?: null,
                ($d['campaign'] ?? '')         ?: null,
                $plannedDate,
                $dueDate,
                $executedDate,
                $basis,
                self::nullableAmount($d['planned_quantity'] ?? null, 'Planned quantity'),
                self::nullableAmount($d['actual_quantity']  ?? null, 'Actual quantity'),
                self::size($d['size_sqft'] ?? null),
                self::nullableAmount($d['planned_cost']     ?? null, 'Planned cost'),
                self::nullableAmount($d['actual_cost']      ?? null, 'Actual cost'),
                self::nullableAmount($d['boost_amount']     ?? null, 'Boost amount'),
                ($d['boost_reach'] ?? '') !== '' ? (int)$d['boost_reach'] : null,
                $status,
                ($d['next_action'] ?? '') ?: null,
                ($d['remarks'] ?? '')     ?: null,
                isset($d['attributes']) ? json_encode($d['attributes']) : null,
                'FORM',
                $_SESSION['user_id'] ?? null,
                $lineId,
            ]);

            $id = (int)$pdo->lastInsertId();

            self::writeLocations($pdo, $id, $locations);

            /*
             * "Also add to the asset register": one asset, linked both ways.
             *
             * Filing a standing-asset head AUTOMATICALLY was tried here
             * and taken back out. It is only safe when an existing sign
             * can be found for the work, and on A1 Polymer it cannot be:
             * of 326 shop sign activities and 458 signs, only 114 share a
             * legacy_id and not one is joined by source_activity_id. With
             * nothing to match, syncFromActivity() MAKES a second sign
             * for most of them -- the register would go from 458 to about
             * 670 and the gap this was meant to close would widen.
             *
             * So it stays on the tick. Automatic filing can come back
             * once the tracker-sourced signs are joined to their
             * activities, and not before: a missing link can still be
             * made, while a duplicate has to be found first.
             */
            if (!empty($d['also_asset'])) {
                CementSheetAssetService::syncFromActivity($pdo, $id, Validator::optionalId($d['asset_type_id'] ?? null));
            }

            Audit::log('ACTIVITY_CREATE', 'activity', $id, ['code' => $code]);

            return $id;
        });
    }

    /* ============================================================
       MULTI-LOCATION DISTRIBUTION

       One POSM production run goes out to many places. Recording it
       as several activities would double-count the production cost;
       recording only the total loses the regional split the map
       exists to show. So the activity holds the run and these rows
       hold each destination.
    ============================================================ */


    /* ============================================================
       EDITING THE CODE

       The code is generated so nobody has to invent one, not because
       it is sacred. A team that already numbers its seminars RET-001
       should be able to keep doing that.

       Two rules make it safe to change:

         - it must stay unique, because the importer matches on it and
           two records sharing a code would silently merge on the next
           upload;
         - the change is written to the audit log, because a code is how
           people refer to a record in email and on paper, and one that
           changes without trace is worse than one that never changes.
    ============================================================ */

    public static function renameCode(
        string $table, string $column, int $id, string $code, string $old
    ): void {
        $code = strtoupper(trim($code));

        if ($code === '' || $code === strtoupper($old)) {
            return;
        }

        if (!preg_match('/^[A-Z0-9][A-Z0-9\-_\/]{1,39}$/', $code)) {
            throw new InvalidArgumentException(
                'A code is 2 to 40 characters: letters, digits, hyphen, underscore or slash.'
            );
        }

        $pdo  = Database::pdo();
        $stmt = $pdo->prepare("SELECT id FROM `$table` WHERE `$column` = ? AND id <> ? LIMIT 1");
        $stmt->execute([$code, $id]);

        if ($stmt->fetchColumn()) {
            throw new InvalidArgumentException(
                "\"$code\" is already used by another record. Codes have to stay unique — "
                . 'the importer matches on them.'
            );
        }

        $pdo->prepare("UPDATE `$table` SET `$column` = ? WHERE id = ?")->execute([$code, $id]);

        Audit::log('CODE_CHANGE', $table, $id, ['from' => $old, 'to' => $code]);
    }

    private static function writeLocations(PDO $pdo, int $activityId, array $rows): void
    {
        $pdo->prepare('DELETE FROM activity_locations WHERE activity_id = ? AND sbu_id = ?')
            ->execute([$activityId, Sbu::id()]);

        if (!$rows) {
            return;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO activity_locations
             (activity_id, division_id, territory_id, trade_partner_id, asset_id,
              place_name, quantity, amount, delivered_date, remarks)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        );

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $stmt->execute([
                $activityId,
                Validator::optionalId($row['division_id']      ?? null),
                Validator::optionalId($row['territory_id']     ?? null),
                Validator::optionalId($row['trade_partner_id'] ?? null),
                Validator::optionalId($row['asset_id']         ?? null),
                ($row['place_name'] ?? '') !== '' ? clean_text((string)$row['place_name']) : null,
                ($row['quantity'] ?? '') !== '' ? Validator::amount($row['quantity'], 'Quantity') : null,
                ($row['amount']   ?? '') !== '' ? Validator::amount($row['amount'], 'Amount') : null,
                Validator::optionalDate($row['delivered_date'] ?? null, 'Delivered date'),
                ($row['remarks'] ?? '') !== '' ? clean_text((string)$row['remarks']) : null,
            ]);
        }
    }

    /**
     * The date the form should pre-fill for a work-order type. A
     * suggestion the user can accept or change — never written on their
     * behalf.
     */
    public static function suggestedDueDate(int $typeId, string $plannedDate): ?string
    {
        $stmt = Database::pdo()->prepare(
            'SELECT lateness_mode, default_lead_days FROM activity_types
             WHERE id = ? AND sbu_id = ?'
        );
        $stmt->execute([$typeId, Sbu::id()]);

        $type = $stmt->fetch();

        if (!$type || $type['lateness_mode'] !== 'DUE_DATE' || empty($type['default_lead_days'])) {
            return null;
        }

        return (new DateTimeImmutable($plannedDate))
            ->add(new DateInterval('P' . (int)$type['default_lead_days'] . 'D'))
            ->format('Y-m-d');
    }

    /**
     * Re-apply a head's lateness rule to the rows already filed under it.
     *
     * PLANNED_DATE and NONE are copied straight across. DUE_DATE keeps any
     * due date a row already has; a row without one gets initiation date
     * (or planned date) plus the head's lead days -- the same rule the
     * importer uses. A DUE_DATE head with no lead time leaves undated rows
     * on the planned date, so they are still measured against something.
     *
     * @return int rows changed
     */
    public static function resyncLateness(int $typeId): int
    {
        $pdo = Database::pdo();

        $stmt = $pdo->prepare(
            'SELECT lateness_mode, default_lead_days FROM activity_types WHERE id = ? AND sbu_id = ?'
        );
        $stmt->execute([$typeId, Sbu::id()]);
        $type = $stmt->fetch();

        if (!$type) {
            return 0;
        }

        $changed = 0;

        if ($type['lateness_mode'] === 'DUE_DATE') {
            $s = $pdo->prepare(
                "UPDATE activities SET lateness_basis = 'DUE'
                 WHERE activity_type_id = ? AND sbu_id = ? AND deleted_at IS NULL
                   AND lateness_basis <> 'DUE' AND due_date IS NOT NULL"
            );
            $s->execute([$typeId, Sbu::id()]);
            $changed += $s->rowCount();

            $lead = (int)($type['default_lead_days'] ?? 0);

            if ($lead > 0) {
                $s = $pdo->prepare(
                    "UPDATE activities
                     SET due_date = DATE_ADD(COALESCE(initiated_date, planned_date), INTERVAL ? DAY),
                         lateness_basis = 'DUE'
                     WHERE activity_type_id = ? AND sbu_id = ? AND deleted_at IS NULL
                       AND lateness_basis <> 'DUE' AND due_date IS NULL
                       AND COALESCE(initiated_date, planned_date) IS NOT NULL"
                );
                $s->execute([$lead, $typeId, Sbu::id()]);
                $changed += $s->rowCount();
            }
        } else {
            $basis = $type['lateness_mode'] === 'NONE' ? 'NONE' : 'PLANNED';

            $s = $pdo->prepare(
                'UPDATE activities SET lateness_basis = ?
                 WHERE activity_type_id = ? AND sbu_id = ? AND deleted_at IS NULL
                   AND lateness_basis <> ?'
            );
            $s->execute([$basis, $typeId, Sbu::id(), $basis]);
            $changed += $s->rowCount();
        }

        return $changed;
    }

    public static function locations(int $activityId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT l.*, d.name AS division_name, t.name AS territory_name,
                    p.name AS partner_name
             FROM activity_locations l
             LEFT JOIN divisions d      ON d.id = l.division_id
             LEFT JOIN territories t    ON t.id = l.territory_id
             LEFT JOIN trade_partners p ON p.id = l.trade_partner_id
             WHERE l.activity_id = ? AND l.sbu_id = ?
             ORDER BY l.id'
        );
        $stmt->execute([$activityId, Sbu::id()]);

        return $stmt->fetchAll();
    }

    /* ============================================================
       UPDATE — partial. Only the keys sent are touched.
    ============================================================ */

    public static function update(int $id, array $d): void
    {
        $existing = self::find($id);

        if (!$existing) {
            throw new RuntimeException('Activity not found.');
        }

        if (!Auth::canAccessDivision($existing['division_id'] ? (int)$existing['division_id'] : null)) {
            throw new RuntimeException('You can only edit records in your own division.');
        }

        $columns = [];
        $params  = [];

        /* Set when the planned date moves. Written inside the same
           transaction as the change itself, so a failed save cannot
           leave a reason on record for something that never happened. */
        $plannedNote = null;

        $simple = [
            'title', 'description', 'location', 'product_category', 'campaign',
            'next_action', 'remarks', 'segment', 'owner_role', 'proof_link',
            'content_type', 'platform', 'topic',
        ];

        foreach ($simple as $field) {
            if (array_key_exists($field, $d)) {
                $columns[] = "$field = ?";
                $params[]  = $d[$field] !== '' ? clean_text((string)$d[$field]) : null;
            }
        }

        $ids = [
            'division_id', 'territory_id', 'owner_id', 'vendor_id',
            'trade_partner_id', 'asset_id', 'parent_activity_id',
        ];

        foreach ($ids as $field) {
            if (array_key_exists($field, $d)) {
                $columns[] = "$field = ?";
                $params[]  = Validator::optionalId($d[$field]);
            }
        }

        /* Moving a record to the other product line. Sent only by a
           unit with lines; validated against that unit's own. */
        if (array_key_exists('line_id', $d) && CementSheetProductLine::enabled()) {
            $columns[] = 'line_id = ?';
            $params[]  = CementSheetProductLine::forWrite($d['line_id'], 'activity');
        }

        if (array_key_exists('priority', $d)) {
            $columns[] = 'priority = ?';
            $params[]  = Validator::inSet($d['priority'],
                            ['LOW','MEDIUM','HIGH','CRITICAL'], 'Priority');
        }

        /*
         * The planned date is fixed once the record exists.
         *
         * It is the commitment everything else is judged against: move
         * it and work that ran late becomes on-time, with no trace that
         * the goalposts moved rather than the work improving. Every
         * other date can be corrected freely.
         *
         * A genuine mistake still has to be fixable, so an admin can
         * change it by sending a reason with it. The reason is recorded.
         * Anyone else is told plainly that it cannot be changed.
         */
        if (array_key_exists('planned_date', $d)) {
            $wanted = Validator::date($d['planned_date'], 'Planned date');

            if ($wanted !== $existing['planned_date']) {
                $reason = clean_text((string)($d['planned_date_reason'] ?? ''));

                /*
                 * Mandatory, and not negotiable.
                 *
                 * Moving the planned date changes whether past work
                 * counts as late. That is a legitimate correction — a
                 * date typed wrong, or read wrong on import — but it is
                 * never a neutral one, and a report that moves with no
                 * stated cause cannot be defended to anyone who asks.
                 *
                 * So the change is allowed and the account of it is
                 * compulsory. Ten characters is a low bar, but it stops
                 * "x" and "fix" standing in for an explanation.
                 */
                if (mb_strlen($reason) < 10) {
                    throw new InvalidArgumentException(
                        'Changing the planned date needs a remark saying why, because it '
                        . 'changes whether this record counts as late. A few words is enough '
                        . '— for example: "typed as March, the seminar was always booked '
                        . 'for May".'
                    );
                }

                $columns[] = 'planned_date = ?';
                $params[]  = $wanted;

                /*
                 * The remark goes into change_events itself, not only
                 * the audit log. The trigger on activities already
                 * records the old and new date against the actor; this
                 * row is what carries the reason alongside it, so the
                 * record's own history panel can show all three
                 * together rather than sending somebody to a separate
                 * audit screen.
                 */
                $plannedNote = [
                    $existing['planned_date'] . ' → ' . $wanted,
                    $reason,
                ];

                /*
                 * Changing it is allowed, and recorded.
                 *
                 * This used to be refused outright unless an admin
                 * supplied a written reason, on the grounds that moving
                 * the planned date turns late work into on-time work.
                 * That reasoning still holds — but a date typed wrong,
                 * or read wrong on import, is worse than a date
                 * corrected, and nobody could fix one without an
                 * administrator.
                 *
                 * So it changes freely now, and the trail is what keeps
                 * it honest: the audit log below, and the database
                 * trigger on activities, both record the old value and
                 * the new one against the person who made the change.
                 * The report can always be explained afterwards.
                 */
                Audit::log('PLANNED_DATE_CHANGE', 'activity', $id, [
                    'from'   => $existing['planned_date'],
                    'to'     => $wanted,
                    'reason' => $reason,
                ]);
            }
        }

        foreach (['initiated_date', 'due_date', 'executed_date'] as $field) {
            if (array_key_exists($field, $d)) {
                $columns[] = "$field = ?";
                $params[]  = Validator::optionalDate($d[$field], Validator::label($field));
            }
        }

        if (array_key_exists('size_sqft', $d)) {
            self::ensureSizeColumn();
            $columns[] = 'size_sqft = ?';
            $params[]  = self::size($d['size_sqft']);
        }

        $amounts = ['planned_quantity', 'initiated_quantity', 'actual_quantity',
                    'planned_cost', 'actual_cost', 'boost_amount'];

        foreach ($amounts as $field) {
            if (array_key_exists($field, $d)) {
                $columns[] = "$field = ?";
                $params[]  = self::nullableAmount($d[$field], $field);
            }
        }

        if (array_key_exists('status', $d)) {
            $columns[] = 'status = ?';
            $params[]  = Validator::inSet($d['status'], self::STATUSES, 'Status');
        }

        if (array_key_exists('boost_reach', $d)) {
            $columns[] = 'boost_reach = ?';
            $params[]  = $d['boost_reach'] !== '' ? (int)$d['boost_reach'] : null;
        }

        if (array_key_exists('attributes', $d)) {
            $columns[] = 'attributes = ?';
            $params[]  = json_encode($d['attributes']);
        }

        /* Applied before the rest, so a clashing code stops the whole
           edit rather than half-applying it. $existing was already
           fetched above — no need to read the row twice. */
        if (array_key_exists('activity_code', $d)) {
            self::renameCode('activities', 'activity_code', $id,
                             (string)$d['activity_code'], (string)$existing['activity_code']);
        }

        $locations = is_array($d['locations'] ?? null) ? $d['locations'] : null;

        if (!$columns && $locations === null) {
            self::syncAssetAfterEdit($id, $d);
            return;
        }

        Database::tx(function (PDO $pdo) use (
            $columns, $params, $id, $locations, $plannedNote, $d
        ): void {
            if ($columns) {
                $params[] = $id;
                $pdo->prepare('UPDATE activities SET ' . implode(', ', $columns) .
                              ' WHERE id = ? AND deleted_at IS NULL')
                    ->execute($params);
            }

            /*
             * The remark, alongside the trigger's own record of the two
             * dates, so the record's history panel shows what changed
             * and why in one place.
             */
            if ($plannedNote) {
                $pdo->prepare(
                    "INSERT INTO change_events
                     (entity_type, entity_id, event_type, field_name,
                      old_value, new_value, actor_id)
                     VALUES ('ACTIVITY', ?, 'UPDATED', 'planned_date_reason', ?, ?, ?)"
                )->execute([
                    $id, $plannedNote[0], $plannedNote[1], $_SESSION['user_id'] ?? null,
                ]);
            }

            if ($locations !== null) {
                self::writeLocations($pdo, $id, $locations);
            }

            /* Same transaction: an asset that cannot be made means the
               edit is not saved either, rather than saved and reported
               as failed. */
            self::syncAssetAfterEdit($id, $d, $pdo);
        });

        /* No change_events insert here on purpose — the trigger has
           already written it, with the actor set by Database::actor(). */

        Audit::log('ACTIVITY_UPDATE', 'activity', $id, ['fields' => array_keys($d)]);
    }

    /**
     * After an edit: make the asset if the box was ticked, and keep an
     * already-linked asset in step (dates, place, status, cost).
     */
    private static function syncAssetAfterEdit(int $id, array $d, ?PDO $inTx = null): void
    {
        $pdo = $inTx ?? Database::pdo();
        $linked = $pdo->prepare('SELECT 1 FROM assets WHERE sbu_id = ? AND source_activity_id = ? AND deleted_at IS NULL');
        $linked->execute([Sbu::id(), $id]);
        /* Pairing a standing-asset head on every save was tried here and
           taken back out, for the reason set out in create(): with the
           two registers unmatched it makes a duplicate sign instead of
           finding the one already there, and an ordinary edit is the
           last place that should quietly add a record. */
        if (!empty($d['also_asset']) || $linked->fetchColumn()) {
            $sync = fn(PDO $p) => CementSheetAssetService::syncFromActivity(
                $p, $id, Validator::optionalId($d['asset_type_id'] ?? null)
            );
            $inTx ? $sync($inTx) : Database::tx($sync);
        }
    }

    /* ============================================================
       AN ASSET THAT IS ALSO AN ACTIVITY

       The other direction of CementSheetAssetService::syncFromActivity(). A shop
       sign typed or uploaded on the Assets page, with "also add to
       Activities" ticked, gets ONE activity: the work of producing and
       installing it. The two point at each other (assets.
       source_activity_id, activities.asset_id), so saving or uploading
       either again updates the pair -- never a second copy -- and the
       money is counted once, on the activity.

       Not done yet -> the activity is PLANNED.
       Installed     -> the activity is done (COMPLETED, or the head's own
                        word for it, INSTALLED) on the install date.

       Returns the activity id, or 0 when no head could be worked out and
       $strict is false (an import row is not failed for that).
    ============================================================ */

    /** Whether the last syncFromAsset() made a new activity (true) or linked/updated one. */
    public static bool $lastSyncCreated = false;

    public static function syncFromAsset(PDO $pdo, int $assetId, ?int $activityTypeId = null, bool $strict = true): int
    {
        self::ensureSizeColumn();
        self::$lastSyncCreated = false;

        $stmt = $pdo->prepare(
            'SELECT s.*, t.name AS type_name, t.code AS type_code
               FROM assets s JOIN asset_types t ON t.id = s.asset_type_id
              WHERE s.id = ? AND s.sbu_id = ? AND s.deleted_at IS NULL'
        );
        $stmt->execute([$assetId, Sbu::id()]);
        $s = $stmt->fetch();

        if (!$s) {
            throw new RuntimeException('Asset not found.');
        }

        /* Up, on a recorded date. "Live" with no install date is what a
           blank Status used to be read as; it proves nothing, and dating
           the work by the day the asset was typed in would invent a fact. */
        $up        = in_array($s['status'], ['LIVE', 'RENEWED', 'EXPIRED', 'DAMAGED'], true);
        $installed = $s['install_date'] !== null && ($up || $s['status'] === 'REMOVED');
        $undated   = $up && $s['install_date'] === null;
        $cancelled = $s['status'] === 'REMOVED' && $s['install_date'] === null;
        $created   = substr((string)$s['created_at'], 0, 10) ?: date('Y-m-d');
        $planned   = $s['planned_date'] ?: ($s['install_date'] ?: $created);
        $executed  = $installed ? ($s['install_date'] ?: $planned) : null;
        $cost      = $s['fabrication_cost'] !== null ? (float)$s['fabrication_cost'] : null;

        /* The activity it already has -- from either side. */
        $find = $pdo->prepare(
            'SELECT a.id FROM activities a
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND (a.id = ? OR a.asset_id = ?)
              ORDER BY (a.id = ?) DESC LIMIT 1'
        );
        $find->execute([Sbu::id(), (int)($s['source_activity_id'] ?? 0), $assetId, (int)($s['source_activity_id'] ?? 0)]);
        $activityId = (int)($find->fetchColumn() ?: 0);

        /* The same row, already on the activity register (uploaded there
           first, without the box ticked): link to it, never copy it. */
        if (!$activityId && $s['legacy_id']) {
            $cand = $pdo->prepare(
                'SELECT a.id, a.location, a.title FROM activities a
                  WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND a.legacy_id = ? AND a.asset_id IS NULL
                    AND NOT EXISTS (SELECT 1 FROM assets x WHERE x.source_activity_id = a.id AND x.deleted_at IS NULL)'
            );
            $cand->execute([Sbu::id(), $s['legacy_id']]);
            $hits = [];
            foreach ($cand->fetchAll() as $r) {
                foreach ([$s['site_owner_name'], $s['address'], CementSheetImportService::placeOf((string)$s['name'])] as $mine) {
                    if (CementSheetImportService::sameOutlet((string)$mine, (string)$r['location']) > 0) {
                        $hits[(int)$r['id']] = true;
                        break;
                    }
                }
            }
            if (count($hits) === 1) {
                $activityId = (int)array_key_first($hits);

                /* Joined now, and they must agree: work not done yet, and a
                   sign "live" with no install date, is a planned sign. */
                if ($undated) {
                    $pdo->prepare("UPDATE assets s JOIN activities a ON a.id = ? SET s.status = 'REQUESTED'
                                    WHERE s.id = ? AND s.sbu_id = ? AND s.status = 'LIVE' AND s.install_date IS NULL
                                      AND a.status NOT IN ('COMPLETED','INSTALLED','PUBLISHED','CANCELLED')")
                        ->execute([$activityId, $assetId, Sbu::id()]);
                }
            }
        }

        if ($activityId) {
            /* The asset register owns one thing about the work: whether the
               sign is up. Everything else about the activity is edited on
               the activity. */
            if ($installed) {
                self::completeFromAsset($pdo, $activityId, (string)$executed, $cost);
            }

            /*
             * Size is the second thing it owns.
             *
             * The sign is measured where it stands, so a size recorded on
             * the asset is the better number -- and if it did not travel
             * back, the same sign would read 48.5 sq ft on one page and
             * 72.25 on the other, which is the disagreement this pairing
             * exists to prevent. Only ever written when the asset has a
             * size; an asset with none never blanks the activity's.
             */
            if (($s['size_sqft'] ?? null) !== null) {
                $pdo->prepare('UPDATE activities SET size_sqft = ?
                                WHERE id = ? AND sbu_id = ?
                                  AND (size_sqft IS NULL OR size_sqft <> ?)')
                    ->execute([$s['size_sqft'], $activityId, Sbu::id(), $s['size_sqft']]);
            }
        } else {
            /* Nothing to date the work by: say so rather than guess. */
            if ($undated) {
                if (!$strict) {
                    return 0;
                }
                throw new InvalidArgumentException(
                    'Give the install date (or set the status to Planned): an asset marked Completed with no install date '
                    . 'cannot say when its activity was done.'
                );
            }

            $typeId = $activityTypeId ?: CementSheetImportService::headForAssetType((string)$s['type_name']);
            if (!$typeId) {
                if (!$strict) {
                    return 0;
                }
                throw new InvalidArgumentException(
                    'Choose an activity head: nothing in "' . $s['type_name'] . '" says which head this work belongs to.'
                );
            }
            $type = self::type($typeId);

            if ($type['requires_region'] && !$s['division_id']) {
                if (!$strict) {
                    return 0;
                }
                throw new InvalidArgumentException(
                    "{$type['name']} requires a division, so choose the asset's division first."
                );
            }

            $status = $installed ? self::doneWord((string)$type['status_set']) : ($cancelled ? 'CANCELLED' : 'PLANNED');
            $basis  = match ($type['lateness_mode'] ?? 'PLANNED_DATE') {
                'DUE_DATE' => 'DUE',
                'NONE'     => 'NONE',
                default    => 'PLANNED',
            };
            $divisionId = $s['division_id'] ? (int)$s['division_id'] : null;
            $code = self::nextCode($pdo, (string)$type['code'], $divisionId, $planned);

            /* Filed under the asset's own tab and ID when nothing else holds
               them, so uploading the same file on the Activities page later
               updates this record instead of adding another. */
            $sheet = (string)($s['source_sheet'] ?? '');
            $lid   = $s['legacy_id'] ?: null;
            if ($lid !== null) {
                $taken = $pdo->prepare('SELECT 1 FROM activities WHERE sbu_id = ? AND deleted_at IS NULL
                                           AND source_sheet = ? AND legacy_id = ? AND planned_date = ? LIMIT 1');
                $taken->execute([Sbu::id(), $sheet, $lid, $planned]);
                if ($taken->fetchColumn()) {
                    $lid = null;
                }
            }

            $pdo->prepare(
                'INSERT INTO activities
                 (activity_code, activity_type_id, title, division_id, territory_id, location,
                  vendor_id, trade_partner_id, asset_id, priority,
                  planned_date, executed_date, lateness_basis,
                  planned_quantity, actual_quantity, size_sqft, planned_cost, actual_cost,
                  status, source_channel, source_sheet, legacy_id, created_by, line_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $code, $typeId, clean_text((string)$s['name']), $divisionId,
                $s['territory_id'], mb_substr((string)($s['address'] ?: $s['site_owner_name']), 0, 255) ?: null,
                $s['vendor_id'], $s['trade_partner_id'], $assetId, 'MEDIUM',
                $planned, $executed, $basis,
                /* The sign's measured size comes back the other way too. */
                1, $installed ? 1 : null, $s['size_sqft'] ?? null, $cost, $installed ? $cost : null,
                $status, $s['source_channel'] === 'EXCEL' ? 'EXCEL' : 'FORM', $sheet, $lid,
                $_SESSION['user_id'] ?? null,
                $s['line_id'] ?? null,
            ]);
            $activityId = (int)$pdo->lastInsertId();

            Audit::log('ACTIVITY_FROM_ASSET', 'activity', $activityId, ['asset' => $assetId, 'code' => $code]);
            self::$lastSyncCreated = true;
        }

        /* Each shows the other. */
        $pdo->prepare('UPDATE activities SET asset_id = ? WHERE id = ? AND sbu_id = ? AND (asset_id IS NULL OR asset_id <> ?)')
            ->execute([$assetId, $activityId, Sbu::id(), $assetId]);
        $pdo->prepare('UPDATE assets SET source_activity_id = ? WHERE id = ? AND sbu_id = ? AND (source_activity_id IS NULL OR source_activity_id <> ?)')
            ->execute([$activityId, $assetId, Sbu::id(), $activityId]);

        return $activityId;
    }

    /**
     * Records already on this register, added to the other one in one go:
     * every activity the current filters select that is a standing asset
     * (a shop sign, a billboard ...) and is not on the asset register yet.
     * Stickers, leaflets, seminars and the like are skipped -- nothing says
     * what kind of asset they would be.
     *
     * @return array{considered:int, added:int, linked:int, skipped:int}
     */
    public static function alsoAssets(array $f): array
    {
        [$where, $params] = self::filters($f);

        $stmt = Database::pdo()->prepare(
            'SELECT a.id FROM activities a WHERE ' . $where . '
                AND NOT EXISTS (SELECT 1 FROM assets x WHERE x.deleted_at IS NULL
                                   AND (x.source_activity_id = a.id OR x.id = a.asset_id))
              ORDER BY a.id LIMIT ' . (self::BULK_LIMIT + 1)
        );
        $stmt->execute($params);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        if (count($ids) > self::BULK_LIMIT) {
            throw new InvalidArgumentException(
                'More than ' . number_format(self::BULK_LIMIT) . ' records are in view. Narrow the filters (a head, a region or a month) and add them in parts.'
            );
        }

        $out = ['considered' => count($ids), 'added' => 0, 'linked' => 0, 'skipped' => 0];

        Database::tx(function (PDO $pdo) use ($ids, &$out): void {
            foreach ($ids as $id) {
                $asset = CementSheetAssetService::syncFromActivity($pdo, $id, null, false);
                if (!$asset) {
                    $out['skipped']++;
                } elseif (CementSheetAssetService::$lastSyncCreated) {
                    $out['added']++;
                } else {
                    $out['linked']++;
                }
            }
        });

        Audit::log('ACTIVITIES_TO_ASSETS', 'activity', null, $out);

        return $out;
    }

    public const BULK_LIMIT = 2000;

    /**
     * The sign is up, so the work is done: mark a linked activity done on
     * the install date. An activity already done, or cancelled, is left alone.
     */
    public static function completeFromAsset(PDO $pdo, int $activityId, string $installDate, ?float $cost): void
    {
        $a = $pdo->prepare('SELECT a.status, t.status_set FROM activities a JOIN activity_types t ON t.id = a.activity_type_id
                             WHERE a.id = ? AND a.sbu_id = ? AND a.deleted_at IS NULL');
        $a->execute([$activityId, Sbu::id()]);
        $a = $a->fetch();

        if (!$a || in_array($a['status'], self::DONE_STATUSES, true) || $a['status'] === 'CANCELLED') {
            return;
        }

        $pdo->prepare(
            'UPDATE activities SET status = ?, executed_date = COALESCE(executed_date, ?),
                    actual_quantity = COALESCE(actual_quantity, planned_quantity, 1),
                    actual_cost = COALESCE(actual_cost, ?)
              WHERE id = ? AND sbu_id = ?'
        )->execute([self::doneWord((string)$a['status_set']), $installDate, $cost, $activityId, Sbu::id()]);
    }

    /** The head's own word for "done": INSTALLED where it has one, else COMPLETED. */
    private static function doneWord(string $statusSet): string
    {
        $set = array_filter(array_map('trim', explode(',', strtoupper($statusSet))));
        foreach (['COMPLETED', 'INSTALLED', 'PUBLISHED'] as $word) {
            if (!$set || in_array($word, $set, true)) {
                return $word;
            }
        }

        return 'COMPLETED';
    }

    /* ============================================================
       SOFT DELETE / RESTORE
    ============================================================ */

    public static function remove(int $id, string $reason): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(
                'A reason is required. A tombstone without one is an unexplained absence.'
            );
        }

        $stmt = Database::pdo()->prepare(
            'UPDATE activities
             SET deleted_at = NOW(), deleted_reason = ?
             WHERE id = ? AND sbu_id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([clean_text($reason), $id, Sbu::id()]);

        /* Nothing matched: either it is already gone, or it belongs to
           another business unit. Both are 'not found' from here, and
           neither may be reported as a successful delete -- a silent
           no-op tells somebody their record went away when it did not. */
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('That activity was not found.');
        }

        Audit::log('ACTIVITY_DELETE', 'activity', $id, ['reason' => $reason]);
    }

    public static function restore(int $id): void
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE activities SET deleted_at = NULL, deleted_reason = NULL
             WHERE id = ? AND sbu_id = ?'
        );
        $stmt->execute([$id, Sbu::id()]);

        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('That activity was not found.');
        }

        Audit::log('ACTIVITY_RESTORE', 'activity', $id);
    }

    /* ============================================================
       READS
    ============================================================ */

    public static function find(int $id): ?array
    {
        $stmt = Database::pdo()->prepare(
            self::selectSql() . ' WHERE a.id = ? AND ' . Sbu::sql('a') . ' LIMIT 1'
        );
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Paged, filtered list. Filters arrive from the query string;
     * everything is bound, nothing is interpolated.
     */
    public static function search(array $f): array
    {
        [$where, $params] = self::filters($f);

        $page    = max(1, (int)($f['page'] ?? 1));
        $perPage = min(200, max(10, (int)($f['per_page'] ?? 50)));
        $offset  = ($page - 1) * $perPage;

        $pdo = Database::pdo();

        $countStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM activities a WHERE ' . $where
        );
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $sortable = [
            'planned_date'  => 'a.planned_date',
            'due_date'      => 'a.due_date',
            'turnaround'    => 'a.turnaround_days',
            'executed_date' => 'a.executed_date',
            'actual_cost'   => 'a.actual_cost',
            'days_late'     => 'a.days_late',
            'created_at'    => 'a.created_at',
        ];

        $sort      = $sortable[$f['sort'] ?? 'planned_date'] ?? 'a.planned_date';
        $direction = strtoupper((string)($f['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

        /*
         * 'activity': the order a register is read in. Work that has
         * happened first, most recent at the top; then what is still
         * to come, soonest first. Sorting purely by planned date put
         * next month's empty plans on page 1 of every unit.
         */
        $orderBy = ($f['sort'] ?? '') === 'activity'
            ? '(a.executed_date IS NULL) ASC, a.executed_date DESC, a.planned_date ASC, a.id DESC'
            : "$sort $direction, a.id DESC";

        $stmt = $pdo->prepare(
            self::selectSql()
            . ' WHERE ' . $where
            . " ORDER BY $orderBy"
            . " LIMIT $perPage OFFSET $offset"
        );
        $stmt->execute($params);

        return [
            'items'    => $stmt->fetchAll(),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => (int)ceil($total / $perPage),
            /* Asked for by the register page (?totals=1, or 2 for the side panel). */
            'totals'   => !empty($f['totals']) ? self::totals($f) : null,
            'detail'   => (string)($f['totals'] ?? '') === '2' ? self::detail($f) : null,
        ];
    }

    public static function history(int $id): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT c.*, u.full_name AS actor_name
             FROM change_events c
             LEFT JOIN users u ON u.id = c.actor_id
             WHERE c.entity_type = 'ACTIVITY' AND c.entity_id = ?
               AND EXISTS (SELECT 1 FROM activities a
                            WHERE a.id = c.entity_id AND " . Sbu::sql('a') . ")
             ORDER BY c.occurred_at DESC, c.id DESC
             LIMIT 200"
        );
        $stmt->execute([$id]);

        /* A move between product lines reads as names, not ids. */
        return array_map(static function (array $c): array {
            if (($c['field_name'] ?? '') === 'line_id') {
                $name = static fn($v) => $v === null || $v === '' ? '—' : ((CementSheetProductLine::find((int)$v)['short_name'] ?? null) ?? (string)$v);
                $c['field_name'] = 'product line';
                $c['old_value']  = $name($c['old_value']);
                $c['new_value']  = $name($c['new_value']);
            }
            return $c;
        }, $stmt->fetchAll());
    }

    public static function deleted(int $limit = 100): array
    {
        $stmt = Database::pdo()->prepare(
            self::selectSql(false)
            . ' WHERE a.deleted_at IS NOT NULL AND ' . Sbu::sql('a') . ' AND ' . CementSheetProductLine::sql('a')
            . ' ORDER BY a.deleted_at DESC LIMIT ' . (int)$limit
        );
        $stmt->execute([]);

        return $stmt->fetchAll();
    }

    /* ============================================================
       INTERNALS
    ============================================================ */

    private static function selectSql(bool $liveOnly = true): string
    {
        return "SELECT a.*,
                       t.code AS type_code,
                       t.name AS type_name,
                       t.category AS type_category,
                       t.unit_label,
                       t.lateness_mode,
                       t.budget_head,
                       d.name AS division_name,
                       d.code AS division_code,
                       te.name AS territory_name,
                       s.name AS owner_name,
                       v.name AS vendor_name,
                       tp.name AS partner_name,
                       (a.executed_date IS NULL
                        AND a.status IN ('PLANNED','INITIATED','IN_PROGRESS','IN_DESIGN','SCHEDULED')
                        AND a.deadline IS NOT NULL
                        AND a.deadline < CURDATE()) AS is_overdue,
                       (SELECT COUNT(*) FROM activity_locations al
                         WHERE al.activity_id = a.id) AS location_count,
                       ast.asset_code AS linked_asset_code,
                       ast.id AS linked_asset_id
                FROM activities a
                JOIN activity_types t ON t.id = a.activity_type_id
                LEFT JOIN divisions d      ON d.id  = a.division_id
                LEFT JOIN territories te   ON te.id = a.territory_id
                LEFT JOIN staff s          ON s.id  = a.owner_id
                LEFT JOIN vendors v        ON v.id  = a.vendor_id
                LEFT JOIN trade_partners tp ON tp.id = a.trade_partner_id
                LEFT JOIN assets ast ON ast.id = a.asset_id AND ast.deleted_at IS NULL";
    }

    /** Builds the WHERE clause shared by search() and the CSV export. */
    public static function filters(array $f): array
    {
        $where  = ['a.deleted_at IS NULL'];
        $params = [];

        /* The business unit, before anything a caller passed in. Not
           optional, and not a caller's job to remember. */
        $where[] = Sbu::where('a', $params);

        /* The product line (Cement Sheet / Dura Roof) the header switch
           is showing. '1=1' in a unit without lines. An explicit
           line_id filter can narrow further, never widen. */
        $where[] = CementSheetProductLine::sql('a');

        if (!empty($f['line_id']) && ($line = CementSheetProductLine::find($f['line_id']))) {
            $where[]  = 'a.line_id = ?';
            $params[] = $line['id'];
        }

        /* Role scoping is applied here and nowhere else, so no caller
           can forget it. */
        $scope = Auth::divisionScope();

        if ($scope !== null) {
            $where[]  = 'a.division_id = ?';
            $params[] = $scope;
        } elseif (($f['division_id'] ?? '') === 'none') {
            /* Activities that carry no division at all. Digital content and
               media buying are national by nature and never get one, so the
               dashboard's "No division" card needs a register view to open;
               without this the id cast to 0 and matched nothing. */
            $where[] = 'a.division_id IS NULL';
        } elseif (!empty($f['division_id'])) {
            $where[]  = 'a.division_id = ?';
            $params[] = (int)$f['division_id'];
        }

        if (!empty($f['activity_type_id'])) {
            $where[]  = 'a.activity_type_id = ?';
            $params[] = (int)$f['activity_type_id'];
        }

        if (!empty($f['territory_id'])) {
            $where[]  = 'a.territory_id = ?';
            $params[] = (int)$f['territory_id'];
        }

        if (!empty($f['owner_id'])) {
            $where[]  = 'a.owner_id = ?';
            $params[] = (int)$f['owner_id'];
        }

        if (!empty($f['status'])) {
            $where[]  = 'a.status = ?';
            $params[] = Validator::inSet($f['status'], self::STATUSES, 'Status');
        }

        if (!empty($f['from'])) {
            $where[]  = 'a.planned_date >= ?';
            $params[] = Validator::date($f['from'], 'From date');
        }

        if (!empty($f['to'])) {
            $where[]  = 'a.planned_date <= ?';
            $params[] = Validator::date($f['to'], 'To date');
        }

        /*
         * The rows one upload put here.
         *
         * After an import the page needs to show exactly what just
         * landed -- not "everything, sorted by planned date", which is
         * how a successful import of fifty rows dated last March looked
         * like nothing had happened at all.
         */
        if (!empty($f['import_batch_id'])) {
            $where[]  = 'a.import_batch_id = ?';
            $params[] = (int)$f['import_batch_id'];
        }

        /*
         * An explicit set of records.
         *
         * An older import's rows no longer carry its batch id -- a later
         * upload overwrites the column -- so the history panel asks
         * for them by id, from what import_rows recorded at the time.
         * Capped, because a filter is a WHERE clause and not a
         * way to post an unbounded list to the database.
         */
        if (!empty($f['ids'])) {
            $ids = array_slice(array_values(array_unique(array_filter(array_map(
                'intval',
                is_array($f['ids']) ? $f['ids'] : explode(',', (string)$f['ids'])
            )))), 0, 500);

            if ($ids) {
                $where[] = 'a.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                foreach ($ids as $id) {
                    $params[] = $id;
                }
            } else {
                /* An id list that resolves to nothing must return
                   nothing, never everything. */
                $where[] = '1 = 0';
            }
        }

        /*
         * The activity head's category: MEDIA, DIGITAL and so on.
         *
         * The Media page needs every figure on it scoped the same way.
         * Its channel table was already limited to MEDIA and DIGITAL
         * heads while its month-by-month chart read every activity in
         * the register, so the page showed Tk 0.00 spend above a graph
         * peaking at 18 lakh. Both now go through here.
         *
         * Values are checked against the enum rather than interpolated,
         * so this cannot become a way to write SQL through a query
         * string.
         */
        if (!empty($f['category'])) {
            $allowed = ['ENGAGEMENT', 'VISIBILITY', 'DIGITAL', 'MEDIA', 'TRADE', 'OTHER'];

            $wanted = array_values(array_intersect(
                $allowed,
                array_map(
                    static fn(string $c): string => strtoupper(trim($c)),
                    is_array($f['category'])
                        ? $f['category']
                        : explode(',', (string)$f['category'])
                )
            ));

            if ($wanted) {
                $where[] = 'a.activity_type_id IN (SELECT id FROM activity_types
                            WHERE category IN ('
                            . implode(',', array_fill(0, count($wanted), '?')) . '))';

                foreach ($wanted as $category) {
                    $params[] = $category;
                }
            } else {
                /* A category nobody recognises must return nothing, not
                   everything. */
                $where[] = '1 = 0';
            }
        }

        if (!empty($f['late'])) {
            $where[] = 'a.is_late = 1';
        }

        /* Quick views: still to do, done, and also on the asset register. */
        if (($f['stage'] ?? '') === 'done') {
            $where[] = "a.status IN ('COMPLETED','INSTALLED','PUBLISHED')";
        } elseif (($f['stage'] ?? '') === 'open') {
            $where[] = "a.status NOT IN ('COMPLETED','INSTALLED','PUBLISHED','CANCELLED')";
        }

        if (!empty($f['with_asset'])) {
            $where[] = 'EXISTS (SELECT 1 FROM assets ax WHERE ax.id = a.asset_id AND ax.deleted_at IS NULL)';
        }

        if (!empty($f['overdue'])) {
            $where[] = "a.executed_date IS NULL
                        AND a.status IN ('PLANNED','INITIATED','IN_PROGRESS','IN_DESIGN','SCHEDULED')
                        AND a.deadline IS NOT NULL
                        AND a.deadline < CURDATE()";
        }

        if (!empty($f['budget_head'])) {
            $where[]  = 'a.activity_type_id IN
                         (SELECT id FROM activity_types WHERE budget_head = ?)';
            $params[] = (string)$f['budget_head'];
        }

        if (!empty($f['q'])) {
            /*
             * Where the words actually are.
             *
             * This looked at the code, the title and the venue. The
             * seminar templates have no title column and no venue
             * column, so on every imported seminar all three were
             * empty and the row could not be found by typing anything
             * — "Tea Party" returned 5 records out of 74, because only
             * 5 happen to repeat it in the title. The other 66 carry it
             * in the segment, which nothing was looking at.
             *
             * The joined names are in here too, so a region or an
             * activity head can be typed straight into the box.
             */
            $columns = [
                'a.activity_code', 'a.title', 'a.location', 'a.segment',
                'a.remarks', 'a.next_action', 'a.legacy_id', 'a.owner_role',
                'a.topic', 'a.platform', 'a.content_type', 'a.campaign',
                'a.product_category',
            ];

            /*
             * The joined names are matched by subquery, not by joining.
             *
             * Eleven different places call this method — the register,
             * the CSV export, nine metrics queries — and each builds its
             * own FROM clause with its own joins. Naming t.name or
             * d.name directly here would work in whichever one I
             * happened to test and be a SQL error in the rest. A
             * condition that depends only on `a` is safe in all of them.
             */
            $joined = [
                'a.activity_type_id IN (SELECT id FROM activity_types
                                         WHERE name LIKE ? OR code LIKE ?)',
                'a.division_id  IN (SELECT id FROM divisions      WHERE name LIKE ?)',
                'a.territory_id IN (SELECT id FROM territories    WHERE name LIKE ?)',
                'a.owner_id     IN (SELECT id FROM staff          WHERE name LIKE ?)',
                'a.vendor_id    IN (SELECT id FROM vendors        WHERE name LIKE ?)',
                'a.trade_partner_id IN (SELECT id FROM trade_partners WHERE name LIKE ?)',
            ];

            $where[] = '(' . implode(' LIKE ? OR ', $columns) . ' LIKE ?'
                     . ' OR ' . implode(' OR ', $joined) . ')';

            $term = '%' . clean_text((string)$f['q']) . '%';

            /* 13 plain columns, then 7 placeholders across the subqueries
               (activity_types carries two). */
            $params = array_merge($params, array_fill(0, count($columns) + 7, $term));
        }

        return [implode(' AND ', $where), $params];
    }

    private static function type(int $id): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT * FROM activity_types
             WHERE id = ? AND sbu_id = ? AND status = 'ACTIVE' LIMIT 1"
        );
        $stmt->execute([$id, Sbu::id()]);

        $type = $stmt->fetch();

        if (!$type) {
            throw new RuntimeException('Unknown or inactive activity type.');
        }

        return $type;
    }

    /** PLB-RAJ-2026-0043 */
    private static function nextCode(
        PDO $pdo,
        string $typeCode,
        ?int $divisionId,
        string $plannedDate
    ): string {
        $short = strtoupper(substr(preg_replace('/[^A-Z0-9]/i', '', $typeCode), 0, 6));

        $divisionCode = 'NAT';

        if ($divisionId) {
            $stmt = $pdo->prepare('SELECT code FROM divisions WHERE id = ? AND sbu_id = ?');
            $stmt->execute([$divisionId, Sbu::id()]);
            $divisionCode = (string)($stmt->fetchColumn() ?: 'NAT');
        }

        /* The code carries the PLAN year, not the calendar year. On a
           July-to-June cycle an August seminar belongs to the following
           fiscal year, and a code that says otherwise would be wrong on
           every report it appears in. */
        $year   = CementSheetMetricsService::yearOf($plannedDate);
        $prefix = "$short-$divisionCode-$year";

        return next_sequence($pdo, 'activities', 'activity_code', $prefix);
    }

    private static function nullableAmount(mixed $value, string $name): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Validator::amount($value, $name);
    }

    /**
     * Size in square feet, bounded by the column that stores it.
     *
     * assets.size_sqft and activities.size_sqft are both DECIMAL(10,2), so
     * anything from 100,000,000 up overflows into SQLSTATE[22003] and a
     * 500 — the same way an out-of-range latitude used to lose a whole
     * asset. Checked here so the answer is a sentence naming the field,
     * not a server error.
     */
    private static function size(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $raw = str_replace([',', ' '], '', (string)$value);

        if (!is_numeric($raw)) {
            throw new InvalidArgumentException('Size in square feet must be a number.');
        }

        $n = (float)$raw;

        if (!is_finite($n) || $n < 0 || $n > 99999999.99) {
            throw new InvalidArgumentException('Size in square feet must be between 0 and 99,999,999.99.');
        }

        return round($n, 2);
    }

    /* ============================================================
       TOTALS FOR WHATEVER THE FILTERS SELECT

       The register shows fifty rows; a person who has typed "Tea
       Party" wants to know what ALL of it comes to. These add up every
       record the filters select, from the same WHERE clause as the
       list, the CSV and the summary, so the figures cannot drift from
       the rows they describe.
    ============================================================ */

    /**
     * The headline sums, by activity head.
     *
     * Quantity and spend follow the register's own rule: the actual
     * figure, and the plan only where nothing has been done yet, kept
     * as separate numbers so the two never blur into one.
     */
    public static function totals(array $f): array
    {
        [$where, $params] = self::filters($f);

        $unit = "COALESCE(NULLIF(TRIM(t.unit_label), ''), '')";
        $head = "COALESCE(t.name, 'Unknown')";

        $stmt = Database::pdo()->prepare(
            "SELECT {$head} AS head, {$unit} AS unit,
                    COUNT(*) AS records,
                    COALESCE(SUM(a.status IN ('COMPLETED','INSTALLED','PUBLISHED')), 0) AS done,
                    COALESCE(SUM(a.actual_quantity), 0) AS qty_done,
                    COALESCE(SUM(CASE WHEN a.actual_quantity IS NULL THEN a.planned_quantity END), 0) AS qty_plan,
                    COALESCE(SUM(a.actual_cost), 0) AS cost_done,
                    COALESCE(SUM(CASE WHEN a.actual_cost IS NULL THEN a.planned_cost END), 0) AS cost_plan,
                    COALESCE(SUM(CASE WHEN a.actual_quantity > 0 AND a.actual_cost IS NOT NULL
                                      THEN a.actual_quantity END), 0) AS pair_qty,
                    COALESCE(SUM(CASE WHEN a.actual_quantity > 0 AND a.actual_cost IS NOT NULL
                                      THEN a.actual_cost END), 0) AS pair_cost,
                    COALESCE(SUM(a.boost_amount), 0) AS boost_amount,
                    COALESCE(SUM(a.boost_reach), 0) AS boost_reach
               FROM activities a
               LEFT JOIN activity_types t ON t.id = a.activity_type_id
              WHERE {$where}
              GROUP BY {$head}, {$unit}
              ORDER BY records DESC, head"
        );
        $stmt->execute($params);

        $sum = [
            'records' => 0, 'done' => 0, 'qty_done' => 0.0, 'qty_plan' => 0.0,
            'cost_done' => 0.0, 'cost_plan' => 0.0, 'pair_qty' => 0.0, 'pair_cost' => 0.0,
            'boost_amount' => 0.0, 'boost_reach' => 0,
        ];
        $heads = [];
        $units = [];

        foreach ($stmt->fetchAll() as $r) {
            $row = [
                'head'      => (string)$r['head'],
                'unit'      => (string)$r['unit'],
                'records'   => (int)$r['records'],
                'done'      => (int)$r['done'],
                'qty_done'  => (float)$r['qty_done'],
                'qty_plan'  => (float)$r['qty_plan'],
                'cost_done' => (float)$r['cost_done'],
                'cost_plan' => (float)$r['cost_plan'],
            ];
            $heads[] = $row;

            foreach (['records', 'done'] as $k) {
                $sum[$k] += $row[$k];
            }
            foreach (['qty_done', 'qty_plan', 'cost_done', 'cost_plan'] as $k) {
                $sum[$k] += $row[$k];
            }
            $sum['pair_qty']     += (float)$r['pair_qty'];
            $sum['pair_cost']    += (float)$r['pair_cost'];
            $sum['boost_amount'] += (float)$r['boost_amount'];
            $sum['boost_reach']  += (int)$r['boost_reach'];

            if ($row['qty_done'] > 0 || $row['qty_plan'] > 0) {
                $units[$row['unit']] = true;
            }
        }

        foreach (['qty_done', 'qty_plan', 'cost_done', 'cost_plan', 'pair_qty', 'pair_cost', 'boost_amount'] as $k) {
            $sum[$k] = round($sum[$k], 2);
        }

        return $sum + [
            'heads'       => $heads,
            /* One unit for the whole view ("participants"), or several ("mixed"). */
            'mixed_units' => count($units) > 1,
            'unit'        => count($units) === 1 ? (string)array_key_first($units) : '',
        ];
    }

    /**
     * Every calculation behind the side panel.
     *
     * Work is split three ways, because that is how people read it:
     * EXECUTED (completed, installed, published -- the actual figures),
     * PLANNED (everything still to do -- the planned figures) and
     * CANCELLED (kept out of the total, shown so it is not a mystery).
     * Total is executed plus planned.
     *
     * Each breakdown is the same sums grouped a different way, so a
     * region's row and the head's row add up to the same headline.
     */
    public static function detail(array $f): array
    {
        [$where, $params] = self::filters($f);
        $pdo = Database::pdo();

        $done = "a.status IN ('COMPLETED','INSTALLED','PUBLISHED')";
        $open = "a.status NOT IN ('COMPLETED','INSTALLED','PUBLISHED','CANCELLED')";
        $canc = "a.status = 'CANCELLED'";

        $agg = "COUNT(*) AS records,
            COALESCE(SUM({$done}), 0) AS done_n,
            COALESCE(SUM({$open}), 0) AS open_n,
            COALESCE(SUM({$canc}), 0) AS cancelled_n,
            COALESCE(SUM(CASE WHEN {$done} THEN a.actual_quantity END), 0)   AS qty_done,
            COALESCE(SUM(CASE WHEN {$done} THEN a.planned_quantity END), 0)  AS qty_done_plan,
            COALESCE(SUM(CASE WHEN {$open} THEN a.planned_quantity END), 0)  AS qty_open,
            COALESCE(SUM(CASE WHEN {$done} THEN a.actual_cost END), 0)       AS cost_done,
            COALESCE(SUM(CASE WHEN {$done} AND a.actual_cost IS NOT NULL AND a.planned_cost IS NOT NULL
                              THEN a.planned_cost END), 0)                   AS cost_done_plan,
            COALESCE(SUM(CASE WHEN {$done} AND a.actual_cost IS NOT NULL AND a.planned_cost IS NOT NULL
                              THEN a.actual_cost END), 0)                    AS cost_done_vs,
            COALESCE(SUM(CASE WHEN {$open} THEN a.planned_cost END), 0)      AS cost_open,
            COALESCE(SUM(CASE WHEN {$open} THEN a.actual_cost END), 0)       AS spent_open,
            COALESCE(SUM(CASE WHEN {$canc} THEN a.planned_cost END), 0)      AS cost_cancelled,
            COALESCE(SUM(CASE WHEN {$canc} THEN a.actual_cost END), 0)       AS spent_cancelled,
            COALESCE(SUM(CASE WHEN {$done} AND a.actual_quantity > 0 AND a.actual_cost IS NOT NULL
                              THEN a.actual_quantity END), 0)                AS pair_qty,
            COALESCE(SUM(CASE WHEN {$done} AND a.actual_quantity > 0 AND a.actual_cost IS NOT NULL
                              THEN a.actual_cost END), 0)                    AS pair_cost,
            COALESCE(SUM(CASE WHEN {$done} AND a.is_late = 1 THEN 1 END), 0) AS late_n,
            COALESCE(SUM(CASE WHEN {$done} AND a.is_late = 1 THEN a.days_late END), 0) AS late_days";

        $money = ['qty_done', 'qty_done_plan', 'qty_open', 'cost_done', 'cost_done_plan', 'cost_done_vs', 'cost_open',
                  'spent_open', 'cost_cancelled', 'spent_cancelled', 'pair_qty', 'pair_cost'];
        $ints  = ['records', 'done_n', 'open_n', 'cancelled_n', 'late_n', 'late_days'];

        $clean = static function (array $r) use ($money, $ints): array {
            foreach ($ints as $k) {
                $r[$k] = (int)$r[$k];
            }
            foreach ($money as $k) {
                $r[$k] = round((float)$r[$k], 2);
            }
            $r['qty_total']  = round($r['qty_done'] + $r['qty_open'], 2);
            $r['cost_total'] = round($r['cost_done'] + $r['cost_open'], 2);
            return $r;
        };

        $group = static function (string $cols, string $join, string $groupBy, string $order) use ($pdo, $agg, $where, $params, $clean): array {
            $stmt = $pdo->prepare(
                "SELECT {$cols}, {$agg}
                   FROM activities a {$join}
                  WHERE {$where}
                  GROUP BY {$groupBy}
                  ORDER BY " . ($order === 'rank' ? 'records DESC' : $order)
            );
            $stmt->execute($params);

            $rows = array_map($clean, $stmt->fetchAll());

            /* Biggest spend first. Done here: MySQL will not sort by an expression over
               its own aggregate aliases. */
            if ($order === 'rank') {
                usort($rows, static fn(array $x, array $y): int
                    => [$y['cost_total'], $y['records']] <=> [$x['cost_total'], $x['records']]);
            }

            return $rows;
        };

        $rank = 'rank';

        $unitExpr = "COALESCE(NULLIF(TRIM(t.unit_label), ''), '')";
        $headExpr = "COALESCE(t.name, 'Unknown')";

        $byHead = $group(
            "{$headExpr} AS label, {$unitExpr} AS unit",
            'LEFT JOIN activity_types t ON t.id = a.activity_type_id',
            "{$headExpr}, {$unitExpr}",
            $rank
        );

        $byRegion = $group(
            "COALESCE(dv.name, 'No region') AS label",
            'LEFT JOIN divisions dv ON dv.id = a.division_id',
            "COALESCE(dv.name, 'No region')",
            $rank
        );

        $byStatus = $group('a.status AS label', '', 'a.status', 'records DESC');

        $monthExpr = "DATE_FORMAT(CASE WHEN {$done} THEN COALESCE(a.executed_date, a.planned_date)
                                       ELSE a.planned_date END, '%Y-%m')";
        $byMonth = array_values(array_filter(
            $group("COALESCE({$monthExpr}, 'No date') AS label", '', "COALESCE({$monthExpr}, 'No date')", 'label ASC'),
            static fn(array $r): bool => $r['records'] > 0
        ));

        /* The overall figures are the heads added up. */
        $all = array_fill_keys(array_merge($ints, $money), 0);
        $units = [];

        foreach ($byHead as $r) {
            foreach (array_keys($all) as $k) {
                $all[$k] += $r[$k];
            }
            if ($r['qty_done'] > 0 || $r['qty_open'] > 0) {
                $units[$r['unit']] = true;
            }
        }

        $all = $clean($all);
        $mixed = count($units) > 1;

        /* Like with like: only executed rows that had both a budget and an actual. */
        $all['variance']     = round($all['cost_done_vs'] - $all['cost_done_plan'], 2);
        $all['variance_pct'] = $all['cost_done_plan'] > 0
            ? round($all['variance'] / $all['cost_done_plan'] * 100, 1) : null;
        $all['cost_per_unit'] = !$mixed && $all['pair_qty'] > 0
            ? round($all['pair_cost'] / $all['pair_qty'], 2) : null;
        $all['cost_per_record'] = $all['done_n'] > 0 && $all['cost_done'] > 0
            ? round($all['cost_done'] / $all['done_n'], 2) : null;
        $all['avg_days_late'] = $all['late_n'] > 0 ? round($all['late_days'] / $all['late_n'], 1) : null;
        $all['mixed_units']  = $mixed;
        $all['unit']         = count($units) === 1 ? (string)array_key_first($units) : '';

        return [
            'overall'   => $all,
            'by_head'   => $byHead,
            'by_region' => $byRegion,
            'by_status' => $byStatus,
            'by_month'  => $byMonth,
        ];
    }
}