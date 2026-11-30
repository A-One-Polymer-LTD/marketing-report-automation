<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of DigitalTemplate.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Digital\DigitalTemplate.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetDigitalTemplate by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to DigitalTemplate, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The digital content plan workbook: one row per post, the columns of
 * the "Plan digital content" form in the same order, drop-downs for
 * every list, and a Content ID that fills itself in.
 *
 *   row 1-3   title, how to use it, the list code
 *   row 5     headings (* = required, as on the form)
 *   row 6+    one post per row
 *
 * Content ID: every download gets its own list code (DIG-2610K7QX),
 * and each row's ID is that code plus the row number -- a constant
 * inside the formula, so sorting or deleting rows never renumbers a
 * post, and two files never hand out the same ID. A post downloaded
 * from the plan carries its existing ID, so the file doubles as the
 * way to edit the plan: change a cell, upload again, that post is
 * updated rather than added twice.
 */
final class CementSheetDigitalTemplate
{
    public const HEAD_ROW = 5;
    public const FIRST_ROW = 6;

    /** [heading, field, required, width] in the plan form's order, then the extras. */
    public const COLUMNS = [
        ['Content ID', 'content_id', false, 22],
        ['Content title', 'title', true, 38],
        ['Content pillar', 'pillar', true, 20],
        ['Content description / creative brief', 'brief', true, 52],
        ['Format', 'format', true, 18],
        ['Primary channel', 'channel', true, 15],
        ['Planned publish date', 'date', true, 15],
        ['Owner', 'owner', true, 18],
        ['Objective', 'objective', true, 14],
        ['Planned boost budget (Tk)', 'boost', false, 15],
        ['Publish time (HH:MM)', 'time', false, 13],
        ['Also post on', 'channels', false, 20],
        ['Caption', 'caption', false, 44],
        ['Stage', 'stage', false, 14],
        ['Post link', 'link', false, 34],
    ];

    /** Other headings the reader accepts for each field (old tracker sheets, typing variations). */
    private const ALIASES = [
        'content_id' => ['content id', 'id', 'post id', 'dig id'],
        'title' => ['content title', 'title', 'topic / hook', 'topic', 'post title', 'content'],
        'pillar' => ['content pillar', 'pillar', 'content type'],
        'brief' => ['content description / creative brief', 'content description', 'creative brief', 'brief', 'description'],
        'format' => ['format', 'content format', 'post format'],
        'channel' => ['primary channel', 'channel', 'platform'],
        'date' => ['planned publish date', 'publish date', 'planned date', 'date'],
        'owner' => ['owner', 'responsible'],
        'objective' => ['objective', 'goal'],
        'boost' => ['planned boost budget (tk)', 'planned boost budget', 'boost budget', 'boost amount', 'boost'],
        'time' => ['publish time (hh:mm)', 'publish time', 'time'],
        'channels' => ['also post on', 'other channels', 'channels'],
        'caption' => ['caption', 'post text', 'copy'],
        'stage' => ['stage', 'status'],
        'link' => ['post link', 'link', 'content link', 'proof link', 'url'],
    ];

    private const S_TITLE = 1, S_SUB = 2, S_LABEL = 3, S_CODE = 4, S_HEAD = 5, S_HEAD_OPT = 6, S_ID = 7, S_IN = 8,
        S_DATE = 9, S_MONEY = 10, S_TEXT = 11, S_NOTE = 12, S_LEG_IN = 13, S_LEG_ID = 14, S_WRAP = 15, S_LIST_HEAD = 16;

    /** A new list code: DIG-<yymm><4 letters>. */
    public static function listCode(): string
    {
        $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $s = '';
        for ($i = 0; $i < 4; $i++) $s .= $abc[random_int(0, strlen($abc) - 1)];
        return 'DIG-' . date('ym') . $s;
    }

    /**
     * @param list<array> $rows posts to prefill (CementSheetDigitalService::rows shape)
     */
    public static function build(string $unit, string $monthLabel, string $code, array $rows): string
    {
        $cells = [];
        $put = static function (int $r, int $c, $v, int $s, string $t = 's') use (&$cells): void { $cells[$r][$c] = [$v, $s, $t]; };
        $last = count(self::COLUMNS) - 1;

        $put(1, 0, 'Digital content plan  ·  ' . $unit . ($monthLabel ? '  ·  ' . $monthLabel : ''), self::S_TITLE);
        for ($c = 1; $c <= $last; $c++) $put(1, $c, '', self::S_TITLE);
        $put(2, 0, 'One row per post. Fill the yellow cells; * columns are required, the same as the Plan content form. '
            . 'The Content ID fills itself in -- leave it alone, it is what lets you edit this file and upload it again as an update.', self::S_SUB);
        $put(3, 0, 'List code', self::S_LABEL);
        $put(3, 1, $code, self::S_CODE);
        $put(3, 3, 'Yellow = type here', self::S_LEG_IN);
        $put(3, 4, 'Grey = fills itself in', self::S_LEG_ID);

        foreach (self::COLUMNS as $i => [$h, , $req]) $put(self::HEAD_ROW, $i, $h . ($req ? ' *' : ''), $req ? self::S_HEAD : self::S_HEAD_OPT);

        $n = max(150, count($rows) + 60);
        for ($k = 0; $k < $n; $k++) {
            $r = self::FIRST_ROW + $k;
            $p = $rows[$k] ?? null;
            if ($p) {
                $put($r, 0, $p['content_id'], self::S_ID);
            } else {
                $id = $code . '-' . sprintf('%04d', $k + 1);
                $put($r, 0, 'IF(COUNTA(B' . $r . ':' . self::col($last) . $r . ')=0,"","' . $id . '")', self::S_ID, 'f');
            }
            $vals = $p ? [
                1 => $p['title'], 2 => $p['pillar'], 3 => $p['brief'], 4 => $p['format'], 5 => $p['channel'],
                6 => $p['date'], 7 => $p['owner'], 8 => $p['objective'], 9 => $p['boost'], 10 => $p['time'],
                11 => implode(', ', $p['channels'] ?? []), 12 => $p['caption'], 13 => $p['stage_label'], 14 => $p['link'],
            ] : [];
            for ($c = 1; $c <= $last; $c++) {
                $v = $vals[$c] ?? null;
                if ($c === 6) { $put($r, $c, $v ? self::serial((string)$v) : '', self::S_DATE, $v ? 'n' : 's'); continue; }
                if ($c === 9) { $put($r, $c, $v !== null && $v !== '' ? (float)$v : '', self::S_MONEY, $v !== null && $v !== '' ? 'n' : 's'); continue; }
                $put($r, $c, $v === null ? '' : (string)$v, in_array($c, [3, 12], true) ? self::S_WRAP : ($c === 10 ? self::S_TEXT : self::S_IN));
            }
        }
        $endRow = self::FIRST_ROW + $n - 1;

        $cols = '';
        foreach (self::COLUMNS as $i => $c) $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $c[3] . '" customWidth="1"/>';

        $rowsXml = '';
        ksort($cells);
        foreach ($cells as $r => $line) {
            ksort($line);
            $ht = $r === 1 ? ' ht="30" customHeight="1"' : ($r === 2 ? ' ht="32" customHeight="1"' : ($r === self::HEAD_ROW ? ' ht="34" customHeight="1"' : ''));
            $rowsXml .= '<row r="' . $r . '"' . $ht . '>';
            foreach ($line as $c => [$v, $s, $t]) $rowsXml .= self::cell(self::col($c) . $r, $v, $s, $t);
            $rowsXml .= '</row>';
        }

        $range = static fn(int $c) => self::col($c) . self::FIRST_ROW . ':' . self::col($c) . $endRow;
        $lists = [2 => ['A', count(CementSheetDigitalService::PILLARS)], 4 => ['B', count(CementSheetDigitalService::FORMATS)],
                  5 => ['C', count(CementSheetDigitalService::CHANNELS)], 8 => ['D', count(CementSheetDigitalService::OBJECTIVES)],
                  13 => ['E', count(CementSheetDigitalService::STAGES)]];
        $dv = '';
        foreach ($lists as $c => [$L, $cnt]) {
            $dv .= '<dataValidation type="list" allowBlank="1" showErrorMessage="1" errorStyle="warning" errorTitle="Not on the list" '
                 . 'error="Pick from the list. A new word is accepted, but check the spelling." sqref="' . $range($c) . '">'
                 . '<formula1>Lists!$' . $L . '$2:$' . $L . '$' . ($cnt + 1) . '</formula1></dataValidation>';
        }
        $dv .= '<dataValidation type="date" operator="greaterThan" allowBlank="1" showErrorMessage="1" errorTitle="A date" '
             . 'error="Type the planned publish date as a date, e.g. 27-Oct-2026." sqref="' . $range(6) . '"><formula1>43831</formula1></dataValidation>';
        $dv .= '<dataValidation type="decimal" operator="greaterThanOrEqual" allowBlank="1" showErrorMessage="1" errorTitle="A number" '
             . 'error="The boost budget in Taka, as a number." sqref="' . $range(9) . '"><formula1>0</formula1></dataValidation>';
        $dv = '<dataValidations count="' . (count($lists) + 2) . '">' . $dv . '</dataValidations>';

        $plan = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><tabColor rgb="FF2563EB"/></sheetPr>'
            . '<sheetViews><sheetView workbookViewId="0" showGridLines="0" tabSelected="1">'
            . '<pane xSplit="2" ySplit="' . self::HEAD_ROW . '" topLeftCell="C' . self::FIRST_ROW . '" activePane="bottomRight" state="frozen"/>'
            . '<selection pane="bottomRight" activeCell="B' . self::FIRST_ROW . '" sqref="B' . self::FIRST_ROW . '"/></sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="18"/><cols>' . $cols . '</cols><sheetData>' . $rowsXml . '</sheetData>'
            . '<autoFilter ref="A' . self::HEAD_ROW . ':' . self::col($last) . $endRow . '"/>'
            . '<mergeCells count="2"><mergeCell ref="A1:' . self::col($last) . '1"/><mergeCell ref="A2:' . self::col($last) . '2"/></mergeCells>'
            . $dv
            . '<pageMargins left="0.3" right="0.3" top="0.4" bottom="0.4" header="0.2" footer="0.2"/>'
            . '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>';

        return XlsxWriter::package(self::parts([
            ['Content plan', $plan],
            ['Lists', self::listsSheet()],
            ['How to fill in', self::guide($code)],
        ], $endRow));
    }

    private static function listsSheet(): string
    {
        $sets = [CementSheetDigitalService::PILLARS, CementSheetDigitalService::FORMATS, CementSheetDigitalService::CHANNELS, CementSheetDigitalService::OBJECTIVES,
                 array_map(static fn($s) => $s[0], array_values(CementSheetDigitalService::STAGES))];
        $heads = ['Content pillar', 'Format', 'Channel', 'Objective', 'Stage'];
        $max = max(array_map('count', $sets));
        $x = '';
        for ($r = 1; $r <= $max + 1; $r++) {
            $x .= '<row r="' . $r . '">';
            foreach ($sets as $c => $set) {
                $v = $r === 1 ? $heads[$c] : ($set[$r - 2] ?? null);
                if ($v !== null) $x .= self::cell(self::col($c) . $r, $v, $r === 1 ? self::S_LIST_HEAD : 0, 's');
            }
            $x .= '</row>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><tabColor rgb="FF94A3B8"/></sheetPr>'
            . '<cols><col min="1" max="5" width="22" customWidth="1"/></cols><sheetData>' . $x . '</sheetData></worksheet>';
    }

    private static function guide(string $code): string
    {
        $lines = [
            ['How to fill in the digital content plan', self::S_TITLE], ['', 0],
            ['1.  One row per post. Columns marked * are required -- the same fields as the Plan content form in the system.', self::S_NOTE],
            ['2.  Pick Content pillar, Format, Primary channel, Objective and Stage from the drop-downs.', self::S_NOTE],
            ['3.  Planned publish date as a date (27-Oct-2026). Publish time is optional, 24-hour HH:MM (18:30) -- needed for automatic posting later.', self::S_NOTE],
            ['4.  Also post on: other channels for the same post, separated by commas (Instagram, LinkedIn).', self::S_NOTE],
            ['5.  Stage: leave blank for Draft. Published needs the Post link once it is live.', self::S_NOTE],
            ['6.  Do not type in the Content ID column. It fills itself in when you type anything else on the row.', self::S_NOTE],
            ['7.  Upload: Digital Marketing -> Monthly plan -> Bulk upload. You see every row before it is saved: new, changed or the same.', self::S_NOTE],
            ['8.  To change the plan later, download it from the same page (Excel -> This month\'s plan), edit, and upload again. Only what changed is saved.', self::S_NOTE],
            ['', 0],
            ['This file\'s list code is ' . $code . '. Every row it creates is numbered ' . $code . '-0001, -0002 ...', self::S_SUB],
            ['Prepared ' . date('d M Y'), self::S_SUB],
        ];
        $x = '';
        foreach ($lines as $i => [$t, $s]) $x .= '<row r="' . ($i + 1) . '"' . ($i === 0 ? ' ht="28" customHeight="1"' : '') . '>'
            . ($t === '' ? '' : self::cell('A' . ($i + 1), $t, $s, 's')) . '</row>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><tabColor rgb="FF16A34A"/></sheetPr>'
            . '<sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews>'
            . '<cols><col min="1" max="1" width="150" customWidth="1"/></cols><sheetData>' . $x . '</sheetData></worksheet>';
    }

    /* ============================================================
       READING AN UPLOAD
    ============================================================ */

    /**
     * The rows of an uploaded plan, as typed.
     *
     * @return array{code:?string, sheet:string, fields:list<string>, rows:list<array{row:int, values:array<string,string>}>}
     */
    public static function read(string $binary, string $name): array
    {
        $book = str_ends_with(strtolower($name), '.csv') ? XlsxReader::readCsv($binary) : XlsxReader::read($binary);
        foreach ($book['sheets'] as $sheet) {
            $grid = $book['rows'][$sheet] ?? [];
            foreach (array_slice($grid, 0, 25, true) as $r => $cells) {
                $map = self::headings($cells);
                if (!isset($map['title']) || count($map) < 3) continue;
                $code = null;
                foreach ($grid as $rr => $cc) {
                    if ($rr >= $r) break;
                    foreach ($cc as $ci => $v) {
                        if (preg_match('/^list code$/i', trim($v)) && isset($cc[$ci + 1]) && preg_match('/^DIG-[A-Z0-9]{4,12}$/i', trim($cc[$ci + 1]))) {
                            $code = strtoupper(trim($cc[$ci + 1]));
                        }
                    }
                }
                $rows = [];
                $blank = 0;
                $maxRow = $grid ? max(array_keys($grid)) : 0;
                for ($rr = $r + 1; $rr <= $maxRow; $rr++) {
                    $cells2 = $grid[$rr] ?? [];
                    $vals = [];
                    foreach ($map as $field => $ci) {
                        $v = trim((string)($cells2[$ci] ?? ''));
                        if ($v !== '') $vals[$field] = $v;
                    }
                    $typed = array_diff_key($vals, ['content_id' => 1]);
                    if (!$typed) { if (++$blank > 60) break; continue; }
                    $blank = 0;
                    if (empty($vals['content_id']) && $code) $vals['content_id'] = $code . '-' . sprintf('%04d', $rr - $r);
                    $rows[] = ['row' => $rr, 'values' => $vals];
                }
                return ['code' => $code, 'sheet' => $sheet, 'fields' => array_keys($map), 'rows' => $rows];
            }
        }
        throw new InvalidArgumentException('No content plan found in this file. It needs a heading row with Content title, Planned publish date and the other plan columns -- download the template to see the layout.');
    }

    /** heading cell -> field, for one row. */
    private static function headings(array $cells): array
    {
        $map = [];
        foreach ($cells as $ci => $v) {
            $k = strtolower(trim(preg_replace('/\s+/', ' ', rtrim(trim((string)$v), '* ')) ?? ''));
            foreach (self::ALIASES as $field => $names) {
                if (!isset($map[$field]) && in_array($k, $names, true)) { $map[$field] = $ci; break; }
            }
        }
        return $map;
    }

    /** Whatever the date cell held -> Y-m-d, or the text back if it cannot be read. */
    public static function date(string $v): string
    {
        $v = trim($v);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return $v;
        if (is_numeric($v) && (float)$v > 30000 && (float)$v < 80000) return gmdate('Y-m-d', (int)round(((float)$v - 25569) * 86400));
        if (preg_match('~^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2,4})$~', $v, $x)) {
            [$a, $b, $y] = [(int)$x[1], (int)$x[2], (int)$x[3]];
            if ($y < 100) $y += 2000;
            [$d, $m] = $a > 12 ? [$a, $b] : ($b > 12 ? [$b, $a] : [$a, $b]);   /* day first, as written in Bangladesh */
            if (checkdate($m, $d, $y)) return sprintf('%04d-%02d-%02d', $y, $m, $d);
        }
        $t = strtotime($v);
        return $t ? date('Y-m-d', $t) : $v;
    }

    /* ============================================================
       XLSX PIECES
    ============================================================ */

    private static function serial(string $ymd): float
    {
        return (float)(floor(strtotime($ymd . ' 00:00:00 UTC') / 86400) + 25569);
    }

    private static function cell(string $ref, $v, int $s, string $t): string
    {
        if ($t === 'f') return '<c r="' . $ref . '" s="' . $s . '"><f>' . self::esc((string)$v) . '</f></c>';
        if ($v === '' || $v === null) return '<c r="' . $ref . '" s="' . $s . '"/>';
        if ($t === 'n') return '<c r="' . $ref . '" s="' . $s . '"><v>' . rtrim(rtrim(sprintf('%.4F', (float)$v), '0'), '.') . '</v></c>';
        return '<c r="' . $ref . '" s="' . $s . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc((string)$v) . '</t></is></c>';
    }

    private static function esc(string $v): string
    {
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v) ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function col(int $i): string
    {
        $out = '';
        for ($n = $i; $n >= 0; $n = intdiv($n, 26) - 1) $out = chr(65 + $n % 26) . $out;
        return $out;
    }

    private static function parts(array $sheets, int $endRow): array
    {
        $n = count($sheets);
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $parts = [];
        foreach ($sheets as $i => [$name, $xml]) {
            $k = $i + 1;
            $ct .= '<Override PartName="/xl/worksheets/sheet' . $k . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wb .= '<sheet name="' . self::esc($name) . '" sheetId="' . $k . '" r:id="rId' . $k . '"/>';
            $rels .= '<Relationship Id="rId' . $k . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $k . '.xml"/>';
            $parts[] = ['name' => 'xl/worksheets/sheet' . $k . '.xml', 'data' => $xml];
        }
        $wb .= '</sheets><definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\'Content plan\'!$A$' . self::HEAD_ROW . ':$O$' . $endRow
             . '</definedName></definedNames><calcPr calcId="0" fullCalcOnLoad="1"/></workbook>';
        $rels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
        return array_merge([
            ['name' => '[Content_Types].xml', 'data' => $ct . '</Types>'],
            ['name' => '_rels/.rels', 'data' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>'],
            ['name' => 'xl/workbook.xml', 'data' => $wb],
            ['name' => 'xl/_rels/workbook.xml.rels', 'data' => $rels],
            ['name' => 'xl/styles.xml', 'data' => self::styles()],
        ], $parts);
    }

    private static function styles(): string
    {
        $fonts = [
            '<font><sz val="11"/><name val="Calibri"/></font>',
            '<font><b/><sz val="15"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>',
            '<font><i/><sz val="10"/><color rgb="FF64748B"/><name val="Calibri"/></font>',
            '<font><b/><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/></font>',
            '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>',
            '<font><b/><sz val="11"/><color rgb="FF1D4ED8"/><name val="Consolas"/></font>',
            '<font><sz val="10"/><color rgb="FF334155"/><name val="Calibri"/></font>',
            '<font><sz val="10"/><color rgb="FF475569"/><name val="Consolas"/></font>',
        ];
        $fill = static fn(string $rgb): string => '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $rgb . '"/><bgColor indexed="64"/></patternFill></fill>';
        $fills = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>',
                  $fill('0F1B3D'), $fill('2563EB'), $fill('475569'), $fill('F1F5F9'), $fill('FFFBEB'), $fill('EFF6FF'), $fill('E2E8F0')];
        $b = '<border><left style="thin"><color rgb="FFD9DEE5"/></left><right style="thin"><color rgb="FFD9DEE5"/></right>'
           . '<top style="thin"><color rgb="FFD9DEE5"/></top><bottom style="thin"><color rgb="FFD9DEE5"/></bottom><diagonal/></border>';
        $al = static fn(string $h, bool $wrap = false, string $v = 'center'): string => '<alignment horizontal="' . $h . '" vertical="' . $v . '"' . ($wrap ? ' wrapText="1"' : '') . '/>';
        $xf = static fn(int $num, int $font, int $fillId, int $border, string $align): string =>
            '<xf numFmtId="' . $num . '" fontId="' . $font . '" fillId="' . $fillId . '" borderId="' . $border . '" xfId="0"'
            . ($num ? ' applyNumberFormat="1"' : '') . ' applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">' . $align . '</xf>';
        $xfs = [
            $xf(0, 0, 0, 0, $al('general')),
            $xf(0, 1, 2, 0, $al('left')),              // 1 title
            $xf(0, 2, 0, 0, $al('left', true)),        // 2 sub
            $xf(0, 3, 0, 0, $al('left')),              // 3 label
            $xf(0, 5, 7, 1, $al('left')),              // 4 code
            $xf(0, 4, 3, 1, $al('center', true)),      // 5 head (required)
            $xf(0, 4, 4, 1, $al('center', true)),      // 6 head (optional)
            $xf(0, 7, 5, 1, $al('left')),              // 7 id
            $xf(0, 0, 6, 1, $al('left')),              // 8 input
            $xf(164, 0, 6, 1, $al('center')),          // 9 date
            $xf(165, 0, 6, 1, $al('right')),           // 10 money
            $xf(49, 0, 6, 1, $al('center')),           // 11 text (time)
            $xf(0, 6, 0, 0, $al('left', true)),        // 12 note
            $xf(0, 6, 6, 1, $al('center')),            // 13 legend input
            $xf(0, 6, 5, 1, $al('center')),            // 14 legend id
            $xf(0, 0, 6, 1, $al('left', true, 'top')), // 15 input, wrapped
            $xf(0, 3, 8, 1, $al('left')),              // 16 list head
        ];
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2"><numFmt numFmtId="164" formatCode="dd\-mmm\-yyyy"/><numFmt numFmtId="165" formatCode="#,##0"/></numFmts>'
            . '<fonts count="' . count($fonts) . '">' . implode('', $fonts) . '</fonts>'
            . '<fills count="' . count($fills) . '">' . implode('', $fills) . '</fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>' . $b . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($xfs) . '">' . implode('', $xfs) . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }
}
