<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of MarketIntelService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Market\MarketIntelService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetMarketIntelService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to MarketIntelService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Market Intelligence: industry and market share figures, entered by
 * the market intelligence team, read by everyone.
 *
 *   ACCESS     MARKET_INTEL users write market share and nothing else;
 *              in an operating unit their own unit, in Head Office all
 *              four. An HOD may correct their own unit. Everyone reads.
 *   IMPORT     reads the BMD Industry Trend workbook as it is, and the
 *              panel's own template, into one figure per brand per month
 *   ANALYSIS   share, growth, YTD, month-on-month, competitor gaps,
 *              trend lines, forecasts (MarketForecast) and plain-language
 *              actions worked out from the figures
 *
 * Every number on the page comes from mi_values / mi_refs and can be
 * traced back to the upload that put it there.
 */
final class CementSheetMarketIntelService
{
    public const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    private const MONTH_WORDS = [
        'jan' => 1, 'january' => 1, 'feb' => 2, 'february' => 2, 'mar' => 3, 'march' => 3,
        'apr' => 4, 'april' => 4, 'may' => 5, 'jun' => 6, 'june' => 6, 'jul' => 7, 'july' => 7,
        'aug' => 8, 'august' => 8, 'sep' => 9, 'sept' => 9, 'september' => 9, 'oct' => 10,
        'october' => 10, 'nov' => 11, 'november' => 11, 'dec' => 12, 'december' => 12,
    ];

    /* ============================================================
       ACCESS
    ============================================================ */

    private static function role(): string
    {
        return (string)(Auth::user()['role_code'] ?? '');
    }

    /** Units this person can read: all four from Head Office, else their own. */
    public static function units(): array
    {
        $list = Sbu::isGroup() ? Sbu::operating() : [Sbu::current()];
        $out = [];
        foreach ($list as $u) {
            $id = (int)$u['id'];
            $out[] = ['id' => $id, 'name' => (string)$u['name'], 'code' => (string)($u['code'] ?? ''),
                      'can_edit' => self::canEdit($id)];
        }
        return $out;
    }

    public static function canView(int $sbu): bool
    {
        if ($sbu === Sbu::HEAD_OFFICE) return false;
        return Sbu::isGroup() ? true : ($sbu === Sbu::id() && Access::can('market_intel'));
    }

    public static function canEdit(int $sbu): bool
    {
        if ($sbu === Sbu::HEAD_OFFICE) return false;
        $role = self::role();
        if ($role === 'MARKET_INTEL') return Sbu::isGroup() || $sbu === Sbu::id();
        /* Staff: whoever their role lets edit Market Intelligence, in their own unit. */
        return !Sbu::isGroup() && $sbu === Sbu::id() && Access::can('market_intel', Access::EDIT);
    }

    public static function canEditAny(): bool
    {
        foreach (self::units() as $u) if ($u['can_edit']) return true;
        return false;
    }

    private static function need(int $sbu, bool $edit): void
    {
        if ($edit ? !self::canEdit($sbu) : !self::canView($sbu)) {
            throw new RuntimeException($edit
                ? 'Only the market intelligence team (or this unit\'s HOD) can change market share figures.'
                : 'That business unit is not yours to open.');
        }
    }

    /* ============================================================
       MASTER DATA
    ============================================================ */

    public static function meta(): array
    {
        $units = self::units();
        foreach ($units as &$u) {
            $u['categories'] = self::categories($u['id']);
        }
        unset($u);

        return [
            'units'    => $units,
            'group'    => Sbu::isGroup(),
            'can_edit' => self::canEditAny(),
            'months'   => self::MONTHS,
        ];
    }

    public static function categories(int $sbu): array
    {
        self::need($sbu, false);
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            "SELECT k.id, k.sbu_id, k.name, k.unit, k.keywords, k.sort_order,
                    (SELECT MAX(v.yr * 100 + v.mo) FROM mi_values v WHERE v.category_id = k.id) AS latest,
                    (SELECT COUNT(*) FROM mi_values v WHERE v.category_id = k.id) AS figures
               FROM mi_categories k
              WHERE k.sbu_id = ? AND k.status = 'ACTIVE'
              ORDER BY k.sort_order, k.name"
        );
        $stmt->execute([$sbu]);
        $out = [];
        foreach ($stmt->fetchAll() as $k) {
            $years = $pdo->prepare('SELECT DISTINCT yr FROM mi_values WHERE category_id = ? ORDER BY yr DESC');
            $years->execute([(int)$k['id']]);
            $refYears = $pdo->prepare('SELECT DISTINCT yr FROM mi_refs WHERE category_id = ? ORDER BY yr DESC');
            $refYears->execute([(int)$k['id']]);
            $latest = (int)($k['latest'] ?? 0);
            $out[] = [
                'id' => (int)$k['id'], 'sbu_id' => (int)$k['sbu_id'], 'name' => $k['name'], 'unit' => $k['unit'],
                'keywords' => $k['keywords'], 'figures' => (int)$k['figures'],
                'years' => array_map('intval', $years->fetchAll(PDO::FETCH_COLUMN)),
                'ref_years' => array_map('intval', $refYears->fetchAll(PDO::FETCH_COLUMN)),
                'latest' => $latest ? ['yr' => intdiv($latest, 100), 'mo' => $latest % 100] : null,
                'brands' => self::brands((int)$k['id']),
            ];
        }
        return $out;
    }

    public static function brands(int $categoryId): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT id, name, aliases, is_ours, is_others, sort_order, status
               FROM mi_brands WHERE category_id = ? ORDER BY status = 'ACTIVE' DESC, is_others, sort_order, name"
        );
        $stmt->execute([$categoryId]);
        return array_map(static fn($b) => [
            'id' => (int)$b['id'], 'name' => $b['name'], 'aliases' => $b['aliases'],
            'is_ours' => (bool)$b['is_ours'], 'is_others' => (bool)$b['is_others'],
            'sort_order' => (int)$b['sort_order'], 'active' => $b['status'] === 'ACTIVE',
        ], $stmt->fetchAll());
    }

    private static function category(int $id, bool $edit = false): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM mi_categories WHERE id = ?');
        $stmt->execute([$id]);
        $k = $stmt->fetch();
        if (!$k) throw new InvalidArgumentException('No such market.');
        self::need((int)$k['sbu_id'], $edit);
        return $k;
    }

    public static function saveCategory(array $b): array
    {
        $name = trim((string)($b['name'] ?? ''));
        $unit = trim((string)($b['unit'] ?? 'MT')) ?: 'MT';
        if ($name === '' || mb_strlen($name) > 120) throw new InvalidArgumentException('Give the market a name (up to 120 characters).');
        $kw = trim((string)($b['keywords'] ?? '')) ?: null;
        $pdo = Database::pdo();
        if (!empty($b['id'])) {
            $k = self::category((int)$b['id'], true);
            $pdo->prepare('UPDATE mi_categories SET name = ?, unit = ?, keywords = ? WHERE id = ?')
                ->execute([$name, mb_substr($unit, 0, 40), $kw, (int)$k['id']]);
            $id = (int)$k['id'];
        } else {
            $sbu = (int)($b['sbu_id'] ?? Sbu::id());
            self::need($sbu, true);
            $pdo->prepare('INSERT INTO mi_categories (sbu_id, name, unit, keywords, sort_order) VALUES (?,?,?,?,
                            (SELECT COALESCE(MAX(k2.sort_order),0)+1 FROM mi_categories k2 WHERE k2.sbu_id = ?))')
                ->execute([$sbu, $name, mb_substr($unit, 0, 40), $kw, $sbu]);
            $id = (int)$pdo->lastInsertId();
        }
        Audit::log('MI_MARKET_SAVE', 'mi_category', $id, ['name' => $name, 'unit' => $unit]);
        return ['id' => $id];
    }

    public static function saveBrand(array $b): array
    {
        $pdo = Database::pdo();
        $name = trim((string)($b['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) throw new InvalidArgumentException('Give the brand a name (up to 120 characters).');
        $aliases = trim((string)($b['aliases'] ?? '')) ?: null;
        $ours = !empty($b['is_ours']) ? 1 : 0;
        $others = !empty($b['is_others']) ? 1 : 0;
        $status = ($b['active'] ?? true) ? 'ACTIVE' : 'INACTIVE';

        if (!empty($b['id'])) {
            $row = $pdo->prepare('SELECT * FROM mi_brands WHERE id = ?');
            $row->execute([(int)$b['id']]);
            $row = $row->fetch();
            if (!$row) throw new InvalidArgumentException('No such brand.');
            $k = self::category((int)$row['category_id'], true);
            $id = (int)$row['id'];
            $pdo->prepare('UPDATE mi_brands SET name = ?, aliases = ?, is_ours = ?, is_others = ?, status = ? WHERE id = ?')
                ->execute([$name, $aliases, $ours, $others, $status, $id]);
        } else {
            $k = self::category((int)($b['category_id'] ?? 0), true);
            $pdo->prepare('INSERT INTO mi_brands (sbu_id, category_id, name, aliases, is_ours, is_others, sort_order)
                           VALUES (?,?,?,?,?,?, (SELECT COALESCE(MAX(b2.sort_order),0)+1 FROM mi_brands b2 WHERE b2.category_id = ?))')
                ->execute([(int)$k['sbu_id'], (int)$k['id'], $name, $aliases, $ours, $others, (int)$k['id']]);
            $id = (int)$pdo->lastInsertId();
        }
        /* One brand is ours in a market. */
        if ($ours) {
            $pdo->prepare('UPDATE mi_brands SET is_ours = 0 WHERE category_id = ? AND id <> ?')->execute([(int)$k['id'], $id]);
        }
        Audit::log('MI_BRAND_SAVE', 'mi_brand', $id, ['name' => $name, 'ours' => $ours]);
        return ['id' => $id];
    }

    /** Type one figure straight into the grid; blank removes it. */
    public static function setValue(array $b): array
    {
        $brand = Database::pdo()->prepare('SELECT * FROM mi_brands WHERE id = ?');
        $brand->execute([(int)($b['brand_id'] ?? 0)]);
        $brand = $brand->fetch();
        if (!$brand) throw new InvalidArgumentException('No such brand.');
        $k = self::category((int)$brand['category_id'], true);
        $yr = (int)($b['yr'] ?? 0);
        $mo = (int)($b['mo'] ?? 0);
        if ($yr < 2000 || $yr > 2100 || $mo < 1 || $mo > 12) throw new InvalidArgumentException('Pick a real month.');
        $raw = trim((string)($b['value'] ?? ''));
        $pdo = Database::pdo();
        if ($raw === '') {
            $pdo->prepare('DELETE FROM mi_values WHERE brand_id = ? AND yr = ? AND mo = ?')->execute([(int)$brand['id'], $yr, $mo]);
            Audit::log('MI_VALUE_CLEAR', 'mi_brand', (int)$brand['id'], ['yr' => $yr, 'mo' => $mo]);
            return ['value' => null];
        }
        $v = self::number($raw);
        if ($v === null || $v < 0) throw new InvalidArgumentException('Type the figure as a number, 0 or more.');
        $pdo->prepare('INSERT INTO mi_values (sbu_id, category_id, brand_id, yr, mo, value, updated_by)
                       VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by)')
            ->execute([(int)$k['sbu_id'], (int)$k['id'], (int)$brand['id'], $yr, $mo, $v, (int)(Auth::user()['id'] ?? 0)]);
        Audit::log('MI_VALUE_SET', 'mi_brand', (int)$brand['id'], ['yr' => $yr, 'mo' => $mo, 'value' => $v]);
        return ['value' => $v];
    }

    public static function clearYear(int $categoryId, int $yr): array
    {
        $k = self::category($categoryId, true);
        $pdo = Database::pdo();
        $a = $pdo->prepare('DELETE FROM mi_values WHERE category_id = ? AND yr = ?');
        $a->execute([(int)$k['id'], $yr]);
        $r = $pdo->prepare('DELETE FROM mi_refs WHERE category_id = ? AND yr = ?');
        $r->execute([(int)$k['id'], $yr]);
        Audit::log('MI_YEAR_CLEAR', 'mi_category', (int)$k['id'], ['yr' => $yr, 'values' => $a->rowCount()]);
        return ['removed' => $a->rowCount() + $r->rowCount()];
    }

    /* ============================================================
       IMPORT: READING A WORKBOOK
    ============================================================ */

    public static function readWorkbook(string $binary, string $fileName): array
    {
        if (!self::canEditAny()) {
            throw new RuntimeException('Only the market intelligence team (or an HOD) can upload market share figures.');
        }
        $lower = strtolower($fileName);
        $book = str_ends_with($lower, '.csv') || str_ends_with($lower, '.tsv')
            ? XlsxReader::readCsv($binary, pathinfo($fileName, PATHINFO_FILENAME))
            : XlsxReader::read($binary);

        $tables = [];
        $empty = [];
        foreach ($book['sheets'] as $sheet) {
            $found = self::parseSheet((string)$sheet, $book['rows'][$sheet] ?? []);
            if (!$found) {
                $empty[] = (string)$sheet;
                continue;
            }
            foreach ($found as $t) {
                $tables[] = self::previewTable($t);
            }
        }

        /* Two tables for the same market and year: the first one counts. */
        $seen = [];
        foreach ($tables as &$t) {
            $key = ($t['category_id'] ?? 0) . '|' . $t['year'];
            if (!empty($t['category_id']) && isset($seen[$key])) {
                $t['include'] = false;
                $t['notes'][] = 'Same market and year as the table on ' . $seen[$key] . ' -- left out so it does not '
                    . 'overwrite it. Tick it to load this one instead.';
            } else {
                $seen[$key] = '"' . $t['sheet'] . '" row ' . $t['header_row'];
            }
        }
        unset($t);

        return ['file' => $fileName, 'tables' => $tables, 'skipped_sheets' => $empty];
    }

    /** A month heading: "Jan", "January", "Aug'26", "June'26", "Aug 2025". */
    private static function monthToken(string $s): ?array
    {
        $s = strtolower(trim(str_replace(['’', '`', '‘'], "'", $s)));
        if (!preg_match("/^([a-z]{3,9})\\.?\\s*(?:['\\-,\\s]\\s*(\\d{2}|\\d{4}))?$/", $s, $m)) return null;
        if (!isset(self::MONTH_WORDS[$m[1]])) return null;
        $yr = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null;
        if ($yr !== null && $yr < 100) $yr += 2000;
        return [self::MONTH_WORDS[$m[1]], $yr];
    }

    private static function number($v): ?float
    {
        if ($v === null) return null;
        $s = trim(str_replace([',', ' ', "\u{00A0}"], '', (string)$v));
        if ($s === '' || $s === '-' || $s === '?' || strcasecmp($s, 'n/a') === 0) return null;
        if (!is_numeric($s)) return null;
        $f = (float)$s;
        return is_finite($f) ? $f : null;
    }

    /**
     * Every table on a sheet: a heading row with three or more months
     * (or Brand + a monthly average), the brand rows under it, down to
     * the Total and the blank line after it.
     */
    public static function parseSheet(string $sheet, array $rows): array
    {
        ksort($rows);
        $rowNos = array_keys($rows);
        $tables = [];

        foreach ($rowNos as $idx => $r) {
            $cells = $rows[$r];
            $months = 0;
            $brandCol = null;
            $avgCol = null;
            foreach ($cells as $c => $v) {
                $v = trim((string)$v);
                if ($v === '') continue;
                if (self::monthToken($v)) $months++;
                if (preg_match('/^(brand|brands|company|name|particulars)$/i', $v)) $brandCol = $c;
                if (preg_match('/avg|average/i', $v)) $avgCol = $c;
            }
            if ($months >= 3 || ($brandCol !== null && $avgCol !== null)) {
                $tables[] = self::readTable($sheet, $rows, $rowNos, $idx);
            }
        }

        return array_values(array_filter($tables, static fn($t) => $t && $t['lines']));
    }

    private static function readTable(string $sheet, array $rows, array $rowNos, int $idx): ?array
    {
        $hr = $rowNos[$idx];
        $head = $rows[$hr];

        /* What sits above the heading: a title line and, on our template,
           Company / Market / Measured in / Year / Reporting month. */
        $info = [];
        $titles = [];
        for ($k = $idx - 1; $k >= 0 && $k >= $idx - 9; $k--) {
            $r = $rowNos[$k];
            if ($hr - $r > 9) break;
            $cells = array_values(array_filter(array_map(static fn($v) => trim((string)$v), $rows[$r]), static fn($v) => $v !== ''));
            if (!$cells) continue;
            $lab = strtolower(rtrim($cells[0], ': '));
            $val = $cells[1] ?? '';
            if (in_array($lab, ['company', 'business unit', 'unit name'], true)) $info['company'] = $val;
            elseif (in_array($lab, ['market', 'category', 'product', 'industry'], true)) $info['market'] = $val;
            elseif (in_array($lab, ['measured in', 'uom', 'unit of measure'], true)) $info['unit'] = $val;
            elseif ($lab === 'year') $info['year'] = $val;
            elseif ($lab === 'reporting month') $info['month'] = $val;
            else $titles[] = implode(' ', $cells);
        }
        $title = implode(' | ', array_reverse($titles));

        /* Columns under a "Growth" or "Share %" banner on the row above
           are worked out from the figures -- the BMD cement sheet repeats
           "Aug'26" under "Share %", and those are shares, not tonnes. */
        $derived = [];
        if ($idx > 0 && $rowNos[$idx - 1] === $hr - 1) {
            $above = $rows[$hr - 1];
            ksort($above);
            $on = false;
            $width = $head ? max(array_keys($head)) : 0;
            for ($c = 0; $c <= $width; $c++) {
                $t = trim((string)($above[$c] ?? ''));
                if ($t !== '') $on = (bool)preg_match('/share|growth|gr\s*%|%|change|index/i', $t);
                if ($on) $derived[$c] = true;
            }
        }

        /* Classify the heading's columns. */
        $cols = [];
        $brandCol = null;
        $firstData = PHP_INT_MAX;
        $explicitYears = [];
        $taken = [];
        foreach ($head as $c => $v) {
            $v = trim((string)$v);
            if ($v === '' || isset($derived[$c])) continue;
            $low = strtolower($v);
            if (preg_match('/^(brand|brands|company|name|particulars)$/i', $v)) { $brandCol = $c; continue; }
            if ($t = self::monthToken($v)) {
                /* The same month twice: the first is the figure, a later one a share. */
                $key = $t[0] . '|' . ($t[1] ?? '');
                if (isset($taken[$key])) continue;
                $taken[$key] = true;
                $cols[$c] = ['kind' => 'month', 'mo' => $t[0], 'yr' => $t[1]];
                if ($t[1]) $explicitYears[] = $t[1];
                $firstData = min($firstData, $c);
                continue;
            }
            if (preg_match("/^ytd\\s*['’\\-\\s]*(\\d{2}|\\d{4})?$/i", $v, $m)) {
                $yr = isset($m[1]) && $m[1] !== '' ? ((int)$m[1] < 100 ? 2000 + (int)$m[1] : (int)$m[1]) : null;
                if (isset($taken['ytd|' . $yr])) continue;
                $taken['ytd|' . $yr] = true;
                $cols[$c] = ['kind' => 'ytd', 'yr' => $yr];
                continue;
            }
            if (preg_match('/^(ytd\s*ly|ly\s*ytd|last\s*year\s*ytd|ytd\s*last\s*year)$/i', $v)) { $cols[$c] = ['kind' => 'ytd_ly']; continue; }
            if (preg_match('/^(same\s*month\s*ly|ly\s*same\s*month|last\s*year\s*same\s*month|same\s*month\s*last\s*year)$/i', $v)) { $cols[$c] = ['kind' => 'ly_same']; continue; }
            if (preg_match('/avg|average/i', $low)) { $cols[$c] = ['kind' => 'avg']; $firstData = min($firstData, $c); continue; }
        }

        /* The table's year: the template's Year cell, then month headings
           that carry one, then a year in the title, then this year. */
        $year = null;
        $source = '';
        if (!empty($info['year']) && preg_match('/(20\d{2})/', (string)$info['year'], $m)) { $year = (int)$m[1]; $source = 'the Year cell'; }
        if (!$year && $explicitYears) { $year = max($explicitYears); $source = 'the month headings'; }
        if (!$year && preg_match_all('/\b(20\d{2})\b/', $title . ' ' . $sheet, $m)) { $year = (int)end($m[1]); $source = 'the title'; }
        if (!$year) { $year = (int)date('Y'); $source = 'this year (nothing in the sheet said)'; }

        /* A month heading with no year belongs to the table's year. */
        foreach ($cols as &$cc) {
            if ($cc['kind'] === 'month' && $cc['yr'] === null) $cc['yr'] = $year;
        }
        unset($cc);

        if ($brandCol === null) {
            /* The brand is the last text column before the first figure. */
            $brandCol = max(0, ($firstData === PHP_INT_MAX ? 1 : $firstData) - 1);
        }

        /* The rows. */
        $lines = [];
        $notes = [];
        $sawTotal = false;
        $blank = 0;
        for ($k = $idx + 1, $n = count($rowNos); $k < $n; $k++) {
            $r = $rowNos[$k];
            if ($r - $rowNos[$k - 1] > 1) $blank += $r - $rowNos[$k - 1] - 1;
            $cells = $rows[$r];

            /* Another table starts here. */
            $mcount = 0;
            foreach ($cells as $v) if (self::monthToken(trim((string)$v))) $mcount++;
            if ($mcount >= 3) break;

            $label = trim((string)($cells[$brandCol] ?? ''));
            if ($label === '' || is_numeric(str_replace(',', '', $label))) {
                $label = '';
                for ($c = 0; $c < $brandCol + 1; $c++) {
                    $t = trim((string)($cells[$c] ?? ''));
                    if ($t !== '' && !is_numeric(str_replace(',', '', $t))) { $label = $t; break; }
                }
            }
            $vals = [];
            foreach ($cols as $c => $def) {
                $v = self::number($cells[$c] ?? null);
                if ($v !== null) $vals[$c] = $v;
            }
            if ($label === '' && !$vals) {
                $blank++;
                if ($sawTotal || $blank > 8) break;
                continue;
            }
            if ($sawTotal && $blank > 0) break;
            $blank = 0;
            if ($label === '') continue;

            $low = strtolower(preg_replace('/\s+/', ' ', $label));
            if (preg_match('/^(s\.?\s*total|sub[\s\-]*total|g\.?\s*total|grand\s*total|total( industry| ms| market)?|industry( total)?)\b/', $low)) {
                $sawTotal = true;
                continue;
            }
            if (preg_match('/share|mkt|growth|%|^gr\b|^sl$/', $low)) continue;

            $line = ['row' => $r, 'label' => $label, 'values' => [], 'ly' => [], 'ytd_ly' => null, 'avg' => null, 'ly_same' => null];
            foreach ($vals as $c => $v) {
                $def = $cols[$c];
                if ($def['kind'] === 'month') {
                    if ($def['yr'] === $year) $line['values'][$def['mo']] = $v;
                    elseif ($def['yr'] === $year - 1) $line['ly'][$def['mo']] = $v;
                } elseif ($def['kind'] === 'ytd' && $def['yr'] !== null && $def['yr'] === $year - 1) {
                    $line['ytd_ly'] = $v;
                } elseif ($def['kind'] === 'ytd_ly') {
                    $line['ytd_ly'] = $v;
                } elseif ($def['kind'] === 'ly_same') {
                    $line['ly_same'] = $v;
                } elseif ($def['kind'] === 'avg') {
                    $line['avg'] = $v;
                }
            }
            if (!$line['values'] && !$line['ly'] && $line['ytd_ly'] === null && $line['avg'] === null && $line['ly_same'] === null) continue;
            $lines[] = $line;
        }

        /* The reporting month: the template says so; otherwise the last
           month with figures. Last year's single-number columns belong to it. */
        /* A month added but the drop-down left on the old one (September
           typed in, Reporting month still "Aug"): the months load as usual,
           but "Same month LY" and "YTD LY" could be August's (as the file
           came) or September's (retyped), so they are left out rather than
           filed against the wrong month -- they would overwrite last year. */
        $rmData = null;
        foreach ($lines as $l) if ($l['values']) $rmData = max($rmData ?? 0, max(array_keys($l['values'])));
        $rmInfo = !empty($info['month']) && ($tok = self::monthToken((string)$info['month'])) ? (int)$tok[0] : null;
        $rm = $rmData !== null || $rmInfo !== null ? max($rmData ?? 0, $rmInfo ?? 0) : null;
        $behind = $rmInfo && $rmData && $rmData > $rmInfo;
        $dropped = false;
        foreach ($lines as &$l) {
            if ($behind && ($l['ly_same'] !== null || $l['ytd_ly'] !== null)) {
                $l['ytd_ly'] = null;
                $dropped = true;
            } elseif ($l['ly_same'] !== null && $rm) {
                $l['ly'][$rm] = $l['ly_same'];
            }
            unset($l['ly_same']);
        }
        unset($l);
        if ($dropped) {
            $a = self::MONTHS[$rmInfo - 1];
            $b = self::MONTHS[$rmData - 1];
            $notes[] = 'The sheet has figures up to ' . $b . ' but its Reporting month still says ' . $a . ', so "Same month LY" and "YTD LY" were left out -- '
                . 'they could be ' . $a . '\'s or ' . $b . '\'s. The monthly figures load as usual. To load last year\'s too, set Reporting month to ' . $b . ', check those two columns and upload again.';
        }
        $lines = array_values(array_filter($lines, static fn($l) => $l['values'] || $l['ly'] || $l['ytd_ly'] !== null || $l['avg'] !== null));

        $kind = array_filter($cols, static fn($d) => $d['kind'] === 'month') ? 'monthly' : 'avg';
        if ($kind === 'avg') $notes[] = 'Only a monthly average per brand -- saved as the year\'s average and shown as a share. '
            . 'Fill the months in the template to get trends and growth.';

        $unitHint = null;
        $blob = strtolower($title . ' ' . ($info['unit'] ?? '') . ' ' . implode(' ', array_map('strval', $head)));
        if (str_contains($blob, 'crore')) $unitHint = 'Crore BDT';
        elseif (str_contains($blob, 'lakh')) $unitHint = 'Lakh BDT';
        elseif (preg_match('/\bmt\b|metric ton/', $blob)) $unitHint = 'MT';

        return [
            'sheet' => $sheet, 'header_row' => $hr, 'title' => $title, 'info' => $info,
            'year' => $year, 'year_source' => $source, 'report_month' => $rm, 'kind' => $kind,
            'unit_hint' => $unitHint, 'lines' => $lines, 'notes' => $notes,
        ];
    }

    /* ============================================================
       IMPORT: MATCHING AND PREVIEW
    ============================================================ */

    private static function norm(string $s): string
    {
        $s = strtolower($s);
        $s = (string)preg_replace('/\(.*$/s', '', $s);
        $s = str_replace('&', 'and', $s);
        return (string)preg_replace('/[^a-z0-9]/', '', $s);
    }

    private static function cleanName(string $label): string
    {
        $n = trim((string)preg_replace('/\s*\(.*$/s', '', $label));
        $n = $n !== '' ? $n : trim($label);
        return mb_substr((string)preg_replace('/\s+/', ' ', $n), 0, 120);
    }

    /**
     * Which market a table is: the Market cell, else words in the sheet
     * name and title. Every market in the group is considered, so a
     * sheet that belongs to another company is recognised as such and
     * left out, rather than landing in the one market this person can
     * edit.
     */
    private static function detectCategory(array &$t): array
    {
        $all = Database::pdo()->query(
            "SELECT k.id, k.sbu_id, k.name, k.unit, k.keywords, s.name AS unit_name
               FROM mi_categories k JOIN sbu s ON s.id = k.sbu_id
              WHERE k.status = 'ACTIVE' ORDER BY k.sbu_id, k.sort_order"
        )->fetchAll();
        foreach ($all as &$k) {
            $k['id'] = (int)$k['id'];
            $k['sbu_id'] = (int)$k['sbu_id'];
        }
        unset($k);
        $mine = array_values(array_filter($all, fn($k) => self::canEdit($k['sbu_id'])));
        if (!$mine) return [null, 'none'];

        $pick = static function (?array $k) use (&$t): array {
            if ($k === null) return [null, 'none'];
            if (!self::canEdit($k['sbu_id'])) {
                $t['notes'][] = 'This looks like ' . $k['unit_name'] . '\'s ' . $k['name'] . ' -- not a market you load, so it is left out.';
                return [null, 'other_unit'];
            }
            return [$k, 'guess'];
        };

        if (!empty($t['info']['market'])) {
            $want = self::norm((string)$t['info']['market']);
            $co = self::norm((string)($t['info']['company'] ?? ''));
            foreach ([true, false] as $strict) {
                foreach ($all as $k) {
                    if (self::norm($k['name']) === $want && (!$strict || $co === '' || self::norm($k['unit_name']) === $co)) {
                        [$hit, $how] = $pick($k);
                        return [$hit, $hit ? 'exact' : $how];
                    }
                }
            }
        }

        $text = ' ' . strtolower($t['sheet'] . ' ' . $t['title'] . ' ' . ($t['info']['market'] ?? '')) . ' ';
        $best = null;
        $score = 0;
        foreach ($all as $k) {
            $words = array_filter(array_map('trim', explode(',', strtolower((string)$k['keywords']))));
            $words[] = strtolower($k['name']);
            foreach ($words as $w) {
                if ($w !== '' && preg_match('/(?<![a-z0-9])' . preg_quote($w, '/') . '(?![a-z0-9])/', $text) && strlen($w) > $score) {
                    $score = strlen($w);
                    $best = $k;
                }
            }
        }
        if ($best) return $pick($best);
        return count($mine) === 1 ? [$mine[0], 'only'] : [null, 'none'];
    }

    private static function matchBrand(array $brands, string $label): array
    {
        $key = self::norm($label);
        if (str_starts_with($key, 'other')) {
            foreach ($brands as $b) if ($b['is_others']) return ['id' => $b['id'], 'name' => $b['name'], 'is_ours' => false, 'is_others' => true, 'new' => false];
            return ['id' => null, 'name' => 'Others', 'is_ours' => false, 'is_others' => true, 'new' => true];
        }
        foreach ($brands as $b) {
            $keys = [self::norm($b['name'])];
            foreach (explode(',', (string)$b['aliases']) as $a) if (trim($a) !== '') $keys[] = self::norm($a);
            if (in_array($key, $keys, true)) {
                return ['id' => $b['id'], 'name' => $b['name'], 'is_ours' => $b['is_ours'], 'is_others' => $b['is_others'], 'new' => false];
            }
        }
        if (strlen($key) >= 5) {
            foreach ($brands as $b) {
                if (levenshtein($key, self::norm($b['name'])) <= 1) {
                    return ['id' => $b['id'], 'name' => $b['name'], 'is_ours' => $b['is_ours'], 'is_others' => $b['is_others'],
                            'new' => false, 'note' => '"' . trim($label) . '" read as ' . $b['name']];
                }
            }
        }
        return ['id' => null, 'name' => self::cleanName($label), 'is_ours' => false, 'is_others' => false, 'new' => true];
    }

    /**
     * A table as it will be loaded: its market, each line's brand, and
     * how many figures are new, changed or the same as on the register.
     */
    public static function previewTable(array $t, ?int $categoryId = null, ?int $year = null): array
    {
        $t['notes'] = $t['notes'] ?? [];
        if ($year) {
            $t['year'] = $year;
            $t['year_source'] = 'you';
        }
        if ($categoryId) {
            $k = self::category($categoryId, true);
            $cat = ['id' => (int)$k['id'], 'sbu_id' => (int)$k['sbu_id'], 'name' => $k['name'], 'unit' => $k['unit']];
            $how = 'you';
        } else {
            [$cat, $how] = self::detectCategory($t);
        }
        $t['category_id'] = $cat['id'] ?? null;
        $t['category_how'] = $how;
        $t['category_name'] = $cat['name'] ?? null;
        $t['sbu_id'] = $cat['sbu_id'] ?? null;
        $t['unit'] = $cat['unit'] ?? null;
        $t['include'] = $t['include'] ?? ($cat !== null);
        if (!$cat && $how === 'none') $t['notes'][] = 'Which market is this? Pick it above -- nothing on the sheet said.';
        if ($cat && $t['unit_hint'] && $cat['unit'] && self::norm((string)$t['unit_hint']) !== self::norm((string)$cat['unit'])) {
            $t['notes'][] = 'The sheet says ' . $t['unit_hint'] . '; this market is kept in ' . $cat['unit'] . '. Check the figures are in the same unit.';
        }

        $brands = $cat ? self::brands((int)$cat['id']) : [];
        $existing = [];
        $existingRefs = [];
        if ($cat) {
            $s = Database::pdo()->prepare('SELECT brand_id, yr, mo, value FROM mi_values WHERE category_id = ? AND yr IN (?, ?)');
            $s->execute([(int)$cat['id'], (int)$t['year'], (int)$t['year'] - 1]);
            foreach ($s->fetchAll() as $r) $existing[(int)$r['brand_id']][(int)$r['yr']][(int)$r['mo']] = (float)$r['value'];
            $s = Database::pdo()->prepare('SELECT brand_id, yr, kind, upto_mo, value FROM mi_refs WHERE category_id = ?');
            $s->execute([(int)$cat['id']]);
            foreach ($s->fetchAll() as $r) $existingRefs[(int)$r['brand_id']][(int)$r['yr']][$r['kind']][(int)$r['upto_mo']] = (float)$r['value'];
        }

        $counts = ['new' => 0, 'changed' => 0, 'same' => 0, 'brands_new' => 0];
        $seen = [];
        $ours = false;
        foreach ($t['lines'] as &$l) {
            $l['include'] = $l['include'] ?? true;
            $m = $cat ? self::matchBrand($brands, (string)$l['label']) : ['id' => null, 'name' => self::cleanName((string)$l['label']), 'is_ours' => false, 'is_others' => false, 'new' => true];
            $l['brand'] = $m;
            $key = $m['id'] ? 'b' . $m['id'] : 'n' . self::norm($m['name']);
            if (isset($seen[$key])) {
                $l['include'] = false;
                $l['note'] = 'Same brand as row ' . $seen[$key] . ' -- left out.';
            } else {
                $seen[$key] = $l['row'];
            }
            if (!empty($m['note'])) $l['note'] = $m['note'];
            if (!$l['include']) continue;
            if ($m['is_ours']) $ours = true;
            if ($m['new']) $counts['brands_new']++;
            $cmp = static function (?float $old, float $new) use (&$counts): string {
                if ($old === null) { $counts['new']++; return 'new'; }
                if (abs($old - $new) > 1e-6) { $counts['changed']++; return 'changed'; }
                $counts['same']++;
                return 'same';
            };
            $l['state'] = [];
            foreach ($l['values'] as $mo => $v) $l['state']['v' . $mo] = $cmp($m['id'] ? ($existing[$m['id']][$t['year']][$mo] ?? null) : null, (float)$v);
            foreach ($l['ly'] as $mo => $v) $l['state']['l' . $mo] = $cmp($m['id'] ? ($existing[$m['id']][$t['year'] - 1][$mo] ?? null) : null, (float)$v);
            if ($l['ytd_ly'] !== null && $t['report_month']) {
                $l['state']['ytd'] = $cmp($m['id'] ? ($existingRefs[$m['id']][$t['year'] - 1]['YTD'][$t['report_month']] ?? null) : null, (float)$l['ytd_ly']);
            }
            if ($l['avg'] !== null) {
                $l['state']['avg'] = $cmp($m['id'] ? ($existingRefs[$m['id']][$t['year']]['AVG'][0] ?? null) : null, (float)$l['avg']);
            }
        }
        unset($l);
        if ($cat && !$ours) {
            $t['notes'][] = 'None of these rows is our brand (' . (implode(', ', array_column(array_filter($brands, fn($b) => $b['is_ours']), 'name')) ?: 'not set') . '). '
                . 'Shares and growth need it -- check the brand names.';
        }
        $t['counts'] = $counts;
        $months = [];
        $lyMonths = [];
        foreach ($t['lines'] as $l) {
            $months = array_merge($months, array_keys($l['values']));
            $lyMonths = array_merge($lyMonths, array_keys($l['ly']));
        }
        $t['months'] = array_values(array_unique($months));
        sort($t['months']);
        $t['ly_months'] = array_values(array_unique($lyMonths));
        sort($t['ly_months']);
        $t['key'] = $t['sheet'] . '|' . $t['header_row'];
        return $t;
    }

    /* ============================================================
       IMPORT: SAVING
    ============================================================ */

    public static function commit(array $body): array
    {
        $file = mb_substr(trim((string)($body['file'] ?? '')), 0, 255) ?: null;
        $tables = (array)($body['tables'] ?? []);
        $userId = (int)(Auth::user()['id'] ?? 0);
        $pdo = Database::pdo();
        $done = [];

        foreach ($tables as $raw) {
            if (empty($raw['include'])) continue;
            $catId = (int)($raw['category_id'] ?? 0);
            $year = (int)($raw['year'] ?? 0);
            if (!$catId) throw new InvalidArgumentException('Pick the market for "' . ($raw['sheet'] ?? 'a table') . '".');
            if ($year < 2000 || $year > 2100) throw new InvalidArgumentException('The year on "' . ($raw['sheet'] ?? '') . '" is not a year.');

            /* Only what the person sent, re-checked here. */
            $clean = [];
            foreach ((array)($raw['lines'] ?? []) as $l) {
                $line = ['row' => (int)($l['row'] ?? 0), 'label' => mb_substr(trim((string)($l['label'] ?? '')), 0, 200),
                         'values' => [], 'ly' => [], 'ytd_ly' => null, 'avg' => null, 'include' => !empty($l['include'])];
                if ($line['label'] === '') continue;
                foreach (['values', 'ly'] as $f) {
                    foreach ((array)($l[$f] ?? []) as $mo => $v) {
                        $mo = (int)$mo;
                        $v = self::number($v);
                        if ($mo < 1 || $mo > 12 || $v === null) continue;
                        if ($v < 0) throw new InvalidArgumentException($line['label'] . ': a negative figure (' . $v . ') is not a sale.');
                        $line[$f][$mo] = $v;
                    }
                }
                foreach (['ytd_ly', 'avg'] as $f) {
                    $v = self::number($l[$f] ?? null);
                    if ($v !== null && $v >= 0) $line[$f] = $v;
                }
                $clean[] = $line;
            }
            $t = [
                'sheet' => mb_substr((string)($raw['sheet'] ?? ''), 0, 120), 'header_row' => (int)($raw['header_row'] ?? 0),
                'title' => '', 'info' => [], 'year' => $year, 'year_source' => 'you',
                'report_month' => ($rm = (int)($raw['report_month'] ?? 0)) >= 1 && $rm <= 12 ? $rm : null,
                'kind' => (string)($raw['kind'] ?? 'monthly'), 'unit_hint' => null, 'lines' => $clean, 'notes' => [],
            ];
            $t = self::previewTable($t, $catId, $year);
            $k = self::category($catId, true);

            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO mi_batches (sbu_id, category_id, file_name, sheet_name, yr, created_by) VALUES (?,?,?,?,?,?)')
                    ->execute([(int)$k['sbu_id'], $catId, $file, $t['sheet'], $year, $userId]);
                $batch = (int)$pdo->lastInsertId();

                $ins = $pdo->prepare('INSERT INTO mi_values (sbu_id, category_id, brand_id, yr, mo, value, batch_id, updated_by)
                                      VALUES (?,?,?,?,?,?,?,?)
                                      ON DUPLICATE KEY UPDATE value = VALUES(value), batch_id = VALUES(batch_id), updated_by = VALUES(updated_by)');
                $ref = $pdo->prepare('INSERT INTO mi_refs (sbu_id, category_id, brand_id, yr, kind, upto_mo, value, batch_id, updated_by)
                                      VALUES (?,?,?,?,?,?,?,?,?)
                                      ON DUPLICATE KEY UPDATE value = VALUES(value), batch_id = VALUES(batch_id), updated_by = VALUES(updated_by)');
                $newBrand = $pdo->prepare('INSERT INTO mi_brands (sbu_id, category_id, name, is_others, sort_order)
                                           VALUES (?,?,?,?, (SELECT COALESCE(MAX(b2.sort_order),0)+1 FROM mi_brands b2 WHERE b2.category_id = ?))');
                $n = ['new' => 0, 'changed' => 0, 'same' => 0, 'brands' => 0];

                foreach ($t['lines'] as $l) {
                    if (empty($l['include'])) continue;
                    $bid = $l['brand']['id'];
                    if (!$bid) {
                        $find = $pdo->prepare('SELECT id FROM mi_brands WHERE category_id = ? AND name = ?');
                        $find->execute([$catId, $l['brand']['name']]);
                        $bid = (int)($find->fetchColumn() ?: 0);
                        if (!$bid) {
                            $newBrand->execute([(int)$k['sbu_id'], $catId, $l['brand']['name'], $l['brand']['is_others'] ? 1 : 0, $catId]);
                            $bid = (int)$pdo->lastInsertId();
                            $n['brands']++;
                        }
                    }
                    foreach ($l['state'] as $key => $state) $n[$state]++;
                    foreach ($l['values'] as $mo => $v) {
                        if (($l['state']['v' . $mo] ?? 'new') !== 'same') $ins->execute([(int)$k['sbu_id'], $catId, $bid, $year, $mo, $v, $batch, $userId]);
                    }
                    foreach ($l['ly'] as $mo => $v) {
                        if (($l['state']['l' . $mo] ?? 'new') !== 'same') $ins->execute([(int)$k['sbu_id'], $catId, $bid, $year - 1, $mo, $v, $batch, $userId]);
                    }
                    if ($l['ytd_ly'] !== null && $t['report_month']) {
                        $ref->execute([(int)$k['sbu_id'], $catId, $bid, $year - 1, 'YTD', $t['report_month'], $l['ytd_ly'], $batch, $userId]);
                    }
                    if ($l['avg'] !== null) {
                        $ref->execute([(int)$k['sbu_id'], $catId, $bid, $year, 'AVG', 0, $l['avg'], $batch, $userId]);
                    }
                }
                $pdo->prepare('UPDATE mi_batches SET cells_new = ?, cells_changed = ?, cells_same = ? WHERE id = ?')
                    ->execute([$n['new'], $n['changed'], $n['same'], $batch]);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            Audit::log('MI_IMPORT', 'mi_category', $catId, ['file' => $file, 'sheet' => $t['sheet'], 'year' => $year] + $n);
            $done[] = ['sheet' => $t['sheet'], 'category' => $t['category_name'], 'category_id' => $catId, 'year' => $year] + $n;
        }

        if (!$done) throw new InvalidArgumentException('Nothing was ticked to load.');
        return ['loaded' => $done];
    }

    public static function batches(int $sbu): array
    {
        self::need($sbu, false);
        $s = Database::pdo()->prepare(
            'SELECT b.id, b.file_name, b.sheet_name, b.yr, b.cells_new, b.cells_changed, b.cells_same, b.created_at,
                    k.name AS market, u.full_name AS by_name
               FROM mi_batches b LEFT JOIN mi_categories k ON k.id = b.category_id LEFT JOIN users u ON u.id = b.created_by
              WHERE b.sbu_id = ? ORDER BY b.id DESC LIMIT 30'
        );
        $s->execute([$sbu]);
        return $s->fetchAll();
    }

    /* ============================================================
       TEMPLATE
    ============================================================ */

    public static function template(int $sbu, ?int $categoryId, int $year): array
    {
        self::need($sbu, false);
        if ($year < 2000 || $year > 2100) throw new InvalidArgumentException('Pick a year between 2000 and 2100.');
        $unit = Sbu::find($sbu) ?? ['name' => 'Unit', 'code' => ''];
        $cats = array_values(array_filter(self::categories($sbu), static fn($k) => !$categoryId || $k['id'] === $categoryId));
        if (!$cats) throw new InvalidArgumentException('This unit has no markets set up yet. Add one on Market Intelligence -> Markets and brands.');

        $markets = [];
        foreach ($cats as $k) {
            [$brands, $V, $R] = self::load((int)$k['id']);
            /* Which month the file reports: the latest with figures, else last month. */
            $rm = 0;
            foreach ($V as $byYr) foreach (array_keys($byYr[$year] ?? []) as $mo) $rm = max($rm, $mo);
            /* A past year is filled January to December; a year still to come starts at January. */
            $now = (int)date('Y');
            if ($year < $now) $rm = 12;
            if (!$rm) $rm = $year === $now ? max(1, (int)date('n') - 1) : 1;

            $values = $ly = $ytdLy = [];
            foreach ($brands as $b) {
                $values[$b['id']] = $V[$b['id']][$year] ?? [];
                if (isset($V[$b['id']][$year - 1][$rm])) $ly[$b['id']] = $V[$b['id']][$year - 1][$rm];
                $y = self::ytdLy($V, $R, $b['id'], $year, $rm);
                if ($y !== null) $ytdLy[$b['id']] = $y;
            }
            /* Biggest first, the way the BMD sheet ranks them. */
            $active = array_values(array_filter($brands, static fn($b) => $b['active']));
            usort($active, static function ($a, $b) use ($values) {
                if ($a['is_others'] !== $b['is_others']) return $a['is_others'] <=> $b['is_others'];
                $d = array_sum($values[$b['id']] ?? []) <=> array_sum($values[$a['id']] ?? []);
                return $d ?: $a['sort_order'] <=> $b['sort_order'];
            });
            $markets[] = ['category' => $k, 'brands' => $active, 'values' => $values, 'ly' => $ly, 'ytd_ly' => $ytdLy, 'report_month' => $rm];
        }

        $binary = CementSheetMarketTemplate::build((string)$unit['name'], $year, $markets);
        $slug = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '-', $categoryId ? $cats[0]['name'] : 'market-share'), '-'));
        $prefix = strtoupper(substr((string)preg_replace('/[^A-Z]/i', '', (string)($unit['code'] ?? '')), 0, 4)) ?: 'MI';
        return ['binary' => $binary, 'name' => $prefix . '-' . $slug . '-' . $year . '.xlsx'];
    }

    /* ============================================================
       ANALYSIS
    ============================================================ */

    /** @return array{0:list<array>,1:array,2:array} brands, values[b][yr][mo], refs[b][yr][kind][upto] */
    private static function load(int $categoryId): array
    {
        $brands = self::brands($categoryId);
        $V = [];
        $s = Database::pdo()->prepare('SELECT brand_id, yr, mo, value FROM mi_values WHERE category_id = ? ORDER BY yr, mo');
        $s->execute([$categoryId]);
        foreach ($s->fetchAll() as $r) $V[(int)$r['brand_id']][(int)$r['yr']][(int)$r['mo']] = (float)$r['value'];
        $R = [];
        $s = Database::pdo()->prepare('SELECT brand_id, yr, kind, upto_mo, value FROM mi_refs WHERE category_id = ?');
        $s->execute([$categoryId]);
        foreach ($s->fetchAll() as $r) $R[(int)$r['brand_id']][(int)$r['yr']][$r['kind']][(int)$r['upto_mo']] = (float)$r['value'];
        return [$brands, $V, $R];
    }

    /** Last year's January-to-month total: its months if all loaded, else the YTD figure given for it. */
    private static function ytdLy(array $V, array $R, int $b, int $year, int $m): ?float
    {
        $months = $V[$b][$year - 1] ?? [];
        $all = true;
        $sum = 0.0;
        for ($i = 1; $i <= $m; $i++) {
            if (!isset($months[$i])) { $all = false; break; }
            $sum += $months[$i];
        }
        if ($all) return $sum;
        return $R[$b][$year - 1]['YTD'][$m] ?? null;
    }

    /**
     * This year's January-to-month total and the figure it is fair to compare
     * it against.
     *
     * A blank month in the workbook is never stored (see the import: a null
     * cell is skipped), so a brand's run of months can have holes in it, and
     * the report month is the latest month *any* brand reached -- so a brand
     * that has not reported yet is short by a month even with no holes.
     * Last year, by contrast, is always a full January-to-month figure.
     * Dividing a short run by a full one is what made YTD growth read low and
     * stopped the YTD columns tying out against the growth beside them.
     *
     * Both sides are therefore summed over the same months. When last year
     * cannot supply exactly those months the growth is dropped rather than
     * guessed, and 'partial' says the run was short so the page can show
     * which months it stands on.
     *
     * @return array{ytd: ?float, ytd_ly: ?float, partial: bool, missing: int[]}
     */
    private static function ytdPair(array $V, array $R, int $b, int $year, int $m): array
    {
        $cur = $V[$b][$year] ?? [];
        $ly  = $V[$b][$year - 1] ?? [];

        $have = $missing = [];
        $ytd = 0.0;
        for ($i = 1; $i <= $m; $i++) {
            if (isset($cur[$i])) { $ytd += $cur[$i]; $have[] = $i; } else { $missing[] = $i; }
        }

        /* Nothing this year: last year still shows, as it did before. */
        if (!$have) {
            return ['ytd' => null, 'ytd_ly' => self::ytdLy($V, $R, $b, $year, $m), 'partial' => false, 'missing' => []];
        }
        /* A full run compares against last year's own full total. */
        if (!$missing) {
            return ['ytd' => $ytd, 'ytd_ly' => self::ytdLy($V, $R, $b, $year, $m), 'partial' => false, 'missing' => []];
        }
        /* A short run needs last year's same months, month for month. */
        $lySum = 0.0;
        foreach ($have as $i) {
            if (!isset($ly[$i])) {
                return ['ytd' => $ytd, 'ytd_ly' => null, 'partial' => true, 'missing' => $missing];
            }
            $lySum += $ly[$i];
        }
        return ['ytd' => $ytd, 'ytd_ly' => $lySum, 'partial' => true, 'missing' => $missing];
    }

    /**
     * The months a YTD figure actually stands on: "Jan-Sep" when the run is
     * whole, "Jan-Jul" when the brand simply has not reported since July, and
     * "Jan-Sep without Apr" when a month in the middle never arrived.
     */
    private static function ytdBasis(int $m, array $missing): string
    {
        if (!$missing) return self::MONTHS[0] . '-' . self::MONTHS[$m - 1];
        $present = array_values(array_diff(range(1, $m), $missing));
        if (!$present) return 'nothing yet';

        $last = max($present);
        $span = self::MONTHS[0] . ($last > 1 ? '-' . self::MONTHS[$last - 1] : '');
        /* Months after the last one reported are not holes, just not in yet. */
        $holes = array_values(array_filter($missing, static fn($i) => $i < $last));
        if (!$holes) return $span;
        return $span . ' without ' . implode(', ', array_map(static fn($i) => self::MONTHS[$i - 1], $holes));
    }

    public static function dashboard(int $categoryId, ?int $year = null, ?int $month = null): array
    {
        $k = self::category($categoryId);
        [$brands, $V, $R] = self::load($categoryId);
        $unit = (string)$k['unit'];
        $cat = ['id' => (int)$k['id'], 'name' => $k['name'], 'unit' => $unit, 'sbu_id' => (int)$k['sbu_id'],
                'unit_name' => (Sbu::find((int)$k['sbu_id'])['name'] ?? '')];

        $byId = [];
        foreach ($brands as $b) $byId[$b['id']] = $b;
        $ours = null;
        foreach ($brands as $b) if ($b['is_ours']) $ours = $b['id'];

        $years = [];
        foreach ($V as $byYr) foreach (array_keys($byYr) as $y) $years[$y] = true;
        krsort($years);
        $years = array_keys($years);

        if (!$years) {
            return self::averagesOnly($cat, $brands, $R, $ours) ?? [
                'category' => $cat, 'empty' => true, 'years' => [], 'brands' => $brands,
                'message' => 'No figures for ' . $k['name'] . ' yet. Upload the BMD workbook or the template to start.',
            ];
        }

        $Y = $year && in_array($year, $years, true) ? $year : $years[0];
        $monthsY = [];
        foreach ($V as $byYr) foreach (array_keys($byYr[$Y] ?? []) as $mo) $monthsY[$mo] = true;
        ksort($monthsY);
        $monthsY = array_keys($monthsY);
        $M = $month && in_array($month, $monthsY, true) ? $month : max($monthsY);

        $val = static fn(int $b, int $y, int $m): ?float => $V[$b][$y][$m] ?? null;
        $prevYm = static fn(int $y, int $m): array => $m > 1 ? [$y, $m - 1] : [$y - 1, 12];
        [$pY, $pM] = $prevYm($Y, $M);

        /* Brands that appear in this year or last. */
        $live = [];
        foreach ($brands as $b) {
            if (!empty($V[$b['id']][$Y]) || !empty($V[$b['id']][$Y - 1]) || !empty($R[$b['id']][$Y - 1])) $live[] = $b;
        }

        /* ---------- one row per brand ---------- */
        $rows = [];
        foreach ($live as $b) {
            $id = $b['id'];
            $p = self::ytdPair($V, $R, $id, $Y, $M);
            $rows[$id] = [
                'id' => $id, 'name' => $b['name'], 'is_ours' => $b['is_ours'], 'is_others' => $b['is_others'],
                'cur' => $val($id, $Y, $M), 'ly' => $val($id, $Y - 1, $M), 'prev' => $val($id, $pY, $pM),
                'ytd' => $p['ytd'], 'ytd_ly' => $p['ytd_ly'],
                'ytd_partial' => $p['partial'], 'ytd_basis' => self::ytdBasis($M, $p['missing']),
                'months' => $V[$id][$Y] ?? [], 'months_ly' => $V[$id][$Y - 1] ?? [],
            ];
        }
        $sum = static function (array $rows, string $f, ?callable $keep = null): ?float {
            $s = 0.0; $n = 0;
            foreach ($rows as $r) {
                if ($r[$f] === null || ($keep && !$keep($r))) continue;
                $s += $r[$f]; $n++;
            }
            return $n ? $s : null;
        };
        $ratio = static fn(?float $a, ?float $b): ?float => ($a !== null && $b !== null && $b > 0) ? $a / $b - 1 : null;
        $share = static fn(?float $a, ?float $b): ?float => ($a !== null && $b !== null && $b > 0) ? $a / $b : null;

        $ind = [
            'cur' => $sum($rows, 'cur'), 'ly' => $sum($rows, 'ly'), 'prev' => $sum($rows, 'prev'),
            'ytd' => $sum($rows, 'ytd'), 'ytd_ly' => $sum($rows, 'ytd_ly'),
        ];
        /* Growth like for like: only brands that have both figures. */
        $lfl = static function (array $rows, string $a, string $b) use ($sum, $ratio): ?float {
            $both = static fn($r) => $r[$a] !== null && $r[$b] !== null;
            return $ratio($sum($rows, $a, $both), $sum($rows, $b, $both));
        };
        $ind['yoy'] = $lfl($rows, 'cur', 'ly');
        $ind['mom'] = $lfl($rows, 'cur', 'prev');
        $ind['ytd_gr'] = $lfl($rows, 'ytd', 'ytd_ly');
        $ind['ly_complete'] = !array_filter($rows, static fn($r) => $r['cur'] !== null && $r['ly'] === null);
        $ind['ytd_ly_complete'] = !array_filter($rows, static fn($r) => $r['ytd'] !== null && $r['ytd_ly'] === null);
        /* Some brand is short of the report month, so the industry YTD is a
           sum over uneven runs -- true of the total and of every share off it. */
        $ind['ytd_partial'] = (bool)array_filter($rows, static fn($r) => !empty($r['ytd_partial']));
        $ind['ytd_short'] = array_values(array_map(
            static fn($r) => ['name' => $r['name'], 'basis' => $r['ytd_basis']],
            array_filter($rows, static fn($r) => !empty($r['ytd_partial']))
        ));
        /* When last year is missing a brand (Others' Aug '25 is "?"), this
           year's share is compared on the same brands, or the change in
           share would only measure the gap in the data. */
        $ind['cur_lfl'] = $sum($rows, 'cur', static fn($r) => $r['ly'] !== null);
        $ind['ytd_lfl'] = $sum($rows, 'ytd', static fn($r) => $r['ytd_ly'] !== null);

        foreach ($rows as &$r) {
            $r['yoy'] = $ratio($r['cur'], $r['ly']);
            $r['mom'] = $ratio($r['cur'], $r['prev']);
            $r['ytd_gr'] = $ratio($r['ytd'], $r['ytd_ly']);
            $r['share'] = $share($r['cur'], $ind['cur']);
            $r['share_ly'] = $share($r['ly'], $ind['ly']);
            $r['share_prev'] = $share($r['prev'], $ind['prev']);
            $r['share_ytd'] = $share($r['ytd'], $ind['ytd']);
            $r['share_ytd_ly'] = $share($r['ytd_ly'], $ind['ytd_ly']);
            $cmpNow = $ind['ly_complete'] ? $r['share'] : $share($r['ly'] !== null ? $r['cur'] : null, $ind['cur_lfl']);
            $cmpYtd = $ind['ytd_ly_complete'] ? $r['share_ytd'] : $share($r['ytd_ly'] !== null ? $r['ytd'] : null, $ind['ytd_lfl']);
            $r['share_pp'] = $cmpNow !== null && $r['share_ly'] !== null ? $cmpNow - $r['share_ly'] : null;
            $r['share_ytd_pp'] = $cmpYtd !== null && $r['share_ytd_ly'] !== null ? $cmpYtd - $r['share_ytd_ly'] : null;
            $r['share_mom_pp'] = $r['share'] !== null && $r['share_prev'] !== null ? $r['share'] - $r['share_prev'] : null;
        }
        unset($r);

        /* Rank by this month and by YTD; the Others bucket is never ranked. */
        $rank = static function (array $rows, string $f): array {
            $list = array_filter($rows, static fn($r) => !$r['is_others'] && $r[$f] !== null);
            uasort($list, static fn($a, $b) => $b[$f] <=> $a[$f]);
            $out = [];
            $i = 0;
            foreach ($list as $id => $r) $out[$id] = ++$i;
            return $out;
        };
        $rk = $rank($rows, 'cur');
        $rkY = $rank($rows, 'ytd');
        foreach ($rows as $id => &$r) {
            $r['rank'] = $rk[$id] ?? null;
            $r['rank_ytd'] = $rkY[$id] ?? null;
        }
        unset($r);

        $our = $ours !== null ? ($rows[$ours] ?? null) : null;
        $comp = array_filter($rows, static fn($r) => !$r['is_ours'] && !$r['is_others']);
        uasort($comp, static fn($a, $b) => ($b['ytd'] ?? 0) <=> ($a['ytd'] ?? 0));
        $top = $comp ? reset($comp) : null;

        /* ---------- monthly series ---------- */
        $series = static function (int $y) use ($V, $live): array {
            $tot = [];
            for ($m = 1; $m <= 12; $m++) {
                $s = null;
                foreach ($live as $b) if (isset($V[$b['id']][$y][$m])) $s = ($s ?? 0.0) + $V[$b['id']][$y][$m];
                $tot[$m] = $s;
            }
            return $tot;
        };
        $total = $series($Y);
        $totalLy = $series($Y - 1);
        $monthly = [];
        foreach (range(1, 12) as $m) {
            $o = $ours !== null ? ($V[$ours][$Y][$m] ?? null) : null;
            $oLy = $ours !== null ? ($V[$ours][$Y - 1][$m] ?? null) : null;
            [$py, $pm] = $prevYm($Y, $m);
            $oPrev = $ours !== null ? ($V[$ours][$py][$pm] ?? null) : null;
            $tPrev = $py === $Y ? $total[$pm] : $totalLy[$pm];
            $tp = $top ? ($V[$top['id']][$Y][$m] ?? null) : null;
            $tpPrev = $top ? ($V[$top['id']][$py][$pm] ?? null) : null;
            $monthly[] = [
                'mo' => $m, 'label' => self::MONTHS[$m - 1],
                'ours' => $o, 'ours_ly' => $oLy, 'industry' => $total[$m], 'industry_ly' => $totalLy[$m],
                'competitors' => $total[$m] !== null && $o !== null ? $total[$m] - $o : null,
                'top' => $tp,
                'share' => $share($o, $total[$m]), 'share_ly' => $share($oLy, $totalLy[$m]),
                'ours_mom' => $ratio($o, $oPrev), 'industry_mom' => $ratio($total[$m], $tPrev),
                'competitors_mom' => $ratio($total[$m] !== null && $o !== null ? $total[$m] - $o : null,
                                            $tPrev !== null && $oPrev !== null ? $tPrev - $oPrev : null),
                'top_mom' => $ratio($tp, $tpPrev),
                'ours_yoy' => $ratio($o, $oLy), 'industry_yoy' => $ratio($total[$m], $totalLy[$m]),
            ];
        }

        /* ---------- trend, forecast ---------- */
        $chron = static function (callable $at) use ($years): array {
            /* The longest run of consecutive months ending at the latest one with a figure. */
            $pts = [];
            $ys = $years;
            sort($ys);
            foreach ($ys as $y) for ($m = 1; $m <= 12; $m++) {
                $v = $at($y, $m);
                if ($v !== null) $pts[$y * 12 + $m - 1] = $v;
            }
            if (!$pts) return [];
            ksort($pts);
            $keys = array_keys($pts);
            $end = end($keys);
            $run = [];
            for ($i = $end; isset($pts[$i]); $i--) array_unshift($run, ['yr' => intdiv($i, 12), 'mo' => $i % 12 + 1, 'v' => $pts[$i]]);
            return $run;
        };
        $industryAt = static function (int $y, int $m) use ($V, $live): ?float {
            $s = null;
            foreach ($live as $b) if (isset($V[$b['id']][$y][$m])) $s = ($s ?? 0.0) + $V[$b['id']][$y][$m];
            return $s;
        };
        $trends = [];
        $forecasts = [];
        $targets = ['industry' => $industryAt];
        foreach ($live as $b) {
            $bid = $b['id'];
            $targets['b' . $bid] = static fn(int $y, int $m) => $V[$bid][$y][$m] ?? null;
        }
        $fcFor = ['industry' => true];
        if ($ours !== null) $fcFor['b' . $ours] = true;
        foreach (array_slice(array_keys($comp), 0, 5) as $cid) $fcFor['b' . $cid] = true;

        foreach ($targets as $key => $at) {
            $run = $chron($at);
            if (!$run) continue;
            $ys = array_column($run, 'v');
            $tr = CementSheetMarketForecast::trend($ys);
            $trends[$key] = [
                'points' => $run, 'trend' => $tr['line'], 'slope' => $tr['slope'], 'r2' => $tr['r2'],
                'ma3' => CementSheetMarketForecast::movingAverage($ys, 3), 'volatility' => CementSheetMarketForecast::volatility(array_slice($ys, -12)),
            ];
            if (isset($fcFor[$key]) && count($run) >= 3) {
                $last = end($run);
                /* A year of history or more: forecast to the end of next year.
                   Less: only to the end of this one -- eight months cannot show
                   a season, and a trend pushed sixteen months out from them
                   turns a monsoon dip into a collapse. */
                $h = count($run) >= 13 ? (12 - $last['mo']) + 12 : max(3, 12 - $last['mo']);
                $f = CementSheetMarketForecast::forecast($ys, $h);
                $steps = [];
                foreach ($f['forecast'] as $i => $v) {
                    $idx = $last['yr'] * 12 + $last['mo'] - 1 + $i + 1;
                    $steps[] = ['yr' => intdiv($idx, 12), 'mo' => $idx % 12 + 1, 'v' => $v, 'lo' => $f['lo'][$i], 'hi' => $f['hi'][$i]];
                }
                $forecasts[$key] = ['model' => $f['model'], 'label' => $f['label'], 'mape' => $f['mape'],
                                    'points' => $f['points'], 'steps' => $steps, 'fitted' => $f['fitted'], 'candidates' => $f['candidates']];
            }
        }

        $outlook = self::outlook($forecasts, $trends, $ours, $V, $industryAt, $rows[$ours] ?? null, $ind);

        /* ---------- tables for the page ---------- */
        $grid = [];
        foreach ($rows as $r) {
            $grid[] = ['id' => $r['id'], 'name' => $r['name'], 'is_ours' => $r['is_ours'], 'is_others' => $r['is_others'],
                       'months' => $r['months'], 'months_ly' => $r['months_ly'], 'ytd' => $r['ytd'], 'ytd_ly' => $r['ytd_ly'],
                       'avg' => $R[$r['id']][$Y]['AVG'][0] ?? null];
        }

        $report = array_values($rows);
        usort($report, static fn($a, $b) => [$a['is_others'], -($a['cur'] ?? -1)] <=> [$b['is_others'], -($b['cur'] ?? -1)]);
        foreach ($report as &$r) unset($r['months'], $r['months_ly']);
        unset($r);

        $insights = self::insights([
            'cat' => $cat, 'Y' => $Y, 'M' => $M, 'rows' => $rows, 'ind' => $ind, 'our' => $our, 'top' => $top,
            'comp' => $comp, 'monthly' => $monthly, 'trends' => $trends, 'forecasts' => $forecasts, 'outlook' => $outlook,
            'ours' => $ours, 'V' => $V, 'live' => $live, 'monthsY' => $monthsY, 'totalLy' => $totalLy,
        ]);

        return [
            'category' => $cat, 'empty' => false, 'years' => $years, 'year' => $Y, 'month' => $M, 'months' => $monthsY,
            'months_ly' => array_values(array_filter(range(1, 12), static fn($m) => $totalLy[$m] !== null)),
            'prev' => ['yr' => $pY, 'mo' => $pM],
            'brands' => array_map(static fn($b) => ['id' => $b['id'], 'name' => $b['name'], 'is_ours' => $b['is_ours'], 'is_others' => $b['is_others']], $live),
            'ours' => $ours, 'top' => $top ? $top['id'] : null,
            'industry' => $ind, 'our_row' => $our, 'report' => $report, 'grid' => $grid, 'monthly' => $monthly,
            'trends' => $trends, 'forecasts' => $forecasts, 'outlook' => $outlook, 'insights' => $insights,
            'updated' => self::lastUpdate($categoryId),
        ];
    }

    private static function lastUpdate(int $categoryId): ?array
    {
        $s = Database::pdo()->prepare(
            'SELECT b.created_at, b.file_name, u.full_name FROM mi_batches b LEFT JOIN users u ON u.id = b.created_by
              WHERE b.category_id = ? ORDER BY b.id DESC LIMIT 1'
        );
        $s->execute([$categoryId]);
        return $s->fetch() ?: null;
    }

    /** GI Fittings as the BMD file has it: one monthly average per brand. */
    private static function averagesOnly(array $cat, array $brands, array $R, ?int $ours): ?array
    {
        $yr = null;
        foreach ($R as $byYr) foreach ($byYr as $y => $kinds) if (isset($kinds['AVG'])) $yr = max($yr ?? 0, $y);
        if (!$yr) return null;
        $rows = [];
        $total = 0.0;
        foreach ($brands as $b) {
            $v = $R[$b['id']][$yr]['AVG'][0] ?? null;
            if ($v === null) continue;
            $rows[] = ['id' => $b['id'], 'name' => $b['name'], 'is_ours' => $b['is_ours'], 'is_others' => $b['is_others'], 'avg' => $v];
            $total += $v;
        }
        usort($rows, static fn($a, $b) => [$a['is_others'], -$a['avg']] <=> [$b['is_others'], -$b['avg']]);
        $i = 0;
        foreach ($rows as &$r) {
            $r['share'] = $total > 0 ? $r['avg'] / $total : null;
            $r['rank'] = $r['is_others'] ? null : ++$i;
        }
        unset($r);
        $our = null;
        foreach ($rows as $r) if ($r['is_ours']) $our = $r;
        $u = $cat['unit'];
        $ins = [];
        if ($our) {
            $above = null;
            foreach ($rows as $r) if (!$r['is_others'] && $r['rank'] === $our['rank'] - 1) $above = $r;
            $ins[] = ['tone' => 'info', 'icon' => 'pie-chart', 'title' => 'Our share of an average month: ' . self::pct($our['share']),
                      'text' => $our['name'] . ' sells ' . self::qty($our['avg'], $u) . ' in an average month of ' . $yr . ', #' . $our['rank'] . ' of ' . $i . ' named brands.',
                      'action' => $above ? 'Closing the gap to ' . $above['name'] . ' takes ' . self::qty($above['avg'] - $our['avg'], $u) . ' more a month.' : 'We lead this market -- defend the position.'];
        }
        foreach ($rows as $r) {
            if ($r['is_others'] && ($r['share'] ?? 0) > 0.25) {
                $ins[] = ['tone' => 'watch', 'icon' => 'box-seam', 'title' => $r['name'] . ' is ' . self::pct($r['share']) . ' of the market',
                          'text' => 'The largest single slice is not a named brand.',
                          'action' => 'Find out which products and channels make up ' . $r['name'] . ' -- it is the biggest pool to convert.'];
            }
        }
        $ins[] = ['tone' => 'idea', 'icon' => 'calendar3', 'title' => 'Load monthly figures to unlock trends and forecasts',
                  'text' => 'Only a monthly average is on file for ' . $cat['name'] . '.',
                  'action' => 'Download the template, fill each month, upload -- growth, trend lines and forecasts switch on.'];
        return ['category' => $cat, 'empty' => false, 'avg_only' => true, 'year' => $yr, 'years' => [$yr],
                'averages' => $rows, 'total' => $total, 'ours' => $ours, 'insights' => $ins, 'brands' => $brands];
    }

    /**
     * Year-end and next-year projections for us, the industry and our share.
     *
     * The rest of this year comes from each series' best model. Next year
     * comes from the models too when there is a year or more of history;
     * with less, it is this year's projected total grown at this year's
     * YTD growth (held within +/-30%) -- the same rule for us and for the
     * industry, so the share it implies is not an artefact of two
     * different models.
     */
    private static function outlook(array $fc, array $trends, ?int $ours, array $V, callable $industryAt, ?array $ourRow, array $ind): ?array
    {
        if ($ours === null || empty($fc['b' . $ours]) || empty($fc['industry'])) return null;
        $o = $fc['b' . $ours];
        $in = $fc['industry'];
        $lastO = end($trends['b' . $ours]['points']);
        $Y = $lastO['yr'];

        $sumYear = static function (array $steps, int $y): float {
            $s = 0.0;
            foreach ($steps as $p) if ($p['yr'] === $y) $s += $p['v'];
            return $s;
        };
        $actual = static function (callable $at, int $y): array {
            $s = 0.0; $n = 0;
            for ($m = 1; $m <= 12; $m++) { $v = $at($y, $m); if ($v !== null) { $s += $v; $n++; } }
            return [$s, $n];
        };
        $ourAt = static fn(int $y, int $m) => $V[$ours][$y][$m] ?? null;
        [$oAct, $oN] = $actual($ourAt, $Y);
        [$iAct, $iN] = $actual($industryAt, $Y);
        $oYE = $oAct + $sumYear($o['steps'], $Y);
        $iYE = $iAct + $sumYear($in['steps'], $Y);

        $long = $o['points'] >= 13 && $in['points'] >= 13;
        if ($long) {
            $oNext = $sumYear($o['steps'], $Y + 1);
            $iNext = $sumYear($in['steps'], $Y + 1);
            $method = 'models, ' . $o['points'] . ' months of history';
        } else {
            $clamp = static fn(?float $g): float => $g === null ? 0.0 : max(-0.3, min(0.3, $g));
            $gO = $clamp($ourRow['ytd_gr'] ?? null);
            $gI = $clamp($ind['ytd_gr'] ?? null);
            $oNext = $oYE * (1 + $gO);
            $iNext = $iYE * (1 + $gI);
            $method = 'this year\'s projected total x YTD growth'
                . (($ourRow['ytd_gr'] ?? null) === null ? ' (no last-year YTD on file, so flat)' : '')
                . ' -- load last year month by month for a seasonal forecast';
        }

        $shareSteps = [];
        foreach ($o['steps'] as $i => $p) {
            $iv = $in['steps'][$i]['v'] ?? null;
            $shareSteps[] = ['yr' => $p['yr'], 'mo' => $p['mo'], 'share' => $iv ? $p['v'] / $iv : null];
        }
        $shareNow = $iAct > 0 ? $oAct / $iAct : null;
        $shareYE = $iYE > 0 ? $oYE / $iYE : null;
        $shareNext = $iNext > 0 ? $oNext / $iNext : null;
        return [
            'year' => $Y, 'months_actual' => $oN, 'method' => $method, 'long' => $long,
            'ours_ytd' => $oAct, 'industry_ytd' => $iAct, 'share_ytd' => $shareNow,
            'ours_year_end' => $oYE, 'industry_year_end' => $iYE, 'share_year_end' => $shareYE,
            'ours_next' => $oNext, 'industry_next' => $iNext, 'share_next' => $shareNext,
            'ours_growth_next' => $oYE > 0 ? $oNext / $oYE - 1 : null,
            'industry_growth_next' => $iYE > 0 ? $iNext / $iYE - 1 : null,
            'share_steps' => $shareSteps,
            /* What one more point of share next year means a month. */
            'plus_one_pp_month' => $iNext > 0 && $shareNext !== null ? (($shareNext + 0.01) * $iNext - $oNext) / 12 : null,
            'hold_share_month' => $iNext > 0 && $shareNow !== null && $shareNext !== null && $shareNext < $shareNow
                ? (($shareNow - $shareNext) * $iNext) / 12 : null,
            'model' => $o['label'], 'mape' => $o['mape'], 'industry_model' => $in['label'], 'industry_mape' => $in['mape'],
        ];
    }

    /* ============================================================
       INSIGHTS -- the numbers turned into what to do about them
    ============================================================ */

    private static function insights(array $c): array
    {
        $out = [];
        $u = $c['cat']['unit'];
        $Y = $c['Y'];
        $M = $c['M'];
        $mon = self::MONTHS[$M - 1] . " '" . substr((string)$Y, 2);
        $monLy = self::MONTHS[$M - 1] . " '" . substr((string)($Y - 1), 2);
        $our = $c['our'];
        $ind = $c['ind'];
        $rows = $c['rows'];

        if (!$our) {
            return [['tone' => 'watch', 'icon' => 'flag', 'title' => 'Mark our brand',
                     'text' => 'No brand in ' . $c['cat']['name'] . ' is marked as ours, so shares and gaps cannot be worked out.',
                     'action' => 'Open Markets and brands and tick our brand.']];
        }

        /* 1. Share, this month against the same month last year. */
        if ($our['share'] !== null) {
            if ($our['share_pp'] !== null) {
                $up = $our['share_pp'] >= 0;
                $gain = self::gainers($rows, 'share_pp', $our['id']);
                $who = $up ? ($gain['losers'][0] ?? null) : ($gain['gainers'][0] ?? null);
                $out[] = [
                    'tone' => $up ? 'good' : 'bad', 'icon' => $up ? 'graph-up-arrow' : 'graph-down-arrow',
                    'title' => 'Market share ' . self::pct($our['share']) . ' in ' . $mon . ' (' . self::pp($our['share_pp']) . ' vs ' . $monLy . ')',
                    'text' => $our['name'] . ' took ' . self::pct($our['share']) . ' of a ' . self::qty($ind['cur'], $u) . ' market, against '
                        . self::pct($our['share_ly']) . ' a year ago' . ($ind['ly_complete'] ? '.' : ' (the change is measured on the brands with figures in both years).')
                        . ($who ? ' ' . $who['name'] . ' moved ' . self::pp($who['share_pp']) . ' over the same year.' : ''),
                    'action' => $up
                        ? 'Keep what worked in ' . self::MONTHS[$M - 1] . ' running; ' . ($who ? $who['name'] . ' is losing ground -- target its dealers while they are exposed.' : 'lock in dealer schemes before competitors respond.')
                        : ($who ? 'Share is going to ' . $who['name'] . '. Compare price, credit terms and availability with ' . $who['name'] . ' in its strongest regions this month.'
                                : 'Find which regions lost volume and fix availability there first.'),
                ];
            } else {
                $out[] = ['tone' => 'info', 'icon' => 'pie-chart', 'title' => 'Market share ' . self::pct($our['share']) . ' in ' . $mon,
                          'text' => $our['name'] . ' is #' . $our['rank'] . ' of ' . count(array_filter($rows, fn($r) => !$r['is_others'] && $r['cur'] !== null)) . ' brands this month.',
                          'action' => 'Load ' . $monLy . ' figures to see whether the share is rising or falling.'];
            }
        }

        /* 2. Growing faster or slower than the market, year to date. */
        if ($our['ytd_gr'] !== null && $ind['ytd_gr'] !== null) {
            $gap = $our['ytd_gr'] - $ind['ytd_gr'];
            $atMarket = $our['ytd_ly'] !== null ? $our['ytd_ly'] * (1 + $ind['ytd_gr']) : null;
            $good = $gap >= 0;
            $out[] = [
                'tone' => $good ? 'good' : 'bad', 'icon' => $good ? 'rocket-takeoff' : 'speedometer',
                'title' => ($good ? ($our['ytd_gr'] < 0 ? 'Shrinking less than' : 'Outgrowing') : ($our['ytd_gr'] < 0 ? 'Shrinking faster than' : 'Growing slower than'))
                    . ' the market: ' . self::pctSigned($our['ytd_gr']) . ' vs industry ' . self::pctSigned($ind['ytd_gr']) . ' YTD',
                'text' => 'January to ' . self::MONTHS[$M - 1] . ': ' . $our['name'] . ' ' . self::qty($our['ytd'], $u) . ', last year ' . self::qty($our['ytd_ly'], $u)
                    . '. The gap to the market is ' . self::pp($gap) . '.',
                'action' => $good
                    ? 'The lead is ' . self::qty(abs($our['ytd'] - ($atMarket ?? $our['ytd'])), $u) . ' over market pace. Reinvest part of it in the regions that delivered it.'
                    : 'At market pace we would have sold ' . self::qty(($atMarket ?? 0) - $our['ytd'], $u) . ' more. Spread over the remaining '
                        . (12 - $M) . ' months that is ' . self::qty((12 - $M) > 0 ? (($atMarket ?? 0) - $our['ytd']) / (12 - $M) : 0, $u) . ' a month to catch up.',
            ];
        }

        /* 3. Momentum: the last three months against the three before. */
        $o = array_column(array_filter($c['monthly'], fn($m) => $m['ours'] !== null && $m['mo'] <= $M), 'ours');
        $i = array_column(array_filter($c['monthly'], fn($m) => $m['industry'] !== null && $m['mo'] <= $M), 'industry');
        if (count($o) >= 6 && count($i) >= 6) {
            $o3 = array_sum(array_slice($o, -3)); $o6 = array_sum(array_slice($o, -6, 3));
            $i3 = array_sum(array_slice($i, -3)); $i6 = array_sum(array_slice($i, -6, 3));
            if ($o6 > 0 && $i6 > 0) {
                $om = $o3 / $o6 - 1;
                $im = $i3 / $i6 - 1;
                $out[] = [
                    'tone' => $om >= $im ? 'good' : 'watch', 'icon' => 'activity',
                    'title' => 'Momentum: last 3 months ' . self::pctSigned($om) . ' (industry ' . self::pctSigned($im) . ')',
                    'text' => 'The latest three months against the three before them -- a steadier read than one month.',
                    'action' => $om >= $im ? 'Momentum is on our side. Push volume targets up for the next quarter.'
                        : 'We are slowing faster than the market. Review the last quarter\'s pricing and dispatch before it shows in the YTD.',
                ];
            }
        }

        /* 4. Competitor watch: who gained most share in a year, and in the month. */
        $g = self::gainers($rows, 'share_pp', $our['id']);
        if ($g['gainers']) {
            $w = $g['gainers'][0];
            $out[] = [
                'tone' => 'watch', 'icon' => 'binoculars',
                'title' => 'Watch ' . $w['name'] . ': ' . self::pp($w['share_pp']) . ' share in a year',
                'text' => $w['name'] . ' is at ' . self::pct($w['share']) . ' (' . self::pctSigned($w['yoy']) . ' volume vs ' . $monLy . ').'
                    . (isset($g['gainers'][1]) ? ' Next: ' . $g['gainers'][1]['name'] . ' ' . self::pp($g['gainers'][1]['share_pp']) . '.' : ''),
                'action' => 'Check what ' . $w['name'] . ' changed -- trade offers, a launch, new dealers or price -- and where. Brief the field team this week.',
            ];
        }
        $mg = self::gainers($rows, 'share_mom_pp', $our['id']);
        if ($mg['gainers'] && ($mg['gainers'][0]['share_mom_pp'] ?? 0) > 0.005) {
            $w = $mg['gainers'][0];
            $out[] = [
                'tone' => 'watch', 'icon' => 'lightning-charge',
                'title' => $w['name'] . ' jumped ' . self::pp($w['share_mom_pp']) . ' in one month',
                'text' => 'From ' . self::qty($w['prev'], $u) . ' to ' . self::qty($w['cur'], $u) . ' (' . self::pctSigned($w['mom']) . ') while we moved ' . self::pctSigned($our['mom']) . '.',
                'action' => 'A one-month jump is usually a scheme or a stock push. Ask the field what ' . $w['name'] . ' offered dealers in ' . self::MONTHS[$M - 1] . '.',
            ];
        }

        /* 5. Rank and the gap to the brand above. */
        if ($our['rank_ytd']) {
            $ranked = array_filter($rows, fn($r) => !$r['is_others'] && $r['rank_ytd']);
            uasort($ranked, fn($a, $b) => $a['rank_ytd'] <=> $b['rank_ytd']);
            $above = null; $below = null;
            foreach ($ranked as $r) {
                if ($r['rank_ytd'] === $our['rank_ytd'] - 1) $above = $r;
                if ($r['rank_ytd'] === $our['rank_ytd'] + 1) $below = $r;
            }
            $mths = max(1, count(array_filter($c['monthsY'], fn($m) => $m <= $M)));
            if ($above) {
                $gapM = ($above['ytd'] - $our['ytd']) / $mths;
                $need = $our['ytd'] > 0 ? $gapM / ($our['ytd'] / $mths) : null;
                if ($need !== null && $need > 0.5) {
                    /* A gap that size is not a one-year target; say what is. */
                    $out[] = [
                        'tone' => 'idea', 'icon' => 'trophy',
                        'title' => '#' . $our['rank_ytd'] . ' of ' . count($ranked) . ' YTD -- ' . $above['name'] . ' is ' . number_format($above['ytd'] / max(1e-9, $our['ytd']), 1) . 'x our size',
                        'text' => $above['name'] . ' has sold ' . self::qty($above['ytd'], $u) . ' this year against our ' . self::qty($our['ytd'], $u) . '.'
                            . ($below ? ' ' . $below['name'] . ' is ' . self::qty(($our['ytd'] - $below['ytd']) / $mths, $u) . ' a month behind us'
                                . ($below['ytd_gr'] !== null && $our['ytd_gr'] !== null && $below['ytd_gr'] > $our['ytd_gr'] ? ' and growing faster (' . self::pctSigned($below['ytd_gr']) . ' vs our ' . self::pctSigned($our['ytd_gr']) . ').' : '.') : ''),
                        'action' => 'Overtaking ' . $above['name'] . ' is not a one-year target. '
                            . ($below ? 'Protect #' . $our['rank_ytd'] . ': keep the lead over ' . $below['name'] . ' above ' . self::qty(($our['ytd'] - $below['ytd']) / $mths, $u) . ' a month and take share from the brands below.' : 'Take share from the brands below us.'),
                    ];
                } else $out[] = [
                    'tone' => 'idea', 'icon' => 'trophy',
                    'title' => '#' . $our['rank_ytd'] . ' of ' . count($ranked) . ' YTD -- ' . self::qty($gapM, $u) . ' a month behind ' . $above['name'],
                    'text' => $above['name'] . ' has sold ' . self::qty($above['ytd'], $u) . ' this year against our ' . self::qty($our['ytd'], $u) . '.'
                        . ($below ? ' ' . $below['name'] . ' is ' . self::qty(($our['ytd'] - $below['ytd']) / $mths, $u) . ' a month behind us'
                            . ($below['ytd_gr'] !== null && $our['ytd_gr'] !== null && $below['ytd_gr'] > $our['ytd_gr'] ? ' and growing faster (' . self::pctSigned($below['ytd_gr']) . ').' : '.') : ''),
                    'action' => 'Overtaking ' . $above['name'] . ' needs ' . self::pctSigned($our['ytd'] > 0 ? $gapM / ($our['ytd'] / $mths) : null)
                        . ' on our monthly run-rate. Pick the two regions where ' . $above['name'] . ' is weakest and set that as the stretch target.',
                ];
            } else {
                $out[] = ['tone' => 'good', 'icon' => 'trophy', 'title' => 'Market leader YTD',
                          'text' => $our['name'] . ' leads with ' . self::pct($our['share_ytd']) . ($below ? ', ' . self::qty(($our['ytd'] - $below['ytd']) / $mths, $u) . ' a month ahead of ' . $below['name'] : '') . '.',
                          'action' => 'Defend: watch ' . ($below['name'] ?? 'the number two') . '\'s growth every month and answer any scheme within the month.'];
            }
        }

        /* 6. Forecast outlook. */
        $ol = $c['outlook'];
        if ($ol && $ol['share_next'] !== null && $ol['share_ytd'] !== null) {
            $d = $ol['share_next'] - $ol['share_ytd'];
            $out[] = [
                'tone' => $d >= 0 ? 'good' : 'bad', 'icon' => 'magic',
                'title' => 'Forecast: ' . self::pct($ol['share_year_end']) . ' share for ' . $ol['year'] . ', ' . self::pct($ol['share_next']) . ' in ' . ($ol['year'] + 1),
                'text' => 'Rest of ' . $ol['year'] . ': ' . $ol['model'] . ($ol['mape'] !== null ? ' (back-test error ±' . round($ol['mape'] * 100) . '%)' : '')
                    . '; ' . ($ol['year'] + 1) . ': ' . $ol['method'] . '. We finish ' . $ol['year'] . ' near ' . self::qty($ol['ours_year_end'], $u)
                    . ' of a ' . self::qty($ol['industry_year_end'], $u) . ' market.',
                'action' => $d < 0
                    ? 'On this path share slips ' . self::pp($d) . '. Holding today\'s share needs about ' . self::qty($ol['hold_share_month'], $u) . ' extra a month next year.'
                    : 'On this path share rises ' . self::pp($d) . '. Each further point of share next year is about ' . self::qty($ol['plus_one_pp_month'], $u) . ' a month.',
            ];
        }

        /* 7. Volatility -- MS rod deliveries swing a lot. */
        $vo = $c['trends']['b' . $our['id']]['volatility'] ?? null;
        $vi = $c['trends']['industry']['volatility'] ?? null;
        if ($vo !== null && $vo > 0.15) {
            $out[] = [
                'tone' => 'watch', 'icon' => 'soundwave',
                'title' => 'Our figures swing ±' . round($vo * 100) . '% month to month' . ($vi !== null ? ' (industry ±' . round($vi * 100) . '%)' : ''),
                'text' => 'Single months mislead in a series this jumpy. The trend line and the 3-month average on the trend chart are the numbers to steer by.',
                'action' => $vi !== null && $vo > $vi * 1.3
                    ? 'We swing more than the market -- the cause is ours (dispatch, stock, credit), not demand. Smooth dispatch and set targets on the 3-month average.'
                    : 'The market itself is volatile. Set monthly targets on the 3-month rolling average and review quarterly.',
            ];
        }

        /* 8. Seasonality from last year's months. */
        $ly = array_filter($c['totalLy'], static fn($v) => $v !== null);
        if (count($ly) >= 10) {
            arsort($ly);
            $peaks = array_slice(array_keys($ly), 0, 3);
            $low = array_key_last($ly);
            $next = null;
            foreach ($peaks as $p) if ($p > $M) { $next = $p; break; }
            $out[] = [
                'tone' => 'idea', 'icon' => 'calendar3',
                'title' => 'Seasonal peaks: ' . implode(', ', array_map(fn($m) => self::MONTHS[$m - 1], $peaks)) . '; low in ' . self::MONTHS[$low - 1],
                'text' => 'From ' . ($Y - 1) . '\'s industry volumes.',
                'action' => $next ? 'Next peak is ' . self::MONTHS[$next - 1] . ': build stock and launch dealer schemes in ' . self::MONTHS[max(1, $next - 1) - 1] . '.'
                    : 'Plan next year\'s schemes a month ahead of the ' . self::MONTHS[$peaks[0] - 1] . ' peak.',
            ];
        }

        /* 9. Market structure. */
        $shares = array_filter(array_map(fn($r) => $r['is_others'] ? null : $r['share_ytd'], $rows), fn($v) => $v !== null);
        if (count($shares) >= 3) {
            rsort($shares);
            $top3 = array_sum(array_slice($shares, 0, 3));
            $hhi = array_sum(array_map(fn($s) => ($s * 100) ** 2, $shares));
            $oth = null;
            foreach ($rows as $r) if ($r['is_others']) $oth = $r;
            $out[] = [
                'tone' => 'info', 'icon' => 'diagram-3',
                'title' => 'Top 3 brands hold ' . self::pct($top3) . ' of the market (HHI ' . number_format($hhi) . ')',
                'text' => ($hhi > 2500 ? 'A concentrated market: a few brands set price.' : ($hhi > 1500 ? 'Moderately concentrated.' : 'A fragmented market: many brands, none dominant.'))
                    . ($oth && $oth['share_ytd'] ? ' Unnamed brands ("' . $oth['name'] . '") hold ' . self::pct($oth['share_ytd']) . '.' : ''),
                'action' => $oth && ($oth['share_ytd'] ?? 0) > 0.1
                    ? 'The small brands in "' . $oth['name'] . '" are the easiest share to win -- target their dealers with availability and credit.'
                    : 'Growth has to come from named competitors; pick one to target each quarter.',
            ];
        }

        /* 10. Data checks. */
        foreach ($rows as $r) {
            $vals = array_values($r['months']);
            if (count($vals) >= 4 && count(array_unique(array_map(fn($v) => round($v, 4), $vals))) === 1) {
                $out[] = ['tone' => 'watch', 'icon' => 'exclamation-diamond',
                          'title' => $r['name'] . ' is the same every month (' . self::qty($vals[0], $u) . ')',
                          'text' => 'A flat figure is usually an estimate, and it moves every share on this page.',
                          'action' => 'Replace the estimate with the real monthly figures when the market report has them.'];
            }
        }
        if (!$ind['ly_complete'] && $ind['ly'] !== null) {
            $miss = array_column(array_filter($rows, fn($r) => $r['cur'] !== null && $r['ly'] === null), 'name');
            $out[] = ['tone' => 'info', 'icon' => 'info-circle', 'title' => $monLy . ' is missing for ' . implode(', ', array_slice($miss, 0, 4)),
                      'text' => 'Industry growth is worked out only on brands that have both years, so it stays fair.',
                      'action' => 'Add the missing ' . $monLy . ' figures to make last year\'s share exact.'];
        }

        return $out;
    }

    private static function gainers(array $rows, string $f, int $oursId): array
    {
        $list = array_values(array_filter($rows, fn($r) => !$r['is_others'] && $r['id'] !== $oursId && $r[$f] !== null));
        usort($list, fn($a, $b) => $b[$f] <=> $a[$f]);
        return [
            'gainers' => array_values(array_filter($list, fn($r) => $r[$f] > 0)),
            'losers' => array_values(array_reverse(array_filter($list, fn($r) => $r[$f] < 0))),
        ];
    }

    /* ---------- words ---------- */

    public static function qty(?float $v, string $unit): string
    {
        if ($v === null) return '—';
        $neg = $v < 0 ? '-' : '';
        $a = abs($v);
        if (stripos($unit, 'crore') !== false) return $neg . number_format($a, $a >= 100 ? 0 : 2) . ' cr';
        if (stripos($unit, 'lakh') !== false) return $neg . number_format($a, 2) . ' lakh';
        if ($a >= 100000) return $neg . number_format($a / 100000, 2) . ' lakh ' . $unit;
        return $neg . number_format($a, $a >= 100 ? 0 : 1) . ' ' . $unit;
    }

    private static function pct(?float $v): string
    {
        return $v === null ? '—' : number_format($v * 100, 1) . '%';
    }

    private static function pctSigned(?float $v): string
    {
        return $v === null ? '—' : ($v >= 0 ? '+' : '') . number_format($v * 100, 1) . '%';
    }

    private static function pp(?float $v): string
    {
        return $v === null ? '—' : ($v >= 0 ? '+' : '') . number_format($v * 100, 1) . ' pp';
    }
}