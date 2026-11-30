<?php
declare(strict_types=1);

/**
 * Reads .xlsx and .csv on the server.
 *
 * Every importer used to depend on SheetJS, fetched from a CDN by the
 * browser. When that CDN is unreachable — a corporate network, a proxy,
 * a filtered connection — nothing loads and every upload fails at once,
 * with no error the person can act on. That is a lot of the system to
 * hang on someone else's server being reachable.
 *
 * So the file is now read here instead. This needs no extensions: the
 * zip container is unpacked with gzinflate(), which is part of zlib and
 * always present, and the XML is scanned directly rather than parsed by
 * SimpleXML or DOM, neither of which is guaranteed on shared hosting.
 *
 * Narrow on purpose. It reads cell values and nothing else — no styles,
 * no charts, no formulas beyond their cached result, which is exactly
 * what an importer needs.
 */
final class XlsxReader
{
    /** Guards against a malicious or corrupt archive claiming a huge part. */
    private const MAX_PART = 64 * 1024 * 1024;

    /**
     * @return array{sheets: array<int,string>, rows: array<string,array<int,array<int,string>>>}
     */
    public static function read(string $binary): array
    {
        $parts = self::unzip($binary);

        if (!isset($parts['xl/workbook.xml'])) {
            throw new RuntimeException(
                'That does not look like an Excel file — it has no workbook inside it. '
                . 'If it was saved as .xls, open it in Excel and save again as .xlsx.'
            );
        }

        $shared = isset($parts['xl/sharedStrings.xml'])
            ? self::sharedStrings($parts['xl/sharedStrings.xml'])
            : [];

        /* Which style indices mean "this is a date". Without it a plain
           50000 in a budget was read as 21 November 2036, because a
           range check cannot tell a date serial from a sum of money. */
        $dateStyles = isset($parts['xl/styles.xml'])
            ? self::dateStyles($parts['xl/styles.xml'])
            : [];

        /* The workbook lists sheets in display order with a relationship
           id; the rels file maps that id to the file holding the sheet.
           Going through both is what keeps tab names attached to the
           right data when a workbook has been reordered. */
        $rels = isset($parts['xl/_rels/workbook.xml.rels'])
            ? self::relationships($parts['xl/_rels/workbook.xml.rels'])
            : [];

        $sheets = [];
        $rows   = [];

        preg_match_all(
            '/<sheet\b[^>]*name="([^"]*)"[^>]*r:id="([^"]*)"[^>]*\/?>/i',
            $parts['xl/workbook.xml'],
            $matches,
            PREG_SET_ORDER
        );

        if (!$matches) {
            /* Some writers put r:id before name. */
            preg_match_all(
                '/<sheet\b[^>]*r:id="([^"]*)"[^>]*name="([^"]*)"[^>]*\/?>/i',
                $parts['xl/workbook.xml'],
                $flipped,
                PREG_SET_ORDER
            );

            foreach ($flipped as $m) {
                $matches[] = [$m[0], $m[2], $m[1]];
            }
        }

        $index = 1;

        foreach ($matches as $m) {
            $name   = self::decode($m[1]);
            $target = $rels[$m[2]] ?? "worksheets/sheet{$index}.xml";
            $path   = 'xl/' . ltrim(str_replace('/xl/', '', $target), '/');

            if (!isset($parts[$path])) {
                $path = 'xl/worksheets/sheet' . $index . '.xml';
            }

            $sheets[] = $name;
            $rows[$name] = isset($parts[$path])
                ? self::sheetRows($parts[$path], $shared, $dateStyles)
                : [];

            $index++;
        }

        return ['sheets' => $sheets, 'rows' => $rows];
    }

    /* ============================================================
       CSV — same shape out, so callers do not care which they got
    ============================================================ */

    public static function readCsv(string $binary, string $sheetName = 'Sheet1'): array
    {
        /* Strip a UTF-8 byte order mark, which Excel writes and which
           would otherwise become part of the first column heading and
           stop it matching anything. */
        $binary = preg_replace('/^\xEF\xBB\xBF/', '', $binary);

        $delimiter = self::sniffDelimiter($binary);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $binary);
        rewind($handle);

        $rows = [];
        $r    = 1;

        while (($line = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $cells = [];

            foreach ($line as $i => $value) {
                if ($value !== null && $value !== '') {
                    $cells[$i] = (string)$value;
                }
            }

            if ($cells) {
                $rows[$r] = $cells;
            }

            $r++;
        }

        fclose($handle);

        return ['sheets' => [$sheetName], 'rows' => [$sheetName => $rows]];
    }

    private static function sniffDelimiter(string $sample): string
    {
        $head = substr($sample, 0, 4096);

        $counts = [
            ','  => substr_count($head, ','),
            "\t" => substr_count($head, "\t"),
            ';'  => substr_count($head, ';'),
        ];

        arsort($counts);

        return (string)array_key_first($counts);
    }

    /* ============================================================
       THE ZIP CONTAINER

       Read from the end: the central directory is authoritative, and
       walking local headers forward breaks on archives that carry data
       descriptors. Only the parts actually needed are inflated.
    ============================================================ */

    /** @return array<string,string> */
    private static function unzip(string $bin): array
    {
        $eocd = strrpos($bin, "PK\x05\x06");

        if ($eocd === false) {
            throw new RuntimeException(
                'That file is not a valid Excel workbook — it may have been renamed '
                . 'from another format, or truncated in transit.'
            );
        }

        $count  = unpack('v', substr($bin, $eocd + 10, 2))[1];
        $offset = unpack('V', substr($bin, $eocd + 16, 4))[1];

        $wanted = [
            'xl/workbook.xml'            => true,
            'xl/sharedStrings.xml'       => true,
            'xl/_rels/workbook.xml.rels' => true,
            'xl/styles.xml'              => true,
        ];

        $parts = [];
        $p     = $offset;

        for ($i = 0; $i < $count; $i++) {
            if (substr($bin, $p, 4) !== "PK\x01\x02") {
                break;
            }

            $head = unpack(
                'vmethod/vmtime/vmdate/Vcrc/Vcsize/Vusize/vnamelen/vextralen/vcommentlen',
                substr($bin, $p + 10, 26)
            );

            $localOffset = unpack('V', substr($bin, $p + 42, 4))[1];
            $name        = substr($bin, $p + 46, $head['namelen']);

            $isSheet = str_starts_with($name, 'xl/worksheets/');

            if (isset($wanted[$name]) || $isSheet) {
                $parts[$name] = self::inflate($bin, $localOffset, $head);
            }

            $p += 46 + $head['namelen'] + $head['extralen'] + $head['commentlen'];
        }

        return $parts;
    }

    private static function inflate(string $bin, int $localOffset, array $head): string
    {
        if (substr($bin, $localOffset, 4) !== "PK\x03\x04") {
            return '';
        }

        /* The local header carries its own name and extra lengths, and
           they are not always the same as the central directory's. */
        $nameLen  = unpack('v', substr($bin, $localOffset + 26, 2))[1];
        $extraLen = unpack('v', substr($bin, $localOffset + 28, 2))[1];

        $start = $localOffset + 30 + $nameLen + $extraLen;
        $size  = $head['csize'];

        if ($size <= 0 || $size > self::MAX_PART) {
            return '';
        }

        $raw = substr($bin, $start, $size);

        if ($head['method'] === 0) {
            return $raw;
        }

        $out = @gzinflate($raw);

        return $out === false ? '' : $out;
    }

    /* ============================================================
       THE XML

       Scanned rather than parsed. SimpleXML and DOM are both optional
       builds and neither is guaranteed on shared hosting, and a sheet
       is regular enough that scanning it is safe.
    ============================================================ */

    /** @return array<int,string> */
    private static function sharedStrings(string $xml): array
    {
        $out = [];

        preg_match_all('/<si\b[^>]*>(.*?)<\/si>/s', $xml, $items);

        foreach ($items[1] as $item) {
            /* A string can be split across several runs when part of it
               is formatted differently; all of them belong together. */
            if (preg_match_all('/<t\b[^>]*>(.*?)<\/t>/s', $item, $runs)) {
                $out[] = self::decode(implode('', $runs[1]));
            } else {
                $out[] = '';
            }
        }

        return $out;
    }

    /** @return array<string,string> */
    private static function relationships(string $xml): array
    {
        $out = [];

        preg_match_all(
            '/<Relationship\b[^>]*Id="([^"]*)"[^>]*Target="([^"]*)"[^>]*\/?>/i',
            $xml,
            $matches,
            PREG_SET_ORDER
        );

        foreach ($matches as $m) {
            $out[$m[1]] = self::decode($m[2]);
        }

        return $out;
    }

    /**
     * Cells keyed by row number, then by zero-based column index.
     *
     * @return array<int,array<int,string>>
     */
    /**
     * Style indices whose number format is a date.
     *
     * Excel stores a date as a number and says so only through the
     * cell's format. 14 to 22 and 45 to 47 are the built-in date and
     * time formats; anything else is a date when its custom format
     * contains a day, month or year placeholder.
     */
    private static function dateStyles(string $xml): array
    {
        $dateFormats = [];

        foreach ([14,15,16,17,18,19,20,21,22,45,46,47] as $id) {
            $dateFormats[$id] = true;
        }

        preg_match_all(
            '/<numFmt\b[^>]*numFmtId="(\d+)"[^>]*formatCode="([^"]*)"[^>]*\/?>/i',
            $xml, $custom, PREG_SET_ORDER
        );

        foreach ($custom as $m) {
            $code = strtolower(self::decode($m[2]));

            /* Strip anything quoted, so a literal "May" in a currency
               format does not make it look like a date. */
            $code = preg_replace('/"[^"]*"/', '', $code);
            $code = str_replace(['\\', '[red]', '[black]'], '', $code);

            if (preg_match('/[dy]/', $code)
                || preg_match('/m{3,}/', $code)
                || preg_match('/(^|[^\[])m[^\]]*[\/\-]/', $code)) {
                $dateFormats[(int)$m[1]] = true;
            }
        }

        /* cellXfs is the list the s="" attribute indexes into. */
        if (!preg_match('/<cellXfs\b[^>]*>(.*?)<\/cellXfs>/s', $xml, $block)) {
            return [];
        }

        preg_match_all('/<xf\b([^>]*?)\s*(?:\/>|>.*?<\/xf>)/s', $block[1], $xfs, PREG_SET_ORDER);

        $styles = [];

        foreach ($xfs as $i => $xf) {
            if (preg_match('/\bnumFmtId="(\d+)"/', $xf[1], $n)
                && isset($dateFormats[(int)$n[1]])) {
                $styles[$i] = true;
            }
        }

        return $styles;
    }

    private static function sheetRows(string $xml, array $shared, array $dateStyles = []): array
    {
        $rows = [];

        preg_match_all('/<row\b([^>]*)>(.*?)<\/row>/s', $xml, $rowMatches, PREG_SET_ORDER);

        $fallbackRow = 0;

        foreach ($rowMatches as $rowMatch) {
            $fallbackRow++;

            $rowNo = preg_match('/\br="(\d+)"/', $rowMatch[1], $r)
                ? (int)$r[1]
                : $fallbackRow;

            $cells = [];

            /*
             * The attribute group is lazy, and deliberately.
             *
             * Greedy, it consumed the trailing slash of a self-closing
             * cell and then matched the ">" of the NEXT one, swallowing
             * that cell as its own body. An empty B3 absorbed C3, so
             * every value after a blank cell landed one column to the
             * left and arrived unresolved.
             */
            preg_match_all(
                '/<c\b([^>]*?)\s*(?:\/>|>(.*?)<\/c>)/s',
                $rowMatch[2], $cellMatches, PREG_SET_ORDER
            );

            $fallbackCol = -1;

            foreach ($cellMatches as $cell) {
                $attrs = $cell[1];
                $body  = $cell[2] ?? '';

                $fallbackCol++;

                $col = preg_match('/\br="([A-Z]+)\d+"/i', $attrs, $ref)
                    ? self::columnIndex($ref[1])
                    : $fallbackCol;

                $fallbackCol = $col;

                $type = preg_match('/\bt="([^"]+)"/', $attrs, $t) ? $t[1] : 'n';

                $style = preg_match('/\bs="(\d+)"/', $attrs, $st) ? (int)$st[1] : -1;

                $value = self::cellValue($type, $body, $shared, isset($dateStyles[$style]));

                if ($value !== '') {
                    $cells[$col] = $value;
                }
            }

            if ($cells) {
                $rows[$rowNo] = $cells;
            }
        }

        return $rows;
    }

    private static function cellValue(
        string $type, string $body, array $shared, bool $isDate = false
    ): string
    {
        if ($type === 'inlineStr') {
            return preg_match_all('/<t\b[^>]*>(.*?)<\/t>/s', $body, $runs)
                ? self::decode(implode('', $runs[1]))
                : '';
        }

        /* A formula cell carries its cached result in <v>. Reading that
           is the whole point: the sheet's own Month, ID and Timeliness
           columns are formulas, and their answers are what we want. */
        if (!preg_match('/<v\b[^>]*>(.*?)<\/v>/s', $body, $v)) {
            return '';
        }

        $raw = self::decode($v[1]);

        if ($type === 's') {
            return $shared[(int)$raw] ?? '';
        }

        if ($type === 'b') {
            return $raw === '1' ? 'TRUE' : 'FALSE';
        }

        if ($type === 'e') {
            /* An Excel error such as #REF! is not a value; treating it
               as one would import the word "#REF!" as a region name. */
            return '';
        }

        /* A date arrives as a serial number, and only the cell's format
           says it is one. Excel's epoch is 1899-12-30 and it wrongly
           treats 1900 as a leap year, which is why the offset is 25569
           rather than 25568. */
        if ($type === 'n' && $isDate && is_numeric($raw) && (float)$raw > 0) {
            return gmdate('Y-m-d', (int)round(((float)$raw - 25569) * 86400));
        }

        return $raw;
    }



    private static function columnIndex(string $letters): int
    {
        $n = 0;

        foreach (str_split(strtoupper($letters)) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    private static function decode(string $s): string
    {
        return html_entity_decode($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}