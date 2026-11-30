<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of MarginService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Roi\MarginService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetMarginService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to MarginService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Contribution margin, from Finance's own unit economics.
 *
 * The design document is explicit: incremental sales become incremental
 * gross profit through a contribution margin that Finance owns. So there
 * is no margin setting to fill in. Each business unit records, month by
 * month, what its Variable cost analyses sheet already reports per MT --
 * invoice value, materials, distribution, other variable cost -- and the
 * margin is calculated from those figures:
 *
 *     contribution per unit = invoice value - materials - distribution - other variable
 *     margin                = contribution / invoice value
 *
 * For a period of several months the margin is weighted by the volume sold
 * each month, so a big month counts for more than a thin one -- the same
 * figure Finance would get from the period's totals.
 *
 * Trade marketing is recorded but never deducted. ROI already subtracts the
 * program's own cost; deducting marketing inside the margin as well would
 * charge every seminar for marketing twice.
 *
 * A program is costed at the margin of the months its extra sales were
 * earned in (its three post months). When Finance has not entered those
 * months yet, the latest twelve months up to the program are used and the
 * source says so. When there is nothing at all, there is no margin: GP and
 * ROI stay blank rather than being guessed.
 */
final class CementSheetMarginService
{
    /** Months of history used when the program's own months are not entered yet. */
    public const TRAILING_MONTHS = 12;

    private static ?array $rows = null;
    private static ?int $rowsSbu = null;

    private static function q(string $sql, array $p = []): PDOStatement
    {
        $s = Database::pdo()->prepare($sql);
        $s->execute($p);
        return $s;
    }

    /** This unit's months, keyed 'YYYY-MM', oldest first. */
    public static function rows(): array
    {
        if (self::$rows !== null && self::$rowsSbu === Sbu::id()) {
            return self::$rows;
        }
        $out = [];
        try {
            foreach (self::q('SELECT * FROM finance_unit_economics WHERE sbu_id = ? ORDER BY month', [Sbu::id()])->fetchAll() as $r) {
                $out[$r['month']] = $r + ['margin' => self::monthMargin($r)];
            }
        } catch (Throwable $e) {
            /* Table not created yet (database/007 not run): no Finance margin. */
            $out = [];
        }
        self::$rowsSbu = Sbu::id();
        return self::$rows = $out;
    }

    /** One month's contribution margin as a fraction, or null when the invoice value is not positive. */
    public static function monthMargin(array $r): ?float
    {
        $inv = (float)$r['invoice_value'];
        if ($inv <= 0) {
            return null;
        }
        $var = (float)$r['materials'] + (float)$r['distribution'] + (float)$r['other_variable'];
        return ($inv - $var) / $inv;
    }

    /**
     * The margin over a set of months, volume-weighted when every month used
     * carries a volume, otherwise each month counts equally.
     * Returns ['margin' => ?float, 'used' => [months], 'missing' => [months]].
     */
    public static function forMonths(array $months): array
    {
        $rows = self::rows();
        $used = [];
        $missing = [];
        foreach ($months as $m) {
            if (isset($rows[$m]) && $rows[$m]['margin'] !== null) {
                $used[] = $m;
            } else {
                $missing[] = $m;
            }
        }
        if (!$used) {
            return ['margin' => null, 'used' => [], 'missing' => $missing, 'weighted' => false];
        }
        $weighted = true;
        foreach ($used as $m) {
            if ($rows[$m]['volume'] === null || (float)$rows[$m]['volume'] <= 0) {
                $weighted = false;
                break;
            }
        }
        $num = 0.0;
        $den = 0.0;
        foreach ($used as $m) {
            $r = $rows[$m];
            $w = $weighted ? (float)$r['volume'] : 1.0;
            $inv = (float)$r['invoice_value'];
            $var = (float)$r['materials'] + (float)$r['distribution'] + (float)$r['other_variable'];
            $num += $w * ($inv - $var);
            $den += $w * $inv;
        }
        return ['margin' => $den > 0 ? $num / $den : null, 'used' => $used, 'missing' => $missing, 'weighted' => $weighted];
    }

    /**
     * The margin for one program: its own post months, else the latest
     * TRAILING_MONTHS entered months up to and including the event month.
     * Returns [margin|null, human-readable source].
     */
    public static function forProgram(array $postMonths, string $eventMonth): array
    {
        $own = self::forMonths($postMonths);
        if ($own['margin'] !== null) {
            $label = 'Finance unit economics, ' . self::span($own['used'])
                . ($own['missing'] ? ' (' . count($own['missing']) . ' of ' . count($postMonths) . ' post months not entered yet)' : '');
            return [$own['margin'], $label];
        }
        $before = array_values(array_filter(array_keys(self::rows()), static fn($m) => $m <= $eventMonth));
        $recent = array_slice($before, -self::TRAILING_MONTHS);
        $trail = self::forMonths($recent);
        if ($trail['margin'] !== null) {
            return [$trail['margin'], 'Finance unit economics, latest ' . count($trail['used']) . ' months to ' . end($trail['used'])
                . ' — the program\'s own months are not entered yet'];
        }
        return [null, 'No Finance unit economics entered for this unit'];
    }

    private static function span(array $months): string
    {
        return count($months) === 1 ? $months[0] : $months[0] . ' to ' . end($months);
    }

    /* ============================================================
       WRITES (admins)
    ============================================================ */

    /** Insert or replace one month. */
    public static function save(array $d): void
    {
        $month = self::month((string)($d['month'] ?? ''));
        $num = static function ($v, string $name, bool $required = false): ?float {
            if ($v === null || $v === '') {
                if ($required) throw new InvalidArgumentException($name . ' is required');
                return null;
            }
            $v = str_replace([',', ' '], '', (string)$v);
            if (!is_numeric($v) || !is_finite((float)$v) || (float)$v < 0 || (float)$v > 1e12) {
                throw new InvalidArgumentException($name . ' must be a positive number');
            }
            return (float)$v;
        };
        $inv = $num($d['invoice_value'] ?? null, 'Invoice value per unit', true);
        if ($inv <= 0) throw new InvalidArgumentException('Invoice value per unit must be above zero');
        $materials = $num($d['materials'] ?? null, 'Materials') ?? 0.0;
        $distribution = $num($d['distribution'] ?? null, 'Distribution') ?? 0.0;
        $other = $num($d['other_variable'] ?? null, 'Other variable cost') ?? 0.0;
        $unit = strtoupper(trim((string)($d['unit'] ?? 'MT'))) ?: 'MT';
        if (mb_strlen($unit) > 12) throw new InvalidArgumentException('Unit is too long');

        self::q(
            'INSERT INTO finance_unit_economics
               (sbu_id, month, unit, volume, invoice_value, materials, distribution, other_variable, trade_marketing, source, entered_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE unit = VALUES(unit), volume = VALUES(volume), invoice_value = VALUES(invoice_value),
               materials = VALUES(materials), distribution = VALUES(distribution), other_variable = VALUES(other_variable),
               trade_marketing = VALUES(trade_marketing), source = VALUES(source), entered_by = VALUES(entered_by)',
            [Sbu::id(), $month, $unit, $num($d['volume'] ?? null, 'Volume'), $inv, $materials, $distribution, $other,
                $num($d['trade_marketing'] ?? null, 'Trade marketing'),
                ($s = trim((string)($d['source'] ?? ''))) === '' ? null : mb_substr(clean_text($s), 0, 160),
                Auth::user()['id'] ?? null]
        );
        self::$rows = null;
        Audit::log('FINANCE_UNIT_ECONOMICS_SAVE', 'finance_unit_economics', null, ['month' => $month, 'invoice_value' => $inv,
            'variable' => $materials + $distribution + $other]);
    }

    public static function delete(string $month): void
    {
        $month = self::month($month);
        self::q('DELETE FROM finance_unit_economics WHERE sbu_id = ? AND month = ?', [Sbu::id(), $month]);
        self::$rows = null;
        Audit::log('FINANCE_UNIT_ECONOMICS_DELETE', 'finance_unit_economics', null, ['month' => $month]);
    }

    /**
     * Rows pasted from the Variable cost analyses sheet, one month a line,
     * tab- or comma-separated, in this order:
     *   month, volume, invoice value, materials, distribution, other variable, trade marketing
     * A header line is skipped. Everything is validated before anything is saved.
     * Returns ['saved' => n].
     */
    public static function paste(string $text, string $source, string $unit): array
    {
        $rows = [];
        foreach (preg_split('/\R/', $text) as $i => $line) {
            if (trim($line) === '') continue;
            $cells = array_map('trim', str_contains($line, "\t") ? explode("\t", $line) : str_getcsv($line));
            if ($i === 0 && !preg_match('/\d/', $cells[0] ?? '')) continue;
            try {
                $rows[] = ['month' => self::month($cells[0] ?? ''), 'volume' => $cells[1] ?? null, 'invoice_value' => $cells[2] ?? null,
                    'materials' => $cells[3] ?? null, 'distribution' => $cells[4] ?? null, 'other_variable' => $cells[5] ?? null,
                    'trade_marketing' => $cells[6] ?? null, 'source' => $source, 'unit' => $unit];
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException('Line ' . ($i + 1) . ': ' . $e->getMessage());
            }
        }
        if (!$rows) throw new InvalidArgumentException('Nothing to import');
        Database::tx(function () use ($rows): void {
            foreach ($rows as $r) {
                try {
                    self::save($r);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException($r['month'] . ': ' . $e->getMessage());
                }
            }
        });
        return ['saved' => count($rows)];
    }

    /** '2025-01', 'Jan-25', 'Jan 2025', 'January 2025', '01/2025' -> '2025-01'. */
    public static function month(string $v): string
    {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $v)) return $v;
        if (preg_match('/^(0?[1-9]|1[0-2])[\/\-.](\d{4})$/', $v, $m)) return $m[2] . '-' . str_pad($m[1], 2, '0', STR_PAD_LEFT);
        if (preg_match('/^([A-Za-z]{3,9})[\s\-\']*(\d{2}|\d{4})$/', $v, $m)) {
            $d = DateTimeImmutable::createFromFormat('!M Y', ucfirst(strtolower(substr($m[1], 0, 3))) . ' ' . (strlen($m[2]) === 2 ? '20' . $m[2] : $m[2]));
            if ($d) return $d->format('Y-m');
        }
        throw new InvalidArgumentException('Month "' . $v . '" is not a month (use 2025-01 or Jan-25)');
    }

    /** The register for the page, with each month's margin. */
    public static function listing(): array
    {
        $items = [];
        foreach (self::rows() as $m => $r) {
            $items[] = ['month' => $m, 'unit' => $r['unit'], 'volume' => $r['volume'] === null ? null : (float)$r['volume'],
                'invoice_value' => (float)$r['invoice_value'], 'materials' => (float)$r['materials'],
                'distribution' => (float)$r['distribution'], 'other_variable' => (float)$r['other_variable'],
                'trade_marketing' => $r['trade_marketing'] === null ? null : (float)$r['trade_marketing'],
                'margin' => $r['margin'], 'source' => $r['source'], 'updated_at' => $r['updated_at']];
        }
        $recent = array_slice(array_keys(self::rows()), -self::TRAILING_MONTHS);
        return ['items' => array_reverse($items), 'trailing' => self::forMonths($recent)];
    }
}
