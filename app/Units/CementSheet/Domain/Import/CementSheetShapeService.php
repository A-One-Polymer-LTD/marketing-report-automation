<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of ShapeService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Import\ShapeService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetShapeService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to ShapeService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Import shapes — teaching the system a file layout once.
 *
 * The problem this solves: every month somebody exports the same sheet
 * and every month the importer guesses at its columns again. A wrong
 * guess stays wrong until a human notices. So the guess is made once,
 * shown with its confidence, corrected by a person, and remembered.
 *
 * A shape is keyed on a fingerprint of the sorted header row, which
 * means the same export matches next month even if the columns moved.
 */
final class CementSheetShapeService
{
    /* ============================================================
       THE FIELD CATALOGUE

       What a column can be mapped to. 'aliases' are the header names
       seen in the wild; 'type' lets a date column be steered away from
       a text field even when the names look alike.
    ============================================================ */

    private const FIELDS = [
        'activity' => [
            'legacy_id'          => ['Source ID or code',    'id',     ['activity code','activity_code','seminar id','content id','posm id','design id','activity id','id','sl','code']],
            'activity_type_code' => ['Activity head',        'text',   ['type name','type_name','media head','workstream','asset type','activity type','head','type','activity head']],
            'title'              => ['Title or location',    'text',   ['topic / hook','design name / brief','title / placement','placement','programme / placement','title','activity','description','name']],
            'description'        => ['Short description',    'text',   ['description','details','notes','short description']],
            'division_name'      => ['Region or division',   'text',   ['division name','division_name','region','division','zone','area']],
            'territory_name'     => ['Territory',            'text',   ['territory name','territory_name','territory / city','territory','city','upazila','thana']],
            'location'           => ['Venue or outlet',      'text',   ['location / outlet','venue','location','outlet','site','place']],
            'segment'            => ['Segment',              'text',   ['retail segment / dealer type','plumber group / contractor type','segment','dealer type','group']],
            'owner_name'         => ['Owner',                'text',   ['owner name','owner_name','owner','requested by','responsible','assigned to']],
            'vendor_name'        => ['Vendor or channel',    'text',   ['channel / publication','media channel','tv channel','publication','vendor','agency','supplier','designer','vendor name']],
            'campaign'           => ['Campaign',             'text',   ['campaign','campaign name']],
            'planned_date'       => ['Planned date',         'date',   ['planned date','start date','on-air start','planned publish date','planned install date','request date','plan date','date']],
            'initiated_date'     => ['Initiated on',         'date',   ['initiation date','initiated date','submitted date','order date']],
            'due_date'           => ['Due date',             'date',   ['due date','target due','needed by','delivery date']],
            'executed_date'      => ['Execution date',       'date',   ['execution date','end date','on-air end','aired date','actual publish date','actual install date','approved date','completion date','actual date','executed date']],
            'planned_quantity'   => ['Planned quantity',     'number', ['planned attendees','planned qty','planned spots','spots planned','insertions planned','planned quantity','target','plan qty']],
            'initiated_quantity' => ['Initiated quantity',   'number', ['initiated qty','initiated quantity','ordered qty']],
            'actual_quantity'    => ['Actual quantity',      'number', ['actual attendees','installed qty','actual qty','spots aired','aired spots','insertions run','achieved','actual quantity']],
            'planned_cost'       => ['Planned cost',         'number', ['budget plan','budget','planned cost','estimated cost','plan cost']],
            'actual_cost'        => ['Actual cost',          'number', ['actual spend','actual cost','spend','expense','cost']],
            'boost_amount'       => ['Boost amount',         'number', ['boost amount','boost spend','boost (bdt)','boost']],
            'boost_reach'        => ['Boost reach',          'number', ['reach','boost reach','impressions']],
            'status'             => ['Status',               'text',   ['status','stage','progress']],
            'priority'           => ['Priority',             'text',   ['priority','urgency']],
            'platform'           => ['Platform',             'text',   ['platform','channel']],
            'content_type'       => ['Content type',         'text',   ['content type','post type']],
            'proof_link'         => ['Proof link',           'text',   ['proof link','content link','file / proof link','link','url','evidence']],
            'remarks'            => ['Remarks',              'text',   ['issue / next action','blocker / next action','notes','remarks','comments','next action']],
        ],

        'asset' => [
            'legacy_id'        => ['Source ID',        'id',     ['asset id','posm id','id','code','sl']],
            'asset_type_code'  => ['Asset type',       'text',   ['asset type','type']],
            'name'             => ['Asset name',       'text',   ['asset name','name','description','location / outlet']],
            'division_name'    => ['Region or division','text',  ['region','division','zone']],
            'territory_name'   => ['Territory',        'text',   ['territory / city','territory','city']],
            'partner_name'     => ['Dealer or retailer','text',  ['dealer','retailer','trade partner','outlet','shop name']],
            'address'          => ['Address',          'text',   ['address','location','site']],
            'vendor_name'      => ['Vendor',           'text',   ['vendor','supplier','agency']],
            'install_date'     => ['Install date',     'date',   ['install date','actual install date','installation date','date']],
            'expiry_date'      => ['Expiry date',      'date',   ['expiry date','contract end','valid till','expiry']],
            'lifetime_months'  => ['Lifetime (months)','number', ['lifetime (months)','contract months','duration','months']],
            'size_sqft'        => ['Size (sq ft)',     'number', ['size (sft)','size sqft','sqft','sft','size','area']],
            'fabrication_cost' => ['Fabrication cost', 'number', ['fabrication cost','making cost','cost','actual spend']],
            'rental_amount'    => ['Rental amount',    'number', ['rental','rent','rental amount']],
            'contract_ref'     => ['Contract reference','text',  ['contract ref','agreement no','contract']],
            'latitude'         => ['Latitude',         'number', ['latitude','lat']],
            'longitude'        => ['Longitude',        'number', ['longitude','lng','long']],
            'status'           => ['Status',           'text',   ['status','condition']],
        ],

        'design' => [
            'legacy_id'      => ['Source ID',          'id',     ['design id','id','code','sl']],
            'title'          => ['Design name / brief','text',   ['design name / brief','design name','title','brief','name']],
            'design_for'     => ['Design for',         'text',   ['asset type','design for','output','deliverable']],
            'workstream'     => ['Workstream',         'text',   ['workstream','campaign','module']],
            'linked_ref'     => ['Linked record',      'text',   ['linked id','linked ref','related id','reference']],
            'purpose'        => ['Reason / purpose',   'text',   ['purpose','reason','why','justification']],
            'division_name'  => ['Region or division', 'text',   ['region','division','zone']],
            'requested_name' => ['Requested by',       'text',   ['requested by','requester','raised by']],
            'designer_name'  => ['Designer',           'text',   ['designer','assigned to','artist']],
            'approval_owner' => ['Approval owner',     'text',   ['approval owner','approver','sign-off']],
            'created_date'   => ['Request date',       'date',   ['request date','raised date','created']],
            'needed_by'      => ['Due date',           'date',   ['due date','needed by','target date']],
            'submitted_date' => ['Submitted date',     'date',   ['submitted date','submission date']],
            'approved_date'  => ['Approved date',      'date',   ['approved date','approval date','signed off']],
            /* Stage and Status are different columns on the tracker's
               design sheet — Stage is where it is in the pipeline, Status
               is the decision. Listing 'stage' as an alias for status let
               it win the match and leave the real Status unmapped. */
            'status'         => ['Status',             'text',   ['status','decision']],
            'stage'          => ['Stage',              'text',   ['stage','pipeline stage']],
            'priority'       => ['Priority',           'text',   ['priority','urgency']],
            'file_link'      => ['File / proof link',  'text',   ['file / proof link','file link','proof link','link','url']],
            'blocker'        => ['Blocker / next action','text', ['blocker / next action','blocker','next action','issue']],
        ],

        /*
         * Gift and media stock. Two live sheets fold into this shape:
         * the Char Bausia depot count and the Anwar Group store list.
         *
         * The depot sheet renames its stock column every month --
         * "Closing Stock-29.05.2024", "Opening Stock-13.03.20",
         * "Current Stock" -- which is why the aliases below cover the
         * idea rather than the wording, and why the date lives in its
         * own column instead of in a heading.
         */
        'gift' => [
            'stock_date'   => ['Reporting date',      'date',   ['reporting date','stock date','as on','as on date','count date','date']],
            'unit_name'    => ['Business unit',       'text',   ['unit','business unit','unit name','sbu','company','factory']],
            'category'     => ['Category',            'text',   ['category','g&m','gift/media','item category','head']],
            'item_code'    => ['Item code',           'id',     ['item code','material code','product code','sku','code']],
            'item_name'    => ['Item name',           'text',   ['item name','item','particulars','product','description','material']],
            'uom'          => ['Unit of measure',     'text',   ['unit of measure','unit of measurement','uom','measure']],
            'opening_qty'  => ['Opening stock',       'number', ['opening stock','opening balance','opening qty','opening']],
            'received_qty' => ['Received',            'number', ['received','received qty','receipt','inward']],
            'issued_qty'   => ['Issued',              'number', ['issued','issued qty','issue','outward','delivered']],
            'closing_qty'  => ['Closing stock',       'number', ['closing stock','closing balance','closing qty','current stock','closing','balance','on hand']],
            'rate'         => ['Rate',                'number', ['rate','unit cost','unit price','price']],
            'value'        => ['Value',               'number', ['value','stock value','total value','amount']],
            'location'     => ['Store or location',   'text',   ['location','store','depot','warehouse','godown']],
            'source_ref'   => ['Source reference',    'text',   ['source ref','challan','doc ref','reference','ref']],
            'remarks'      => ['Remarks',             'text',   ['remarks','note','notes','comment','comments']],
        ],
    ];

    public const ENTITIES = [
        'activity'    => 'Execution tracker — one row per activity',
        'asset'       => 'Asset register — billboards, shop signs, sites',
        'plan_target' => 'Budget workbook — heads down the side, months across the top',
        'design'      => 'Design approvals — one row per design request',
        'gift'        => 'Gift & media stock — one row per item per count date',
        'sales'       => 'Sales figures — one row per division and period',
    ];

    /** The field list a mapping dropdown offers. */
    public static function fields(string $entity): array
    {
        $out = [];

        foreach (self::FIELDS[$entity] ?? [] as $key => [$label, $type, $aliases]) {
            $out[] = ['key' => $key, 'label' => $label, 'type' => $type];
        }

        return $out;
    }

    /* ============================================================
       FINGERPRINT
    ============================================================ */

    public static function fingerprint(array $headers): string
    {
        $norm = array_filter(array_map(
            fn($h): string => preg_replace('/[^a-z0-9]+/', '', strtolower(trim((string)$h))),
            $headers
        ));

        sort($norm);

        return sha1(implode('|', $norm));
    }

    /* ============================================================
       MATCHING

       Two signals, deliberately kept separate:
         - the header's name against the field's known aliases
         - the sample values' shape against the field's type

       A column called "Date" full of numbers is not a date, and a
       column called "Qty" full of text is not a quantity. Scoring the
       name alone would take both at their word.
    ============================================================ */

    public static function analyse(string $entity, array $headers, array $samples = []): array
    {
        $fields = self::FIELDS[$entity] ?? [];

        $headers = array_values(array_filter(
            array_map(fn($h): string => trim((string)$h), $headers),
            fn(string $h): bool => $h !== ''
        ));

        /* ------------------------------------------------------------
           Score every column against every field, then assign the
           strongest pairs first.

           Assigning in column order is what produced nonsense like
           "Month" taking Segment at 50% — leaving "Retail Segment /
           Dealer Type" to settle for something else despite being an
           exact match. Whoever fits best gets the field, wherever they
           sit in the row.
        ------------------------------------------------------------ */
        $kinds = [];
        $pairs = [];

        foreach ($headers as $header) {
            $values = array_slice($samples[$header] ?? [], 0, 8);
            $kinds[$header] = self::detectKind($values);

            foreach ($fields as $key => [$label, $type, $aliases]) {
                $name  = self::score($header, $aliases);
                $score = $name;

                /*
                 * The sample data adjusts a name match; it never creates
                 * one. "Month #" holds numbers, but that is no reason to
                 * call it Boost amount — without the name agreeing, the
                 * type says nothing about meaning.
                 *
                 * Only date and number carry a real signal. An id column
                 * is text on the page and must not be penalised for it.
                 */
                if ($name >= 0.6 && in_array($type, ['date', 'number'], true)
                    && $kinds[$header] !== null
                ) {
                    $score = $kinds[$header] === $type
                        ? min(1.0, $name + 0.15)
                        : $name * 0.55;
                }

                /* 0.42 let almost anything through. A column the system
                   is barely half sure about is better left unmapped and
                   shown as a question than quietly filled in wrong. */
                if ($score >= 0.6) {
                    $pairs[] = ['column' => $header, 'field' => $key, 'score' => $score];
                }
            }
        }

        usort($pairs, fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        $byColumn = [];
        $usedField = [];

        foreach ($pairs as $pair) {
            if (isset($byColumn[$pair['column']]) || isset($usedField[$pair['field']])) {
                continue;
            }

            $byColumn[$pair['column']]  = $pair;
            $usedField[$pair['field']]  = true;
        }

        $out = [];

        foreach ($headers as $header) {
            $hit    = $byColumn[$header] ?? null;
            $values = array_slice($samples[$header] ?? [], 0, 8);

            $out[] = [
                'column'     => $header,
                'field'      => $hit['field'] ?? null,
                'confidence' => $hit ? (int)round($hit['score'] * 100) : 0,
                'certain'    => $hit ? $hit['score'] >= 0.9 : false,
                'kind'       => $kinds[$header] ?? 'text',
                'samples'    => array_slice(array_values(array_filter(
                    $values, fn($v): bool => trim((string)$v) !== ''
                )), 0, 2),
            ];
        }

        return $out;
    }

    private static function score(string $header, array $aliases): float
    {
        $h = self::key($header);

        if ($h === '') {
            return 0.0;
        }

        $best = 0.0;

        foreach ($aliases as $alias) {
            $a = self::key($alias);

            if ($h === $a) {
                return 1.0;
            }

            /* Containment scores well but not perfectly: "actual cost"
               inside "total actual cost" is a strong hint, not a fact. */
            if (str_contains($h, $a) || str_contains($a, $h)) {
                $best = max($best, 0.86);
                continue;
            }

            /*
             * Fuzzy matching is for typos and spacing, not for words
             * that merely share letters. "Month" against "Segment"
             * scored about half on similar_text and took the field,
             * leaving the real "Retail Segment / Dealer Type" unmapped
             * and loading a month name into the segment column.
             *
             * Short headers are where this bites, because there is
             * little text for the measure to work with. Below eight
             * characters, resemblance is not evidence.
             */
            if (strlen($h) < 8 || strlen($a) < 8) {
                continue;
            }

            similar_text($h, $a, $percent);

            /* Capped below "certain": a guess is never a confirmation. */
            $best = max($best, min(0.8, $percent / 100));
        }

        return $best;
    }

    private static function key(string $v): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower(trim($v)));
    }

    /** What the sample values actually look like. */
    private static function detectKind(array $values): ?string
    {
        $values = array_values(array_filter(
            $values, fn($v): bool => trim((string)$v) !== ''
        ));

        if (!$values) {
            return null;
        }

        $dates = $numbers = 0;

        foreach ($values as $v) {
            $v = trim((string)$v);

            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $v)
                || preg_match('#^\d{1,2}[/-]\d{1,2}[/-]\d{2,4}$#', $v)
                || (is_numeric($v) && (float)$v > 20000 && (float)$v < 60000 && !str_contains($v, '.'))
            ) {
                $dates++;
                continue;
            }

            if (is_numeric(str_replace([',', ' '], '', $v))) {
                $numbers++;
            }
        }

        $n = count($values);

        if ($dates / $n >= 0.6)   return 'date';
        if ($numbers / $n >= 0.6) return 'number';

        return 'text';
    }

    /* ============================================================
       SAVED SHAPES
    ============================================================ */

    public static function find(array $headers): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT s.*, u.full_name AS confirmed_by_name
             FROM import_shapes s
             LEFT JOIN users u ON u.id = s.confirmed_by
             WHERE s.fingerprint = ? AND s.sbu_id = ? LIMIT 1'
        );
        $stmt->execute([self::fingerprint($headers), Sbu::id()]);

        $row = $stmt->fetch();

        if ($row) {
            $row['column_map'] = json_decode((string)$row['column_map'], true) ?: [];
        }

        return $row ?: null;
    }

    public static function all(): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT s.*, u.full_name AS confirmed_by_name
             FROM import_shapes s
             LEFT JOIN users u ON u.id = s.confirmed_by
             WHERE s.sbu_id = ?
             ORDER BY s.last_used_at IS NULL, s.last_used_at DESC, s.name'
        );
        $stmt->execute([Sbu::id()]);

        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $map = json_decode((string)$row['column_map'], true) ?: [];
            $row['column_map']   = $map;
            $row['mapped_count'] = count(array_filter($map));
        }

        return $rows;
    }

    public static function save(array $d): int
    {
        Validator::required($d, ['name', 'headers', 'column_map']);

        $entity = (string)($d['target_entity'] ?? 'activity');

        if (!isset(self::ENTITIES[$entity])) {
            throw new InvalidArgumentException('Unknown file kind: ' . $entity);
        }

        $map = array_filter(
            (array)$d['column_map'],
            fn($v): bool => $v !== null && $v !== ''
        );

        if (!$map) {
            throw new InvalidArgumentException(
                'Nothing is mapped, so there is no shape to remember.'
            );
        }

        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO import_shapes
             (name, fingerprint, target_entity, column_map, default_type_code,
              confirmed_by, confirmed_at)
             VALUES (?,?,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE
               name = VALUES(name),
               target_entity = VALUES(target_entity),
               column_map = VALUES(column_map),
               default_type_code = VALUES(default_type_code),
               confirmed_by = VALUES(confirmed_by),
               confirmed_at = NOW()'
        )->execute([
            clean_text((string)$d['name']),
            self::fingerprint((array)$d['headers']),
            $entity,
            json_encode($map),
            ($d['default_type_code'] ?? '') ?: null,
            $_SESSION['user_id'] ?? null,
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('SHAPE_SAVE', 'import_shape', $id ?: null, ['name' => $d['name']]);

        return $id;
    }

    public static function recordUse(int $id): void
    {
        Database::pdo()
            ->prepare('UPDATE import_shapes
                       SET load_count = load_count + 1, last_used_at = NOW()
                       WHERE id = ?')
            ->execute([$id]);
    }

    public static function forget(int $id): void
    {
        Database::pdo()
            ->prepare('DELETE FROM import_shapes WHERE id = ? AND sbu_id = ?')
            ->execute([$id, Sbu::id()]);
        Audit::log('SHAPE_FORGET', 'import_shape', $id);
    }
}