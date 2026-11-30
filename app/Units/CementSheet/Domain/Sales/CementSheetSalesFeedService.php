<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of SalesFeedService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Sales\SalesFeedService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetSalesFeedService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to SalesFeedService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The sales feed: the retailing system PUSHES its data here.
 *
 * Three rules make a push feed trustworthy, and all three live here:
 *
 *   1. A resend is harmless. Every row is keyed by the sender's own id
 *      (order_id, mr_id, dealer_id ...) and written with an upsert, so a
 *      retry after a timeout updates the same row instead of counting
 *      the sale twice.
 *
 *   2. Receiving is only storing. A batch is validated, written and
 *      answered in well under a second. The monthly summaries the pages
 *      read are refreshed afterwards (refreshQueued), so a slow report
 *      can never make the sender time out and retry.
 *
 *   3. Everything is on record. Each batch — accepted, partly rejected
 *      or refused — is logged with its counts and the reason for every
 *      rejected row, so "the numbers look wrong" can always be traced
 *      to "it never arrived" or "it arrived like this".
 */
final class CementSheetSalesFeedService
{
    public const MAX_ROWS  = 1000;
    public const MAX_BYTES = 8 * 1024 * 1024;

    /**
     * What each entity accepts.
     *
     * Field names are the ones the sales API already uses
     * (retailer_info_id, product_quantity ...), so the sender can post
     * the objects it already builds. `in` lists every name a field
     * answers to.
     *
     * types: id (positive int), int, num, str, date, datetime, status
     */
    private const ENTITIES = [
        'orders' => [
            'table' => 'sales_order_lines',
            'key'   => 'order_id',
            'month' => 'order_date',
            'fields' => [
                'order_id'    => ['id',       true,  ['order_id']],
                'order_no'    => ['str40',    false, ['order_no']],
                'order_date'  => ['datetime', true,  ['order_date']],
                'dsm_id'      => ['int',      false, ['dsm_id']],
                'asm_id'      => ['int',      false, ['asm_id']],
                'base_id'     => ['int',      false, ['base_id']],
                'staff_id'    => ['int',      false, ['staff_id']],
                'item_id'     => ['int',      false, ['item_id']],
                'item_code'   => ['str40',    false, ['item_code']],
                'item_name'   => ['str255',   false, ['item_name']],
                'retailer_id' => ['int',      false, ['retailer_info_id', 'retailer_id']],
                'dealer_id'   => ['int',      false, ['dealer_id']],
                'quantity'    => ['num',      false, ['product_quantity', 'quantity']],
                'gross_price' => ['num',      false, ['gross_price']],
                'discount'    => ['num',      false, ['discount']],
                'discount_2'  => ['num',      false, ['discount_2']],
                'discount_3'  => ['num',      false, ['discount_3']],
                'sub_total'   => ['num',      true,  ['sub_total']],
                'status'      => ['status',   false, ['status']],
                'source_updated_at' => ['datetime', false, ['updated_at']],
            ],
        ],
        'money_receipts' => [
            'table' => 'sales_money_receipts',
            'key'   => 'mr_id',
            'month' => 'mr_date',
            'fields' => [
                'mr_id'     => ['id',     true,  ['mr_id', 'money_receipt_id', 'id']],
                'mr_no'     => ['str40',  false, ['mr_no', 'money_receipt_no']],
                'mr_date'   => ['date',   true,  ['mr_date', 'receipt_date', 'date']],
                'dealer_id' => ['int',    false, ['dealer_id']],
                'base_id'   => ['int',    false, ['base_id']],
                'asm_id'    => ['int',    false, ['asm_id']],
                'dsm_id'    => ['int',    false, ['dsm_id']],
                'staff_id'  => ['int',    false, ['staff_id']],
                'team'      => ['str40',  false, ['team', 'team_name']],
                'category'  => ['str60',  false, ['category']],
                'amount'    => ['num',    true,  ['amount']],
                'status'    => ['status', false, ['status']],
                'source_updated_at' => ['datetime', false, ['updated_at']],
            ],
        ],
        'dealers' => [
            'table' => 'sales_dealers',
            'key'   => 'dealer_id',
            'fields' => [
                'dealer_id'   => ['id',     true,  ['dealer_id', 'id']],
                'dealer_code' => ['str60',  false, ['dealer_code', 'code']],
                'name'        => ['str255', false, ['dealer_name', 'name']],
                'base_id'     => ['int',    false, ['base_id']],
                'district'    => ['str80',  false, ['district']],
                'thana'       => ['str80',  false, ['thana', 'upazila']],
                'address'     => ['str500', false, ['address']],
                'phone'       => ['str40',  false, ['phone', 'mobile']],
                'latitude'    => ['lat',    false, ['latitude', 'lat']],
                'longitude'   => ['lng',    false, ['longitude', 'lng', 'long']],
                'status'      => ['str20',  false, ['status']],
            ],
        ],
        'retailers' => [
            'table' => 'sales_retailers',
            'key'   => 'retailer_id',
            'fields' => [
                'retailer_id'   => ['id',     true,  ['retailer_info_id', 'retailer_id', 'id']],
                'retailer_code' => ['str60',  false, ['retailer_code', 'code']],
                'name'          => ['str255', false, ['retailer_name', 'shop_name', 'name']],
                'retailer_type' => ['str40',  false, ['retailer_type', 'type']],
                'dealer_id'     => ['int',    false, ['dealer_id']],
                'base_id'       => ['int',    false, ['base_id']],
                'district'      => ['str80',  false, ['district']],
                'thana'         => ['str80',  false, ['thana', 'upazila']],
                'address'       => ['str500', false, ['address']],
                'phone'         => ['str40',  false, ['phone', 'mobile']],
                'latitude'      => ['lat',    false, ['latitude', 'lat']],
                'longitude'     => ['lng',    false, ['longitude', 'lng', 'long']],
                'status'        => ['str20',  false, ['status']],
            ],
        ],
        'items' => [
            'table' => 'sales_items',
            'key'   => 'item_id',
            'fields' => [
                'item_id'    => ['id',     true,  ['item_id', 'id']],
                'item_code'  => ['str40',  false, ['item_code', 'code']],
                'item_name'  => ['str255', false, ['item_name', 'name']],
                'team'       => ['str40',  false, ['team', 'team_name']],
                'item_class' => ['str80',  false, ['class', 'item_class']],
                'sub_class'  => ['str80',  false, ['sub_class']],
                'unit_price' => ['num',    false, ['price', 'unit_price', 'gross_price']],
                'status'     => ['str20',  false, ['status']],
            ],
        ],
    ];

    /** Hierarchy entities share one table, told apart by level. */
    private const ORG = [
        'sales_heads' => 'SALES_HEAD',
        'dsms'        => 'DSM',
        'asms'        => 'ASM',
        'bases'       => 'BASE',
        'staff'       => 'STAFF',
    ];

    /** Shared normalisation for the trusted server-side pull worker. */
    public static function ingestFromCli(int $sbu, string $entity, array $rows): array
    {
        if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
        if (count($rows) > self::MAX_ROWS) throw new InvalidArgumentException('Batch too large');
        if (isset(self::ORG[$entity])) return self::storeOrg($sbu, self::ORG[$entity], $rows);
        if (!isset(self::ENTITIES[$entity])) throw new InvalidArgumentException('Unknown entity');
        return self::store($sbu, $entity, $rows);
    }

    public static function entities(): array
    {
        return array_merge(array_keys(self::ENTITIES), array_keys(self::ORG));
    }

    /* ============================================================
       KEYS
    ============================================================ */

    /**
     * @return array{id:int, key:string} The key is returned once and never stored.
     *
     * Keys have no expiry date. A key works until an admin revokes it.
     */
    public static function createKey(string $name, ?string $allowedIps = null): array
    {
        $name = trim($name);

        if ($name === '') {
            throw new InvalidArgumentException('Give the key a name, e.g. "Retailing system".');
        }

        /* Keys belong to one operating unit. Head Office has no sales of its
           own, so a key made there would send rows that belong to nobody. */
        if (Sbu::isGroup()) {
            throw new InvalidArgumentException('Head Office has no sales of its own. Create the key from the business unit whose sales it will send.');
        }

        $key = 'a1mk_' . bin2hex(random_bytes(24));

        Database::pdo()->prepare(
            'INSERT INTO sales_feed_keys (sbu_id, name, key_prefix, key_hash, allowed_ips, created_by)
             VALUES (?,?,?,?,?,?)'
        )->execute([
            Sbu::id(), mb_substr($name, 0, 120), substr($key, 0, 12), hash('sha256', $key),
            self::cleanIps($allowedIps), $_SESSION['user_id'] ?? null,
        ]);

        $id = (int)Database::pdo()->lastInsertId();
        Audit::log('SALES_FEED_KEY_CREATE', 'sales_feed_key', $id, ['name' => $name]);

        return ['id' => $id, 'key' => $key];
    }

    public static function revokeKey(int $id): void
    {
        $stmt = Database::pdo()->prepare(
            "UPDATE sales_feed_keys SET status = 'REVOKED', revoked_at = NOW()
             WHERE id = ? AND sbu_id = ? AND status = 'ACTIVE'"
        );
        $stmt->execute([$id, Sbu::id()]);

        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('Key not found or already revoked.');
        }

        Audit::log('SALES_FEED_KEY_REVOKE', 'sales_feed_key', $id);
    }

    public static function keys(): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT id, name, key_prefix, allowed_ips, status, last_used_at, last_ip, created_at, revoked_at
             FROM sales_feed_keys WHERE sbu_id = ? ORDER BY status, created_at DESC'
        );
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }

    private static function cleanIps(?string $ips): ?string
    {
        $list = array_values(array_filter(array_map('trim', explode(',', (string)$ips)), static fn($v) => $v !== ''));
        foreach ($list as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) throw new InvalidArgumentException('Invalid allowed IP address');
        }
        return $list ? implode(',', $list) : null;
    }

    /** The key row for a presented key, or null. */
    public static function authenticate(string $presented, string $ip): ?array
    {
        if (!preg_match('/^a1mk_[a-f0-9]{48}$/', $presented)) {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT * FROM sales_feed_keys WHERE key_hash = ? AND status = 'ACTIVE' LIMIT 1"
        );
        $stmt->execute([hash('sha256', $presented)]);
        $key = $stmt->fetch();

        if (!$key) {
            return null;
        }

        if ($key['allowed_ips'] && !in_array($ip, explode(',', (string)$key['allowed_ips']), true)) {
            return null;
        }

        return $key;
    }

    /* ============================================================
       RECEIVING
    ============================================================ */

    /**
     * Handle one POST. Returns [httpStatus, responseBody].
     *
     * Status codes are chosen for the sender's retry logic:
     *   200  stored (some rows may still be listed as rejected — do not resend those unchanged)
     *   400  the request itself is malformed — fix, do not retry as is
     *   401  missing or wrong key — do not retry
     *   404  unknown entity
     *   413  too many rows or too large — split and resend
     *   500  our fault — retry later
     */
    public static function receive(string $entity, string $presentedKey, string $body, string $ip, ?string $clientBatchId): array
    {
        $started = microtime(true);
        $bytes   = strlen($body);
        $key     = null;

        $finish = static function (int $status, array $out, array $counts = []) use (
            &$key, $entity, $clientBatchId, $bytes, $started, $ip
        ): array {
            $ms = (int)round((microtime(true) - $started) * 1000);

            try {
                Database::pdo()->prepare(
                    'INSERT INTO sales_feed_batches
                     (sbu_id, key_id, entity, client_batch_id, http_status, received, inserted, updated,
                      rejected, errors, message, payload_bytes, duration_ms, remote_ip)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
                )->execute([
                    $key['sbu_id'] ?? null, $key['id'] ?? null, mb_substr($entity, 0, 40),
                    $clientBatchId, $status,
                    $counts['received'] ?? 0, $counts['inserted'] ?? 0, $counts['updated'] ?? 0,
                    $counts['rejected'] ?? 0,
                    !empty($out['errors']) ? json_encode(array_slice($out['errors'], 0, 200)) : null,
                    isset($out['message']) ? mb_substr((string)$out['message'], 0, 255) : null,
                    $bytes, $ms, $ip,
                ]);
                $out['batch_id'] = (int)Database::pdo()->lastInsertId();
            } catch (Throwable $e) {
                /* Logging must never turn a stored batch into a failure. */
            }

            $out['duration_ms'] = $ms;

            return [$status, $out];
        };

        $key = self::authenticate($presentedKey, $ip);

        if (!$key) {
            return $finish(401, ['ok' => false, 'message' => 'Missing, wrong or revoked API key.']);
        }

        Database::pdo()->prepare('UPDATE sales_feed_keys SET last_used_at = NOW(), last_ip = ? WHERE id = ?')
            ->execute([$ip, $key['id']]);

        if (!isset(self::ENTITIES[$entity]) && !isset(self::ORG[$entity])) {
            return $finish(404, ['ok' => false,
                'message' => 'Unknown entity. Use one of: ' . implode(', ', self::entities())]);
        }

        /* The same X-Batch-Id twice: answer with what the first one did. */
        if ($clientBatchId !== null && $clientBatchId !== '') {
            $stmt = Database::pdo()->prepare(
                'SELECT id, received, inserted, updated, rejected, errors FROM sales_feed_batches
                 WHERE sbu_id = ? AND entity = ? AND client_batch_id = ? AND http_status = 200
                 ORDER BY id LIMIT 1'
            );
            $stmt->execute([$key['sbu_id'], $entity, $clientBatchId]);

            if ($prev = $stmt->fetch()) {
                return [200, [
                    'ok' => true, 'duplicate' => true, 'batch_id' => (int)$prev['id'],
                    'received' => (int)$prev['received'], 'inserted' => (int)$prev['inserted'],
                    'updated' => (int)$prev['updated'], 'rejected' => (int)$prev['rejected'],
                    'errors' => $prev['errors'] ? json_decode((string)$prev['errors'], true) : [],
                    'message' => 'This X-Batch-Id was already stored; nothing was written again.',
                ]];
            }
        }

        if ($bytes > self::MAX_BYTES) {
            return $finish(413, ['ok' => false, 'message' => 'Body larger than 8 MB. Send smaller batches.']);
        }

        $json = json_decode($body, true);
        $rows = is_array($json) ? ($json['rows'] ?? (array_is_list($json) ? $json : ($json['data'] ?? null))) : null;

        if (!is_array($rows)) {
            return $finish(400, ['ok' => false,
                'message' => 'Body must be JSON: {"rows": [ ... ]}' . (json_last_error() ? ' (' . json_last_error_msg() . ')' : '')]);
        }

        if (count($rows) > self::MAX_ROWS) {
            return $finish(413, ['ok' => false,
                'message' => 'At most ' . self::MAX_ROWS . ' rows per request; this had ' . count($rows) . '.']);
        }

        $sbu = (int)$key['sbu_id'];

        try {
            $result = isset(self::ORG[$entity])
                ? self::storeOrg($sbu, self::ORG[$entity], $rows)
                : self::store($sbu, $entity, $rows);
        } catch (InvalidArgumentException $e) {
            return $finish(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            error_log('Sales feed store failed: ' . $e->getMessage());

            return $finish(500, ['ok' => false,
                'message' => 'Could not store the batch. Nothing was written; retry later.']);
        }

        return $finish(200, ['ok' => true] + $result, $result);
    }

    /** Validate one value against its type. Throws with a readable reason. */
    private static function cast(mixed $v, string $type, string $field): mixed
    {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return null;
        }

        if (is_array($v)) {
            throw new InvalidArgumentException("$field must be a single value");
        }

        $s = trim((string)$v);

        switch ($type) {
            case 'id':
            case 'int':
                if (!preg_match('/^\d{1,19}$/', $s) || ($type === 'id' && (int)$s <= 0)) {
                    throw new InvalidArgumentException("$field must be a whole number");
                }
                return (int)$s;
            case 'num':
            case 'lat':
            case 'lng':
                $s = str_replace(',', '', $s);
                if (!is_numeric($s)) {
                    throw new InvalidArgumentException("$field must be a number");
                }
                $n = (float)$s;
                if ($type === 'lat' && ($n < -90 || $n > 90))  { return null; }
                if ($type === 'lng' && ($n < -180 || $n > 180)) { return null; }
                return $n;
            case 'date':
            case 'datetime':
                $d = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $s)
                    ?: DateTimeImmutable::createFromFormat('Y-m-d', $s);
                if (!$d || $d->format('Y') < 2000 || $d->format('Y') > 2100) {
                    throw new InvalidArgumentException("$field must be YYYY-MM-DD" . ($type === 'datetime' ? ' or YYYY-MM-DD HH:MM:SS' : ''));
                }
                return $d->format($type === 'date' ? 'Y-m-d' : (strlen($s) > 10 ? 'Y-m-d H:i:s' : 'Y-m-d 00:00:00'));
            case 'status':
                $u = strtoupper($s);
                return match (true) {
                    in_array($u, ['CANCELLED', 'CANCELED', 'CANCEL', 'VOID', 'DELETED', '0'], true) => 'CANCELLED',
                    in_array($u, ['RETURNED', 'RETURN'], true) => 'RETURNED',
                    default => 'ACTIVE',
                };
            default:
                $len = (int)substr($type, 3);
                return mb_substr($s, 0, $len);
        }
    }

    /** Map and validate a batch of raw rows. @return array{0:array,1:array} good rows, errors */
    private static function normalise(array $spec, array $rows): array
    {
        $good = [];
        $errors = [];
        $keyField = $spec['key'];

        foreach ($rows as $i => $raw) {
            if (!is_array($raw)) {
                $errors[] = ['index' => $i, 'id' => null, 'message' => 'Row is not an object'];
                continue;
            }

            $row = [];
            $extra = $raw;

            try {
                foreach ($spec['fields'] as $col => [$type, $required, $names]) {
                    $value = null;
                    foreach ($names as $n) {
                        if (array_key_exists($n, $raw)) {
                            $value = $raw[$n];
                            unset($extra[$n]);
                            break;
                        }
                    }

                    $row[$col] = self::cast($value, $type, $names[0]);

                    if ($required && $row[$col] === null) {
                        throw new InvalidArgumentException($names[0] . ' is required');
                    }
                }
            } catch (InvalidArgumentException $e) {
                $errors[] = ['index' => $i, 'id' => $raw[$spec['fields'][$keyField][2][0]] ?? null,
                             'message' => $e->getMessage()];
                continue;
            }

            if (array_key_exists('attrs', self::columnsOf($spec)) && $extra) {
                $row['attrs'] = json_encode($extra, JSON_UNESCAPED_UNICODE);
            }

            if (isset($good[$row[$keyField]])) {
                throw new InvalidArgumentException('Duplicate stable row ID in one batch. Orders require a line-level ID, not a shared memo/header ID.');
            }
            $good[$row[$keyField]] = $row;
        }

        return [array_values($good), $errors];
    }

    private static function columnsOf(array $spec): array
    {
        return in_array($spec['table'], ['sales_dealers', 'sales_retailers', 'sales_items'], true)
            ? ['attrs' => true] : [];
    }

    private static function store(int $sbu, string $entity, array $rows): array
    {
        $spec = self::ENTITIES[$entity];
        [$good, $errors] = self::normalise($spec, $rows);

        $counts = ['received' => count($rows), 'inserted' => 0, 'updated' => 0,
                   'rejected' => count($rows) - count($good), 'errors' => $errors];

        if (!$good) {
            return $counts;
        }

        $pdo    = Database::pdo();
        $table  = $spec['table'];
        $keyCol = $spec['key'];
        $cols   = array_keys($good[0]);
        $ids    = array_column($good, $keyCol);

        Database::tx(function (PDO $pdo) use ($sbu, $spec, $table, $keyCol, $cols, $good, $ids, &$counts): void {
            /* Which rows exist already, and the month each one sat in —
               a corrected date moves a sale between months, and both
               months' summaries need refreshing. */
            $months   = [];
            $existing = [];

            foreach (array_chunk($ids, 500) as $chunk) {
                $sql = 'SELECT ' . $keyCol . (isset($spec['month']) ? ', ' . $spec['month'] : '')
                     . " FROM $table WHERE sbu_id = ? AND $keyCol IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')';
                $stmt = $pdo->prepare($sql);
                $stmt->execute(array_merge([$sbu], $chunk));

                foreach ($stmt->fetchAll() as $r) {
                    $existing[(string)$r[$keyCol]] = true;
                    if (isset($spec['month'])) {
                        $months[substr((string)$r[$spec['month']], 0, 7) . '-01'] = true;
                    }
                }
            }

            $allCols = array_merge(['sbu_id'], $cols);

            /* A field left out of a row keeps what is stored, so a short
               "cancel this order" row does not wipe the dealer, item and
               quantity off it. */
            $updates = implode(', ', array_map(
                static fn($c) => "$c = COALESCE(VALUES($c), $c)", $cols
            ));
            $place = '(' . implode(',', array_fill(0, count($allCols), '?')) . ')';

            foreach (array_chunk($good, 250) as $chunk) {
                $params = [];

                foreach ($chunk as $row) {
                    $params[] = $sbu;
                    foreach ($cols as $c) {
                        $params[] = $row[$c];
                    }
                    if (isset($spec['month'])) {
                        $months[substr((string)$row[$spec['month']], 0, 7) . '-01'] = true;
                    }
                }

                $pdo->prepare(
                    "INSERT INTO $table (" . implode(',', $allCols) . ') VALUES '
                    . implode(',', array_fill(0, count($chunk), $place))
                    . " ON DUPLICATE KEY UPDATE $updates"
                )->execute($params);
            }

            $counts['updated']  = count($existing);
            $counts['inserted'] = count($good) - count($existing);

            if ($months) {
                self::queue($pdo, $sbu, array_keys($months));
            }

            /* Items decide the team a sale counts under: a changed item
               means every month may have moved. */
            if ($table === 'sales_items') {
                $pdo->prepare(
                    'INSERT IGNORE INTO sales_refresh_queue (sbu_id, month_start)
                     SELECT DISTINCT sbu_id, month_start FROM sales_month_base WHERE sbu_id = ?'
                )->execute([$sbu]);
            }
        });

        return $counts;
    }

    private static function storeOrg(int $sbu, string $level, array $rows): array
    {
        $spec = [
            'key' => 'ext_id',
            'table' => 'sales_org',
            'fields' => [
                'ext_id'    => ['id',     true,  ['id', 'sales_head_id', 'dsm_id', 'asm_id', 'base_id', 'staff_id']],
                'code'      => ['str60',  false, ['code', 'staff_code', 'base_code']],
                'name'      => ['str180', false, ['name', 'staff_name', 'base_name', 'dsm_name', 'asm_name']],
                'parent_id' => ['int',    false, ['parent_id', 'sales_head_id_parent', 'dsm_id_parent', 'asm_id_parent']],
                'status'    => ['str20',  false, ['status']],
            ],
        ];

        /* A base's parent is its ASM, an ASM's its DSM ... */
        $parentField = ['DSM' => 'sales_head_id', 'ASM' => 'dsm_id', 'BASE' => 'asm_id', 'STAFF' => 'base_id'][$level] ?? null;
        $ownField    = ['SALES_HEAD' => 'sales_head_id', 'DSM' => 'dsm_id', 'ASM' => 'asm_id', 'BASE' => 'base_id', 'STAFF' => 'staff_id'][$level];

        $mapped = [];
        foreach ($rows as $r) {
            if (is_array($r)) {
                $r['id'] ??= $r[$ownField] ?? null;
                if ($parentField && !isset($r['parent_id']) && isset($r[$parentField]) && $parentField !== $ownField) {
                    $r['parent_id'] = $r[$parentField];
                }
                unset($r[$ownField]);
            }
            $mapped[] = $r;
        }

        [$good, $errors] = self::normalise($spec, $mapped);

        $counts = ['received' => count($rows), 'inserted' => 0, 'updated' => 0,
                   'rejected' => count($rows) - count($good), 'errors' => $errors];

        if (!$good) {
            return $counts;
        }

        Database::tx(function (PDO $pdo) use ($sbu, $level, $good, &$counts): void {
            $ids  = array_column($good, 'ext_id');
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM sales_org WHERE sbu_id = ? AND level = ? AND ext_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')'
            );
            $stmt->execute(array_merge([$sbu, $level], $ids));
            $existing = (int)$stmt->fetchColumn();

            foreach (array_chunk($good, 250) as $chunk) {
                $params = [];
                foreach ($chunk as $r) {
                    array_push($params, $sbu, $level, $r['ext_id'], $r['code'], $r['name'], $r['parent_id'], $r['status']);
                }

                $pdo->prepare(
                    'INSERT INTO sales_org (sbu_id, level, ext_id, code, name, parent_id, status) VALUES '
                    . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?)'))
                    . ' ON DUPLICATE KEY UPDATE code = VALUES(code), name = VALUES(name),
                        parent_id = VALUES(parent_id), status = VALUES(status)'
                )->execute($params);
            }

            $counts['updated']  = $existing;
            $counts['inserted'] = count($good) - $existing;
        });

        return $counts;
    }

    private static function queue(PDO $pdo, int $sbu, array $months): void
    {
        foreach (array_chunk($months, 200) as $chunk) {
            $params = [];
            foreach ($chunk as $m) {
                array_push($params, $sbu, $m);
            }

            $pdo->prepare(
                'INSERT IGNORE INTO sales_refresh_queue (sbu_id, month_start) VALUES '
                . implode(',', array_fill(0, count($chunk), '(?,?)'))
            )->execute($params);
        }
    }

    /* ============================================================
       SUMMARIES
    ============================================================ */

    /**
     * Rebuild the monthly summaries for every queued month.
     *
     * Run by cron every few minutes, and straight after a batch once the
     * sender has had its answer. Each month is rebuilt whole inside one
     * transaction, so a page never reads half a month.
     *
     * @return array{months:int, ms:int}
     */
    public static function refreshQueued(int $limit = 36, ?int $sbu = null): array
    {
        $started = microtime(true);
        $pdo     = Database::pdo();

        $stmt = $pdo->prepare('SELECT sbu_id, month_start FROM sales_refresh_queue'
            . ($sbu === null ? '' : ' WHERE sbu_id = ?') . ' ORDER BY queued_at LIMIT ' . max(1, $limit));
        $stmt->execute($sbu === null ? [] : [$sbu]);
        $rows = $stmt->fetchAll();

        foreach ($rows as $r) {
            self::refreshMonth((int)$r['sbu_id'], (string)$r['month_start']);
        }

        return ['months' => count($rows), 'ms' => (int)round((microtime(true) - $started) * 1000)];
    }

    public static function refreshMonth(int $sbu, string $monthStart): void
    {
        $from = (new DateTimeImmutable($monthStart))->format('Y-m-01');
        $to   = (new DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');

        Database::tx(function (PDO $pdo) use ($sbu, $from, $to): void {
            /* Take this month off the queue first. If a batch for it
               lands while we are rebuilding, it queues the month again
               and the next run picks up its rows. */
            $pdo->prepare('DELETE FROM sales_refresh_queue WHERE sbu_id = ? AND month_start = ?')
                ->execute([$sbu, $from]);

            $pdo->prepare('DELETE FROM sales_month_base WHERE sbu_id = ? AND month_start = ?')->execute([$sbu, $from]);
            $pdo->prepare('DELETE FROM sales_month_outlet WHERE sbu_id = ? AND month_start = ?')->execute([$sbu, $from]);
            $pdo->prepare('DELETE FROM sales_month_dealer WHERE sbu_id = ? AND month_start = ?')->execute([$sbu, $from]);

            /* Orders by base and team. Cancelled and returned lines are
               excluded: they were never sales. */
            $pdo->prepare(
                "INSERT INTO sales_month_base
                   (sbu_id, month_start, base_id, asm_id, dsm_id, team, order_value, order_qty, order_lines, orders, retailers, dealers)
                 SELECT o.sbu_id, ?, COALESCE(o.base_id, 0), MAX(o.asm_id), MAX(o.dsm_id), COALESCE(i.team, ''),
                        SUM(o.sub_total), SUM(o.quantity), COUNT(*),
                        COUNT(DISTINCT o.order_no), COUNT(DISTINCT o.retailer_id), COUNT(DISTINCT o.dealer_id)
                 FROM sales_order_lines o
                 LEFT JOIN sales_items i ON i.sbu_id = o.sbu_id AND i.item_id = o.item_id
                 WHERE o.sbu_id = ? AND o.order_day BETWEEN ? AND ? AND (o.status IS NULL OR o.status = 'ACTIVE')
                 GROUP BY o.sbu_id, COALESCE(o.base_id, 0), COALESCE(i.team, '')"
            )->execute([$from, $sbu, $from, $to]);

            /* Collections by base and team, merged into the same rows. */
            $pdo->prepare(
                "INSERT INTO sales_month_base (sbu_id, month_start, base_id, team, collection)
                 SELECT m.sbu_id, ?, COALESCE(m.base_id, 0), COALESCE(m.team, ''), SUM(m.amount)
                 FROM sales_money_receipts m
                 WHERE m.sbu_id = ? AND m.mr_date BETWEEN ? AND ? AND (m.status IS NULL OR m.status = 'ACTIVE')
                 GROUP BY m.sbu_id, COALESCE(m.base_id, 0), COALESCE(m.team, '')
                 ON DUPLICATE KEY UPDATE collection = VALUES(collection)"
            )->execute([$from, $sbu, $from, $to]);

            /* Per dealer and team, for the Sales Data drill-down. */
            $pdo->prepare(
                "INSERT INTO sales_month_dealer (sbu_id, month_start, dealer_id, team, base_id, order_value, order_lines, retailers)
                 SELECT o.sbu_id, ?, COALESCE(o.dealer_id, 0), COALESCE(i.team, ''),
                        MAX(COALESCE(o.base_id, 0)), SUM(o.sub_total), COUNT(*), COUNT(DISTINCT o.retailer_id)
                 FROM sales_order_lines o
                 LEFT JOIN sales_items i ON i.sbu_id = o.sbu_id AND i.item_id = o.item_id
                 WHERE o.sbu_id = ? AND o.order_day BETWEEN ? AND ? AND (o.status IS NULL OR o.status = 'ACTIVE')
                 GROUP BY o.sbu_id, COALESCE(o.dealer_id, 0), COALESCE(i.team, '')"
            )->execute([$from, $sbu, $from, $to]);

            /* Per outlet, for cohorts: a seminar's retailers and dealers. */
            $pdo->prepare(
                "INSERT INTO sales_month_outlet (sbu_id, month_start, retailer_id, dealer_id, base_id, order_value, order_lines)
                 SELECT o.sbu_id, ?, COALESCE(o.retailer_id, 0), COALESCE(o.dealer_id, 0),
                        MAX(COALESCE(o.base_id, 0)), SUM(o.sub_total), COUNT(*)
                 FROM sales_order_lines o
                 WHERE o.sbu_id = ? AND o.order_day BETWEEN ? AND ? AND (o.status IS NULL OR o.status = 'ACTIVE')
                 GROUP BY o.sbu_id, COALESCE(o.retailer_id, 0), COALESCE(o.dealer_id, 0)"
            )->execute([$from, $sbu, $from, $to]);
        });
    }

    /* ============================================================
       MONITORING
    ============================================================ */

    /** What the Sales Feed page shows. */
    public static function status(): array
    {
        $pdo = Database::pdo();
        $sbu = Sbu::id();

        $stmt = $pdo->prepare(
            "SELECT entity,
                    MAX(received_at) AS last_batch,
                    MAX(CASE WHEN http_status = 200 THEN received_at END) AS last_ok,
                    SUM(received_at >= NOW() - INTERVAL 1 DAY AND http_status = 200) AS batches_24h,
                    SUM(CASE WHEN received_at >= NOW() - INTERVAL 1 DAY THEN received END) AS rows_24h,
                    SUM(CASE WHEN received_at >= NOW() - INTERVAL 1 DAY THEN rejected END) AS rejected_24h,
                    SUM(received_at >= NOW() - INTERVAL 1 DAY AND http_status <> 200) AS failed_24h
             FROM sales_feed_batches WHERE sbu_id = ? GROUP BY entity"
        );
        $stmt->execute([$sbu]);
        $byEntity = [];
        foreach ($stmt->fetchAll() as $r) {
            $byEntity[$r['entity']] = $r;
        }

        $count = static function (string $sql) use ($pdo, $sbu): int {
            $s = $pdo->prepare($sql);
            $s->execute([$sbu]);
            return (int)$s->fetchColumn();
        };

        $stmt = $pdo->prepare(
            "SELECT MIN(order_day) AS first_day, MAX(order_date) AS last_order FROM sales_order_lines WHERE sbu_id = ?"
        );
        $stmt->execute([$sbu]);
        $span = $stmt->fetch() ?: [];

        $entities = [];
        foreach (self::entities() as $e) {
            $entities[] = ['entity' => $e] + ($byEntity[$e] ?? [
                'last_batch' => null, 'last_ok' => null, 'batches_24h' => 0,
                'rows_24h' => 0, 'rejected_24h' => 0, 'failed_24h' => 0,
            ]);
        }

        $lastOrders = $byEntity['orders']['last_ok'] ?? null;

        return [
            'entities'   => $entities,
            'stored'     => [
                'order_lines'    => $count('SELECT COUNT(*) FROM sales_order_lines WHERE sbu_id = ?'),
                'money_receipts' => $count('SELECT COUNT(*) FROM sales_money_receipts WHERE sbu_id = ?'),
                'dealers'        => $count('SELECT COUNT(*) FROM sales_dealers WHERE sbu_id = ?'),
                'retailers'      => $count('SELECT COUNT(*) FROM sales_retailers WHERE sbu_id = ?'),
                'items'          => $count('SELECT COUNT(*) FROM sales_items WHERE sbu_id = ?'),
                'org'            => $count('SELECT COUNT(*) FROM sales_org WHERE sbu_id = ?'),
                'first_day'      => $span['first_day'] ?? null,
                'last_order'     => $span['last_order'] ?? null,
            ],
            'queued_months' => $count('SELECT COUNT(*) FROM sales_refresh_queue WHERE sbu_id = ?'),
            /* The safety net: a feed that went quiet is flagged here,
               because the sender will not tell us it stopped. */
            'stale'      => $lastOrders === null || strtotime((string)$lastOrders) < time() - 26 * 3600,
            'last_orders_batch' => $lastOrders,
            'keys'       => self::keys(),
        ];
    }

    public static function batches(array $f = []): array
    {
        $where  = ['sbu_id = ?'];
        $params = [Sbu::id()];

        if (!empty($f['entity'])) {
            $where[]  = 'entity = ?';
            $params[] = (string)$f['entity'];
        }

        if (!empty($f['problems'])) {
            $where[] = '(http_status <> 200 OR rejected > 0)';
        }

        $stmt = Database::pdo()->prepare(
            'SELECT id, key_id, entity, client_batch_id, http_status, received, inserted, updated, rejected,
                    errors, message, payload_bytes, duration_ms, remote_ip, received_at
             FROM sales_feed_batches WHERE ' . implode(' AND ', $where) . '
             ORDER BY id DESC LIMIT 200'
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }
}