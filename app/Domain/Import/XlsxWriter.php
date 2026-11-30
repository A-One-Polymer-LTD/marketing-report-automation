<?php
declare(strict_types=1);

/**
 * A small .xlsx writer.
 *
 * An xlsx file is a zip archive of XML parts. PHP's ZipArchive would do
 * the packing, but it is a compiled extension and shared hosts do not
 * always have it — it is missing on the machine this was built on. So
 * the archive is written by hand. It deflates each part when zlib is
 * there and stores it plainly when it is not, so the one hard
 * dependency is still only crc32().
 *
 * Deliberately narrow: the upload templates, laid out like the
 * tracker's own tabs, and the plain report exports. Everything those
 * two need and nothing else. If this ever needs charts or pivot
 * tables, reach for a real library rather than growing this one.
 */
final class XlsxWriter
{
    /** @var array<int,array{name:string,data:string}> */
    private array $parts = [];

    /* Style indices, in the order they are written into styles.xml. */
    private const S_DEFAULT  = 0;
    private const S_HEADER   = 1;
    private const S_TITLE    = 2;
    private const S_SUBTITLE = 3;
    private const S_SECTION  = 4;
    private const S_EXAMPLE  = 5;
    private const S_NOTE     = 6;
    private const S_SUBHEAD  = 7;
    private const S_TOTAL    = 8;   /* the tracker's green TOTAL row */
    private const S_EX_DATE  = 9;   /* the example row, where it holds a date */
    private const S_DATE     = 10;  /* a date column waiting to be typed into */

    /**
     * @param array{title:string,upload:string,upload_line:string,section:string,
     *              note:string,
     *              columns:array<int,array{0:string,1:string,2:bool,3:?string}>,
     *              example:array<int,string>} $spec
     */
    public static function template(array $spec): string
    {
        $w = new self();

        $sheetName = self::tabName((string)($spec['sheet'] ?? $spec['title'] ?? 'Template'));

        $w->parts[] = ['name' => '[Content_Types].xml', 'data' => self::contentTypes(2)];
        $w->parts[] = ['name' => '_rels/.rels',         'data' => self::rootRels()];
        $w->parts[] = ['name' => 'xl/workbook.xml',
                       'data' => self::workbook([$sheetName, 'How to fill this in'])];
        $w->parts[] = ['name' => 'xl/_rels/workbook.xml.rels', 'data' => self::workbookRels(2)];
        $w->parts[] = ['name' => 'xl/styles.xml',       'data' => self::styles()];
        $w->parts[] = ['name' => 'xl/worksheets/sheet1.xml', 'data' => self::dataSheet($spec)];
        $w->parts[] = ['name' => 'xl/worksheets/sheet2.xml', 'data' => self::notesSheet($spec)];

        return $w->zip();
    }

    /**
     * A plain export: one sheet of rows, one sheet saying what was asked
     * for.
     *
     * The second sheet is the point. A table that has been emailed on
     * twice cannot say which filters produced it, and the answer to
     * "these numbers look wrong" is almost always that they were taken
     * under a different filter than the one being argued about.
     *
     * Returned rather than sent, because the caller has already written
     * its own Content-Disposition by the time it gets here.
     */
    public static function report(
        array $headers,
        array $rows,
        string $meta = '',
        string $sheetName = 'Report'
    ): string {
        $w = new self();

        $w->parts[] = ['name' => '[Content_Types].xml', 'data' => self::contentTypes(2)];
        $w->parts[] = ['name' => '_rels/.rels',         'data' => self::rootRels()];
        $w->parts[] = ['name' => 'xl/workbook.xml',
                       'data' => self::workbook([self::tabName($sheetName), 'Filters'])];
        $w->parts[] = ['name' => 'xl/_rels/workbook.xml.rels', 'data' => self::workbookRels(2)];
        $w->parts[] = ['name' => 'xl/styles.xml',       'data' => self::styles()];
        $w->parts[] = ['name' => 'xl/worksheets/sheet1.xml',
                       'data' => self::reportSheet($headers, $rows)];
        $w->parts[] = ['name' => 'xl/worksheets/sheet2.xml',
                       'data' => self::metaSheet($meta)];

        return $w->zip();
    }

    /**
     * A workbook of several tables, then the sheet saying what was asked for.
     *
     * Each sheet is ['name' => ..., 'headers' => [...], 'rows' => [[...]]].
     * Used where one export is more than one table: the rows themselves,
     * and the totals worked out over them.
     */
    public static function book(array $sheets, string $meta = ''): string
    {
        $sheets = array_values(array_filter($sheets, static fn($s): bool => !empty($s['headers'])));

        if (!$sheets) {
            $sheets = [['name' => 'Report', 'headers' => ['Nothing to export'], 'rows' => []]];
        }

        $w = new self();
        $n = count($sheets) + 1;

        $names = [];
        foreach ($sheets as $i => $sheet) {
            $base = self::tabName((string)($sheet['name'] ?? 'Sheet' . ($i + 1)));
            $name = $base;
            $k = 2;

            /* Excel refuses two tabs with the same name, whatever the case. */
            while (in_array(strtolower($name), array_map('strtolower', $names), true)) {
                $suffix = ' ' . $k++;
                $name = (function_exists('mb_substr') ? mb_substr($base, 0, 31 - strlen($suffix)) : substr($base, 0, 31 - strlen($suffix))) . $suffix;
            }

            $names[] = $name;
        }
        $names[] = 'Filters';

        $w->parts[] = ['name' => '[Content_Types].xml', 'data' => self::contentTypes($n)];
        $w->parts[] = ['name' => '_rels/.rels',         'data' => self::rootRels()];
        $w->parts[] = ['name' => 'xl/workbook.xml',     'data' => self::workbook($names)];
        $w->parts[] = ['name' => 'xl/_rels/workbook.xml.rels', 'data' => self::workbookRels($n)];
        $w->parts[] = ['name' => 'xl/styles.xml',       'data' => self::styles()];

        foreach ($sheets as $i => $sheet) {
            $w->parts[] = ['name' => 'xl/worksheets/sheet' . ($i + 1) . '.xml',
                           'data' => self::reportSheet((array)$sheet['headers'], (array)($sheet['rows'] ?? []))];
        }

        $w->parts[] = ['name' => 'xl/worksheets/sheet' . $n . '.xml', 'data' => self::metaSheet($meta)];

        return $w->zip();
    }

    /* ============================================================
       THE SHEETS
    ============================================================ */

    /* The rows the tracker uses, and this copies exactly. */
    private const ROW_TITLE    = 1;
    private const ROW_SUBTITLE = 2;
    private const ROW_SUMMARY  = 4;    /* headings of the monthly block */
    private const ROW_MONTHS   = 5;    /* Jan .. Dec run 5 to 16        */
    private const ROW_TOTAL    = 17;
    private const ROW_SECTION  = 19;

    /**
     * The heading row.
     *
     * Public because TemplateService writes it into its formulas as
     * {hrow} — ROW()-20 on the first data row is 1 — and a number that
     * has to agree in two files is a number that will eventually
     * disagree. Everything else here stays private.
     */
    public const ROW_HEADER = 20;

    private const ROW_FIRST = 21;

    /*
     * Formulas are pre-filled this far: 5,000 data rows.
     *
     * It was 220 -- 200 rows -- and row 201 of a real file had no ID,
     * no month and no timeliness, because the formulas simply stopped.
     * The person saw the sheet "not taking" their rows. Excel handles
     * 5,000 rows of light formulas without noticing; the download grows
     * from about 15 KB to about 250 KB.
     */
    private const ROW_LAST  = 5020;

    private const MONTHS = ['Jan','Feb','Mar','Apr','May','Jun',
                            'Jul','Aug','Sep','Oct','Nov','Dec'];

    /**
     * A sheet laid out exactly like the tracker's own tabs.
     *
     *   1      title banner
     *   2      what the sheet is for
     *   4-17   the monthly roll-up, ending in TOTAL
     *   19     section strip
     *   20     the column headings
     *   21+    the rows, with the derived columns already carrying
     *          their formulas so an ID, a month and a timeliness
     *          verdict appear as soon as a date is typed
     *
     * The importer looks for the heading row rather than assuming a
     * position, so everything above row 20 is for the people filling it
     * in and costs the upload nothing.
     */
    private static function dataSheet(array $spec): string
    {
        $columns = $spec['columns'];
        $count   = count($columns);
        $lastCol = self::colName($count - 1);

        /* Where the roll-up has to point. Found by heading rather than
           hard-coded, so a column added or moved cannot silently break
           the formulas underneath. */
        $find = function (array $names) use ($columns): ?string {
            foreach ($columns as $i => $c) {
                foreach ($names as $n) {
                    if (strcasecmp(trim($c[0]), $n) === 0) {
                        return self::colName($i);
                    }
                }
            }
            return null;
        };

        $monthCol  = $find(['Month #', 'Due Month #']);
        $statusCol = $find(['Status']);
        $timeCol   = $find(['Timeliness', 'Action Timeliness']);

        $cols = '';

        foreach ($columns as $i => $c) {
            $sample = (string)($spec['example'][$i] ?? '');
            $width  = max(strlen($c[0]) + 3, min(30, strlen($sample) + 3), 12);
            $cols  .= '<col min="' . ($i + 1) . '" max="' . ($i + 1)
                    . '" width="' . $width . '" customWidth="1"/>';
        }

        $rows = '';

        /* --- banner --- */
        $rows .= '<row r="1" ht="36.75" customHeight="1">'
               . self::cell('A1', $spec['title'], self::S_TITLE)
               . self::blanks(1, $count, self::S_TITLE) . '</row>';

        $rows .= '<row r="2" ht="29.25" customHeight="1">'
               . self::cell('A2', $spec['upload_line'], self::S_SUBTITLE)
               . self::blanks(2, $count, self::S_SUBTITLE) . '</row>';

        /*
         * The monthly roll-up, but only where it can count something.
         *
         * A budget sheet has no Month # or Status column — its months
         * are the columns themselves — so the block would sit there
         * with six empty headings counting nothing. Left out, and the
         * headings still land on row 20 so every template opens the
         * same way.
         */
        if ($monthCol && $statusCol) {
            $rows .= self::summaryBlock($monthCol, $statusCol, $timeCol);
        }

        /* --- section strip --- */
        $rows .= '<row r="' . self::ROW_SECTION . '" ht="18" customHeight="1">'
               . self::cell('A' . self::ROW_SECTION, $spec['section'], self::S_SECTION)
               . self::blanks(self::ROW_SECTION, $count, self::S_SECTION) . '</row>';

        /* --- headings --- */
        $cells = '';

        foreach ($columns as $i => $c) {
            $cells .= self::cell(
                self::ref($i, self::ROW_HEADER),
                $c[0] . (($c[2] ?? false) ? ' *' : ''),
                self::S_HEADER
            );
        }

        $rows .= '<row r="' . self::ROW_HEADER . '" ht="32" customHeight="1">'
               . $cells . '</row>';

        /*
         * No example row on the data sheet any more. It sat on row 21 and
         * had to be deleted by hand; when it was typed over instead, its
         * leftover cells (an execution date, an actual spend) were loaded
         * as if they were real. The example now lives on the "How to fill
         * this in" sheet, beside each column's explanation, and row 21 is
         * the first empty row like every row after it.
         *
         * Blank rows carrying only the derived formulas.
         *
         * Type a planned date on row 60 and the ID, the month and the
         * timeliness verdict fill themselves in, exactly as they do in
         * the tracker. The columns a person types into stay empty —
         * except for the date ones, which are given the date format so
         * that what is typed into them is stored as a date rather than
         * as text that merely looks like one. Everything downstream
         * depends on that: MONTH() reads it, the comparison against
         * TODAY() means something, and the importer gets a date back.
         */
        for ($r = self::ROW_FIRST; $r <= self::ROW_LAST; $r++) {
            $cells = '';

            foreach ($columns as $i => $c) {
                if (($c[3] ?? null) !== null) {
                    /* {seq} is this row's own number, written into its formula as
                       a constant: sorting moves it with the row, so an ID never
                       jumps to another row's data the way ROW() made it. */
                    $cells .= self::cell(
                        self::ref($i, $r),
                        str_replace(['{row}', '{seq}'],
                                    [(string)$r, sprintf('%04d', $r - self::ROW_HEADER)], $c[3]),
                        self::S_DEFAULT
                    );
                    continue;
                }

                if (self::isDateColumn((string)$c[0])) {
                    $cells .= '<c r="' . self::ref($i, $r) . '" s="' . self::S_DATE . '"/>';
                }
            }

            if ($cells !== '') {
                $rows .= '<row r="' . $r . '">' . $cells . '</row>';
            }
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
             . '<sheetViews><sheetView workbookViewId="0" showGridLines="0">'
             . '<pane ySplit="' . self::ROW_HEADER . '" topLeftCell="A' . self::ROW_FIRST
             . '" activePane="bottomLeft" state="frozen"/>'
             . '<selection pane="bottomLeft" activeCell="A' . self::ROW_FIRST
             . '" sqref="A' . self::ROW_FIRST . '"/>'
             . '</sheetView></sheetViews>'
             . '<sheetFormatPr defaultRowHeight="15"/>'
             . '<cols>' . $cols . '</cols>'
             . '<sheetData>' . $rows . '</sheetData>'
             . '<autoFilter ref="A' . self::ROW_HEADER . ':' . $lastCol . self::ROW_HEADER . '"/>'
             . '<mergeCells count="3">'
             . '<mergeCell ref="A1:' . $lastCol . '1"/>'
             . '<mergeCell ref="A2:' . $lastCol . '2"/>'
             . '<mergeCell ref="A' . self::ROW_SECTION . ':' . $lastCol . self::ROW_SECTION . '"/>'
             . '</mergeCells>'
             . '</worksheet>';
    }

    /**
     * Month # / Month / Target / Planned Records / Completed / On Time,
     * twelve rows and a total — the same block the tracker opens every
     * tab with.
     *
     * When a sheet has no month or status column the block is left out
     * rather than filled with formulas that would count nothing.
     */
    private static function summaryBlock(?string $monthCol, ?string $statusCol, ?string $timeCol): string
    {
        $first = self::ROW_FIRST;
        $last  = self::ROW_LAST;

        $heads = ['Month #', 'Month', 'Target', 'Planned Records', 'Completed', 'On Time'];

        $rows = '<row r="' . self::ROW_SUMMARY . '" ht="18" customHeight="1">';

        foreach ($heads as $i => $h) {
            $rows .= self::cell(self::ref($i, self::ROW_SUMMARY), $h, self::S_HEADER);
        }

        $rows .= '</row>';

        for ($m = 1; $m <= 12; $m++) {
            $r = self::ROW_MONTHS + $m - 1;

            $planned = $monthCol
                ? '=COUNTIF($' . $monthCol . '$' . $first . ':$' . $monthCol . '$' . $last . ',A' . $r . ')'
                : '';

            $done = ($monthCol && $statusCol)
                ? '=COUNTIFS($' . $monthCol . '$' . $first . ':$' . $monthCol . '$' . $last . ',A' . $r
                  . ',$' . $statusCol . '$' . $first . ':$' . $statusCol . '$' . $last . ',"Completed")'
                : '';

            $onTime = ($monthCol && $statusCol && $timeCol)
                ? '=COUNTIFS($' . $monthCol . '$' . $first . ':$' . $monthCol . '$' . $last . ',A' . $r
                  . ',$' . $statusCol . '$' . $first . ':$' . $statusCol . '$' . $last . ',"Completed"'
                  . ',$' . $timeCol . '$' . $first . ':$' . $timeCol . '$' . $last . ',"On Time")'
                : '';

            $rows .= '<row r="' . $r . '">'
                   . self::cell('A' . $r, (string)$m, self::S_DEFAULT)
                   . self::cell('B' . $r, self::MONTHS[$m - 1], self::S_DEFAULT)
                   /* Target is left for a person to type — it is a
                      decision, not something that can be derived. */
                   . self::cell('C' . $r, '', self::S_DEFAULT)
                   . self::cell('D' . $r, $planned, self::S_DEFAULT)
                   . self::cell('E' . $r, $done,    self::S_DEFAULT)
                   . self::cell('F' . $r, $onTime,  self::S_DEFAULT)
                   . '</row>';
        }

        $t = self::ROW_TOTAL;

        $rows .= '<row r="' . $t . '">'
               . self::cell('A' . $t, '', self::S_TOTAL)
               . self::cell('B' . $t, 'TOTAL', self::S_TOTAL);

        foreach (['C', 'D', 'E', 'F'] as $col) {
            $rows .= self::cell($col . $t,
                '=SUM(' . $col . self::ROW_MONTHS . ':' . $col . ($t - 1) . ')', self::S_TOTAL);
        }

        return $rows . '</row>';
    }

    /**
     * Empty cells carrying a fill.
     *
     * A merged range only paints the colour of its first cell, so the
     * rest of the row has to exist and carry the style or the banner
     * stops halfway across.
     */
    private static function blanks(int $row, int $count, int $style): string
    {
        $out = '';

        for ($i = 1; $i < $count; $i++) {
            $out .= '<c r="' . self::ref($i, $row) . '" s="' . $style . '"/>';
        }

        return $out;
    }

    private static function notesSheet(array $spec): string
    {
        $rows = '';
        $r = 1;

        $line = function (string $text, int $style) use (&$rows, &$r): void {
            $rows .= '<row r="' . $r . '">' . self::cell('A' . $r, $text, $style) . '</row>';
            $r++;
        };

        $rows .= '<row r="1" ht="36.75" customHeight="1">'
               . self::cell('A1', 'How to fill this in', self::S_TITLE) . '</row>';
        $r = 2;
        $line('', self::S_DEFAULT);
        $line('1.  Type or paste your rows from row ' . self::ROW_FIRST . ' downward, as many as you have. '
            . 'The headings are on row ' . self::ROW_HEADER . '. There is nothing to delete first.',
              self::S_DEFAULT);
        $line('2.  Leave a column blank rather than guessing — blank means unknown, '
            . 'and a wrong value looks like a fact.', self::S_DEFAULT);
        $line('3.  Save, then upload on: ' . $spec['upload'] . '. Every row is listed on screen before '
            . 'anything is saved; a row with a problem can be corrected there.', self::S_DEFAULT);
        $line('', self::S_DEFAULT);
        $line('A heading marked * is required. A row missing one is held back for a person '
            . 'to fix rather than guessed at.', self::S_DEFAULT);
        $line('A shaded column fills itself in from the dates beside it. Leave those alone — '
            . 'the system works them out again on upload.', self::S_DEFAULT);
        if (!empty($spec['list_code'])) {
            $line('IDs: this file\'s list code is ' . $spec['list_code'] . '. Every ID it makes carries it ('
                . $spec['list_example'] . ', then -0002 and so on), so no other file can have the same ID -- '
                . 'a second calendar or plan made from this template gets a code of its own.', self::S_DEFAULT);
            $line('An ID belongs to its row: sort, filter or move rows freely and each keeps its ID. '
                . 'Upload the file again to update what it loaded -- changed dates included. Add new rows '
                . 'at the bottom, where the IDs are already waiting; do not type or copy IDs by hand.',
                  self::S_DEFAULT);
            $line('Starting a new plan or calendar? Download a fresh template rather than copying this '
                . 'file, so the new one gets its own list code.', self::S_DEFAULT);
        }
        $line('One file per brand: if this sheet is for one brand (Dura Roof, say), put the brand '
            . 'name in place of the company name in cell A1 of the first sheet — "Anwar Dura Roof  ·  '
            . $spec['sheet'] . '". The brand is then shown on every record the file loads.', self::S_DEFAULT);
        $line('', self::S_DEFAULT);
        $line($spec['note'], self::S_DEFAULT);
        $line('', self::S_DEFAULT);
        $line('What each column means', self::S_SUBHEAD);
        $line('', self::S_DEFAULT);

        foreach ($spec['columns'] as $i => $c) {
            [$name, $help, $required] = [$c[0], $c[1] ?? '', $c[2] ?? false];
            $example = ($c[3] ?? null) === null ? trim((string)($spec['example'][$i] ?? '')) : '';

            $text = $name . ($required ? '  (required)' : '')
                  . (($c[3] ?? null) !== null ? '  (fills itself in)' : '')
                  . ($help !== '' ? '  —  ' . $help : '')
                  . ($example !== '' ? '   Example: ' . $example : '');

            $line($text, self::S_DEFAULT);
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
             . '<sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews>'
             . '<cols><col min="1" max="1" width="118" customWidth="1"/></cols>'
             . '<sheetData>' . $rows . '</sheetData></worksheet>';
    }

    /* ============================================================
       THE REPORT SHEETS
    ============================================================ */

    private static function reportSheet(array $headers, array $rows): string
    {
        $headers = array_values($headers);
        $count   = max(1, count($headers));
        $lastCol = self::colName($count - 1);

        $cols = '';

        foreach ($headers as $i => $h) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1)
                   . '" width="' . max(12, min(38, strlen((string)$h) + 4)) . '" customWidth="1"/>';
        }

        $body = '<row r="1" ht="28" customHeight="1">';

        foreach ($headers as $i => $h) {
            $body .= self::cell(self::ref($i, 1), (string)$h, self::S_HEADER);
        }

        $body .= '</row>';

        $r = 2;

        foreach ($rows as $row) {
            $cells = '';

            foreach (array_values((array)$row) as $i => $v) {
                if ($v === null || $v === '') {
                    continue;
                }

                /* A value out of the database is already typed; only a
                   string has to be sniffed. An export is never a
                   formula, so a leading = is left as text rather than
                   becoming one — a cell reading "=2+2" in a report is
                   data somebody typed, not a calculation. */
                $cells .= is_int($v) || is_float($v)
                    ? '<c r="' . self::ref($i, $r) . '"><v>' . self::number((float)$v) . '</v></c>'
                    : self::cell(self::ref($i, $r), (string)$v, self::S_DEFAULT, self::S_DATE, false);
            }

            if ($cells !== '') {
                $body .= '<row r="' . $r . '">' . $cells . '</row>';
            }

            $r++;
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
             . '<sheetViews><sheetView workbookViewId="0">'
             . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
             . '</sheetView></sheetViews>'
             . '<sheetFormatPr defaultRowHeight="15"/>'
             . '<cols>' . $cols . '</cols>'
             . '<sheetData>' . $body . '</sheetData>'
             . '<autoFilter ref="A1:' . $lastCol . '1"/>'
             . '</worksheet>';
    }

    private static function metaSheet(string $meta): string
    {
        $rows = '<row r="1">'
              . self::cell('A1', 'Generated', self::S_SUBHEAD)
              . self::cell('B1', date('Y-m-d H:i:s'), self::S_DEFAULT, null, false)
              . '</row>'
              . '<row r="2">'
              . self::cell('A2', 'Filters and totals', self::S_SUBHEAD)
              . self::cell('B2', $meta, self::S_DEFAULT, null, false)
              . '</row>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
             . '<sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews>'
             . '<cols><col min="1" max="1" width="24" customWidth="1"/>'
             . '<col min="2" max="2" width="118" customWidth="1"/></cols>'
             . '<sheetData>' . $rows . '</sheetData></worksheet>';
    }

    /* ============================================================
       CELLS
    ============================================================ */

    /**
     * Inline strings rather than a shared-strings table: one fewer part
     * to keep consistent, and a template is far too small for the
     * de-duplication to be worth anything.
     *
     * $dateStyle, when given, is the style a plain YYYY-MM-DD value is
     * written with — as a real date rather than as text. $formulas is
     * turned off by the report, where a leading = is somebody's data.
     */
    private static function cell(
        string $ref,
        string $value,
        int $style,
        ?int $dateStyle = null,
        bool $formulas = true
    ): string {
        if ($value === '') {
            return '<c r="' . $ref . '" s="' . $style . '"/>';
        }

        /* A leading = makes it a formula, the same as typing it in.
           No cached value is written; Excel computes it on open. */
        if ($formulas && $value[0] === '=') {
            return '<c r="' . $ref . '" s="' . $style . '">'
                 . '<f>' . self::esc(substr($value, 1)) . '</f></c>';
        }

        /*
         * A date is stored as a date.
         *
         * Written as text it looks right and behaves wrongly: MONTH()
         * has to guess at it, and a comparison against TODAY() is a
         * text-to-number comparison, which in Excel makes every text
         * date larger than every real one. The Timeliness column would
         * read "Pending" forever and nobody would see why.
         */
        if ($dateStyle !== null) {
            $serial = self::dateSerial($value);

            if ($serial !== null) {
                return '<c r="' . $ref . '" s="' . $dateStyle . '"><v>' . $serial . '</v></c>';
            }
        }

        /* A number stays a number so Excel can sum it; everything else
           is written as text, which keeps codes like 001 intact. */
        if (is_numeric($value) && !preg_match('/^-?0\d/', $value) && strlen($value) <= 15) {
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
        }

        return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr">'
             . '<is><t xml:space="preserve">' . self::esc($value) . '</t></is></c>';
    }

    /**
     * Excel's serial for a plain ISO date, or null.
     *
     * Deliberately narrow: only YYYY-MM-DD, which is what the templates
     * carry. Anything looser starts turning order numbers and sizes
     * into dates, which is the exact failure XlsxReader's dateStyles()
     * exists to undo at the other end.
     *
     * The epoch is 1899-12-30 rather than the 31st, because Excel
     * believes 1900 was a leap year and the offset absorbs it.
     */
    private static function dateSerial(string $value): ?int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($value), $m)) {
            return null;
        }

        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return null;
        }

        $days = (int)floor(
            (gmmktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]) + 2209161600) / 86400
        );

        return $days > 0 ? $days : null;
    }

    /** Is this a column somebody types a date into? */
    private static function isDateColumn(string $heading): bool
    {
        return (bool)preg_match('/\bdate\b/i', $heading);
    }

    /** A float Excel will read back as the same number. */
    private static function number(float $v): string
    {
        if (!is_finite($v)) {
            return '0';
        }

        return rtrim(rtrim(sprintf('%.10F', $v), '0'), '.') ?: '0';
    }

    /**
     * XML text.
     *
     * The control characters go first: XML 1.0 cannot carry them at
     * all, and one stray 0x0B pasted in from a PDF makes the whole
     * workbook unopenable rather than one cell wrong.
     */
    private static function esc(string $v): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v)
              ?? preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v)
              ?? $v;

        return htmlspecialchars($clean, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function ref(int $columnIndex, int $row): string
    {
        return self::colName($columnIndex) . $row;
    }

    private static function colName(int $i): string
    {
        $name = '';

        for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $name = chr(65 + (($n - 1) % 26)) . $name;
        }

        return $name;
    }

    /**
     * A tab name Excel will accept: 31 characters, and none of
     * : \ / ? * [ ]. A workbook that breaks either rule is refused on
     * open with no useful reason given.
     */
    private static function tabName(string $name): string
    {
        $clean = trim(str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $name));
        $clean = trim((string)preg_replace('/\s+/u', ' ', $clean));

        if ($clean === '') {
            $clean = 'Sheet1';
        }

        return function_exists('mb_substr') ? mb_substr($clean, 0, 31) : substr($clean, 0, 31);
    }

    /* ============================================================
       THE FIXED PARTS
    ============================================================ */

    private static function contentTypes(int $sheets): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
             . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
             . '<Default Extension="xml" ContentType="application/xml"/>'
             . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';

        for ($i = 1; $i <= $sheets; $i++) {
            $xml .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml"'
                  . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return $xml
             . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
             . '</Types>';
    }

    private static function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
             . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
             . '</Relationships>';
    }

    /**
     * The first tab is named after the tracker's own, because the
     * importer reads the workstream from it.
     *
     * The seminar sheets carry no "Activity Head" column — which kind of
     * seminar a row is was always implied by which tab you were on. Name
     * the tab "Retail Seminars" and that stays true; name it "Template"
     * and every row is held for a person to say what it is.
     *
     * fullCalcOnLoad, because the formula cells are written without a
     * cached answer: Excel fills them in the moment it opens the file.
     *
     * @param array<int,string> $sheetNames
     */
    private static function workbook(array $sheetNames): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
             . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
             . '<sheets>';

        foreach (array_values($sheetNames) as $i => $name) {
            $xml .= '<sheet name="' . self::esc(self::tabName($name)) . '" sheetId="' . ($i + 1)
                  . '" r:id="rId' . ($i + 1) . '"/>';
        }

        return $xml . '</sheets><calcPr calcId="0" fullCalcOnLoad="1"/></workbook>';
    }

    private static function workbookRels(int $sheets): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';

        for ($i = 1; $i <= $sheets; $i++) {
            $xml .= '<Relationship Id="rId' . $i . '"'
                  . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
                  . ' Target="worksheets/sheet' . $i . '.xml"/>';
        }

        return $xml . '<Relationship Id="rId' . ($sheets + 1) . '"'
             . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"'
             . ' Target="styles.xml"/></Relationships>';
    }

    /**
     * The tracker's own palette, so a template looks like the workbook
     * the team already uses rather than something from another system.
     *
     *   #1F4E78  banner and column headings, white bold on top
     *   #D9EAF7  the subtitle and section strips
     *   #C1E4F5  the example row, the same blue the tracker bands with
     *   #E2F0D9  totals
     */
    private static function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'

             /* 164 is the first id available to a document; 14 and its
                neighbours are Excel's own and are locale-dependent, so
                the format is spelled out rather than borrowed. */
             . '<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy\\-mm\\-dd"/></numFmts>'

             . '<fonts count="6">'
             . '<font><sz val="11"/><name val="Calibri"/></font>'
             . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
             . '<font><b/><sz val="16"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
             . '<font><sz val="11"/><color rgb="FF1F4E78"/><name val="Calibri"/></font>'
             . '<font><b/><sz val="11"/><color rgb="FF1F4E78"/><name val="Calibri"/></font>'
             . '<font><i/><sz val="10"/><color rgb="FF6B7280"/><name val="Calibri"/></font>'
             . '</fonts>'

             . '<fills count="6">'
             . '<fill><patternFill patternType="none"/></fill>'
             . '<fill><patternFill patternType="gray125"/></fill>'
             . '<fill><patternFill patternType="solid"><fgColor rgb="FF1F4E78"/><bgColor indexed="64"/></patternFill></fill>'
             . '<fill><patternFill patternType="solid"><fgColor rgb="FFD9EAF7"/><bgColor indexed="64"/></patternFill></fill>'
             . '<fill><patternFill patternType="solid"><fgColor rgb="FFC1E4F5"/><bgColor indexed="64"/></patternFill></fill>'
             . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2F0D9"/><bgColor indexed="64"/></patternFill></fill>'
             . '</fills>'

             . '<borders count="2">'
             . '<border><left/><right/><top/><bottom/><diagonal/></border>'
             . '<border>'
             . '<left style="thin"><color rgb="FFBFD7EA"/></left>'
             . '<right style="thin"><color rgb="FFBFD7EA"/></right>'
             . '<top style="thin"><color rgb="FFBFD7EA"/></top>'
             . '<bottom style="thin"><color rgb="FFBFD7EA"/></bottom><diagonal/></border>'
             . '</borders>'

             . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'

             . '<cellXfs count="11">'
             /* 0 default */
             . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1">'
             . '<alignment vertical="center"/></xf>'
             /* 1 column heading */
             . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">'
             . '<alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
             /* 2 title banner */
             . '<xf numFmtId="0" fontId="2" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1">'
             . '<alignment horizontal="left" vertical="center" indent="1"/></xf>'
             /* 3 subtitle strip */
             . '<xf numFmtId="0" fontId="3" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1">'
             . '<alignment horizontal="left" vertical="center" indent="1" wrapText="1"/></xf>'
             /* 4 section strip */
             . '<xf numFmtId="0" fontId="4" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1">'
             . '<alignment horizontal="left" vertical="center" indent="1"/></xf>'
             /* 5 example row */
             . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1">'
             . '<alignment vertical="center"/></xf>'
             /* 6 quiet note */
             . '<xf numFmtId="0" fontId="5" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1">'
             . '<alignment vertical="center"/></xf>'
             /* 7 heading on the notes sheet */
             . '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1">'
             . '<alignment vertical="center"/></xf>'
             /* 8 TOTAL row — the tracker's green */
             . '<xf numFmtId="0" fontId="4" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">'
             . '<alignment vertical="center"/></xf>'
             /* 9 example row, where it holds a date */
             . '<xf numFmtId="164" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1">'
             . '<alignment vertical="center"/></xf>'
             /* 10 a date column waiting to be typed into */
             . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1">'
             . '<alignment vertical="center"/></xf>'
             . '</cellXfs>'

             /* The one named style. Without it some readers warn that
                the workbook has no default and substitute their own. */
             . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'

             . '</styleSheet>';
    }

    /**
     * Zip ready-made parts into a workbook. For callers that write their
     * own sheet XML (the market share template) but want the same
     * archive every other download here uses.
     *
     * @param list<array{name:string,data:string}> $parts
     */
    public static function package(array $parts): string
    {
        $w = new self();
        $w->parts = $parts;

        return $w->zip();
    }

    /* ============================================================
       THE ARCHIVE

       Deflated where zlib is there, stored where it is not. The parts
       are almost all XML and give back three quarters of their size,
       which matters once a template carries two hundred rows of
       pre-filled formulas. Sizes and CRCs go in both the local header
       and the central directory — no data descriptors — because that
       is where XlsxReader and Excel both look for them.
    ============================================================ */

    private function zip(): string
    {
        $local   = '';
        $central = '';
        $offset  = 0;

        [$time, $date] = self::dosTime();

        $canDeflate = function_exists('gzdeflate');

        foreach ($this->parts as $part) {
            $name = $part['name'];
            $data = $part['data'];
            $crc  = crc32($data);
            $size = strlen($data);

            $packed = $data;
            $method = 0;

            if ($canDeflate) {
                $try = @gzdeflate($data, 6);

                /* Compression that made it bigger is not compression. */
                if (is_string($try) && strlen($try) < $size) {
                    $packed = $try;
                    $method = 8;
                }
            }

            $csize = strlen($packed);

            $header = pack('VvvvvvVVVvv',
                0x04034b50, 20, 0, $method, $time, $date, $crc, $csize, $size, strlen($name), 0
            ) . $name;

            $local .= $header . $packed;

            $central .= pack('VvvvvvvVVVvvvvvVV',
                0x02014b50, 20, 20, 0, $method, $time, $date, $crc, $csize, $size,
                strlen($name), 0, 0, 0, 0, 32, $offset
            ) . $name;

            $offset += strlen($header) + $csize;
        }

        $count = count($this->parts);

        return $local . $central . pack('VvvvvVVv',
            0x06054b50, 0, 0, $count, $count, strlen($central), $offset, 0
        );
    }

    /** MS-DOS time and date, which is what the zip format stores. */
    private static function dosTime(): array
    {
        $t = getdate();

        if ($t['year'] < 1980) {
            return [0, (1 << 5) | 1];
        }

        return [
            ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2),
            (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'],
        ];
    }
}