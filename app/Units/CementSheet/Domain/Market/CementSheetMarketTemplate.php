<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of MarketTemplate.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Market\MarketTemplate.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetMarketTemplate by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to MarketTemplate, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The market share workbook the intelligence team fills in.
 *
 * One tab per market, laid out the way the BMD Industry Trend file
 * already is -- brands down the side, months across the top -- so
 * nobody has to learn a new shape:
 *
 *   rows 4-8    Company, Market, Measured in, Year, Reporting month
 *               (a drop-down: every formula follows it)
 *   row 10      SL | Brand | Jan ... Dec | YTD | YTD share | month |
 *               month share | Same month LY | growth | YTD LY | YTD growth
 *   rows 11+    one row per brand, ours highlighted, Others straight
 *               under them, room for new brands, Total industry, our share
 *
 * Yellow cells are typed into; grey ones are formulas (YTD, shares,
 * growth, totals), exactly the sums the BMD sheet does by hand.
 * The file downloads with the figures already on the register, so it
 * doubles as the way to correct them: change a number, upload again,
 * that cell is updated.
 *
 * A market with a layout set (mi_categories.layout, 006_market_templates.sql)
 * gets the BMD sheet itself instead, cell for cell:
 *   BMD_MONTHLY  Pipe Fittings and Pipe Fittings (Partial) -- SL | Brand |
 *                Jan ... | Aug'26 | Aug'25 | Aug,25/26 | YTD'26 | YTD'25 |
 *                YTD Gr%, Total, Mkt Share by A1, and last year January-December below
 *   BMD_AVG      GI Fittings -- Brand | Monthly avg Sales | Share %, Total MS
 */
final class CementSheetMarketTemplate
{
    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    private const HEAD_ROW  = 10;
    private const FIRST_ROW = 11;
    private const SPARE     = 4;   /* empty rows for brands not on the list yet */

    /* Styles, by position in cellXfs below. */
    private const S_TITLE = 1, S_SUB = 2, S_INFO_LABEL = 3, S_INFO = 4, S_HEAD = 5, S_HEAD_CALC = 6,
        S_BRAND = 7, S_INPUT = 8, S_CALC = 9, S_CALC_PCT = 10, S_TOTAL_LABEL = 11, S_TOTAL = 12,
        S_TOTAL_PCT = 13, S_SHARE_LABEL = 14, S_SHARE_PCT = 15, S_OURS_BRAND = 16, S_OURS_INPUT = 17,
        S_NOTE = 18, S_SL = 19, S_HEAD_LY = 20, S_NOTE_HEAD = 21, S_OTHERS_BRAND = 22;

    /**
     * @param list<array{category:array,brands:list<array>,values:array,ly:array,ytd_ly:array,report_month:int}> $markets
     */
    public static function build(string $company, int $year, array $markets): string
    {
        self::$dynFonts = self::$dynFills = self::$dynXf = [];
        $sheets = [];
        $names = [];
        $generic = false;
        foreach ($markets as $m) {
            $layout = strtoupper(trim((string)($m['category']['layout'] ?? '')));
            $want = trim((string)($m['category']['sheet_name'] ?? '')) ?: (string)$m['category']['name'];
            $name = self::tabName($want, $names);
            $names[] = $name;
            if ($layout === 'BMD_MONTHLY') {
                $sheets[] = ['name' => $name] + self::bmdMonthly($name, $year, $m);
            } elseif ($layout === 'BMD_CEMENT') {
                $sheets[] = ['name' => $name] + self::bmdCement($name, $year, $m);
            } elseif ($layout === 'BMD_ISPAT') {
                $sheets[] = ['name' => $name] + self::bmdIspat($name, $year, $m);
            } elseif ($layout === 'BMD_YEAR') {
                $sheets[] = ['name' => $name] + self::bmdYear($year, $m);
            } elseif ($layout === 'BMD_AVG') {
                $sheets[] = ['name' => $name] + self::bmdAvg($year, $m);
            } else {
                $sheets[] = ['name' => $name, 'xml' => self::sheet($company, $year, $m)];
                $generic = true;
            }
        }
        /* The guide explains the generic layout; a BMD-only file stays exactly the BMD sheets. */
        if ($generic) {
            $names[] = 'How to fill in';
            $sheets[] = ['name' => 'How to fill in', 'xml' => self::guide($company, $year)];
        }

        $parts = [
            ['name' => '[Content_Types].xml', 'data' => self::contentTypes(count($sheets))],
            ['name' => '_rels/.rels', 'data' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>'],
            ['name' => 'xl/workbook.xml', 'data' => self::workbook($names)],
            ['name' => 'xl/_rels/workbook.xml.rels', 'data' => self::workbookRels(count($sheets))],
            ['name' => 'xl/styles.xml', 'data' => self::styles()],
        ];
        foreach ($sheets as $i => $s) {
            $parts[] = ['name' => 'xl/worksheets/sheet' . ($i + 1) . '.xml', 'data' => $s['xml']];
        }

        return XlsxWriter::package($parts);
    }

    /* ============================================================
       THE BMD LAYOUTS
       The market intelligence team's own workbook, cell for cell:
       same title, same columns, same brand lines, same Total and
       "Mkt Share by A1" rows, same colours, and last year's
       January-December block under the table.
    ============================================================ */

    /* Style ids for the BMD sheets (cellXfs, after the generic ones). */
    private const B_TITLE = 23, B_HEAD = 24, B_HEAD_WRAP = 25, B_SL = 26, B_BRAND = 27, B_NUM = 28, B_PCT = 29,
        B_OURS_BRAND = 30, B_OURS_NUM = 31, B_OURS_PCT = 32, B_SHARE_LABEL = 33, B_SHARE_PCT = 34,
        B_SHARE_PCT2 = 35, B_SHARE_BLANK = 36, B_BOX = 37, G_TEXT = 38, G_NUM = 39, G_PCT = 40, G_PLAIN = 41,
        B_HEAD_PLAIN = 42;

    /**
     * PVC Pipe & Fittings (and its Partial twin), for one reporting month:
     *
     *   row 4   {year},PVC Pipe & Fittings Sales volume (In BDT Crore Taka)
     *   row 6   SL | Brand | Jan ... (month before) | Aug'26 | Aug'25 | Aug,25/26 | YTD'26 | YTD'25 | YTD Gr%
     *   row 7+  one row per brand in the sheet's order, A1 green
     *           Total, then "Mkt Share by A1" in yellow
     *   below   last year, January to December, with its Yearly Total
     *
     * The formulas are the sheet's own (J/K-1, SUM(C:J), M/N-1, A1/Total),
     * only kept blank instead of #DIV/0! while a month is still empty.
     */
    private static function bmdMonthly(string $tab, int $year, array $m): array
    {
        $cat    = $m['category'];
        $brands = self::blockBrands($m, false);
        $m      = self::bucket($m, $brands);
        $rm     = max(1, min(12, (int)$m['report_month']));
        $yy     = substr((string)$year, -2);
        $py     = substr((string)($year - 1), -2);
        $mon    = self::MONTHS[$rm - 1];
        $cells  = [];
        $put = static function (int $row, int $col, $value, int $style, bool $formula = false) use (&$cells): void {
            $cells[$row][$col] = [$value, $style, $formula, null];
        };

        /* Columns: plain months up to the one before, then the reporting block. */
        $CUR = 1 + $rm;
        $LY = $CUR + 1; $GR = $CUR + 2; $YTD = $CUR + 3; $YLY = $CUR + 4; $YGR = $CUR + 5;
        $L = static fn(int $c): string => self::col($c);

        $H = 6;
        $first = 7;
        $n = count($brands);
        $last = $first + $n - 1;
        $total = $last + 1;
        $share = $total + 1;

        $title = trim((string)($cat['sheet_title'] ?? '')) ?: '{YEAR},' . $cat['name'] . ' (' . $cat['unit'] . ')';
        $put(4, 1, str_replace('{YEAR}', (string)$year, $title), self::B_TITLE);

        $put($H, 0, 'SL', self::B_HEAD_PLAIN);
        $put($H, 1, 'Brand', self::B_HEAD);
        for ($mo = 1; $mo < $rm; $mo++) $put($H, 1 + $mo, self::MONTHS[$mo - 1], self::B_HEAD);
        $put($H, $CUR, $mon . "'" . $yy, self::B_HEAD);
        $put($H, $LY, $mon . "'" . $py, self::B_HEAD);
        $put($H, $GR, $mon . ',' . $py . '/' . $yy, self::B_HEAD_WRAP);
        $put($H, $YTD, "YTD'" . $yy, self::B_HEAD);
        $put($H, $YLY, "YTD'" . $py, self::B_HEAD);
        $put($H, $YGR, 'YTD Gr%', self::B_HEAD_WRAP);

        $num = static fn($v): bool => $v !== null && $v !== '';
        $rows = [];
        $ourRow = null;
        $ourName = '';
        $heights = [4 => 18.0, $H => 28.8];

        foreach ($brands as $i => $b) {
            $r = $first + $i;
            $ours = !empty($b['is_ours']);
            if ($ours) { $ourRow = $r; $ourName = (string)$b['name']; }
            $bid = $b['id'];
            $label = trim((string)($b['sheet_label'] ?? '')) ?: (string)$b['name'];
            $len = mb_strlen($label);
            if ($len > 50) $heights[$r] = 43.2; elseif ($len > 25) $heights[$r] = 28.8;

            $sN = $ours ? self::B_OURS_NUM : self::B_NUM;
            $sP = $ours ? self::B_OURS_PCT : self::B_PCT;
            $put($r, 0, (string)($i + 1), self::B_SL);
            $put($r, 1, $label, $ours ? self::B_OURS_BRAND : self::B_BRAND);

            $vals = [];
            for ($mo = 1; $mo <= $rm; $mo++) {
                $v = $m['values'][$bid][$mo] ?? null;
                $vals[$mo] = $v === null ? null : (float)$v;
                $put($r, 1 + $mo, $v === null ? '' : self::num((float)$v), $sN);
            }
            $ly = $m['ly'][$bid] ?? null;
            $yl = $m['ytd_ly'][$bid] ?? null;
            $put($r, $LY, $ly === null ? '' : self::num((float)$ly), $sN);
            $put($r, $YLY, $yl === null ? '' : self::num((float)$yl), $sN);

            $c = $L($CUR) . $r; $k = $L($LY) . $r; $y = $L($YTD) . $r; $u = $L($YLY) . $r;
            $put($r, $GR, 'IF(OR(' . $c . '="",' . $k . '="",' . $k . '=0),"",' . $c . '/' . $k . '-1)', $sP, true);
            $put($r, $YTD, 'IF(COUNT(C' . $r . ':' . $c . ')=0,"",SUM(C' . $r . ':' . $c . '))', $sN, true);
            $put($r, $YGR, 'IF(OR(' . $y . '="",' . $u . '="",' . $u . '=0),"",' . $y . '/' . $u . '-1)', self::B_PCT, true);

            $has = array_filter($vals, $num);
            $rows[$r] = ['m' => $vals, 'cur' => $vals[$rm], 'ly' => $ly === null ? null : (float)$ly,
                         'ytd' => $has ? array_sum($has) : null, 'yl' => $yl === null ? null : (float)$yl];
        }

        /* Total. */
        $sum = static function (callable $pick) use ($rows) {
            $xs = array_filter(array_map($pick, $rows), static fn($v) => $v !== null);
            return $xs ? array_sum($xs) : null;
        };
        $T = ['ly' => $sum(fn($x) => $x['ly']), 'yl' => $sum(fn($x) => $x['yl'])];
        for ($mo = 1; $mo <= $rm; $mo++) $T[$mo] = $sum(fn($x) => $x['m'][$mo]);
        $T['cur'] = $T[$rm];
        $monthTotals = array_filter(array_map(fn($mo) => $T[$mo], range(1, $rm)), static fn($v) => $v !== null);
        $T['ytd'] = $monthTotals ? array_sum($monthTotals) : null;

        $grow = static fn($a, $b) => $a !== null && $b !== null && (float)$b != 0.0 ? (float)$a / (float)$b - 1 : '';
        $div  = static fn($a, $b) => $a !== null && $b !== null && (float)$b != 0.0 ? (float)$a / (float)$b : '';

        foreach ($rows as $r => $x) {
            $cells[$r][$GR][3]  = $grow($x['cur'], $x['ly']);
            $cells[$r][$YTD][3] = $x['ytd'] ?? '';
            $cells[$r][$YGR][3] = $grow($x['ytd'], $x['yl']);
        }

        $put($total, 0, '', self::B_BOX);
        $put($total, 1, 'Total', self::B_BRAND);
        $sumOf = static fn(string $col) => 'IF(COUNT(' . $col . $first . ':' . $col . $last . ')=0,"",SUM(' . $col . $first . ':' . $col . $last . '))';
        for ($mo = 1; $mo <= $rm; $mo++) {
            $put($total, 1 + $mo, $sumOf($L(1 + $mo)), self::B_NUM, true);
            $cells[$total][1 + $mo][3] = $T[$mo] ?? '';
        }
        $put($total, $LY, $sumOf($L($LY)), self::B_NUM, true);
        $cells[$total][$LY][3] = $T['ly'] ?? '';
        $c = $L($CUR) . $total; $k = $L($LY) . $total; $y = $L($YTD) . $total; $u = $L($YLY) . $total;
        $put($total, $GR, 'IF(OR(' . $c . '="",' . $k . '="",' . $k . '=0),"",' . $c . '/' . $k . '-1)', self::B_PCT, true);
        $cells[$total][$GR][3] = $grow($T['cur'], $T['ly']);
        $put($total, $YTD, 'IF(COUNT(C' . $total . ':' . $c . ')=0,"",SUM(C' . $total . ':' . $c . '))', self::B_NUM, true);
        $cells[$total][$YTD][3] = $T['ytd'] ?? '';
        $put($total, $YLY, $sumOf($L($YLY)), self::B_NUM, true);
        $cells[$total][$YLY][3] = $T['yl'] ?? '';
        $put($total, $YGR, 'IF(OR(' . $y . '="",' . $u . '="",' . $u . '=0),"",' . $y . '/' . $u . '-1)', self::B_PCT, true);
        $cells[$total][$YGR][3] = $grow($T['ytd'], $T['yl']);

        /* Mkt Share by A1: every figure column over the Total; the two growth columns stay empty. */
        $put($share, 0, '', self::B_BOX);
        $put($share, 1, trim((string)($cat['share_label'] ?? '')) ?: 'Mkt Share by ' . ($ourName !== '' ? $ourName : '(mark our brand)'), self::B_SHARE_LABEL);
        $shareCols = array_merge(range(2, $CUR), [$LY, $YTD, $YLY]);
        foreach ($shareCols as $col) {
            $style = $col === $YTD || $col === $YLY ? self::B_SHARE_PCT2 : self::B_SHARE_PCT;
            if (!$ourRow) { $put($share, $col, '', $style); continue; }
            $X = $L($col);
            $put($share, $col, 'IF(OR(' . $X . $total . '="",' . $X . $total . '=0,' . $X . $ourRow . '=""),"",' . $X . $ourRow . '/' . $X . $total . ')', $style, true);
            $o = $rows[$ourRow];
            [$a, $t] = $col <= $CUR ? [$o['m'][$col - 1], $T[$col - 1]]
                : ($col === $LY ? [$o['ly'], $T['ly']] : ($col === $YTD ? [$o['ytd'], $T['ytd']] : [$o['yl'], $T['yl']]));
            $cells[$share][$col][3] = $div($a, $t);
        }
        $put($share, $GR, '', self::B_SHARE_BLANK);
        $put($share, $YGR, '', self::B_SHARE_BLANK);

        /* Remarks, beside the table, when a brand carries one (RFL With / Without Shine Bath Fittings). */
        $remarks = array_filter(array_map(static fn($b) => trim((string)($b['remark'] ?? '')), $m['brands']));
        if ($remarks) {
            $put($H, $YGR + 1, 'Remarks', self::B_HEAD);
            foreach ($brands as $i => $b) {
                $t = trim((string)($b['remark'] ?? ''));
                if ($t !== '') $put($first + $i, $YGR + 1, $t, self::reg('Calibri|11|', null, 0, 0, 'left', 'center'));
            }
        }

        /* Columns, as wide as the BMD sheet's. */
        $w = [0 => 3.0, 1 => 25.11];
        for ($mo = 1; $mo < $rm; $mo++) $w[1 + $mo] = 6.55;
        $w[$CUR] = 7.0; $w[$LY] = 7.0; $w[$GR] = 6.44; $w[$YTD] = 7.0; $w[$YLY] = 7.0; $w[$YGR] = 6.33;

        /* Last year, January to December, under the table -- as the sheet keeps 2025. */
        $merges = [];
        $inputs = ['C' . $first . ':' . $L($LY) . $last, $L($YLY) . $first . ':' . $L($YLY) . $last];
        $y = $share + 5;
        $partial = strtoupper(trim((string)($cat['variant'] ?? ''))) === 'PARTIAL';
        $fill = $partial ? 'DEEBF7' : 'DDEBF7';
        $yrStyle = self::reg('Calibri|14|b', $fill, 0, 3, 'center', '');
        $put($y, 1, (string)($year - 1), $yrStyle);
        for ($c = 2; $c <= 14; $c++) $put($y, $c, '', $yrStyle);
        $merges[] = 'B' . $y . ':O' . $y;
        $heights[$y] = 18.75;
        $hb  = self::reg('Calibri|11|b', $fill, 0, 3, 'center', 'center');
        $hbw = self::reg('Calibri|11|b', $fill, 0, 3, 'center', 'center', true);
        $put($y + 1, 1, 'Brand', $hb);
        $put($y + 2, 1, '', $hb);
        $merges[] = 'B' . ($y + 1) . ':B' . ($y + 2);
        $put($y + 1, 2, trim((string)($cat['ly_title'] ?? '')) ?: $cat['name'] . ' (' . $cat['unit'] . ')', $hb);
        for ($c = 3; $c <= 13; $c++) $put($y + 1, $c, '', $hb);
        $merges[] = 'C' . ($y + 1) . ':N' . ($y + 1);
        $unitWord = stripos((string)$cat['unit'], 'crore') !== false ? 'Crore' : (string)$cat['unit'];
        $put($y + 1, 14, "Yearly Total\n(In " . $unitWord . ')', $hbw);
        $put($y + 2, 14, '', $hbw);
        $merges[] = 'O' . ($y + 1) . ':O' . ($y + 2);
        foreach (self::MONTHS as $k => $mn) $put($y + 2, 2 + $k, $mn, $hb);
        if ($remarks) $put($y + 2, 15, 'Remarks', $hb);

        $lyBrands = self::blockBrands($m, true);
        $f2 = $y + 3;
        foreach ($lyBrands as $i => $b) {
            $r = $f2 + $i;
            $ours = !empty($b['is_ours']);
            $rowFill = $ours ? 'E2EFDA' : ($i === 0 ? 'EDCBCB' : null);
            $label = trim((string)($b['sheet_label'] ?? '')) ?: (string)$b['name'];
            $len = mb_strlen($label);
            if ($len > 50) $heights[$r] = 45.0; elseif ($len > 22) $heights[$r] = 30.0;
            $put($r, 1, $label, self::reg($rowFill ? 'Calibri|11|b' : 'Calibri|11|', $rowFill, 0, 3, 'center', 'center', true));
            $vals = [];
            for ($mo = 1; $mo <= 12; $mo++) {
                $v = $m['prev'][$b['id']][$mo] ?? null;
                $vals[] = $v;
                $put($r, 1 + $mo, $v === null ? '' : self::num((float)$v), self::reg('Calibri|11|', $rowFill, 2, 3, 'center', 'center'));
            }
            $put($r, 14, self::fSum('C' . $r . ':N' . $r), self::reg('Calibri|11|', 'EDCBCB', self::ACC, 3, 'center', 'center'), true);
            $cells[$r][14][3] = self::tot($vals) ?? '';
            $t = trim((string)($b['remark'] ?? ''));
            if ($t !== '') $put($r, 15, $t, self::reg('Calibri|11|', null, 0, 0, 'left', 'center'));
        }
        if ($lyBrands) $inputs[] = 'C' . $f2 . ':N' . ($f2 + count($lyBrands) - 1);
        for ($c = 2; $c <= 13; $c++) $w[$c] = max($w[$c] ?? 8.43, 6.57);
        $w[14] = max($w[14] ?? 8.43, 12.0);
        if ($remarks) {
            $w[$YGR + 1] = max($w[$YGR + 1] ?? 8.43, 31.0);
            $w[15] = max($w[15] ?? 8.43, 31.0);
        }

        $xml = self::emit($cells, $heights, $w, $merges, self::numberRule(implode(' ', $inputs)));

        return ['xml' => $xml];
    }

    /**
     * GI Fittings, as the BMD sheet keeps it: "Figure in MT", the year,
     * then Brand | Monthly avg Sales | Share % and a Total MS row.
     */
    private static function bmdAvg(int $year, array $m): array
    {
        $cat = $m['category'];
        $brands = self::bmdOrder($m['brands']);
        $cells = [];
        $put = static function (int $row, int $col, $value, int $style, bool $formula = false) use (&$cells): void {
            $cells[$row][$col] = [$value, $style, $formula, null];
        };

        $put(3, 2, 'Figure in ' . $cat['unit'], self::G_PLAIN);
        $put(5, 2, (string)$year, self::G_PLAIN);
        $put(6, 1, 'Brand', self::G_TEXT);
        $put(6, 2, 'Monthly avg Sales', self::G_TEXT);
        $put(6, 3, 'Share %', self::G_TEXT);

        $first = 7;
        $last = $first + count($brands) - 1;
        $total = $last + 1;
        $avg = [];
        foreach ($brands as $i => $b) {
            $r = $first + $i;
            $v = $m['avg'][$b['id']] ?? null;
            $avg[$r] = $v === null ? null : (float)$v;
            $put($r, 1, trim((string)($b['sheet_label'] ?? '')) ?: (string)$b['name'], self::G_TEXT);
            $put($r, 2, $v === null ? '' : self::num((float)$v), self::G_NUM);
            $put($r, 3, 'IF(OR($C$' . $total . '="",$C$' . $total . '=0,C' . $r . '=""),"",C' . $r . '/$C$' . $total . ')', self::G_PCT, true);
        }
        $known = array_filter($avg, static fn($v) => $v !== null);
        $sum = $known ? array_sum($known) : null;
        foreach ($avg as $r => $v) $cells[$r][3][3] = $v !== null && $sum ? $v / $sum : '';

        $put($total, 1, 'Total MS', self::G_TEXT);
        $put($total, 2, 'IF(COUNT(C' . $first . ':C' . $last . ')=0,"",SUM(C' . $first . ':C' . $last . '))', self::G_NUM, true);
        $cells[$total][2][3] = $sum ?? '';
        $put($total, 3, 'IF(OR(C' . $total . '="",C' . $total . '=0),"",SUM(D' . $first . ':D' . $last . '))', self::G_PCT, true);
        $cells[$total][3][3] = $sum ? 1 : '';

        $rowsXml = '';
        ksort($cells);
        foreach ($cells as $r => $line) {
            ksort($line);
            $ht = $r === 6 || $r === $total ? ' ht="46.8" customHeight="1"' : ($r > 6 && $r < $total ? ' ht="23.4" customHeight="1"' : '');
            $rowsXml .= '<row r="' . $r . '"' . $ht . '>';
            foreach ($line as $c => [$v, $s, $f, $cached]) $rowsXml .= self::cell(self::col($c) . $r, $v, $s, $f, $cached);
            $rowsXml .= '</row>';
        }

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
             . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
             . '<sheetViews><sheetView workbookViewId="0"><selection activeCell="C' . $first . '" sqref="C' . $first . '"/></sheetView></sheetViews>'
             . '<sheetFormatPr defaultRowHeight="14.4"/>'
             . '<cols><col min="2" max="2" width="11" customWidth="1"/><col min="3" max="3" width="16" customWidth="1"/>'
             . '<col min="4" max="4" width="12" customWidth="1"/></cols>'
             . '<sheetData>' . $rowsXml . '</sheetData>'
             . '<dataValidations count="1"><dataValidation type="decimal" operator="greaterThanOrEqual" allowBlank="1" showErrorMessage="1" '
             . 'errorTitle="A number" error="Type the figure as a number (no text, no units)." sqref="C' . $first . ':C' . $last . '"><formula1>0</formula1></dataValidation></dataValidations>'
             . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
             . '</worksheet>';

        return ['xml' => $xml];
    }

    /* ============================================================
       STYLE REGISTRY (Cement, Ispat, C Sheet)
       Each distinct look is registered once and appended to the
       fixed style tables in styles().
    ============================================================ */

    private const BASE_FONTS = 12, BASE_FILLS = 14, BASE_XF = 43;
    private const ACC = 166;   /* _(* #,##0_);_(* \(#,##0\);_(* "-"??_);_(@_) -- the sheets' number format */

    /** @var array<string,int> */
    private static array $dynFonts = [], $dynFills = [], $dynXf = [];

    /**
     * @param string $font "Calibri|11|b" (name|size|b for bold)
     * @param int    $border 0 none, 3 all sides, 4 top+bottom, 5 left end, 6 right end
     */
    private static function reg(string $font, ?string $fill, int $fmt, int $border = 3, string $h = 'center', string $v = 'center', bool $wrap = false): int
    {
        if (!isset(self::$dynFonts[$font])) self::$dynFonts[$font] = count(self::$dynFonts);
        $fontId = self::BASE_FONTS + self::$dynFonts[$font];
        $fillId = 0;
        if ($fill) {
            if (!isset(self::$dynFills[$fill])) self::$dynFills[$fill] = count(self::$dynFills);
            $fillId = self::BASE_FILLS + self::$dynFills[$fill];
        }
        $align = '<alignment' . ($h !== '' ? ' horizontal="' . $h . '"' : '') . ($v !== '' ? ' vertical="' . $v . '"' : '') . ($wrap ? ' wrapText="1"' : '') . '/>';
        $xf = '<xf numFmtId="' . $fmt . '" fontId="' . $fontId . '" fillId="' . $fillId . '" borderId="' . $border . '" xfId="0"'
            . ' applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">' . $align . '</xf>';
        if (!isset(self::$dynXf[$xf])) self::$dynXf[$xf] = count(self::$dynXf);
        return self::BASE_XF + self::$dynXf[$xf];
    }

    /** The worksheet XML around a filled cell map. */
    private static function emit(array $cells, array $heights, array $widths, array $merges, string $validations = '',
                                 bool $grid = true, ?int $zoom = null): string
    {
        $cols = '';
        ksort($widths);
        foreach ($widths as $c => $w) $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $w . '" customWidth="1"/>';
        $rows = '';
        ksort($cells);
        foreach ($cells as $r => $line) {
            ksort($line);
            $ht = isset($heights[$r]) ? ' ht="' . $heights[$r] . '" customHeight="1"' : '';
            $rows .= '<row r="' . $r . '"' . $ht . '>';
            foreach ($line as $c => [$v, $s, $f, $cached]) $rows .= self::cell(self::col($c) . $r, $v, $s, $f, $cached);
            $rows .= '</row>';
        }
        $mc = '';
        if ($merges) {
            $mc = '<mergeCells count="' . count($merges) . '">';
            foreach ($merges as $m) $mc .= '<mergeCell ref="' . $m . '"/>';
            $mc .= '</mergeCells>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
             . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
             . '<sheetViews><sheetView workbookViewId="0"' . ($grid ? '' : ' showGridLines="0"') . ($zoom ? ' zoomScale="' . $zoom . '" zoomScaleNormal="' . $zoom . '"' : '') . '/></sheetViews>'
             . '<sheetFormatPr defaultRowHeight="14.4"/>'
             . ($cols !== '' ? '<cols>' . $cols . '</cols>' : '')
             . '<sheetData>' . $rows . '</sheetData>'
             . $mc . $validations
             . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
             . '<pageSetup orientation="landscape"/>'
             . '</worksheet>';
    }

    private static function numberRule(string $sqref): string
    {
        return '<dataValidations count="1"><dataValidation type="decimal" operator="greaterThanOrEqual" allowBlank="1" showErrorMessage="1" '
             . 'errorTitle="A number" error="Type the figure as a number (no text, no units)." sqref="' . $sqref . '"><formula1>0</formula1></dataValidation></dataValidations>';
    }

    /** Sum of the known figures, or null when there are none. */
    private static function tot(array $xs): ?float
    {
        $xs = array_filter($xs, static fn($v) => $v !== null && $v !== '');
        return $xs ? (float)array_sum($xs) : null;
    }

    private static function ratio($a, $b, float $minus = 0.0)
    {
        return $a !== null && $a !== '' && $b !== null && $b !== '' && (float)$b != 0.0 ? (float)$a / (float)$b - $minus : '';
    }

    /** A formula that stays blank until both figures are there: a/b (-1). */
    private static function fDiv(string $a, string $b, bool $growth = false): string
    {
        return 'IF(OR(' . $a . '="",' . $b . '="",' . $b . '=0),"",' . $a . '/' . $b . ($growth ? '-1' : '') . ')';
    }

    private static function fSum(string $range): string
    {
        return 'IF(COUNT(' . $range . ')=0,"",SUM(' . $range . '))';
    }

    /* ============================================================
       CEMENT DELIVERY
         row 3   Growth | Share %  (banners over their two columns)
         row 4   SL | Brand | Jan ... Aug'26 | YTD'26 | Aug'25 | YTD'25 |
                 Aug'25/26 | YTD | YTD'26 | Aug'26
         row 5+  brands, Anwar highlighted, Others, Total, Mkt share by ACL
         below   last year, January to December, Total, ACL Mkt share
    ============================================================ */
    private static function bmdCement(string $tab, int $year, array $m): array
    {
        $cat = $m['category'];
        $all = self::blockBrands($m, false);
        $m   = self::bucket($m, $all);
        $rm  = max(1, min(12, (int)$m['report_month']));
        $yy  = substr((string)$year, -2);
        $py  = substr((string)($year - 1), -2);
        $mon = self::MONTHS[$rm - 1];
        $L   = static fn(int $c): string => self::col($c);
        $cells = [];
        $put = static function (int $r, int $c, $v, int $s, bool $f = false) use (&$cells): void { $cells[$r][$c] = [$v, $s, $f, null]; };

        $CUR = 2 + $rm; $YTD = $CUR + 1; $LY = $CUR + 2; $YLY = $CUR + 3; $GRM = $CUR + 4; $GRY = $CUR + 5; $SHY = $CUR + 6; $SHM = $CUR + 7;
        $H = 4; $first = 5;

        /* Banners over the worked-out columns. */
        $put(3, $GRM, 'Growth', self::reg('Calibri|11|', 'E2EFDA', 0, 3, 'center', ''));
        $put(3, $GRY, '', self::reg('Calibri|11|', null, 0, 4, '', ''));
        $put(3, $SHY, 'Share %', self::reg('Calibri|11|', 'FFD966', 0, 3, 'center', ''));
        $put(3, $SHM, '', self::reg('Calibri|11|', null, 0, 4, '', ''));
        $merges = [$L($GRM) . '3:' . $L($GRY) . '3', $L($SHY) . '3:' . $L($SHM) . '3'];

        /* Headings: the first five months in their own colours, the rest in pink, as on the sheet. */
        $monthFill = ['DAE3F3', 'F8CBAD', 'E2F0D9', 'CEFEE8', 'E5E5FF'];
        $head = static fn(?string $fill): int => self::reg('Calibri|11|b', $fill, 0, 3, 'center', 'center', true);
        $put($H, 1, 'SL', $head(null));
        $put($H, 2, 'Brand', $head(null));
        for ($mo = 1; $mo < $rm; $mo++) $put($H, 2 + $mo, self::MONTHS[$mo - 1], $head($monthFill[$mo - 1] ?? 'FFD1D1'));
        $pink = $head('FFD1D1');
        $put($H, $CUR, $mon . "'" . $yy, $rm <= 5 ? $head($monthFill[$rm - 1]) : $pink);
        $put($H, $YTD, "YTD'" . $yy, $pink);
        $put($H, $LY, $mon . "'" . $py, $pink);
        $put($H, $YLY, "YTD'" . $py, $pink);
        $put($H, $GRM, $mon . "'" . $py . '/' . $yy, $pink);
        $put($H, $GRY, 'YTD', $pink);
        $put($H, $SHY, "YTD'" . $yy, $pink);
        $put($H, $SHM, $mon . "'" . $yy, $pink);

        $named  = array_values(array_filter($all, static fn($b) => empty($b['is_others'])));
        $others = array_values(array_filter($all, static fn($b) => !empty($b['is_others'])));
        $list = array_merge($named, $others);
        $last = $first + count($list) - 1;
        $total = $last + 1;
        $share = $total + 1;

        $rows = [];
        $ourRow = null;
        foreach ($list as $i => $b) {
            $r = $first + $i;
            $ours = !empty($b['is_ours']);
            $oth = !empty($b['is_others']);
            if ($ours) $ourRow = $r;
            $fill = $ours ? 'FFF2CC' : null;
            $bid = $b['id'];
            $put($r, 1, $oth ? '' : (string)($i + 1), self::reg('Arial|10|', null, self::ACC));
            $put($r, 2, trim((string)($b['sheet_label'] ?? '')) ?: (string)$b['name'], self::reg('Calibri|11|', $fill, 0, 3, 'center', 'center', true));
            $vals = [];
            for ($mo = 1; $mo <= $rm; $mo++) {
                $v = $m['values'][$bid][$mo] ?? null;
                $vals[$mo] = $v === null ? null : (float)$v;
                $put($r, 2 + $mo, $v === null ? '' : self::num((float)$v), $mo === $rm ? self::reg('Calibri|11|', $fill, self::ACC) : self::reg('Arial|10|', $fill, self::ACC));
            }
            $ly = $m['ly'][$bid] ?? null;
            $yl = $m['ytd_ly'][$bid] ?? null;
            $calc = self::reg('Calibri|11|', $fill, self::ACC);
            $pct  = self::reg('Calibri|11|', null, 9);
            $pctS = self::reg('Calibri|11|', null, $ours ? 165 : 9);
            $c = $L($CUR) . $r; $y = $L($YTD) . $r; $k = $L($LY) . $r; $u = $L($YLY) . $r;
            $put($r, $YTD, self::fSum('D' . $r . ':' . $c), $calc, true);
            $put($r, $LY, $ly === null ? '' : self::num((float)$ly), $calc);
            $put($r, $YLY, $yl === null ? '' : self::num((float)$yl), $calc);
            $put($r, $GRM, self::fDiv($c, $k, true), $pct, true);
            $put($r, $GRY, self::fDiv($y, $u, true), $pct, true);
            $put($r, $SHY, self::fDiv($y, '$' . $L($YTD) . '$' . $total), $pctS, true);
            $put($r, $SHM, self::fDiv($c, '$' . $L($CUR) . '$' . $total), $pctS, true);
            $rows[$r] = ['m' => $vals, 'cur' => $vals[$rm], 'ytd' => self::tot($vals), 'ly' => $ly === null ? null : (float)$ly, 'yl' => $yl === null ? null : (float)$yl];
        }

        $T = ['cur' => null];
        for ($mo = 1; $mo <= $rm; $mo++) $T[$mo] = self::tot(array_map(fn($x) => $x['m'][$mo], $rows));
        $T['cur'] = $T[$rm];
        foreach (['ytd', 'ly', 'yl'] as $f) $T[$f] = self::tot(array_column($rows, $f));
        foreach ($rows as $r => $x) {
            $cells[$r][$YTD][3] = $x['ytd'] ?? '';
            $cells[$r][$GRM][3] = self::ratio($x['cur'], $x['ly'], 1);
            $cells[$r][$GRY][3] = self::ratio($x['ytd'], $x['yl'], 1);
            $cells[$r][$SHY][3] = self::ratio($x['ytd'], $T['ytd']);
            $cells[$r][$SHM][3] = self::ratio($x['cur'], $T['cur']);
        }

        /* Total. */
        $put($total, 1, 'Total', self::reg('Calibri|11|b', 'D8E4BC', 0, 3, 'center', '', true));
        $put($total, 2, '', self::reg('Calibri|11|', null, 0, 3, '', ''));
        $merges[] = 'B' . $total . ':C' . $total;
        $tn = self::reg('Arial|10|b', 'E2F0D9', self::ACC, 3, 'center', 'center', true);
        $tp = self::reg('Calibri|11|', null, 9);
        foreach (array_merge(range(3, $CUR), [$YTD, $LY, $YLY]) as $col) {
            $put($total, $col, self::fSum($L($col) . $first . ':' . $L($col) . $last), $tn, true);
            $cells[$total][$col][3] = ($col <= $CUR ? $T[$col - 2] : ($col === $YTD ? $T['ytd'] : ($col === $LY ? $T['ly'] : $T['yl']))) ?? '';
        }
        $c = $L($CUR) . $total; $y = $L($YTD) . $total;
        $put($total, $GRM, self::fDiv($c, $L($LY) . $total, true), $tp, true);
        $cells[$total][$GRM][3] = self::ratio($T['cur'], $T['ly'], 1);
        $put($total, $GRY, self::fDiv($y, $L($YLY) . $total, true), $tp, true);
        $cells[$total][$GRY][3] = self::ratio($T['ytd'], $T['yl'], 1);
        $put($total, $SHY, self::fDiv($y, '$' . $L($YTD) . '$' . $total), $tp, true);
        $cells[$total][$SHY][3] = self::ratio($T['ytd'], $T['ytd']);
        $put($total, $SHM, self::fDiv($c, '$' . $L($CUR) . '$' . $total), $tp, true);
        $cells[$total][$SHM][3] = self::ratio($T['cur'], $T['cur']);

        /* Mkt share by ACL. */
        $label = trim((string)($cat['share_label'] ?? '')) ?: 'Mkt share';
        $put($share, 1, '', self::reg('Calibri|11|', 'DEEBF7', 0, 3, 'center', ''));
        $put($share, 2, $label, self::reg('Calibri|11|', 'DEEBF7', 0, 3, '', ''));
        $sp = self::reg('Calibri|11|', 'DEEBF7', 165, 3, 'center', '');
        foreach ([$GRM, $GRY, $SHY, $SHM] as $col) $put($share, $col, '', self::reg('Calibri|11|', 'DEEBF7', 0, 0, '', ''));
        foreach (array_merge(range(3, $CUR), [$YTD, $LY, $YLY]) as $col) {
            if (!$ourRow) { $put($share, $col, '', $sp); continue; }
            $put($share, $col, self::fDiv($L($col) . $ourRow, $L($col) . $total), $sp, true);
            $cells[$share][$col][3] = self::ratio($cells[$ourRow][$col][3] ?? self::cellNum($cells[$ourRow][$col][0]), $cells[$total][$col][3]);
        }

        $widths = [1 => 4.11, 2 => 16.44];
        for ($mo = 1; $mo <= $rm; $mo++) $widths[2 + $mo] = 10.33;
        $widths[$YTD] = 11.33; $widths[$LY] = 10.33; $widths[$YLY] = 11.33; $widths[$GRM] = 8.44; $widths[$GRY] = 6.89; $widths[$SHY] = 5.55;

        /* Last year, January to December, under the table -- as the sheet keeps 2025. */
        $heights = [$H => 28.8];
        $inputs = ['D' . $first . ':' . $L($CUR) . $last, $L($LY) . $first . ':' . $L($YLY) . $last];
        $t = $share + 5;
        $lyTitle = trim((string)($cat['ly_title'] ?? '')) ?: $cat['name'] . ' {YEAR}';
        $put($t, 3, str_replace('{YEAR}', (string)($year - 1), $lyTitle), self::reg('Calibri|11|', null, 0, 0, 'center', ''));
        $H2 = $t + 1;
        $heights[$H2] = 30.0;
        $hb = self::reg('Calibri|11|b', null, self::ACC, 3, 'center', 'center');
        $put($H2, 1, 'SL', $hb);
        $put($H2, 2, 'Brand', $hb);
        foreach (self::MONTHS as $k2 => $mn) $put($H2, 3 + $k2, $mn, $hb);
        $put($H2, 15, "Total\n(Jan-Dec\u{2019}" . $py . ')', self::reg('Calibri|11|b', null, self::ACC, 3, 'center', 'center', true));
        $lyList = self::blockBrands($m, true);
        $f2 = $H2 + 1;
        $l2 = $f2 + count($lyList) - 1;
        $tot2 = $l2 + 1;
        $sh2 = $tot2 + 1;
        $ly = [];
        $our2 = null;
        foreach ($lyList as $i => $b) {
            $r = $f2 + $i;
            $ours = !empty($b['is_ours']);
            if ($ours) $our2 = $r;
            $vs = self::reg('Calibri|11|', $ours ? 'FFFF00' : null, self::ACC, 3, '', '');
            $put($r, 1, (string)($i + 1), self::reg('Calibri|11|', null, self::ACC, 3, 'center', ''));
            $put($r, 2, trim((string)($b['sheet_label'] ?? '')) ?: (string)$b['name'], self::reg('Calibri|11|', null, self::ACC, 3, '', ''));
            $vals = [];
            for ($mo = 1; $mo <= 12; $mo++) {
                $v = $m['prev'][$b['id']][$mo] ?? null;
                $vals[$mo] = $v === null ? null : (float)$v;
                $put($r, 2 + $mo, $v === null ? '' : self::num((float)$v), $vs);
            }
            $put($r, 15, self::fSum('D' . $r . ':O' . $r), $vs, true);
            $cells[$r][15][3] = self::tot($vals) ?? '';
            $ly[$r] = $vals;
        }
        $n2 = self::reg('Calibri|11|', null, self::ACC, 3, '', '');
        $put($tot2, 1, '', self::reg('Calibri|11|', null, 0, 3, 'center', ''));
        $put($tot2, 2, 'Total', self::reg('Calibri|11|', null, self::ACC, 3, 'center', ''));
        $T2 = [];
        for ($c = 3; $c <= 15; $c++) {
            $put($tot2, $c, self::fSum($L($c) . $f2 . ':' . $L($c) . $l2), $n2, true);
            $T2[$c] = $c <= 14 ? self::tot(array_column($ly, $c - 2)) : self::tot(array_map(fn($x) => self::tot($x), $ly));
            $cells[$tot2][$c][3] = $T2[$c] ?? '';
        }
        $blue = self::reg('Calibri|11|', 'DEEBF7', 0, 3, 'center', '');
        $put($sh2, 1, '', $blue);
        $put($sh2, 2, trim((string)($cat['ly_share_label'] ?? '')) ?: $label, self::reg('Calibri|11|', 'DEEBF7', self::ACC, 3, '', ''));
        $sp2 = self::reg('Calibri|11|', 'DEEBF7', 10, 3, 'center', 'center');
        for ($c = 3; $c <= 14; $c++) {
            if (!$our2) { $put($sh2, $c, '', $sp2); continue; }
            $put($sh2, $c, self::fDiv($L($c) . $our2, $L($c) . $tot2), $sp2, true);
            $cells[$sh2][$c][3] = self::ratio($ly[$our2][$c - 2], $T2[$c]);
        }
        $put($sh2, 15, '', $blue);
        if ($lyList) $inputs[] = 'D' . $f2 . ':O' . $l2;
        $widths[15] = max($widths[15] ?? 8.43, 12.14);
        for ($c = 3; $c <= 14; $c++) $widths[$c] = max($widths[$c] ?? 8.43, 10.29);

        $xml = self::emit($cells, $heights, $widths, $merges, self::numberRule(implode(' ', $inputs)), true, 85);

        return ['xml' => $xml];
    }

    /** A typed-in figure held as text in the cell map, as a number (or null). */
    private static function cellNum($v): ?float
    {
        return $v === null || $v === '' || !is_numeric($v) ? null : (float)$v;
    }

    /* ============================================================
       ISPAT DELIVARY
         row 2   Ispat Monthly Delivery (in MT) 2026
         row 3   SL | Brand | January ... | Aug'26 | July26/Aug'26 | Aug'25 |
                 Gr %(Aug'25/26) | YTD'26 | YTD'25 | Gr%
         rows    the brands, S Total, Others (yellow), G. Total (red), AIL Share
         below   last year, January to December, G.Total, AIL Mkt Share
    ============================================================ */
    private static function bmdIspat(string $tab, int $year, array $m): array
    {
        $cat = $m['category'];
        $all = self::blockBrands($m, false);
        $m   = self::bucket($m, $all);
        $rm  = max(1, min(12, (int)$m['report_month']));
        $yy  = substr((string)$year, -2);
        $py  = substr((string)($year - 1), -2);
        $mon = self::MONTHS[$rm - 1];
        $full = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        $L   = static fn(int $c): string => self::col($c);
        $cells = [];
        $put = static function (int $r, int $c, $v, int $s, bool $f = false) use (&$cells): void { $cells[$r][$c] = [$v, $s, $f, null]; };

        $CUR = 1 + $rm; $MOM = $CUR + 1; $LY = $CUR + 2; $GRM = $CUR + 3; $YTD = $CUR + 4; $YLY = $CUR + 5; $GRY = $CUR + 6;
        $H = 3; $first = 4;

        $title = trim((string)($cat['sheet_title'] ?? '')) ?: $cat['name'] . ' (in ' . $cat['unit'] . ') {YEAR}';
        $put(2, 0, str_replace('{YEAR}', (string)$year, $title), self::reg('Calibri|14|b', null, 0, 5, '', ''));
        for ($c = 1; $c < $GRY; $c++) $put(2, $c, '', self::reg('Calibri|14|b', null, 0, 4, '', ''));
        $put(2, $GRY, '', self::reg('Calibri|14|b', null, 0, 6, '', ''));

        $hd = self::reg('Calibri|11|b', null, 0, 3, 'center', 'center');
        $hw = self::reg('Calibri|11|b', null, 0, 3, 'center', 'center', true);
        $put($H, 0, 'SL', $hd);
        $put($H, 1, 'Brand', $hd);
        for ($mo = 1; $mo < $rm; $mo++) $put($H, 1 + $mo, $full[$mo - 1], $hd);
        $put($H, $CUR, $mon . "'" . $yy, $hd);
        $prevLabel = $rm > 1 ? $full[$rm - 2] . $yy : 'December' . $py;
        $put($H, $MOM, $prevLabel . '/' . $mon . "'" . $yy, $hw);
        $put($H, $LY, $mon . "'" . $py, $hd);
        $put($H, $GRM, 'Gr %(' . $mon . "'" . $py . '/' . $yy . ')', $hw);
        $put($H, $YTD, "YTD'" . $yy, $hd);
        $put($H, $YLY, "YTD'" . $py, $hd);
        $put($H, $GRY, 'Gr%', $hd);

        $named  = array_values(array_filter($all, static fn($b) => empty($b['is_others'])));
        $othB   = array_values(array_filter($all, static fn($b) => !empty($b['is_others'])))[0] ?? null;
        $last   = $first + count($named) - 1;
        $stot   = $last + 1;
        $oth    = $othB ? $stot + 1 : null;
        $gtot   = ($oth ?? $stot) + 1;
        $share  = $gtot + 1;

        $num = self::reg('Calibri|11|', null, self::ACC, 3, 'center', '');
        $pct = self::reg('Calibri|11|', null, 9, 3, 'center', '');
        $rows = [];
        $ourRow = null;
        $rowOf = static function (array $b, int $r) use ($m, $rm): array {
            $vals = [];
            for ($mo = 1; $mo <= $rm; $mo++) { $v = $m['values'][$b['id']][$mo] ?? null; $vals[$mo] = $v === null ? null : (float)$v; }
            $ly = $m['ly'][$b['id']] ?? null; $yl = $m['ytd_ly'][$b['id']] ?? null;
            return ['m' => $vals, 'cur' => $vals[$rm], 'prev' => $rm > 1 ? $vals[$rm - 1] : null, 'ytd' => self::tot($vals),
                    'ly' => $ly === null ? null : (float)$ly, 'yl' => $yl === null ? null : (float)$yl,
                    'label' => trim((string)($b['sheet_label'] ?? '')) ?: (string)$b['name']];
        };
        $growthCells = function (int $r, int $pctStyle, array $x) use (&$cells, $put, $L, $CUR, $MOM, $LY, $GRM, $YTD, $YLY, $GRY, $rm): void {
            $c = $L($CUR) . $r;
            $put($r, $MOM, $rm > 1 ? self::fDiv($c, $L($CUR - 1) . $r, true) : '', $pctStyle, $rm > 1);
            if ($rm > 1) $cells[$r][$MOM][3] = self::ratio($x['cur'], $x['prev'], 1);
            $put($r, $GRM, self::fDiv($c, $L($LY) . $r, true), $pctStyle, true);
            $cells[$r][$GRM][3] = self::ratio($x['cur'], $x['ly'], 1);
            $put($r, $GRY, self::fDiv($L($YTD) . $r, $L($YLY) . $r, true), $pctStyle, true);
            $cells[$r][$GRY][3] = self::ratio($x['ytd'], $x['yl'], 1);
        };

        foreach ($named as $i => $b) {
            $r = $first + $i;
            if (!empty($b['is_ours'])) $ourRow = $r;
            $x = $rowOf($b, $r);
            $put($r, 0, (string)($i + 1), self::reg('Calibri|11|', null, 0, 3, 'center', 'center'));
            $put($r, 1, $x['label'], self::reg('Calibri|11|b', null, 0, 3, 'center', ''));
            for ($mo = 1; $mo <= $rm; $mo++) $put($r, 1 + $mo, $x['m'][$mo] === null ? '' : self::num($x['m'][$mo]), $num);
            $put($r, $LY, $x['ly'] === null ? '' : self::num($x['ly']), $num);
            $put($r, $YTD, self::fSum('C' . $r . ':' . $L($CUR) . $r), $num, true);
            $cells[$r][$YTD][3] = $x['ytd'] ?? '';
            $put($r, $YLY, $x['yl'] === null ? '' : self::num($x['yl']), $num);
            $growthCells($r, $pct, $x);
            $rows[$r] = $x;
        }

        /* S Total: the named brands. */
        $S = ['m' => [], 'ly' => self::tot(array_column($rows, 'ly')), 'yl' => self::tot(array_column($rows, 'yl'))];
        for ($mo = 1; $mo <= $rm; $mo++) $S['m'][$mo] = self::tot(array_map(fn($x) => $x['m'][$mo], $rows));
        $S['cur'] = $S['m'][$rm]; $S['prev'] = $rm > 1 ? $S['m'][$rm - 1] : null; $S['ytd'] = self::tot($S['m']);
        $sb = self::reg('Calibri|11|b', null, self::ACC, 3, 'center', '');
        $put($stot, 0, 'S Total', self::reg('Calibri|11|b', null, 0, 3, 'center', ''));
        $put($stot, 1, '', self::reg('Calibri|11|', null, 0, 3, '', ''));
        $merges = ['A' . $stot . ':B' . $stot];
        foreach (array_merge(range(2, $CUR), [$LY, $YLY]) as $col) {
            $put($stot, $col, self::fSum($L($col) . $first . ':' . $L($col) . $last), $sb, true);
            $cells[$stot][$col][3] = ($col <= $CUR ? $S['m'][$col - 1] : ($col === $LY ? $S['ly'] : $S['yl'])) ?? '';
        }
        $put($stot, $YTD, self::fSum('C' . $stot . ':' . $L($CUR) . $stot), $sb, true);
        $cells[$stot][$YTD][3] = $S['ytd'] ?? '';
        $growthCells($stot, $pct, $S);

        /* Others, in yellow, outside S Total. */
        $O = null;
        if ($othB) {
            $O = $rowOf($othB, $oth);
            $yb = self::reg('Calibri|11|b', 'FFFF00', self::ACC, 3, 'center', '');
            $yp = self::reg('Calibri|11|', 'FFFF00', 9, 3, 'center', '');
            $put($oth, 0, $O['label'], self::reg('Calibri|11|b', 'FFFF00', 0, 3, 'center', ''));
            $put($oth, 1, '', self::reg('Calibri|11|', null, 0, 3, '', ''));
            $merges[] = 'A' . $oth . ':B' . $oth;
            for ($mo = 1; $mo <= $rm; $mo++) $put($oth, 1 + $mo, $O['m'][$mo] === null ? '' : self::num($O['m'][$mo]), $yb);
            $put($oth, $MOM, '', $yp);
            $put($oth, $LY, $O['ly'] === null ? '' : self::num($O['ly']), $yb);
            $put($oth, $GRM, '', $yp);
            $put($oth, $YTD, '', $yb);
            $put($oth, $YLY, $O['yl'] === null ? '' : self::num($O['yl']), $yb);
            $put($oth, $GRY, '', $yp);
        }

        /* G. Total: S Total + Others, month by month (red, as on the sheet). */
        $red = self::reg('Calibri|11|', 'FF0000', self::ACC, 3, 'center', '');
        $put($gtot, 0, '', self::reg('Calibri|11|', 'FF0000', 0, 3, '', ''));
        $put($gtot, 1, 'G. Total', self::reg('Calibri|11|b', 'FF0000', 0, 3, 'center', ''));
        $G = [];
        for ($col = 2; $col <= $CUR; $col++) {
            $range = $L($col) . $stot . ':' . $L($col) . ($oth ?? $stot);
            $put($gtot, $col, self::fSum($range), $red, true);
            $G[$col] = self::tot([$S['m'][$col - 1], $O ? $O['m'][$col - 1] : null]);
            $cells[$gtot][$col][3] = $G[$col] ?? '';
        }
        foreach ([$MOM, $GRM, $YLY, $GRY] as $col) $put($gtot, $col, '', $red);
        foreach ([$LY, $YTD] as $col) $put($gtot, $col, '', self::reg('Calibri|11|', null, self::ACC, 3, 'center', ''));

        /* AIL Share: ours over G. Total, month by month. */
        $put($share, 0, '', self::reg('Calibri|11|', null, 0, 3, '', ''));
        $put($share, 1, trim((string)($cat['share_label'] ?? '')) ?: 'Share', self::reg('Calibri|11|b', null, 0, 3, 'center', ''));
        $sp = self::reg('Calibri|11|', null, 10, 3, 'center', '');
        for ($col = 2; $col <= $CUR; $col++) {
            if (!$ourRow) { $put($share, $col, '', $sp); continue; }
            $put($share, $col, self::fDiv($L($col) . $ourRow, $L($col) . $gtot), $sp, true);
            $cells[$share][$col][3] = self::ratio($rows[$ourRow]['m'][$col - 1], $G[$col]);
        }
        for ($col = $CUR + 1; $col <= $GRY; $col++) $put($share, $col, '', self::reg('Calibri|11|', null, self::ACC, 3, '', ''));

        $widths = [0 => 2.89, 1 => 13.66];
        for ($mo = 1; $mo < $rm; $mo++) $widths[1 + $mo] = strlen($full[$mo - 1]) > 7 ? 13.44 : 10.66;
        $widths[$CUR] = 10.66; $widths[$MOM] = 10.66; $widths[$LY] = 10.66; $widths[$GRM] = 14.11; $widths[$YTD] = 10.66; $widths[$YLY] = 10.66;

        $inputs = ['C' . $first . ':' . $L($CUR) . ($oth ?? $last), $L($LY) . $first . ':' . $L($LY) . ($oth ?? $last),
                   $L($YLY) . $first . ':' . $L($YLY) . ($oth ?? $last)];
        $heights = [2 => 18.0, $H => 28.8];

        /* Last year, January to December, under the table -- as the sheet keeps 2025. */
        $t = $share + 5;
        $lyTitle = trim((string)($cat['ly_title'] ?? '')) ?: $cat['name'] . ' {YEAR}';
        $ts = self::reg('Calibri|14|b', 'F2DCDB', 0, 3, 'center', '');
        $put($t, 0, str_replace('{YEAR}', (string)($year - 1), $lyTitle), $ts);
        for ($c = 1; $c <= 14; $c++) $put($t, $c, '', $ts);
        $merges[] = 'A' . $t . ':O' . $t;
        $heights[$t] = 18.75;
        $H2 = $t + 1;
        $hp = self::reg('Calibri|11|b', 'F2DCDB', 0, 3, 'center', 'center');
        $put($H2, 0, 'SL', $hp);
        $put($H2, 1, 'Brand', $hp);
        foreach ($full as $k2 => $mn) $put($H2, 2 + $k2, $mn, $hp);
        $put($H2, 14, 'Total', $hp);

        /* Each month in its own colour, as on the sheet. */
        $tint = ['DCE6F1', 'F2DCDB', 'EBF1DE', 'E4DFEC', 'DAEEF3', 'F9D7FD', 'E6FFB3', 'C9FFFF', 'FFFF81', 'FF8FA4', 'A7BCFF', '8EFAC7'];
        $lyAll = self::blockBrands($m, true);
        $lyNamed = array_values(array_filter($lyAll, static fn($b) => empty($b['is_others'])));
        $lyOth = array_values(array_filter($lyAll, static fn($b) => !empty($b['is_others'])))[0] ?? null;
        $f2 = $H2 + 1;
        $ly = [];
        $our2 = null;
        $sumStyle = self::reg('Calibri|11|', null, self::ACC, 3, '', '');
        foreach ($lyNamed as $i => $b) {
            $r = $f2 + $i;
            if (!empty($b['is_ours'])) $our2 = $r;
            $put($r, 0, (string)($i + 1), self::reg('Calibri|11|', null, 0, 3, 'center', 'center'));
            $put($r, 1, trim((string)($b['sheet_label'] ?? '')) ?: (string)$b['name'], self::reg('Calibri|11|b', null, 0, 3, 'center', ''));
            $vals = [];
            for ($mo = 1; $mo <= 12; $mo++) {
                $v = $m['prev'][$b['id']][$mo] ?? null;
                $vals[$mo] = $v === null ? null : (float)$v;
                $put($r, 1 + $mo, $v === null ? '' : self::num((float)$v), self::reg('Calibri|11|', $tint[$mo - 1], self::ACC, 3, '', ''));
            }
            $put($r, 14, self::fSum('C' . $r . ':N' . $r), $sumStyle, true);
            $cells[$r][14][3] = self::tot($vals) ?? '';
            $ly[$r] = $vals;
        }
        $o2 = $f2 + count($lyNamed);
        if ($lyOth) {
            $vals = [];
            $put($o2, 0, trim((string)($lyOth['sheet_label'] ?? '')) ?: (string)$lyOth['name'], self::reg('Calibri|11|', null, 0, 3, '', ''));
            $put($o2, 1, '', self::reg('Calibri|11|', null, 0, 3, '', ''));
            $merges[] = 'A' . $o2 . ':B' . $o2;
            $oc = self::reg('Calibri|11|', null, self::ACC, 3, 'center', '');
            for ($mo = 1; $mo <= 12; $mo++) {
                $v = $m['prev'][$lyOth['id']][$mo] ?? null;
                $vals[$mo] = $v === null ? null : (float)$v;
                $put($o2, 1 + $mo, $v === null ? '' : self::num((float)$v), $oc);
            }
            $put($o2, 14, self::fSum('C' . $o2 . ':N' . $o2), $oc, true);
            $cells[$o2][14][3] = self::tot($vals) ?? '';
            $ly[$o2] = $vals;
            $g2 = $o2 + 1;
        } else {
            $g2 = $o2;
        }
        $lyLast = $g2 - 1;
        $put($g2, 0, '', self::reg('Calibri|11|', null, 0, 3, '', ''));
        $put($g2, 1, 'G.Total', self::reg('Calibri|11|b', null, 0, 3, 'center', ''));
        $gc = self::reg('Calibri|11|', null, self::ACC, 3, 'center', '');
        $G2 = [];
        for ($c = 2; $c <= 14; $c++) {
            $put($g2, $c, self::fSum($L($c) . $f2 . ':' . $L($c) . $lyLast), $gc, true);
            $G2[$c] = $c <= 13 ? self::tot(array_column($ly, $c - 1)) : self::tot(array_map(fn($x) => self::tot($x), $ly));
            $cells[$g2][$c][3] = $G2[$c] ?? '';
        }
        $s2 = $g2 + 1;
        $heights[$s2] = 30.0;
        $put($s2, 0, '', self::reg('Calibri|11|', null, 0, 3, 'center', ''));
        $put($s2, 1, trim((string)($cat['ly_share_label'] ?? '')) ?: (trim((string)($cat['share_label'] ?? '')) ?: 'Share'),
            self::reg('Calibri|11|', null, 0, 3, 'center', '', true));
        $sp2 = self::reg('Calibri|11|', null, 10, 3, 'center', 'center');
        for ($c = 2; $c <= 13; $c++) {
            if (!$our2) { $put($s2, $c, '', $sp2); continue; }
            $put($s2, $c, self::fDiv($L($c) . $our2, $L($c) . $g2), $sp2, true);
            $cells[$s2][$c][3] = self::ratio($ly[$our2][$c - 1], $G2[$c]);
        }
        $put($s2, 14, '', $sp2);
        if ($ly) $inputs[] = 'C' . $f2 . ':N' . $lyLast;
        for ($c = 2; $c <= 13; $c++) $widths[$c] = max($widths[$c] ?? 8.43, strlen($full[$c - 2]) > 7 ? 13.44 : 10.66);

        $xml = self::emit($cells, $heights, $widths, $merges, self::numberRule(implode(' ', $inputs)), false, 85);

        return ['xml' => $xml];
    }

    /* ============================================================
       C SHEET: this year and last year, January to December
         Cement Sheet Industry Figure/ Monthly delivery-2026
         Brand | Jan ... Dec | Total, the brands, Total, Mkt Share by ACSL
         then the same block for 2025
    ============================================================ */
    private static function bmdYear(int $year, array $m): array
    {
        $cat = $m['category'];
        $list = self::bmdOrder($m['brands']);
        $cells = [];
        $heights = [];
        $merges = [];
        $put = static function (int $r, int $c, $v, int $s, bool $f = false) use (&$cells): void { $cells[$r][$c] = [$v, $s, $f, null]; };
        $L = static fn(int $c): string => self::col($c);
        $titleText = trim((string)($cat['sheet_title'] ?? '')) ?: $cat['name'] . ' - {YEAR}';
        $shareLabel = trim((string)($cat['share_label'] ?? '')) ?: 'Mkt Share';

        $top = 1;
        $inputs = [];
        foreach ([[$year, $m['values'], 'DBFDED', 'DBFDED'], [$year - 1, $m['prev'] ?? [], 'DAE3F3', 'DEEBF7']] as [$yr, $V, $titleFill, $headFill]) {
            $t = self::reg('Calibri|14|b', $titleFill, 0, 3, 'center', 'center');
            $put($top, 0, str_replace('{YEAR}', (string)$yr, $titleText), $t);
            for ($c = 1; $c <= 13; $c++) $put($top, $c, '', $t);
            $merges[] = 'A' . $top . ':N' . $top;
            $heights[$top] = 18.0;

            $H = $top + 1;
            $hd = self::reg('Calibri|11|b', $headFill, 0, 3, 'center', 'center');
            $put($H, 0, 'Brand', $hd);
            foreach (self::MONTHS as $i => $mn) $put($H, 1 + $i, $mn, $hd);
            $put($H, 13, 'Total', $hd);

            $first = $H + 1;
            $last = $first + count($list) - 1;
            $total = $last + 1;
            $share = $total + 1;
            $lab = self::reg('Calibri|11|b', 'DEEBF7', 0, 3, 'center', 'center');
            $num = self::reg('Calibri|11|', null, self::ACC, 3, 'center', 'center');
            $numB = self::reg('Calibri|11|b', null, self::ACC, 3, 'center', 'center');
            $rows = [];
            $ourRow = null;
            foreach ($list as $i => $b) {
                $r = $first + $i;
                if (!empty($b['is_ours'])) $ourRow = $r;
                $put($r, 0, trim((string)($b['sheet_label'] ?? '')) ?: (string)$b['name'], $lab);
                $vals = [];
                for ($mo = 1; $mo <= 12; $mo++) {
                    $v = $V[$b['id']][$mo] ?? null;
                    $vals[$mo] = $v === null ? null : (float)$v;
                    $put($r, $mo, $v === null ? '' : self::num((float)$v), $num);
                }
                $put($r, 13, self::fSum('B' . $r . ':M' . $r), $numB, true);
                $cells[$r][13][3] = self::tot($vals) ?? '';
                $rows[$r] = $vals;
            }
            $put($total, 0, 'Total', $lab);
            $T = [];
            for ($mo = 1; $mo <= 12; $mo++) {
                $put($total, $mo, self::fSum($L($mo) . $first . ':' . $L($mo) . $last), $num, true);
                $T[$mo] = self::tot(array_column($rows, $mo));
                $cells[$total][$mo][3] = $T[$mo] ?? '';
            }
            $put($total, 13, self::fSum('N' . $first . ':N' . $last), $numB, true);
            $cells[$total][13][3] = self::tot($T) ?? '';

            $put($share, 0, $shareLabel, self::reg('Calibri|11|b', 'DEEBF7', 0, 3, 'center', 'center', true));
            $heights[$share] = 28.8;
            $sp = self::reg('Calibri|11|', null, 9, 3, 'center', 'center');
            for ($c = 1; $c <= 13; $c++) {
                if (!$ourRow) { $put($share, $c, '', $sp); continue; }
                $put($share, $c, self::fDiv($L($c) . $ourRow, $L($c) . $total), $sp, true);
                $a = $c <= 12 ? $rows[$ourRow][$c] : self::tot($rows[$ourRow]);
                $cells[$share][$c][3] = self::ratio($a, $cells[$total][$c][3]);
            }
            $inputs[] = 'B' . $first . ':M' . $last;
            $top = $share + 2;
        }

        return ['xml' => self::emit($cells, $heights, [0 => 10.33, 1 => 9.11], $merges, self::numberRule(implode(' ', $inputs)))];
    }

    /**
     * The brand rows of one year's block: the brands with a figure in that
     * year, in the sheet's order. A year with no figures yet takes the other
     * year's brands, and failing that every active brand -- so a January
     * template still lists last year's brands, and 2026 does not list a brand
     * that only sold in 2025.
     */
    private static function blockBrands(array $m, bool $lastYear): array
    {
        $all = self::bmdOrder($m['brands']);
        $with = static function (array $V) use ($all): array {
            return array_values(array_filter($all, static fn($b) =>
                (bool)array_filter($V[$b['id']] ?? [], static fn($v) => $v !== null && $v !== '')));
        };
        $cur  = $with($m['values'] ?? []);
        $prev = $with($m['prev'] ?? []);
        return $lastYear ? ($prev ?: ($cur ?: $all)) : ($cur ?: ($prev ?: $all));
    }

    /**
     * On a BMD table "Others" is every brand the table does not list. A brand
     * the system keeps separately but this block leaves out (Cement's Insee,
     * Metrocem ... in 2026) is inside Others here, so its last-year figures
     * are added into the Others line's last-year columns -- the totals then
     * come out as the sheet has them. (On upload the same amounts are taken
     * out again: CementSheetMarketIntelService::netOthers.)
     */
    private static function bucket(array $m, array $block): array
    {
        $in = [];
        $others = null;
        foreach ($block as $b) {
            $in[$b['id']] = true;
            if (!empty($b['is_others'])) $others = $b['id'];
        }
        if ($others === null) return $m;
        foreach ($m['brands'] as $b) {
            if (isset($in[$b['id']]) || !empty($b['is_others']) || (isset($b['active']) && !$b['active'])) continue;
            foreach (['ly', 'ytd_ly'] as $f) {
                $v = $m[$f][$b['id']] ?? null;
                if ($v === null) continue;
                $m[$f][$others] = ($m[$f][$others] ?? 0) + (float)$v;
            }
        }
        return $m;
    }

    /** The brands in the sheet's own order (sort order, Others last), active ones only. */
    private static function bmdOrder(array $brands): array
    {
        $list = array_values(array_filter($brands, static fn($b) => !isset($b['active']) || $b['active']));
        usort($list, static fn($a, $b) => [(int)!empty($a['is_others']), (int)($a['sort_order'] ?? 0), (string)$a['name']]
                                        <=> [(int)!empty($b['is_others']), (int)($b['sort_order'] ?? 0), (string)$b['name']]);
        return $list;
    }

    /* ============================================================
       ONE MARKET
    ============================================================ */

    private static function sheet(string $company, int $year, array $m): string
    {
        $cat    = $m['category'];
        $brands = $m['brands'];
        $rm     = (int)$m['report_month'];
        $cells  = [];

        $put = static function (int $row, int $col, $value, int $style, bool $formula = false) use (&$cells): void {
            $cells[$row][$col] = [$value, $style, $formula, null];
        };

        $unit = (string)$cat['unit'];
        $put(1, 0, $cat['name'] . '  ·  ' . $company . '  ·  ' . $year, self::S_TITLE);
        for ($c = 1; $c <= 21; $c++) $put(1, $c, '', self::S_TITLE);
        $put(2, 0, 'Type each brand\'s monthly figure in ' . $unit . ' into the yellow cells. Grey columns, the Total row and '
            . 'the share row work themselves out. Pick the Reporting month and YTD, growth and shares follow it.', self::S_SUB);

        $info = [
            4 => ['Company', $company],
            5 => ['Market', (string)$cat['name']],
            6 => ['Measured in', $unit],
            7 => ['Year', (string)$year],
            8 => ['Reporting month', $rm ? self::MONTHS[$rm - 1] : ''],
        ];
        foreach ($info as $r => [$label, $value]) {
            $put($r, 1, $label, self::S_INFO_LABEL);
            $put($r, 2, $value, self::S_INFO);
        }
        $put(4, 4, 'Yellow = type here', self::S_INPUT);
        $put(5, 4, 'Grey = formula', self::S_CALC);
        $put(6, 4, 'Pink = our brand', self::S_OURS_BRAND);

        /* Headings. */
        $H = self::HEAD_ROW;
        $put($H, 0, 'SL', self::S_HEAD);
        $put($H, 1, 'Brand', self::S_HEAD);
        foreach (self::MONTHS as $i => $mon) $put($H, 2 + $i, $mon, self::S_HEAD);
        $heads = [14 => ['YTD', self::S_HEAD_CALC], 15 => ['YTD share', self::S_HEAD_CALC],
                  16 => ['Reporting month', self::S_HEAD_CALC], 17 => ['Month share', self::S_HEAD_CALC],
                  18 => ['Same month LY', self::S_HEAD_LY], 19 => ['Growth vs LY', self::S_HEAD_CALC],
                  20 => ['YTD LY', self::S_HEAD_LY], 21 => ['YTD growth', self::S_HEAD_CALC]];
        foreach ($heads as $c => [$t, $s]) $put($H, $c, $t, $s);

        /*
         * Brand rows, in the BMD order: ours and the named brands, then
         * Others straight under them (every brand not named -- it is part
         * of the industry total, so it is always there, even for a market
         * with no Others yet), then empty rows for brands not on the list.
         */
        $named  = array_values(array_filter($brands, static fn($b) => !$b['is_others']));
        $others = array_values(array_filter($brands, static fn($b) => $b['is_others']));
        if (!$others) $others = [['id' => null, 'name' => 'Others', 'is_ours' => false, 'is_others' => true]];
        $list = array_merge($named, $others);
        for ($i = 0; $i < self::SPARE; $i++) $list[] = null;

        $first = self::FIRST_ROW;
        $last  = $first + count($list) - 1;
        $total = $last + 1;
        $share = $total + 1;
        $ourRow = null;

        $mref = '$C$8';
        $hdr  = '$C$' . $H . ':$N$' . $H;

        /*
         * Every formula is written with the answer it gives now, so the
         * totals and shares show in a preview or in Protected View too,
         * before Excel works anything out itself.
         */
        $num  = static fn($v): bool => $v !== null && $v !== '';
        $div  = static fn($a, $b) => $num($a) && $num($b) && (float)$b != 0.0 ? (float)$a / (float)$b : '';
        $grow = static fn($a, $b) => $num($a) && $num($b) && (float)$b != 0.0 ? (float)$a / (float)$b - 1 : '';
        $rowVals = [];

        foreach ($list as $i => $b) {
            $r = $first + $i;
            $ours = $b && !empty($b['is_ours']);
            $isOth = $b && !empty($b['is_others']);
            if ($ours) $ourRow = $r;
            $bid = $b['id'] ?? null;
            $label = $b ? (string)$b['name'] : '';
            /* The Others bucket says what it holds; "Others ..." still reads back as Others on upload. */
            if ($isOth && preg_match('/^others?$/i', trim($label))) $label = 'Others (all other brands)';
            $put($r, 0, (string)($i + 1), self::S_SL);
            $put($r, 1, $label, $ours ? self::S_OURS_BRAND : ($isOth ? self::S_OTHERS_BRAND : self::S_BRAND));

            $vals = [];
            for ($mo = 1; $mo <= 12; $mo++) {
                $v = $bid !== null ? ($m['values'][$bid][$mo] ?? null) : null;
                $vals[$mo] = $v === null ? null : (float)$v;
                $put($r, 1 + $mo, $v === null ? '' : self::num((float)$v), $ours ? self::S_OURS_INPUT : self::S_INPUT);
            }
            $has = array_filter($vals, static fn($v) => $v !== null);
            $ytd = !$has ? '' : array_sum(array_filter(array_slice($vals, 0, $rm ?: 12, true), static fn($v) => $v !== null));
            $mon = (!$rm || !$has || $vals[$rm] === null) ? '' : $vals[$rm];
            $ly = $bid !== null ? ($m['ly'][$bid] ?? null) : null;
            $yl = $bid !== null ? ($m['ytd_ly'][$bid] ?? null) : null;
            $rowVals[$r] = ['m' => $vals, 'O' => $ytd, 'Q' => $mon, 'S' => $ly, 'U' => $yl];

            $row = 'C' . $r . ':N' . $r;
            $put($r, 14, 'IF(COUNT(' . $row . ')=0,"",IF(' . $mref . '="",SUM(' . $row . '),SUM(C' . $r . ':INDEX(' . $row . ',MATCH(' . $mref . ',' . $hdr . ',0)))))', self::S_CALC, true);
            $put($r, 15, 'IF(OR(O' . $r . '="",$O$' . $total . '="",$O$' . $total . '=0),"",O' . $r . '/$O$' . $total . ')', self::S_CALC_PCT, true);
            $put($r, 16, 'IF(OR(' . $mref . '="",COUNT(' . $row . ')=0),"",IF(INDEX(' . $row . ',MATCH(' . $mref . ',' . $hdr . ',0))="","",INDEX(' . $row . ',MATCH(' . $mref . ',' . $hdr . ',0))))', self::S_CALC, true);
            $put($r, 17, 'IF(OR(Q' . $r . '="",$Q$' . $total . '="",$Q$' . $total . '=0),"",Q' . $r . '/$Q$' . $total . ')', self::S_CALC_PCT, true);
            $put($r, 18, $ly === null ? '' : self::num((float)$ly), self::S_INPUT);
            $put($r, 19, 'IF(OR(S' . $r . '="",S' . $r . '=0,Q' . $r . '=""),"",Q' . $r . '/S' . $r . '-1)', self::S_CALC_PCT, true);
            $put($r, 20, $yl === null ? '' : self::num((float)$yl), self::S_INPUT);
            $put($r, 21, 'IF(OR(U' . $r . '="",U' . $r . '=0,O' . $r . '=""),"",O' . $r . '/U' . $r . '-1)', self::S_CALC_PCT, true);
        }

        /* Column totals, as the formulas below will make them. */
        $sumCol = static function (callable $pick) use ($rowVals) {
            $xs = array_filter(array_map($pick, $rowVals), static fn($v) => $v !== null && $v !== '');
            return $xs ? array_sum($xs) : '';
        };
        $T = ['O' => $sumCol(fn($x) => $x['O']), 'Q' => $sumCol(fn($x) => $x['Q']),
              'S' => $sumCol(fn($x) => $x['S']), 'U' => $sumCol(fn($x) => $x['U'])];
        for ($mo = 1; $mo <= 12; $mo++) $T[$mo] = $sumCol(fn($x) => $x['m'][$mo]);

        /* Each brand row's worked-out columns. */
        foreach ($rowVals as $r => $x) {
            $cells[$r][14][3] = $x['O'];
            $cells[$r][15][3] = $div($x['O'], $T['O']);
            $cells[$r][16][3] = $x['Q'];
            $cells[$r][17][3] = $div($x['Q'], $T['Q']);
            $cells[$r][19][3] = $x['Q'] === '' ? '' : $grow($x['Q'], $x['S']);
            $cells[$r][21][3] = $x['O'] === '' ? '' : $grow($x['O'], $x['U']);
        }

        /* Total industry: every row above, Others included. */
        $put($total, 0, '', self::S_TOTAL_LABEL);
        $put($total, 1, 'Total industry (brands + Others)', self::S_TOTAL_LABEL);
        foreach (range(2, 18) as $c) {
            if ($c === 15 || $c === 17) {
                $P = self::col($c - 1) . $total;
                $put($total, $c, 'IF(OR(' . $P . '="",' . $P . '=0),"",1)', self::S_TOTAL_PCT, true);
                $cells[$total][$c][3] = $num($T[$c === 15 ? 'O' : 'Q']) && (float)$T[$c === 15 ? 'O' : 'Q'] != 0.0 ? 1 : '';
                continue;
            }
            $L = self::col($c);
            $put($total, $c, 'IF(COUNT(' . $L . $first . ':' . $L . $last . ')=0,"",SUM(' . $L . $first . ':' . $L . $last . '))', self::S_TOTAL, true);
            $cells[$total][$c][3] = $c <= 13 ? $T[$c - 1] : ($c === 14 ? $T['O'] : ($c === 16 ? $T['Q'] : $T['S']));
        }
        $put($total, 19, 'IF(OR(S' . $total . '="",S' . $total . '=0,Q' . $total . '=""),"",Q' . $total . '/S' . $total . '-1)', self::S_TOTAL_PCT, true);
        $cells[$total][19][3] = $T['Q'] === '' ? '' : $grow($T['Q'], $T['S']);
        $put($total, 20, 'IF(COUNT(U' . $first . ':U' . $last . ')=0,"",SUM(U' . $first . ':U' . $last . '))', self::S_TOTAL, true);
        $cells[$total][20][3] = $T['U'];
        $put($total, 21, 'IF(OR(U' . $total . '="",U' . $total . '=0,O' . $total . '=""),"",O' . $total . '/U' . $total . '-1)', self::S_TOTAL_PCT, true);
        $cells[$total][21][3] = $T['O'] === '' ? '' : $grow($T['O'], $T['U']);

        /* Our share, the line the BMD sheet calls "Mkt Share by A1". */
        $ourName = $ourRow ? (string)($cells[$ourRow][1][0] ?? '') : '';
        $put($share, 0, '', self::S_SHARE_LABEL);
        $put($share, 1, $ourRow ? 'Market share · ' . $ourName : 'Market share · (mark our brand)', self::S_SHARE_LABEL);
        if ($ourRow) {
            $o = $rowVals[$ourRow];
            foreach (array_merge(range(2, 14), [16, 18, 20]) as $c) {
                $L = self::col($c);
                $put($share, $c, 'IF(OR(' . $L . $total . '="",' . $L . $total . '=0,' . $L . $ourRow . '=""),"",' . $L . $ourRow . '/' . $L . $total . ')', self::S_SHARE_PCT, true);
                [$a, $t] = $c <= 13 ? [$o['m'][$c - 1], $T[$c - 1]]
                    : ($c === 14 ? [$o['O'], $T['O']] : ($c === 16 ? [$o['Q'], $T['Q']] : ($c === 18 ? [$o['S'], $T['S']] : [$o['U'], $T['U']])));
                $cells[$share][$c][3] = $div($a, $t);
            }
        }

        $put($share + 2, 1, 'Notes', self::S_NOTE_HEAD);
        $notes = [
            'Others (grey row) is every brand not named above, as one figure a month -- it is part of the industry total, so fill it or the shares come out too high.',
            'A new brand: type its name in an empty row under Others. It is added to the list when you upload.',
            'Leave a month blank until you have its figure -- blank is not zero.',
            'Same month LY and YTD LY are only needed when last year\'s months are not loaded month by month.',
            'Last year month by month: copy this tab, set Year to ' . ($year - 1) . ' and fill January to December.',
            'Upload on: Market Intelligence -> Upload data. Uploading the same file again updates what changed.',
        ];
        foreach ($notes as $i => $t) $put($share + 3 + $i, 1, $t, self::S_NOTE);

        /* Columns. */
        $cols = '<col min="1" max="1" width="5" customWidth="1"/>'
              . '<col min="2" max="2" width="30" customWidth="1"/>'
              . '<col min="3" max="14" width="11" customWidth="1"/>'
              . '<col min="15" max="15" width="13" customWidth="1"/>'
              . '<col min="16" max="16" width="11" customWidth="1"/>'
              . '<col min="17" max="17" width="15" customWidth="1"/>'
              . '<col min="18" max="18" width="12" customWidth="1"/>'
              . '<col min="19" max="19" width="15" customWidth="1"/>'
              . '<col min="20" max="20" width="12" customWidth="1"/>'
              . '<col min="21" max="21" width="13" customWidth="1"/>'
              . '<col min="22" max="22" width="12" customWidth="1"/>';

        $rowsXml = '';
        ksort($cells);
        foreach ($cells as $r => $line) {
            ksort($line);
            $ht = $r === 1 ? ' ht="30" customHeight="1"' : ($r === 2 ? ' ht="30" customHeight="1"' : ($r === $H ? ' ht="30" customHeight="1"' : ''));
            $rowsXml .= '<row r="' . $r . '"' . $ht . '>';
            foreach ($line as $c => [$v, $s, $f, $cached]) {
                $rowsXml .= self::cell(self::col($c) . $r, $v, $s, $f, $cached);
            }
            $rowsXml .= '</row>';
        }

        $cf = '<conditionalFormatting sqref="T' . $first . ':T' . $total . ' V' . $first . ':V' . $total . '">'
            . '<cfRule type="cellIs" dxfId="0" priority="1" operator="greaterThan"><formula>0</formula></cfRule>'
            . '<cfRule type="cellIs" dxfId="1" priority="2" operator="lessThan"><formula>0</formula></cfRule>'
            . '</conditionalFormatting>';

        $dv = '<dataValidations count="2">'
            . '<dataValidation type="list" allowBlank="1" showErrorMessage="1" sqref="C8"><formula1>"'
            . implode(',', self::MONTHS) . '"</formula1></dataValidation>'
            . '<dataValidation type="decimal" operator="greaterThanOrEqual" allowBlank="1" showErrorMessage="1" '
            . 'errorTitle="A number" error="Type the figure as a number (no text, no units)." sqref="C' . $first . ':N' . $last
            . ' S' . $first . ':S' . $last . ' U' . $first . ':U' . $last . '"><formula1>0</formula1></dataValidation>'
            . '</dataValidations>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
             . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
             . '<sheetPr><tabColor rgb="FF2A9D8F"/></sheetPr>'
             . '<sheetViews><sheetView workbookViewId="0" showGridLines="0">'
             . '<pane xSplit="2" ySplit="' . $H . '" topLeftCell="C' . $first . '" activePane="bottomRight" state="frozen"/>'
             . '<selection pane="bottomRight" activeCell="C' . $first . '" sqref="C' . $first . '"/>'
             . '</sheetView></sheetViews>'
             . '<sheetFormatPr defaultRowHeight="16"/>'
             . '<cols>' . $cols . '</cols>'
             . '<sheetData>' . $rowsXml . '</sheetData>'
             . '<mergeCells count="2"><mergeCell ref="A1:V1"/><mergeCell ref="A2:V2"/></mergeCells>'
             . $cf . $dv
             . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
             . '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
             . '</worksheet>';
    }

    private static function guide(string $company, int $year): string
    {
        $lines = [
            ['How to fill in the market share workbook', self::S_TITLE],
            ['', 0],
            ['1.  One tab per market. Do not rename the Market cell (row 5) -- it tells the system which market the tab is.', self::S_NOTE],
            ['2.  Type each brand\'s figure for each month into the yellow cells, in the unit shown in "Measured in".', self::S_NOTE],
            ['3.  Pick the Reporting month (row 8). YTD, the month column, shares and growth all follow it.', self::S_NOTE],
            ['4.  Same month LY and YTD LY: last year\'s figures for the reporting month and year-to-date. Fill them only if last year is not loaded month by month.', self::S_NOTE],
            ['5.  Others (the grey row under the brands) is every brand not named, as one figure a month. It counts in the industry total, so fill it -- without it the shares come out too high.', self::S_NOTE],
            ['6.  A brand that is not listed: type it in an empty row under Others. It joins the list on upload.', self::S_NOTE],
            ['7.  Blank means "not known yet". Type 0 only when the brand really sold nothing.', self::S_NOTE],
            ['8.  Upload: Market Intelligence -> Upload data. You see every figure before it is saved; uploading again updates what changed.', self::S_NOTE],
            ['', 0],
            ['The system also reads the BMD Industry Trend workbook as it is -- brands down the side, the months of any year across (Jan, Feb ... or Jan\'' . substr((string)$year, 2) . '), the same month last year and YTD last year. Totals, shares and growth columns are recognised and skipped.', self::S_NOTE],
            ['Any year works: download the template for the year you need (Template -> pick or type a year), or copy a tab and change its Year cell.', self::S_NOTE],
            ['', 0],
            ['Prepared for ' . $company . ' market intelligence · ' . date('d M Y'), self::S_SUB],
        ];
        $rows = '';
        foreach ($lines as $i => [$t, $s]) {
            $r = $i + 1;
            $rows .= '<row r="' . $r . '"' . ($r === 1 ? ' ht="30" customHeight="1"' : '') . '>' . self::cell('A' . $r, $t, $s, false) . '</row>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
             . '<sheetPr><tabColor rgb="FFE76F51"/></sheetPr>'
             . '<sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews>'
             . '<cols><col min="1" max="1" width="150" customWidth="1"/></cols>'
             . '<sheetData>' . $rows . '</sheetData></worksheet>';
    }

    /* ============================================================
       XML
    ============================================================ */

    private static function cell(string $ref, $value, int $style, bool $formula, $cached = null): string
    {
        if ($formula) {
            $f = '<f>' . self::esc((string)$value) . '</f>';
            if ($cached === null) return '<c r="' . $ref . '" s="' . $style . '">' . $f . '</c>';
            if ($cached === '') return '<c r="' . $ref . '" s="' . $style . '" t="str">' . $f . '<v></v></c>';
            return '<c r="' . $ref . '" s="' . $style . '">' . $f . '<v>' . self::cachedNum((float)$cached) . '</v></c>';
        }
        $value = (string)$value;
        if ($value === '') {
            return '<c r="' . $ref . '" s="' . $style . '"/>';
        }
        if (is_numeric($value) && !preg_match('/^0\d/', $value) && $style !== self::S_INFO && $style !== self::S_SL) {
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
        }
        if ($style === self::S_SL && ctype_digit($value)) {
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
        }
        return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc($value) . '</t></is></c>';
    }

    private static function cachedNum(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.10F', $v), '0'), '.');
        return $s === '' || $s === '-0' ? '0' : $s;
    }

    private static function num(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');
        return $s === '' || $s === '-0' ? '0' : $s;
    }

    private static function esc(string $v): string
    {
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function col(int $i): string
    {
        $out = '';
        for ($n = $i; $n >= 0; $n = intdiv($n, 26) - 1) $out = chr(65 + $n % 26) . $out;
        return $out;
    }

    private static function tabName(string $name, array $taken): string
    {
        $clean = trim((string)preg_replace('/\s+/', ' ', str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $name)));
        $clean = mb_substr($clean !== '' ? $clean : 'Market', 0, 28);
        $out = $clean;
        for ($i = 2; in_array(mb_strtolower($out), array_map('mb_strtolower', $taken), true); $i++) $out = $clean . ' ' . $i;
        return $out;
    }

    private static function contentTypes(int $n): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
           . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
           . '<Default Extension="xml" ContentType="application/xml"/>'
           . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
           . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        for ($i = 1; $i <= $n; $i++) {
            $x .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return $x . '</Types>';
    }

    private static function workbook(array $names): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
           . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        foreach ($names as $i => $n) {
            $x .= '<sheet name="' . self::esc($n) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }
        return $x . '</sheets><calcPr calcId="0" fullCalcOnLoad="1"/></workbook>';
    }

    private static function workbookRels(int $n): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        for ($i = 1; $i <= $n; $i++) {
            $x .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        return $x . '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    }

    /**
     * The panel's palette: deep teal banner, teal headings, slate for
     * the worked-out columns, coral for our brand, warm yellow where a
     * person types.
     */
    private static function styles(): string
    {
        $fonts = [
            '<font><sz val="11"/><name val="Calibri"/></font>',                                   // 0
            '<font><b/><sz val="15"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>',        // 1 title
            '<font><i/><sz val="10"/><color rgb="FF6B7280"/><name val="Calibri"/></font>',        // 2 sub
            '<font><b/><sz val="11"/><color rgb="FF1F2937"/><name val="Calibri"/></font>',        // 3 bold
            '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>',        // 4 bold white
            '<font><b/><sz val="11"/><color rgb="FFC2462B"/><name val="Calibri"/></font>',        // 5 bold coral
            '<font><sz val="10"/><color rgb="FF4B5563"/><name val="Calibri"/></font>',            // 6 note
            '<font><sz val="10"/><color rgb="FF9CA3AF"/><name val="Calibri"/></font>',            // 7 SL
            /* The BMD sheet: plain black Calibri. */
            '<font><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font>',            // 8 BMD body
            '<font><b/><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font>',        // 9 BMD bold
            '<font><b/><sz val="14"/><color rgb="FF000000"/><name val="Calibri"/></font>',        // 10 BMD title
            '<font><sz val="18"/><color rgb="FF000000"/><name val="Calibri"/></font>',            // 11 GI table
        ];
        $fill = static fn(string $rgb): string => '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $rgb . '"/><bgColor indexed="64"/></patternFill></fill>';
        $fills = [
            '<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>',
            $fill('264653'), $fill('F1F5F9'), $fill('FFF4D6'), $fill('2A9D8F'), $fill('3D5A80'),
            $fill('FFFBEB'), $fill('F3F4F6'), $fill('E6F4F1'), $fill('FDE8E2'), $fill('E9C46A'),
            $fill('E2EFDA'),   // 12 BMD: our brand's row (light green)
            $fill('FFF2CC'),   // 13 BMD: Mkt Share row (light yellow)
        ];
        $borders = [
            '<border><left/><right/><top/><bottom/><diagonal/></border>',
            '<border><left style="thin"><color rgb="FFD9DEE5"/></left><right style="thin"><color rgb="FFD9DEE5"/></right>'
            . '<top style="thin"><color rgb="FFD9DEE5"/></top><bottom style="thin"><color rgb="FFD9DEE5"/></bottom><diagonal/></border>',
            '<border><left style="thin"><color rgb="FFD9DEE5"/></left><right style="thin"><color rgb="FFD9DEE5"/></right>'
            . '<top style="medium"><color rgb="FF2A9D8F"/></top><bottom style="thin"><color rgb="FFD9DEE5"/></bottom><diagonal/></border>',
            '<border><left style="thin"><color auto="1"/></left><right style="thin"><color auto="1"/></right>'
            . '<top style="thin"><color auto="1"/></top><bottom style="thin"><color auto="1"/></bottom><diagonal/></border>',   // 3 BMD grid
            '<border><left/><right/><top style="thin"><color auto="1"/></top><bottom style="thin"><color auto="1"/></bottom><diagonal/></border>',       // 4 top + bottom
            '<border><left style="thin"><color auto="1"/></left><right/><top style="thin"><color auto="1"/></top><bottom style="thin"><color auto="1"/></bottom><diagonal/></border>',   // 5 left end
            '<border><left/><right style="thin"><color auto="1"/></right><top style="thin"><color auto="1"/></top><bottom style="thin"><color auto="1"/></bottom><diagonal/></border>', // 6 right end
        ];
        $al = static fn(string $h, bool $wrap = false): string => '<alignment horizontal="' . $h . '" vertical="center"' . ($wrap ? ' wrapText="1"' : '') . '/>';
        $xf = static fn(int $num, int $font, int $fillId, int $border, string $align): string =>
            '<xf numFmtId="' . $num . '" fontId="' . $font . '" fillId="' . $fillId . '" borderId="' . $border . '" xfId="0"'
            . ($num ? ' applyNumberFormat="1"' : '') . ' applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">' . $align . '</xf>';

        $xfs = [
            $xf(0, 0, 0, 0, $al('general')),                 // 0
            $xf(0, 1, 2, 0, $al('left')),                    // 1 title
            $xf(0, 2, 0, 0, $al('left', true)),              // 2 sub
            $xf(0, 3, 3, 1, $al('left')),                    // 3 info label
            $xf(0, 3, 4, 1, $al('left')),                    // 4 info value
            $xf(0, 4, 5, 1, $al('center', true)),            // 5 head
            $xf(0, 4, 6, 1, $al('center', true)),            // 6 head calc
            $xf(0, 3, 0, 1, $al('left')),                    // 7 brand
            $xf(164, 0, 7, 1, $al('right')),                 // 8 input
            $xf(164, 0, 8, 1, $al('right')),                 // 9 calc
            $xf(165, 0, 8, 1, $al('right')),                 // 10 calc pct
            $xf(0, 3, 9, 2, $al('left')),                    // 11 total label
            $xf(164, 3, 9, 2, $al('right')),                 // 12 total
            $xf(165, 3, 9, 2, $al('right')),                 // 13 total pct
            $xf(0, 5, 10, 1, $al('left')),                   // 14 share label
            $xf(165, 5, 10, 1, $al('right')),                // 15 share pct
            $xf(0, 5, 10, 1, $al('left')),                   // 16 ours brand
            $xf(164, 5, 10, 1, $al('right')),                // 17 ours input
            $xf(0, 6, 0, 0, $al('left', true)),              // 18 note
            $xf(0, 7, 0, 1, $al('center')),                  // 19 SL
            $xf(0, 3, 11, 1, $al('center', true)),           // 20 head LY (typed)
            $xf(0, 3, 0, 0, $al('left')),                    // 21 note head
            $xf(0, 3, 8, 1, $al('left')),                    // 22 Others label (grey)
            /* The BMD sheets. Built-in number formats: 1 = "0", 9 = "0%", 10 = "0.00%". */
            $xf(0, 10, 0, 0, '<alignment horizontal="left"/>'),   // 23 title
            $xf(0, 9, 0, 3, $al('center')),                  // 24 heading
            $xf(0, 9, 0, 3, $al('center', true)),            // 25 heading, wrapped
            $xf(0, 8, 0, 3, $al('center')),                  // 26 SL
            $xf(0, 8, 0, 3, $al('center', true)),            // 27 brand
            $xf(1, 8, 0, 3, $al('center')),                  // 28 figure
            $xf(9, 8, 0, 3, $al('center')),                  // 29 growth
            $xf(0, 8, 12, 3, $al('center', true)),           // 30 our brand
            $xf(1, 8, 12, 3, $al('center')),                 // 31 our figure
            $xf(9, 8, 12, 3, $al('center')),                 // 32 our growth
            $xf(0, 8, 13, 3, $al('center', true)),           // 33 Mkt Share label
            $xf(9, 8, 13, 3, $al('center')),                 // 34 Mkt Share %
            $xf(10, 8, 13, 3, $al('center')),                // 35 Mkt Share % (YTD, two decimals)
            $xf(0, 8, 13, 3, $al('center')),                 // 36 Mkt Share, empty cell
            $xf(0, 8, 0, 3, $al('general')),                 // 37 bordered empty
            $xf(0, 11, 0, 3, $al('center', true)),           // 38 GI text
            $xf(0, 11, 0, 3, $al('center')),                 // 39 GI figure
            $xf(9, 11, 0, 3, $al('center')),                 // 40 GI share
            $xf(0, 8, 0, 0, $al('general')),                 // 41 GI loose cell (Figure in MT, year)
            $xf(0, 8, 0, 3, $al('center')),                  // 42 heading, not bold (SL)
        ];

        /* The Cement, Ispat and C Sheet layouts register their own styles (reg()). */
        if (count($fonts) !== self::BASE_FONTS || count($fills) !== self::BASE_FILLS || count($xfs) !== self::BASE_XF) {
            throw new LogicException('MarketTemplate style tables and their BASE_ counts disagree.');
        }
        foreach (self::$dynFonts as $key => $_) {
            [$name, $size, $flags] = explode('|', $key) + ['Calibri', '11', ''];
            $fonts[] = '<font>' . (str_contains($flags, 'b') ? '<b/>' : '') . '<sz val="' . $size . '"/><color rgb="FF000000"/><name val="' . $name . '"/></font>';
        }
        foreach (self::$dynFills as $rgb => $_) $fills[] = $fill($rgb);
        foreach (self::$dynXf as $x => $_) $xfs[] = $x;

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
             . '<numFmts count="3"><numFmt numFmtId="164" formatCode="#,##0.00"/><numFmt numFmtId="165" formatCode="0.0%"/>'
             . '<numFmt numFmtId="166" formatCode="' . self::esc('_(* #,##0_);_(* \\(#,##0\\);_(* "-"??_);_(@_)') . '"/></numFmts>'
             . '<fonts count="' . count($fonts) . '">' . implode('', $fonts) . '</fonts>'
             . '<fills count="' . count($fills) . '">' . implode('', $fills) . '</fills>'
             . '<borders count="' . count($borders) . '">' . implode('', $borders) . '</borders>'
             . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
             . '<cellXfs count="' . count($xfs) . '">' . implode('', $xfs) . '</cellXfs>'
             . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
             . '<dxfs count="2"><dxf><font><b/><color rgb="FF15803D"/></font></dxf><dxf><font><b/><color rgb="FFB91C1C"/></font></dxf></dxfs>'
             . '</styleSheet>';
    }
}