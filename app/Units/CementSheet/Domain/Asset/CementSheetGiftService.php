<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of GiftService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Asset\GiftService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetGiftService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to GiftService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Gift and merchandise management.
 *
 * "Where are the gifts going. Seminars all require. Factory stock for
 * items. In and out required."
 *
 * The design decision worth stating: stock on hand is NEVER stored. It
 * is the sum of the movement ledger, read through v_gift_stock. A
 * stored balance and its own history will eventually disagree, and when
 * they do there is no way to tell which one lied. Summing the ledger is
 * marginally slower and always correct.
 */
final class CementSheetGiftService
{
    /* ============================================================
       CATALOGUE
    ============================================================ */

    public static function items(bool $withStock = true): array
    {
        $stmt = Database::pdo()->prepare(
            $withStock
                /* The view carries no id, category or status. Without
                   them the stock table showed every category as blank
                   and the issue form posted an undefined item id. */
                ? 'SELECT v.*, g.id, g.category, g.status
                   FROM v_gift_stock v
                   JOIN gift_items g ON g.id = v.gift_item_id AND g.sbu_id = v.sbu_id
                   WHERE v.sbu_id = ? AND ' . CementSheetProductLine::sql('g') . ' ORDER BY v.name'
                : "SELECT * FROM gift_items
                   WHERE sbu_id = ? AND " . CementSheetProductLine::sql() . " AND status = 'ACTIVE' ORDER BY name"
        );
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }

    /**
     * The lots an item's stock is held in, for the items that have more
     * than one.
     *
     * The stock list shows one line per item, because 792 pans is what
     * the store holds. But those 792 were counted as 43 old ones at 310
     * and 749 new at 420, and a single line cannot say that. This is
     * that breakdown, and only for items where there is one to give.
     *
     * A lot's quantity is worked out exactly as the item's is -- the
     * movements, not the declared balance -- so the lots always add up
     * to the figure on the item's own row, whatever has moved since the
     * count. The rate is the one the lot was last counted at.
     *
     * @return array<int, array<int, array>> keyed by gift_item_id
     */
    public static function lots(): array
    {
        $sbu = Sbu::id();

        try {
            $stmt = Database::pdo()->prepare(
                "SELECT m.gift_item_id,
                        COALESCE(m.lot_ref, '') AS lot_ref,
                        COALESCE(SUM(CASE WHEN m.move_type = 'IN'  THEN m.quantity
                                          WHEN m.move_type = 'OUT' THEN -m.quantity
                                          ELSE 0 END), 0) AS qty_on_hand,
                        MAX(CASE WHEN m.balance_after IS NOT NULL THEN m.moved_on END) AS counted_on,
                        (SELECT s.unit_cost FROM gift_stock_moves s
                          WHERE s.sbu_id = ? AND s.gift_item_id = m.gift_item_id
                            AND COALESCE(s.lot_ref, '') = COALESCE(m.lot_ref, '')
                            AND s.balance_after IS NOT NULL
                          ORDER BY s.moved_on DESC, s.id DESC LIMIT 1) AS unit_cost,
                        (SELECT s.remarks FROM gift_stock_moves s
                          WHERE s.sbu_id = ? AND s.gift_item_id = m.gift_item_id
                            AND COALESCE(s.lot_ref, '') = COALESCE(m.lot_ref, '')
                            AND s.balance_after IS NOT NULL
                          ORDER BY s.moved_on DESC, s.id DESC LIMIT 1) AS note
                 FROM gift_stock_moves m
                 WHERE m.sbu_id = ?
                 GROUP BY m.gift_item_id, COALESCE(m.lot_ref, '')
                 ORDER BY m.gift_item_id, COALESCE(m.lot_ref, '')"
            );
            $stmt->execute([$sbu, $sbu, $sbu]);
            $rows = $stmt->fetchAll();
        } catch (Throwable $e) {
            /* Without database/011 there are no lots to show, and the
               stock list is exactly what it always was. */
            return [];
        }

        $byItem = [];

        foreach ($rows as $r) {
            $byItem[(int)$r['gift_item_id']][] = [
                'lot_ref'     => (string)$r['lot_ref'],
                'qty_on_hand' => (float)$r['qty_on_hand'],
                'unit_cost'   => $r['unit_cost'] === null ? null : (float)$r['unit_cost'],
                'counted_on'  => $r['counted_on'],
                'note'        => $r['note'],
            ];
        }

        /* One lot is not a breakdown; it is the row the person is
           already looking at. */
        return array_filter($byItem, static fn(array $l): bool => count($l) > 1);
    }

    public static function createItem(array $d): int
    {
        Validator::required($d, ['code', 'name']);

        /* Cement Sheet or Dura Roof: required in a unit with lines. */
        $lineId = CementSheetProductLine::forWrite($d['line_id'] ?? null, 'gift item');

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO gift_items (code, name, category, unit, unit_cost, reorder_level, line_id)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([
            strtoupper(trim((string)$d['code'])),
            clean_text((string)$d['name']),
            ($d['category'] ?? '') !== '' ? clean_text((string)$d['category']) : null,
            ($d['unit'] ?? '') !== '' ? clean_text((string)$d['unit']) : 'pcs',
            ($d['unit_cost'] ?? '') !== '' ? Validator::amount($d['unit_cost'], 'Unit cost') : null,
            ($d['reorder_level'] ?? '') !== ''
                ? Validator::amount($d['reorder_level'], 'Reorder level') : null,
            $lineId,
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('GIFT_ITEM_CREATE', 'gift_item', $id, ['code' => $d['code']]);

        return $id;
    }

    /** Edit an item's catalogue details. Partial: only keys sent. */
    public static function updateItem(int $id, array $d): void
    {
        $item = self::findItem($id);

        $columns = [];
        $params  = [];

        if (array_key_exists('code', $d)) {
            $code = strtoupper(trim((string)$d['code']));
            if ($code === '') {
                throw new InvalidArgumentException('An item needs a code.');
            }
            $dupe = Database::pdo()->prepare('SELECT id FROM gift_items WHERE sbu_id = ? AND code = ? AND id <> ?');
            $dupe->execute([Sbu::id(), $code, $id]);
            if ($dupe->fetchColumn()) {
                throw new InvalidArgumentException("Another item already uses the code $code.");
            }
            $columns[] = 'code = ?';
            $params[]  = $code;
        }

        /* Moving the item to the other product line. */
        if (array_key_exists('line_id', $d) && CementSheetProductLine::enabled()) {
            $columns[] = 'line_id = ?';
            $params[]  = CementSheetProductLine::forWrite($d['line_id'], 'gift item');
        }

        if (array_key_exists('name', $d)) {
            if (trim((string)$d['name']) === '') {
                throw new InvalidArgumentException('An item needs a name.');
            }
            $columns[] = 'name = ?';
            $params[]  = clean_text((string)$d['name']);
        }

        if (array_key_exists('category', $d)) {
            $columns[] = 'category = ?';
            $params[]  = trim((string)$d['category']) !== '' ? clean_text((string)$d['category']) : null;
        }

        if (array_key_exists('unit', $d)) {
            $columns[] = 'unit = ?';
            $params[]  = trim((string)$d['unit']) !== '' ? clean_text((string)$d['unit']) : 'pcs';
        }

        foreach (['unit_cost' => 'Unit cost', 'reorder_level' => 'Reorder level'] as $field => $label) {
            if (array_key_exists($field, $d)) {
                $columns[] = "$field = ?";
                $params[]  = ($d[$field] ?? '') !== '' ? Validator::amount($d[$field], $label) : null;
            }
        }

        if (array_key_exists('status', $d)) {
            $columns[] = 'status = ?';
            $params[]  = Validator::inSet($d['status'], ['ACTIVE', 'INACTIVE'], 'Status');
        }

        if (!$columns) {
            return;
        }

        $params[] = $id;
        $params[] = Sbu::id();

        Database::pdo()->prepare('UPDATE gift_items SET ' . implode(', ', $columns)
                                 . ' WHERE id = ? AND sbu_id = ?')->execute($params);

        Audit::log('GIFT_ITEM_UPDATE', 'gift_item', $id, [
            'code' => $item['code'], 'fields' => array_keys($d),
        ]);
    }

    /**
     * Delete an item.
     *
     * An item with movements is refused unless $withMoves is set, in
     * which case its whole ledger goes with it -- the stock figures for
     * that item then simply stop existing, rather than being left
     * pointing at nothing.
     */
    public static function deleteItem(int $id, bool $withMoves = false): void
    {
        $item = self::findItem($id);

        $count = Database::pdo()->prepare('SELECT COUNT(*) FROM gift_stock_moves WHERE gift_item_id = ? AND sbu_id = ?');
        $count->execute([$id, Sbu::id()]);
        $moves = (int)$count->fetchColumn();

        if ($moves > 0 && !$withMoves) {
            throw new RuntimeException(sprintf(
                '%s has %d stock movement%s. Delete those too, or mark the item inactive instead.',
                $item['name'], $moves, $moves === 1 ? '' : 's'
            ));
        }

        Database::tx(function (PDO $pdo) use ($id): void {
            $pdo->prepare('DELETE FROM gift_stock_moves WHERE gift_item_id = ? AND sbu_id = ?')
                ->execute([$id, Sbu::id()]);
            $pdo->prepare('DELETE FROM gift_items WHERE id = ? AND sbu_id = ?')
                ->execute([$id, Sbu::id()]);
        });

        Audit::log('GIFT_ITEM_DELETE', 'gift_item', $id, [
            'code' => $item['code'], 'name' => $item['name'], 'moves_deleted' => $moves,
        ]);
    }

    private static function findItem(int $id): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM gift_items WHERE id = ? AND sbu_id = ?');
        $stmt->execute([$id, Sbu::id()]);
        $item = $stmt->fetch();

        if (!$item) {
            throw new RuntimeException('Gift item not found.');
        }

        return $item;
    }

    /* ============================================================
       MOVEMENTS
    ============================================================ */

    public const MOVE_TYPES = ['IN', 'OUT', 'ADJUST'];

    /**
     * Record stock arriving from the factory, or going out to an event.
     *
     * An OUT is refused when it would drive the balance negative. That
     * is deliberate: a negative gift balance is not a state the
     * warehouse can be in, so it is a data-entry error every time, and
     * it is far cheaper to reject it now than to reconcile it later.
     */
    public static function move(array $d): int
    {
        Validator::required($d, ['gift_item_id', 'move_type', 'quantity', 'moved_on']);

        $itemId   = Validator::id($d['gift_item_id'], 'Gift item');
        $type     = Validator::inSet($d['move_type'], self::MOVE_TYPES, 'Movement type');
        $quantity = Validator::amount($d['quantity'], 'Quantity');
        $movedOn  = Validator::date($d['moved_on'], 'Movement date');

        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity must be greater than zero.');
        }

        if ($type === 'OUT' && empty($d['issued_to']) && empty($d['activity_id'])) {
            throw new InvalidArgumentException(
                'An issue must record where the gifts went — an activity, or a name.'
            );
        }

        return Database::tx(function (PDO $pdo) use ($d, $itemId, $type, $quantity, $movedOn): int {
            if ($type === 'OUT') {
                $stmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(CASE WHEN move_type = 'OUT' THEN -quantity
                                              ELSE quantity END), 0)
                     FROM gift_stock_moves
                     WHERE gift_item_id = ? AND sbu_id = ? FOR UPDATE"
                );
                $stmt->execute([$itemId, Sbu::id()]);

                $onHand = (float)$stmt->fetchColumn();

                if ($quantity > $onHand) {
                    throw new RuntimeException(sprintf(
                        'Only %s in stock; cannot issue %s.',
                        money($onHand), money($quantity)
                    ));
                }
            }

            $pdo->prepare(
                'INSERT INTO gift_stock_moves
                 (gift_item_id, move_type, quantity, unit_cost, moved_on, source,
                  activity_id, division_id, issued_to, reference, remarks, created_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $itemId,
                $type,
                $quantity,
                ($d['unit_cost'] ?? '') !== '' ? Validator::amount($d['unit_cost'], 'Unit cost') : null,
                $movedOn,
                ($d['source'] ?? '') !== '' ? clean_text((string)$d['source']) : null,
                Validator::optionalId($d['activity_id'] ?? null),
                Validator::optionalId($d['division_id'] ?? null),
                ($d['issued_to'] ?? '') !== '' ? clean_text((string)$d['issued_to']) : null,
                ($d['reference'] ?? '') !== '' ? clean_text((string)$d['reference']) : null,
                ($d['remarks'] ?? '') !== '' ? clean_text((string)$d['remarks']) : null,
                $_SESSION['user_id'] ?? null,
            ]);

            $id = (int)$pdo->lastInsertId();

            Audit::log('GIFT_MOVE', 'gift_stock_move', $id, [
                'item' => $itemId, 'type' => $type, 'qty' => $quantity,
            ]);

            return $id;
        });
    }

    /**
     * Correct a movement already on the ledger.
     *
     * The same rules as recording one: positive quantity, an issue says
     * where it went, and no change may leave the item with less than
     * nothing on hand.
     */
    public static function updateMove(int $id, array $d): void
    {
        $move = self::findMove($id);
        $row  = array_merge($move, array_intersect_key($d, array_flip([
            'gift_item_id', 'move_type', 'quantity', 'unit_cost', 'moved_on', 'source',
            'activity_id', 'division_id', 'issued_to', 'reference', 'remarks',
        ])));

        $itemId   = Validator::id($row['gift_item_id'], 'Gift item');
        $type     = Validator::inSet($row['move_type'], self::MOVE_TYPES, 'Movement type');
        $quantity = Validator::amount($row['quantity'], 'Quantity');
        $movedOn  = Validator::date((string)$row['moved_on'], 'Movement date');

        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity must be greater than zero.');
        }

        if ($type === 'OUT' && empty($row['issued_to']) && empty($row['activity_id'])) {
            throw new InvalidArgumentException('An issue must record where the gifts went — an activity, or a name.');
        }

        self::findItem($itemId);

        $text = static fn($v): ?string => ($v ?? '') !== '' ? clean_text((string)$v) : null;

        Database::tx(function (PDO $pdo) use ($id, $move, $row, $itemId, $type, $quantity, $movedOn, $text): void {
            $pdo->prepare(
                'UPDATE gift_stock_moves
                 SET gift_item_id = ?, move_type = ?, quantity = ?, unit_cost = ?, moved_on = ?,
                     source = ?, activity_id = ?, division_id = ?, issued_to = ?, reference = ?, remarks = ?
                 WHERE id = ? AND sbu_id = ?'
            )->execute([
                $itemId, $type, $quantity,
                ($row['unit_cost'] ?? '') !== '' && $row['unit_cost'] !== null
                    ? Validator::amount($row['unit_cost'], 'Unit cost') : null,
                $movedOn,
                $text($row['source']),
                Validator::optionalId($row['activity_id']),
                Validator::optionalId($row['division_id']),
                $text($row['issued_to']),
                $text($row['reference']),
                $text($row['remarks']),
                $id, Sbu::id(),
            ]);

            self::assertNotNegative($pdo, $itemId);

            if ((int)$move['gift_item_id'] !== $itemId) {
                self::assertNotNegative($pdo, (int)$move['gift_item_id']);
            }
        });

        Audit::log('GIFT_MOVE_UPDATE', 'gift_stock_move', $id, [
            'before' => ['item' => $move['gift_item_id'], 'type' => $move['move_type'], 'qty' => $move['quantity']],
            'after'  => ['item' => $itemId, 'type' => $type, 'qty' => $quantity],
        ]);
    }

    /** Remove a movement. Refused if it would leave negative stock. */
    public static function deleteMove(int $id): void
    {
        $move = self::findMove($id);

        Database::tx(function (PDO $pdo) use ($id, $move): void {
            $pdo->prepare('DELETE FROM gift_stock_moves WHERE id = ? AND sbu_id = ?')
                ->execute([$id, Sbu::id()]);

            self::assertNotNegative($pdo, (int)$move['gift_item_id']);
        });

        Audit::log('GIFT_MOVE_DELETE', 'gift_stock_move', $id, [
            'item' => $move['gift_item_id'], 'type' => $move['move_type'], 'qty' => $move['quantity'],
        ]);
    }

    private static function findMove(int $id): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM gift_stock_moves WHERE id = ? AND sbu_id = ?');
        $stmt->execute([$id, Sbu::id()]);
        $move = $stmt->fetch();

        if (!$move) {
            throw new RuntimeException('Stock movement not found.');
        }

        return $move;
    }

    /** Throws (rolling back the caller's transaction) if on-hand < 0. */
    private static function assertNotNegative(PDO $pdo, int $itemId): void
    {
        $stmt = $pdo->prepare(
            "SELECT g.name,
                    COALESCE(SUM(CASE m.move_type WHEN 'IN' THEN m.quantity
                                                  WHEN 'OUT' THEN -m.quantity END), 0) AS on_hand
             FROM gift_items g
             LEFT JOIN gift_stock_moves m ON m.gift_item_id = g.id AND m.sbu_id = g.sbu_id
             WHERE g.id = ? AND g.sbu_id = ?
             GROUP BY g.id, g.name"
        );
        $stmt->execute([$itemId, Sbu::id()]);
        $r = $stmt->fetch();

        if ($r && (float)$r['on_hand'] < 0) {
            throw new RuntimeException(sprintf(
                'That change would leave %s at %s on hand. Correct or remove the issues first.',
                $r['name'], money((float)$r['on_hand'])
            ));
        }
    }

    public static function moves(array $f = []): array
    {
        $where  = ['1=1'];
        $params = [];

        $where[] = Sbu::where('m', $params);
        $where[] = CementSheetProductLine::sql('g');

        $scope = Auth::divisionScope();

        if ($scope !== null) {
            $where[]  = '(m.division_id = ? OR m.division_id IS NULL)';
            $params[] = $scope;
        } elseif (!empty($f['division_id'])) {
            $where[]  = 'm.division_id = ?';
            $params[] = (int)$f['division_id'];
        }

        if (!empty($f['gift_item_id'])) {
            $where[]  = 'm.gift_item_id = ?';
            $params[] = (int)$f['gift_item_id'];
        }

        if (!empty($f['move_type'])) {
            $where[]  = 'm.move_type = ?';
            $params[] = Validator::inSet($f['move_type'], self::MOVE_TYPES, 'Movement type');
        }

        if (!empty($f['from'])) {
            $where[]  = 'm.moved_on >= ?';
            $params[] = Validator::date($f['from'], 'From date');
        }

        if (!empty($f['to'])) {
            $where[]  = 'm.moved_on <= ?';
            $params[] = Validator::date($f['to'], 'To date');
        }

        $stmt = Database::pdo()->prepare(
            'SELECT m.*, g.name AS item_name, g.code AS item_code, g.unit,
                    d.name AS division_name, a.activity_code, a.title AS activity_title,
                    u.full_name AS entered_by
             FROM gift_stock_moves m
             JOIN gift_items g       ON g.id = m.gift_item_id
             LEFT JOIN divisions d   ON d.id = m.division_id
             LEFT JOIN activities a  ON a.id = m.activity_id
             LEFT JOIN users u       ON u.id = m.created_by
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY m.moved_on DESC, m.id DESC
             LIMIT 500'
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Where the gifts actually went — the question the feedback asked
     * first, and the one a stock balance alone cannot answer.
     */
    public static function distribution(array $f = []): array
    {
        $params = [];
        $filter = '';

        $scope = Auth::divisionScope();

        if ($scope !== null) {
            $filter   = ' AND m.division_id = ?';
            $params[] = $scope;
        } elseif (!empty($f['division_id'])) {
            $filter   = ' AND m.division_id = ?';
            $params[] = (int)$f['division_id'];
        }

        $stmt = Database::pdo()->prepare(
            "SELECT COALESCE(d.name, 'Unassigned')      AS division_name,
                    g.name                              AS item_name,
                    SUM(m.quantity)                     AS quantity,
                    SUM(m.quantity * COALESCE(m.unit_cost, g.unit_cost, 0)) AS value,
                    COUNT(DISTINCT m.activity_id)       AS events
             FROM gift_stock_moves m
             JOIN gift_items g     ON g.id = m.gift_item_id
             LEFT JOIN divisions d ON d.id = m.division_id
             WHERE m.move_type = 'OUT' AND " . Sbu::sql('m') . ' AND ' . CementSheetProductLine::sql('g') . " $filter
             GROUP BY COALESCE(d.name, 'Unassigned'), g.name
             ORDER BY value DESC"
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /** Items at or below their reorder level. */
    public static function lowStock(): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM v_gift_stock
             WHERE sbu_id = ? AND ' . CementSheetProductLine::sql() . '
               AND reorder_level IS NOT NULL AND qty_on_hand <= reorder_level
             ORDER BY qty_on_hand'
        );
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }
}