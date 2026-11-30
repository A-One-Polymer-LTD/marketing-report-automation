<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of BaseChangeService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Roi\BaseChangeService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetBaseChangeService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to BaseChangeService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Sales base changes, phase by phase.
 *
 * The sales team reorganises its bases from time to time: two bases are
 * combined into one ("Dumuria" + "Terokhada" sold as "Dumuria" from October),
 * a base is renamed, or one is split into two. The sales lines already loaded
 * are never rewritten -- each month stays exactly as the sales team reported
 * it. Instead each change is recorded once, with the month it took effect
 * and a note, and every comparison that crosses that month reads the bases
 * of the change together:
 *
 *   before the change   X + Y   (as they were reported then)
 *   after the change    X       (which now holds both)
 *
 * so a combined base is never read as growth, nor its old partner as a
 * collapse. Effectiveness & ROI uses expand() for every program whose
 * measurement window crosses a change, and shows the note with it.
 *
 * The table is created on first use.
 */
final class CementSheetBaseChangeService
{
    public const TYPES = ['COMBINE' => 'Combined', 'RENAME' => 'Renamed', 'SPLIT' => 'Split'];

    /** A base someone said is not part of any change, so it is not asked about again. */
    private const IGNORE = 'NOT_A_CHANGE';

    public const CREATE_SQL = "CREATE TABLE IF NOT EXISTS sales_base_changes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        sbu_id TINYINT UNSIGNED NOT NULL,
        change_type VARCHAR(12) NOT NULL,
        effective_month DATE NOT NULL,
        from_bases TEXT NOT NULL,
        to_bases TEXT NOT NULL,
        note TEXT NULL,
        created_by BIGINT UNSIGNED NULL,
        updated_by BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        deleted_at DATETIME NULL,
        KEY sbc_unit_month (sbu_id, effective_month)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    private static bool $ready = false;
    private static ?array $cache = null;

    public static function ensureTable(): void
    {
        if (self::$ready) {
            return;
        }
        try {
            Database::pdo()->exec(self::CREATE_SQL);
        } catch (Throwable $e) {
            /* A read must never fail over this table: without it there are simply no changes. */
            if (!self::exists()) {
                throw $e;
            }
        }
        self::$ready = true;
    }

    private static function exists(): bool
    {
        try {
            Database::pdo()->query('SELECT 1 FROM sales_base_changes LIMIT 1');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** How two spellings of one base are compared: case, spaces and underscores ignored. */
    public static function key(string $base): string
    {
        return trim((string)preg_replace('/[\s_]+/u', ' ', mb_strtolower(trim($base))));
    }

    /* ============================================================
       READING
    ============================================================ */

    /** Every recorded change of this unit, oldest first, with its sentence. */
    public static function all(bool $withIgnored = false): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            try {
                self::ensureTable();
                $st = Database::pdo()->prepare(
                    'SELECT c.*, u.full_name AS by_name FROM sales_base_changes c LEFT JOIN users u ON u.id = c.created_by
                      WHERE c.sbu_id = ? AND c.deleted_at IS NULL ORDER BY c.effective_month, c.id'
                );
                $st->execute([Sbu::id()]);
                foreach ($st->fetchAll() as $r) {
                    $from = json_decode((string)$r['from_bases'], true) ?: [];
                    $to   = json_decode((string)$r['to_bases'], true) ?: [];
                    $row  = [
                        'id' => (int)$r['id'], 'type' => (string)$r['change_type'],
                        'month' => substr((string)$r['effective_month'], 0, 7),
                        'from' => array_values($from), 'to' => array_values($to),
                        'note' => $r['note'] !== null ? (string)$r['note'] : '',
                        'by' => (string)($r['by_name'] ?? ''), 'created_at' => (string)$r['created_at'],
                    ];
                    $row['text'] = self::sentence($row);
                    self::$cache[] = $row;
                }
            } catch (Throwable $e) {
                self::$cache = [];
            }
        }

        return $withIgnored ? self::$cache
            : array_values(array_filter(self::$cache, static fn($c) => $c['type'] !== self::IGNORE));
    }

    /** "Oct 2026: Dumuria + Terokhada combined as Dumuria" */
    public static function sentence(array $c): string
    {
        $m = DateTimeImmutable::createFromFormat('!Y-m', $c['month']);
        $when = $m ? $m->format('M Y') : $c['month'];
        $from = implode(' + ', $c['from']);
        $to   = implode(' + ', $c['to']);
        return match ($c['type']) {
            'COMBINE' => "$when: $from combined as $to",
            'RENAME'  => "$when: $from renamed $to",
            'SPLIT'   => "$when: $from split into $to",
            default   => "$when: $from",
        };
    }

    /**
     * The bases to read together with $bases, for a window of months.
     *
     * Every recorded change whose month falls inside [$fromMonth, $toMonth]
     * (any change, when both are null) and that touches one of $bases adds
     * all the bases on both sides of it -- repeated, so a chain of changes
     * is followed to the end. $allBases are the base names as the sales
     * lines spell them; only those are returned.
     *
     * Returns [bases, changes used].
     */
    public static function expand(array $bases, array $allBases, ?string $fromMonth, ?string $toMonth): array
    {
        $changes = array_values(array_filter(self::all(), static fn($c) =>
            ($fromMonth === null || $c['month'] >= $fromMonth) && ($toMonth === null || $c['month'] <= $toMonth)));
        if (!$changes || !$bases) {
            return [$bases, []];
        }

        $byKey = [];
        foreach ($allBases as $b) {
            $byKey[self::key((string)$b)][] = (string)$b;
        }

        $keys = [];
        foreach ($bases as $b) {
            $keys[self::key((string)$b)] = true;
        }

        $used = [];
        do {
            $grew = false;
            foreach ($changes as $i => $c) {
                if (isset($used[$i])) continue;
                $side = array_map([self::class, 'key'], array_merge($c['from'], $c['to']));
                if (!array_intersect($side, array_keys($keys))) continue;
                $used[$i] = $c;
                foreach ($side as $k) {
                    if (!isset($keys[$k])) {
                        $keys[$k] = true;
                        $grew = true;
                    }
                }
            }
        } while ($grew);

        $out = $bases;
        foreach (array_keys($keys) as $k) {
            foreach ($byKey[$k] ?? [] as $raw) {
                if (!in_array($raw, $out, true)) $out[] = $raw;
            }
        }
        sort($out);

        return [$out, array_values($used)];
    }

    /**
     * What looks like a change in the latest sales, and is not recorded yet.
     *
     *   new   a base whose first sale is in the last two loaded months, in a
     *         unit with older history
     *   gone  a base that sold in the three months before the latest month
     *         and not in the latest month
     */
    public static function detect(): array
    {
        self::ensureTable();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT base, DATE_FORMAT(MIN(sale_date), '%Y-%m') AS first_m, DATE_FORMAT(MAX(sale_date), '%Y-%m') AS last_m,
                                    SUM(net_sales) AS sales
                               FROM sales_daily_lines WHERE sbu_id = ? GROUP BY base");
        $st->execute([Sbu::id()]);
        $rows = $st->fetchAll();
        if (!$rows) {
            return ['latest_month' => null, 'new' => [], 'gone' => []];
        }

        $latest = max(array_column($rows, 'last_m'));
        $first  = min(array_column($rows, 'first_m'));
        $shift  = static fn(string $ym, int $n): string => (new DateTimeImmutable($ym . '-01'))->modify("$n month")->format('Y-m');

        $known = [];
        foreach (self::all(true) as $c) {
            foreach (array_merge($c['from'], $c['to']) as $b) $known[self::key($b)] = true;
        }

        $new = $gone = [];
        if ($first < $shift($latest, -2)) {
            foreach ($rows as $r) {
                if (isset($known[self::key((string)$r['base'])])) continue;
                if ($r['first_m'] >= $shift($latest, -1)) {
                    $new[] = ['base' => (string)$r['base'], 'first_month' => $r['first_m'], 'sales' => (float)$r['sales']];
                } elseif ($r['last_m'] < $latest && $r['last_m'] >= $shift($latest, -3)) {
                    $gone[] = ['base' => (string)$r['base'], 'last_month' => $r['last_m'], 'sales' => (float)$r['sales']];
                }
            }
        }
        usort($new, static fn($a, $b) => $b['sales'] <=> $a['sales']);
        usort($gone, static fn($a, $b) => $b['sales'] <=> $a['sales']);

        return ['latest_month' => $latest, 'new' => array_slice($new, 0, 40), 'gone' => array_slice($gone, 0, 40)];
    }

    /** The base names the sales lines use, for the pickers. */
    public static function baseNames(): array
    {
        $st = Database::pdo()->prepare('SELECT DISTINCT base FROM sales_daily_lines WHERE sbu_id = ? ORDER BY base');
        $st->execute([Sbu::id()]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /* ============================================================
       WRITING
    ============================================================ */

    public static function save(array $d): array
    {
        self::ensureTable();

        $type = strtoupper(trim((string)($d['type'] ?? '')));
        if (!isset(self::TYPES[$type])) {
            throw new InvalidArgumentException('Choose what changed: combined, renamed or split.');
        }
        $month = trim((string)($d['month'] ?? ''));
        if (!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $month)) {
            throw new InvalidArgumentException('Give the month the change took effect, as YYYY-MM.');
        }

        $clean = static function ($list): array {
            $out = [];
            foreach ((array)$list as $b) {
                $b = trim(clean_text(is_scalar($b) ? (string)$b : ''));
                if ($b === '') continue;
                if (mb_strlen($b) > 120) throw new InvalidArgumentException('A base name is longer than 120 characters.');
                $k = self::key($b);
                if (!isset($out[$k])) $out[$k] = $b;
            }
            return array_values($out);
        };
        $from = $clean($d['from'] ?? []);
        $to   = $clean($d['to'] ?? []);

        if ($type === 'COMBINE' && (count($from) < 2 || count($to) !== 1)) {
            throw new InvalidArgumentException('A combination needs two or more old bases and the one base they became.');
        }
        if ($type === 'RENAME' && (count($from) !== 1 || count($to) !== 1 || self::key($from[0]) === self::key($to[0]))) {
            throw new InvalidArgumentException('A rename needs one old name and a different new name.');
        }
        if ($type === 'SPLIT' && (count($from) !== 1 || count($to) < 2)) {
            throw new InvalidArgumentException('A split needs one old base and the two or more bases it became.');
        }

        $note = trim((string)($d['note'] ?? ''));
        $note = $note === '' ? null : mb_substr($note, 0, 2000);
        $me   = (int)(Auth::user()['id'] ?? 0) ?: null;
        $pdo  = Database::pdo();
        $id   = !empty($d['id']) ? (int)$d['id'] : null;

        if ($id) {
            $pdo->prepare('UPDATE sales_base_changes SET change_type = ?, effective_month = ?, from_bases = ?, to_bases = ?, note = ?, updated_by = ?
                            WHERE id = ? AND sbu_id = ? AND deleted_at IS NULL')
                ->execute([$type, $month . '-01', json_encode($from, JSON_UNESCAPED_UNICODE), json_encode($to, JSON_UNESCAPED_UNICODE),
                           $note, $me, $id, Sbu::id()]);
        } else {
            $pdo->prepare('INSERT INTO sales_base_changes (sbu_id, change_type, effective_month, from_bases, to_bases, note, created_by, updated_by)
                           VALUES (?,?,?,?,?,?,?,?)')
                ->execute([Sbu::id(), $type, $month . '-01', json_encode($from, JSON_UNESCAPED_UNICODE),
                           json_encode($to, JSON_UNESCAPED_UNICODE), $note, $me, $me]);
            $id = (int)$pdo->lastInsertId();
        }

        self::$cache = null;
        Audit::log('SALES_BASE_CHANGE', 'sales_base', $id, ['type' => $type, 'month' => $month, 'from' => $from, 'to' => $to]);

        return ['id' => $id];
    }

    public static function delete(int $id): void
    {
        self::ensureTable();
        Database::pdo()->prepare('UPDATE sales_base_changes SET deleted_at = NOW(), updated_by = ? WHERE id = ? AND sbu_id = ?')
            ->execute([(int)(Auth::user()['id'] ?? 0) ?: null, $id, Sbu::id()]);
        self::$cache = null;
    }

    /** "This base is not part of a change": stop asking about it. */
    public static function dismiss(array $bases): int
    {
        self::ensureTable();
        $n = 0;
        foreach ($bases as $b) {
            $b = trim(clean_text(is_scalar($b) ? (string)$b : ''));
            if ($b === '') continue;
            Database::pdo()->prepare('INSERT INTO sales_base_changes (sbu_id, change_type, effective_month, from_bases, to_bases, created_by)
                                      VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([Sbu::id(), self::IGNORE, date('Y-m-01'), json_encode([$b], JSON_UNESCAPED_UNICODE), '[]',
                           (int)(Auth::user()['id'] ?? 0) ?: null]);
            $n++;
        }
        self::$cache = null;
        return $n;
    }
}
