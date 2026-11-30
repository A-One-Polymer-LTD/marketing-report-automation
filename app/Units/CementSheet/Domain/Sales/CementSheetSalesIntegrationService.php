<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of SalesIntegrationService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Sales\SalesIntegrationService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetSalesIntegrationService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to SalesIntegrationService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Daily sales ledger, shared by every operating business unit.
 *
 * One row per unit x day x customer x product group:
 *
 *   sale_date,team,sales_head,dsm,asm,base,customer_code,customer_name,
 *   customer_type,product_group,net_sales
 *
 * No voucher or line IDs. Instead, a day is the unit of replacement:
 * the first batch of an upload that contains a day clears that day for
 * the business unit, and every row of that upload for the day is then
 * added. Re-sending a day therefore corrects it rather than doubling it.
 * A retried batch (same upload_id + batch_no) is recognised and skipped.
 *
 * The business unit always comes from the API key or the signed-in
 * admin, never from the file. Head Office has no sales of its own.
 */
final class CementSheetSalesIntegrationService
{
    public const MAX_ROWS = 1000;

    /**
     * Decimal places kept for net_sales. Amounts are held internally as whole
     * units of 10^-SCALE_DP taka, so nothing is rounded away on the way in.
     *
     * Changing this means changing the net_sales columns to match, in the same
     * release: see database/006_net_sales_precision.sql.
     */
    public const SCALE_DP = 6;

    /** 10 ** SCALE_DP. */
    private const SCALE = 1000000;

    /**
     * Integer digits allowed before the point. 12 + SCALE_DP keeps every value
     * and every batch total inside PHP's exact integer range.
     */
    private const INT_DIGITS = 12;

    public const COLUMNS = ['sale_date', 'team', 'sales_head', 'dsm', 'asm', 'base', 'customer_code',
        'customer_name', 'customer_type', 'product_group', 'net_sales'];

    public const REQUIRED = ['sale_date', 'sales_head', 'dsm', 'asm', 'base', 'customer_code', 'customer_type', 'net_sales'];

    /** Header spellings the sales systems already use, mapped to ours. */
    public const ALIASES = [
        'date' => 'sale_date', 'sales_date' => 'sale_date', 'invoice_date' => 'sale_date',
        'team_name' => 'team',
        'sales_head_name' => 'sales_head',
        'dsm_name' => 'dsm',
        'asm_name' => 'asm',
        'base_name' => 'base', 'territory' => 'base', 'territory_name' => 'base',
        'dealer_code' => 'customer_code', 'party_code' => 'customer_code',
        'dealer_name' => 'customer_name', 'party_name' => 'customer_name',
        'party_type' => 'customer_type',
        'product_category' => 'product_group', 'category_name' => 'product_group',
        'amount' => 'net_sales', 'sales_amount' => 'net_sales',
    ];

    private const TEXT_LIMITS = ['team' => 60, 'sales_head' => 120, 'dsm' => 120, 'asm' => 120, 'base' => 120,
        'customer_code' => 60, 'customer_name' => 160, 'customer_type' => 30, 'product_group' => 120];

    public static function query(string $sql, array $p = []): PDOStatement
    {
        $q = Database::pdo()->prepare($sql);
        $q->execute($p);
        return $q;
    }

    public static function bump(int $sbu): void
    {
        self::query('INSERT INTO sales_sync_state(sbu_id,revision) VALUES(?,1) ON DUPLICATE KEY UPDATE revision=revision+1,updated_at=NOW()', [$sbu]);
    }

    public static function revision(int $sbu): int
    {
        return (int)self::query('SELECT revision FROM sales_sync_state WHERE sbu_id=?', [$sbu])->fetchColumn();
    }

    public static function text(mixed $v, int $max, string $name): string
    {
        if (!is_scalar($v) || trim((string)$v) === '' || mb_strlen(trim((string)$v)) > $max) {
            throw new InvalidArgumentException('Invalid ' . $name);
        }
        return trim((string)$v);
    }

    /* ============================================================
       ONE ROW
    ============================================================ */

    /** Lower-case the keys and apply the header aliases. Unknown columns are ignored. */
    public static function canonical(array $r): array
    {
        $out = [];
        foreach ($r as $k => $v) {
            $key = strtolower(trim((string)$k));
            $key = preg_replace('/[\s\-]+/', '_', $key);
            if (in_array($key, self::COLUMNS, true)) {
                $out[$key] = $v;
            }
        }
        foreach ($r as $k => $v) {
            $key = preg_replace('/[\s\-]+/', '_', strtolower(trim((string)$k)));
            $to = self::ALIASES[$key] ?? null;
            if ($to !== null && !array_key_exists($to, $out)) {
                $out[$to] = $v;
            }
        }
        return $out;
    }

    /** @return array{0:array,1:int} normalised row and net sales in scaled whole units */
    public static function row(array $raw, string $today): array
    {
        $r = self::canonical($raw);

        foreach (self::REQUIRED as $col) {
            if (!isset($r[$col]) || !is_scalar($r[$col]) || trim((string)$r[$col]) === '') {
                throw new InvalidArgumentException($col . ' is required');
            }
        }

        $date = trim((string)$r['sale_date']);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('sale_date must be YYYY-MM-DD, got "' . mb_substr($date, 0, 20) . '"');
        }
        if ($date > $today) {
            throw new InvalidArgumentException('sale_date ' . $date . ' is in the future');
        }

        $out = ['sale_date' => $date];
        foreach (self::TEXT_LIMITS as $col => $max) {
            $v = $r[$col] ?? '';
            if (!is_scalar($v) && $v !== null) {
                throw new InvalidArgumentException($col . ' must be text');
            }
            $v = trim(preg_replace('/\s+/u', ' ', (string)$v));
            if (mb_strlen($v) > $max) {
                throw new InvalidArgumentException($col . ' is longer than ' . $max . ' characters');
            }
            $out[$col] = $v;
        }
        $out['customer_type'] = mb_strtoupper($out['customer_type']);
        /* "08068 ;08009", "08068, 08009": one tidy form for a row that lists several dealers. */
        $out['customer_code'] = trim((string)preg_replace('/\s*[;,]\s*/u', ';', $out['customer_code']), '; ');

        /* Thousands separators, ordinary and non-breaking spaces, and a currency
           label in front of the figure are all stripped before the check. */
        $amount = preg_replace('/^(?:BDT|Tk\.?|৳)\s*/iu', '', trim((string)$r['net_sales']));
        $amount = str_replace([',', ' ', "\u{00A0}"], '', (string)$amount);
        if (!preg_match('/^(-?)(\d{1,' . self::INT_DIGITS . '})(?:\.(\d{1,' . self::SCALE_DP . '}))?$/D', $amount, $m)) {
            throw new InvalidArgumentException('net_sales must be a number with at most ' . self::INT_DIGITS
                . ' digits before the point and ' . self::SCALE_DP . ' after it, got "'
                . mb_substr((string)$r['net_sales'], 0, 24) . '"');
        }
        $units = (int)$m[2] * self::SCALE + (int)str_pad($m[3] ?? '', self::SCALE_DP, '0');
        if ($m[1] === '-') {
            $units = -$units;
        }

        return [$out, $units];
    }

    /* ============================================================
       DEALER CODES THE SALES FILE MANGLES
    ============================================================ */

    /**
     * Excel drops the leading zero of a code typed as a number: "08008"
     * arrives as "8008" and would be a new customer. Every code part this
     * unit already has, keyed without its leading zeros, so it can be put back.
     *
     * @return array<string,string>
     */
    private static function knownCodeParts(int $sbu): array
    {
        $out = [];
        try {
            $codes = self::query('SELECT DISTINCT customer_code FROM sales_daily_lines WHERE sbu_id = ?', [$sbu])
                ->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return [];
        }
        foreach ($codes as $code) {
            foreach (explode(';', (string)preg_replace('/\s*\(.*$/u', '', (string)$code)) as $part) {
                $part = trim($part);
                if ($part !== '' && ctype_digit($part) && $part[0] === '0') {
                    $out[ltrim($part, '0')] ??= $part;
                }
            }
        }
        return $out;
    }

    /** "8008" -> "08008" when this unit's own history writes it with the zero. */
    private static function restoreZeros(string $code, array $known): string
    {
        if (!$known || !preg_match('/^[0-9;]+$/', $code)) {
            return $code;
        }
        $parts = array_map(static fn($p) => ($p !== '' && $p[0] !== '0' && isset($known[$p])) ? $known[$p] : $p, explode(';', $code));
        $fixed = implode(';', $parts);
        return mb_strlen($fixed) <= self::TEXT_LIMITS['customer_code'] ? $fixed : $code;
    }

    /** "04028 (Kalia_R)": the same dealer's line for one base, within the 60-character limit. */
    private static function withBase(string $code, string $base): string
    {
        $room = self::TEXT_LIMITS['customer_code'] - mb_strlen($code) - 3;
        return $room >= 3 ? $code . ' (' . mb_substr($base, 0, $room) . ')' : $code;
    }

    /**
     * One dealer listed under two bases on the same day (a dealer who serves
     * several territories) used to be added into one line under the last
     * base, so the other bases lost those sales. Each base keeps its own line.
     */
    private static function ownBase(array $lines, array $r): string
    {
        $key = static fn(string $code) => $r['sale_date'] . "\x1f" . mb_strtolower($code) . "\x1f" . mb_strtolower($r['product_group']);
        $k = $key($r['customer_code']);
        if (!isset($lines[$k]) || mb_strtolower(trim($lines[$k][0]['base'])) === mb_strtolower(trim($r['base']))) {
            return $r['customer_code'];
        }
        return self::withBase($r['customer_code'], $r['base']);
    }

    private static function money(int $units): string
    {
        $sign = $units < 0 ? '-' : '';
        $abs = abs($units);
        return $sign . intdiv($abs, self::SCALE) . '.'
            . str_pad((string)($abs % self::SCALE), self::SCALE_DP, '0', STR_PAD_LEFT);
    }

    /* ============================================================
       INGEST
    ============================================================ */

    /**
     * @param string|null $uploadId  Same value for every batch of one file. Omitted = this request is the whole upload.
     * @param int|null    $batchNo   1, 2, 3… within the upload. A repeated number is skipped, so retries are safe.
     */
    public static function ingest(int $sbu, string $source, array $rows, ?string $uploadId = null, ?int $batchNo = null): array
    {
        $unit = self::query('SELECT id FROM sbu WHERE id=? AND status=\'ACTIVE\'', [$sbu])->fetchColumn();
        if (!$unit) {
            throw new InvalidArgumentException('This key or login does not belong to an active business unit.');
        }
        if ($sbu === Sbu::HEAD_OFFICE) {
            throw new InvalidArgumentException('Head Office has no sales of its own. Send each unit\'s sales with that unit\'s key.');
        }

        $source = trim($source);
        if (mb_strlen($source) > 120) {
            throw new InvalidArgumentException('Source name is longer than 120 characters');
        }
        if ($source === '') {
            $source = 'Sales upload';
        }

        if (!$rows || !array_is_list($rows) || count($rows) > self::MAX_ROWS) {
            throw new InvalidArgumentException('Send between 1 and ' . self::MAX_ROWS . ' rows per request');
        }

        if ($uploadId === null || $uploadId === '') {
            $uploadId = 'req-' . bin2hex(random_bytes(12));
            $batchNo = 1;
        } elseif (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $uploadId)) {
            throw new InvalidArgumentException('upload_id must be 8-64 letters, digits, "-" or "_"');
        }
        $batchNo = $batchNo ?? 1;
        if ($batchNo < 1 || $batchNo > 1000000) {
            throw new InvalidArgumentException('batch_no must be a positive whole number');
        }

        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka')))->format('Y-m-d');

        /* Validate everything before writing anything: a batch is stored whole or not at all. */
        $zeros = self::knownCodeParts($sbu);
        $lines = [];
        foreach ($rows as $i => $raw) {
            if (!is_array($raw)) {
                throw new InvalidArgumentException('Row ' . ($i + 1) . ' of this batch is not an object');
            }
            try {
                [$r, $units] = self::row($raw, $today);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException('Row ' . ($i + 1) . ' of this batch: ' . $e->getMessage());
            }
            $r['customer_code'] = self::restoreZeros($r['customer_code'], $zeros);
            $r['customer_code'] = self::ownBase($lines, $r);
            /* Two rows for the same day, customer and product group are added together. */
            $key = $r['sale_date'] . "\x1f" . mb_strtolower($r['customer_code']) . "\x1f" . mb_strtolower($r['product_group']);
            if (isset($lines[$key])) {
                $lines[$key][1] += $units;
                if ($r['customer_name'] === '') {
                    $r['customer_name'] = $lines[$key][0]['customer_name'];
                }
                /* Keep the spelling of the first row, so "c9" never renames "C9". */
                $r['customer_code'] = $lines[$key][0]['customer_code'];
                $r['product_group'] = $lines[$key][0]['product_group'];
                $lines[$key][0] = $r;
            } else {
                $lines[$key] = [$r, $units];
            }
        }

        $dates = array_values(array_unique(array_map(static fn($l) => $l[0]['sale_date'], $lines)));
        sort($dates);

        /* Markers are only needed while an upload is in flight. */
        self::query('DELETE FROM sales_upload_days WHERE received_at < NOW() - INTERVAL 30 DAY LIMIT 1000');
        self::query('DELETE FROM sales_upload_batches WHERE received_at < NOW() - INTERVAL 30 DAY LIMIT 1000');

        return Database::tx(function () use ($sbu, $source, $uploadId, $batchNo, $rows, $lines, $dates): array {
            /* One upload at a time per unit. */
            self::query('INSERT IGNORE INTO sales_sync_state(sbu_id) VALUES(?)', [$sbu]);
            self::query('SELECT revision FROM sales_sync_state WHERE sbu_id=? FOR UPDATE', [$sbu]);

            $batch = self::query(
                'INSERT IGNORE INTO sales_upload_batches(sbu_id,upload_id,batch_no,row_count,source) VALUES(?,?,?,?,?)',
                [$sbu, $uploadId, $batchNo, count($rows), $source]
            );
            if ($batch->rowCount() === 0) {
                return ['upload_id' => $uploadId, 'batch_no' => $batchNo, 'already_received' => true,
                    'rows_received' => count($rows), 'lines_stored' => 0, 'days_replaced' => 0, 'rows_removed' => 0];
            }

            $replaced = 0;
            $removed = 0;
            foreach ($dates as $date) {
                $first = self::query('INSERT IGNORE INTO sales_upload_days(sbu_id,upload_id,sale_date) VALUES(?,?,?)', [$sbu, $uploadId, $date]);
                if ($first->rowCount() === 1) {
                    $removed += self::query('DELETE FROM sales_daily_lines WHERE sbu_id=? AND sale_date=?', [$sbu, $date])->rowCount();
                    $replaced++;
                }
            }

            $insert = Database::pdo()->prepare(
                'INSERT INTO sales_daily_lines
                   (sbu_id,sale_date,team,sales_head,dsm,asm,base,customer_code,customer_name,customer_type,product_group,net_sales,source)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                   net_sales=net_sales+VALUES(net_sales), team=VALUES(team), sales_head=VALUES(sales_head),
                   dsm=VALUES(dsm), asm=VALUES(asm), base=VALUES(base),
                   customer_name=IF(VALUES(customer_name)=\'\', customer_name, VALUES(customer_name)),
                   customer_type=VALUES(customer_type), source=VALUES(source), received_at=NOW()'
            );
            $total = 0;
            $sameKey = Database::pdo()->prepare(
                'SELECT base FROM sales_daily_lines WHERE sbu_id = ? AND sale_date = ? AND customer_code = ? AND product_group = ?'
            );
            foreach ($lines as [$r, $units]) {
                /* An earlier batch of this upload already holds this dealer on this day
                   under another base: keep the two bases apart rather than add them up. */
                $sameKey->execute([$sbu, $r['sale_date'], $r['customer_code'], $r['product_group']]);
                $there = $sameKey->fetchColumn();
                if ($there !== false && mb_strtolower(trim((string)$there)) !== mb_strtolower(trim($r['base']))) {
                    $r['customer_code'] = self::withBase($r['customer_code'], $r['base']);
                }
                $insert->execute([$sbu, $r['sale_date'], $r['team'], $r['sales_head'], $r['dsm'], $r['asm'], $r['base'],
                    $r['customer_code'], $r['customer_name'], $r['customer_type'], $r['product_group'], self::money($units), $source]);
                $total += $units;
            }

            self::bump($sbu);

            return ['upload_id' => $uploadId, 'batch_no' => $batchNo, 'already_received' => false,
                'rows_received' => count($rows), 'lines_stored' => count($lines),
                'days_replaced' => $replaced, 'rows_removed' => $removed,
                'first_day' => $dates[0], 'last_day' => $dates[count($dates) - 1], 'net_sales' => self::money($total)];
        });
    }

    /** Kept for scripts that still call the old name. */
    public static function ingestInvoices(int $sbu, string $source, array $rows): array
    {
        return self::ingest($sbu, $source, $rows);
    }

    /* ============================================================
       COVERAGE AND STATUS
    ============================================================ */

    public static function certify(array $d): void
    {
        Access::need('sales_feed', Access::EDIT);
        if (Sbu::isGroup()) {
            throw new InvalidArgumentException('Certify coverage from the business unit that owns the sales.');
        }
        $from = CementSheetRoiMath::date((string)($d['from'] ?? ''));
        $to = CementSheetRoiMath::date((string)($d['to'] ?? ''));
        if ($to < $from || $to >= new DateTimeImmutable('today') || $from->diff($to)->days > 1096) {
            throw new InvalidArgumentException('Use a completed date range of at most 3 years');
        }
        $evidence = self::text($d['evidence'] ?? null, 500, 'reconciliation evidence');
        $source = self::query('SELECT source FROM sales_daily_lines WHERE sbu_id=? ORDER BY received_at DESC LIMIT 1', [Sbu::id()])->fetchColumn();
        if ($source === false) {
            throw new InvalidArgumentException('Load sales data before certifying coverage');
        }
        $source = mb_substr((string)$source, 0, 60);

        Database::tx(function () use ($from, $to, $source, $evidence, $d): void {
            for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
                if (!empty($d['revoke'])) {
                    self::query('DELETE FROM sales_coverage WHERE sbu_id=? AND sales_day=?', [Sbu::id(), $day->format('Y-m-d')]);
                } else {
                    self::query('INSERT INTO sales_coverage(sbu_id,sales_day,source,evidence,approved_by) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE source=VALUES(source),evidence=VALUES(evidence),approved_by=VALUES(approved_by),approved_at=NOW()',
                        [Sbu::id(), $day->format('Y-m-d'), $source, $evidence, Auth::user()['id']]);
                }
            }
            self::bump(Sbu::id());
            Audit::log('SALES_COVERAGE', 'sales', null, $d);
        });
    }

    public static function status(): array
    {
        Access::need('sales_feed', Access::VIEW);
        $id = Sbu::id();
        return [
            'unit' => Sbu::name(),
            'is_group' => Sbu::isGroup(),
            'state' => self::query('SELECT * FROM sales_sync_state WHERE sbu_id=?', [$id])->fetch() ?: null,
            'runs' => self::query('SELECT * FROM sales_sync_runs WHERE sbu_id=? ORDER BY id DESC LIMIT 30', [$id])->fetchAll(),
            'ledger' => self::query('SELECT COUNT(*) AS `line_count`,COUNT(DISTINCT customer_code) AS customers,MIN(sale_date) AS first_day,MAX(sale_date) AS last_day,MAX(received_at) AS refreshed_at FROM sales_daily_lines WHERE sbu_id=?', [$id])->fetch(),
            'months' => self::query('SELECT DATE_FORMAT(sale_date,\'%Y-%m\') AS `month`,COUNT(DISTINCT sale_date) AS days_loaded,COUNT(DISTINCT customer_code) AS customers,SUM(net_sales) AS net_sales FROM sales_daily_lines WHERE sbu_id=? GROUP BY `month` ORDER BY `month` DESC LIMIT 24', [$id])->fetchAll(),
            'uploads' => self::query('SELECT upload_id,source,COUNT(*) AS batches,SUM(row_count) AS `row_total`,MIN(received_at) AS started_at,MAX(received_at) AS finished_at FROM sales_upload_batches WHERE sbu_id=? GROUP BY upload_id,source ORDER BY finished_at DESC LIMIT 15', [$id])->fetchAll(),
            'coverage' => self::query('SELECT DATE_FORMAT(sales_day,\'%Y-%m\') AS `month`,COUNT(*) AS certified_days FROM sales_coverage WHERE sbu_id=? GROUP BY `month` ORDER BY `month` DESC LIMIT 48', [$id])->fetchAll(),
        ];
    }
}