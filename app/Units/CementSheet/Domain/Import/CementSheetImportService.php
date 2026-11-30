<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of ImportService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Import\ImportService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetImportService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to ImportService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Excel / paste intake.
 *
 * Every intake channel writes to the same staging contract and passes
 * the same validator. There is no shortcut into activities or assets —
 * a row reaches the register only after it has been staged in
 * import_rows and resolved.
 *
 * The browser parses the workbook with SheetJS and posts rows as JSON,
 * which keeps PhpSpreadsheet (and its memory profile) off a shared
 * cPanel host entirely. The server still validates everything: the
 * client is a convenience, never the authority.
 *
 * Flow:
 *   preview()  stage rows, resolve regions, report what will happen
 *   commit()   write only the rows that resolved cleanly
 */
final class CementSheetImportService
{
    /*
     * A heading is matched on its letters and digits only -- norm_key()
     * strips everything else -- so the match is exact, not fuzzy.
     * "Activity / Task" is not "Activity", and for a long time the
     * Execution Log template shipped eight headings that matched
     * nothing: Update Date, Activity / Task, Executed Qty, Next Due
     * Date, Issue / Blocker and Log ID among them. Those columns were
     * read, found no field, and filed as loose extra data. Because
     * Update Date was one of them, the log had no planned date at all
     * and every row failed the one field that is required.
     *
     * They are listed here as well as being corrected in the template,
     * so a sheet somebody already filled in keeps working.
     */
    /*
     * Header aliases, taken from the real Execution Tracker rather than
     * guessed. Each sheet names the same idea differently — a seminar has
     * "Planned Attendees" where POSM has "Planned Qty" — so one alias list
     * covers all of them and the first match wins.
     */
    private const H = [
        'legacy_id'      => ['Activity Code','activity_code','Seminar ID','Content ID','POSM ID',
                             'Design ID','Activity ID','Log ID','Media ID','ID','Sl'],
        /* "Content Type" is deliberately NOT here. On a digital sheet it
           holds "Product Education" or "Offer/Promotion" — the kind of
           post, not the activity head — and claiming it here made the
           importer read a content category as a workstream. */
        'type_code'      => ['Media Head','Workstream','Asset Type','Type','Activity Type','Activity Head'],
        'title'          => ['Topic / Hook','Design Name / Brief','Title / Placement','Title','Placement',
                             'Programme / Placement','Activity / Task','Activity','Description'],
        'division_name'  => ['Region','Division','Zone','Area'],
        'territory_name' => ['Territory / City','Territory','City'],
        'location'       => ['Location / Outlet','Venue','Location','Outlet'],
        'segment'        => ['Retail Segment / Dealer Type','Plumber Group / Contractor Type',
                             'Segment','Dealer Type'],
        'owner_name'     => ['Owner','Requested By','Responsible','Assigned To'],
        'vendor_name'    => ['Channel / Publication','Media Channel','TV Channel','Publication',
                             'Vendor','Agency','Supplier','Designer'],
        'planned_date'   => ['Planned Date','Start Date','On-Air Start','Planned Publish Date','Planned Install Date',
                             'Request Date','Update Date','Plan Date','Date'],
        'initiated_date' => ['Initiation Date','Initiated Date','Submitted Date'],
        'due_date'       => ['Due Date','Next Due Date','Target Due','Needed By'],
        'executed_date'  => ['Execution Date','End Date','On-Air End','Aired Date','Actual Publish Date',
                             'Actual Install Date','Approved Date','Completion Date','Actual Date',
                             'Executed Date','Actual Executed Date','Actual Execution Date','Actual End Date'],
        'planned_qty'    => ['Planned Attendees','Planned Qty','Planned Spots','Spots Planned','Insertions Planned',
                             'Planned Quantity','Target'],
        'initiated_qty'  => ['Initiated Qty','Initiated Quantity'],
        'actual_qty'     => ['Actual Attendees','Installed Qty','Executed Qty','Actual Qty','Spots Aired',
                             'Aired Spots','Insertions Run','Achieved'],
        'planned_cost'   => ['Budget Plan','Budget','Planned Cost','Estimated Cost'],
        'actual_cost'    => ['Actual Spend','Actual Cost','Spend','Expense'],
        'boost_amount'   => ['Boost Amount','Boost Spend','Boost (BDT)','Boost',
                             'Buying Amount','Media Buying'],
        'boost_reach'    => ['Boost Reach','Reach','Impressions','People Reached'],
        'topic'          => ['Topic Hook','Topic / Hook','Topic','Hook','Campaign Theme'],
        /* activities.campaign existed and nothing ever filled it. Media
           is bought by campaign (Election, Ramadan, FIFA World Cup), so
           the media template carries it and the page groups by it. */
        'campaign'       => ['Campaign','Campaign Name'],
        'status'         => ['Status','Stage','Progress'],
        'priority'       => ['Priority'],
        'platform'       => ['Platform'],
        'content_type'   => ['Content Type'],
        'proof_link'     => ['Proof Link','Content Link','File / Proof Link','Link'],
        'remarks'        => ['Issue / Next Action','Blocker / Next Action','Issue / Blocker',
                             'Notes','Remarks','Comments'],
        /* activities.description exists and the column matcher offered
           it, but nothing here ever read it -- a mapped Description
           column was loaded nowhere. */
        'description'    => ['Description','Short Description','Details','Particulars'],
    ];

    /*
     * Which activity type a sheet defaults to. The tracker keeps one
     * workstream per sheet, so the sheet name is a far better signal than
     * any column in it — POSM & OOH has an "Asset Type" column holding
     * "Shop Sign" and "Billboard", which are the sub-type, not the
     * workstream.
     */
    private const SHEET_TYPE = [
        'retail seminars'          => 'SEM_RETAIL',
        'plumber seminars'         => 'SEM_PLUMBER',
        'digital content calendar' => 'DIG_CONTENT',
        'posm ooh'                 => 'POSM_DIST',
        'posm and ooh'             => 'POSM_DIST',
        'design approvals'         => 'DESIGN_REQ',
        'market visits'            => 'MKT_VISIT',
        'tv atl'                   => 'TV_ATL',
    ];

    /*
     * What the codes above -- and the ones in SUBTYPE_MAP -- are called.
     *
     * Those codes are A1 Polymer's. They are hardcoded here because the
     * tracker's tab names are fixed, but a code only means anything
     * inside one unit: Anwar Cement Sheet files the same workstream
     * under DIGITAL_CONTENT, and Ispat may call it something else
     * again. Codes are allowed to repeat across units and are not
     * required to.
     *
     * So nothing in this file may use one of these codes directly. It
     * is read as the NAME of a workstream, and unitHead() turns that
     * name into whichever code THIS unit uses for it. Without that step
     * the importer worked for A1 Polymer and for nobody else: a
     * Digital Content sheet uploaded to Cement Sheet was rejected
     * outright, even though that unit had a Digital Content head all
     * along.
     */
    private const CANONICAL_NAME = [
        'SEM_RETAIL'    => 'Retailer Seminar',
        'SEM_PLUMBER'   => 'Plumber Seminar',
        'SEM_MASON'     => 'Mason Meet',
        'SEM_TEA'       => 'Tea Party',
        'MKT_VISIT'     => 'Market Visit',
        'POSM_DIST'     => 'POSM Distribution',
        'POSM_PROD'     => 'POSM Production',
        'OOH_CAMPAIGN'  => 'OOH Campaign',
        'OOH_SHOPSIGN'  => 'Shop Sign',
        'OOH_BILLBOARD' => 'Billboard',
        'OOH_OTHER'     => 'Other OOH',
        'DIG_CONTENT'   => 'Digital Content',
        'DIG_VIDEO'     => 'Video Post',
        'DIG_STATIC'    => 'Static Post',
        'TV_ATL'        => 'TV / ATL',
        'PRINT_MEDIA'   => 'Newspaper & Print Media',
        'DESIGN_REQ'    => 'Design Request',
        'GIFT_DIST'     => 'Gift Items',
        'PRINTING'      => 'Printing',
        'OTHER_ACT'     => 'Other',
    ];

    /* The same idea for the asset register's codes. */
    private const ASSET_CANONICAL_NAME = [
        'AST_SHOPSIGN'   => 'Shop Sign',
        'AST_BILLBOARD'  => 'Billboard',
        'AST_LIGHTBOX'   => 'Light Box',
        'AST_NEONSIGN'   => 'Neon Sign',
        'AST_GANTRY'     => 'Gantry',
        'AST_UNIPOLE'    => 'Unipole',
        'AST_WALLPAINT'  => 'Wall Painting',
        'AST_NAMEPLATE'  => 'Name Plate',
        'AST_KIOSK'      => 'Kiosk',
        'AST_BUSSHELTER' => 'Bus Shelter',
        'AST_ROADSIGN'   => 'Road Sign',
        'AST_BANNER'     => 'Banner',
        'AST_VEHICLE'    => 'Vehicle',
    ];

    /* The tracker's per-sheet status words mapped to the stored enum. */
    private const STATUS_MAP = [
        'planned' => 'PLANNED',   'initiated' => 'INITIATED',
        'in progress' => 'IN_PROGRESS', 'in design' => 'IN_DESIGN',
        'approved' => 'APPROVED', 'scheduled' => 'SCHEDULED',
        'published' => 'PUBLISHED', 'installed' => 'INSTALLED',
        'completed' => 'COMPLETED', 'complete' => 'COMPLETED', 'done' => 'COMPLETED',
        'cancelled' => 'CANCELLED', 'canceled' => 'CANCELLED',
        'blocked' => 'BLOCKED', 'on hold' => 'ON_HOLD',
        'not started' => 'PLANNED', 'brief pending' => 'PLANNED',
        'submitted for approval' => 'IN_PROGRESS', 'revision required' => 'IN_PROGRESS',
    ];

    /*
     * "Shop Sign" and "Billboard" appear in the POSM sheet's Asset Type
     * column, and the feedback asked for them as their own heads. When a
     * row names one, it wins over the sheet default.
     */
    private const SUBTYPE_MAP = [
        'shop sign' => 'OOH_SHOPSIGN', 'billboard' => 'OOH_BILLBOARD',
        'light box' => 'OOH_SHOPSIGN', 'banner'    => 'OOH_OTHER',
        'dangling'  => 'POSM_DIST',    'poster'    => 'POSM_DIST',
        'sticker'   => 'POSM_DIST',    'catalogue' => 'POSM_DIST',
        'leaflet'   => 'POSM_DIST',
        'social post' => 'DIG_STATIC', 'video'     => 'DIG_VIDEO',
        'tv commercial' => 'TV_ATL',   'press ad'  => 'PRINT_MEDIA',
    ];

    /* ============================================================
       PREVIEW
    ============================================================ */

    /**
     * @param array $rows raw associative rows straight from SheetJS
     */
    /**
     * A confirmed column map, when there is one, beats the built-in
     * guesses. That is the whole point of a shape: a person settled the
     * ambiguity once, so the importer stops re-deciding it every month.
     *
     * Keys are the file's own header names, values are register fields.
     */
    private static ?array $map = null;

    /**
     * Fields the column mapping never mentioned, read from the file's
     * own headers instead. Surfaced in the preview so a mapping that
     * quietly omits the money column is visible rather than silent.
     */
    private static array $mapGaps = [];

    public static function useMap(?array $map): void
    {
        /* The template's derived columns (Month #, Month, Timeliness ...)
           are worked out from the dates and never read. A saved matching
           that sent "Month #" to the initiation date, "Timeliness" to the
           due date and "Month" to the segment is ignored for them. */
        foreach (array_keys((array)$map) as $column) {
            $k = compare_key(rtrim((string)$column, ' *'));
            if (in_array($k, ['month', 'month', 'due month', 'due month', 'timeliness', 'action timeliness', 'ageing days'], true)
                || preg_match('/^(due )?month( #| no| number)?$/', strtolower(trim((string)$column, ' *')))) {
                unset($map[$column]);
            }
        }

        self::$map     = $map ?: null;
        self::$mapGaps = [];
    }

    /** @return array<string,string> field => the header it was read from */
    public static function mapGaps(): array
    {
        return self::$mapGaps;
    }

    /**
     * The head every row loads as, when nothing in the file says.
     *
     * A sheet exported on its own often drops the workstream column
     * entirely — it was implied by which tab you were on. Rather than
     * refuse the whole file, let the person say once what these rows are.
     */
    private static ?string $defaultType = null;

    public static function useDefaultType(?string $code): void
    {
        self::$defaultType = $code ?: null;
    }

    /**
     * The reporting date a stock row inherits when it carries none.
     *
     * The gift template puts the count date in a cell ABOVE the header
     * row and repeats it down a column. Only the rows below the header
     * are posted, so a sheet that filled in the cell and left the
     * column blank would arrive with no date at all. The wizard reads
     * that cell in the browser and sends it here.
     *
     * A row's own date always wins. This is the fallback, never an
     * override -- a file covering two dates must still be able to say
     * so, row by row.
     */
    private static ?string $defaultDate = null;

    public static function useDefaultDate(?string $date): void
    {
        self::$defaultDate = $date ? self::parseDate($date) : null;
    }

    /*
     * Rows that look like a copy of something already on the register.
     *
     * The tracker templates number their rows themselves (PLB-001,
     * PLB-002 ...), so the same seminar arrives under a different ID
     * whenever a file is re-saved, a tab is renamed, or rows are
     * inserted above it. Matching on the ID alone then INSERTS a second
     * copy. Before a row is created, the register is searched for a
     * live activity with the same head, region, territory, planned
     * date, quantities, cost and title under a different identity. One
     * found is reported as a duplicate and held back -- unless the
     * person ticks "load duplicates anyway", which is the honest way to
     * say two identical seminars really did happen.
     */
    private static bool $allowDuplicates = false;

    /** Row numbers (as the preview reported them) the person chose to keep despite looking like duplicates. */
    private static array $allowRows = [];

    public static function useAllowDuplicates(bool $allow, array $rows = []): void
    {
        self::$allowDuplicates = $allow;
        self::$allowRows       = array_fill_keys(array_map('intval', $rows), true);
    }

    /** The sheet row each posted row came from (gift page), by position. */
    private static array $rowNumbers = [];

    /**
     * The brand a workbook says it is for, read by the page from the
     * banner above the headings ("Anwar Dura Roof  ·  Digital Content
     * Calendar"). Two brands' files saved from the same template share a
     * tab name AND the same row IDs (DIG-001 ...), so without this they
     * overwrote each other on every upload. A brand other than the unit
     * itself becomes part of the source label: "Anwar Dura Roof · Digital
     * Content Calendar".
     */
    private static ?string $brand = null;

    /** Remove register rows from this sheet that the file no longer has. */
    private static bool $removeMissing = false;

    /** (legacy id | planned date) of every row in the file being read. */
    private static array $fileKeys = [];

    /** Tab name each (tab, activity head) pair is filed under, for this import. */
    private static array $sheetByHead = [];

    /** Row index => the list ID it is loaded under (a copied row's second use gets "-2"). */
    private static array $rowListId = [];

    /** List ID => ['id' => register row, 'sheet' => its tab], for the list IDs this file carries. */
    private static array $listIdHits = [];

    /** List ID => every live register row carrying it (id, sheet, location, territory). */
    private static array $listIdRows = [];

    /**
     * Hand-typed ID => the one register row it can only be, for IDs that
     * are not from a template.
     *
     * A template ID (DIG-2609K7QX-0001) is unique by construction, so
     * finding it on the register is proof. A reference somebody typed --
     * "POSM-001", "A-12", "7" -- is not: the next list starts at 1 again.
     * So these are resolved only where the answer cannot be in doubt:
     * one occurrence in the file, one live row on the same list carrying
     * it. Anything less certain is left to the older matching, which
     * guesses from the file name and is right more often than not.
     *
     * @var array<string,array{id:int,sheet:string}>
     */
    private static array $looseIdHits = [];

    /** List ID => [outlet, territory] as this file gives them. */
    private static array $listPlaces = [];

    /** (ID | planned date) => [outlet, territory] as this file gives them. */
    private static array $filePlaces = [];

    /**
     * Tabs that hold ANOTHER file's list which happens to use this file's
     * IDs for other outlets. Nothing on them is an earlier version of a
     * row of this file, so nothing on them is updated, moved or offered
     * for removal by it.
     */
    private static array $otherLists = [];

    /**
     * An ID from a current template: head, the file's list code, the row.
     * DIG-2609K7QX-0001. Unique to one file, so it identifies its record
     * on its own -- no tab name or date needed.
     */
    public static function isListId(?string $id): bool
    {
        return $id !== null && (bool)preg_match('/^[A-Z]{2,6}-\d{4}[A-Z2-9]{4}-\d{4}(-\d+)?$/', $id);
    }

    /** "DIG-2609K7QX-0001" -> "DIG-2609K7QX-" (the list it belongs to). */
    private static function listPrefix(string $id): string
    {
        return (string)preg_replace('/^([A-Z]{2,6}-\d{4}[A-Z2-9]{4}-).*$/', '$1', $id);
    }

    /**
     * Which hand-typed IDs name exactly one record, and so can be
     * updated rather than inserted again.
     *
     * Separated from the query that feeds it because this is the whole
     * of the judgement, and a rule about not overwriting the wrong
     * record should be readable on its own and testable without a
     * database behind it.
     *
     * An ID is resolved only when BOTH sides are unambiguous:
     *
     *   - the file uses it once. Twice means two rows would claim one
     *     record and the second would silently win.
     *   - the register has one live row with it on this same list. Two
     *     means the numbering restarted and there is no way to tell
     *     which is meant.
     *
     * Everything else returns nothing and falls through to the older
     * matching. This can turn a guess into a certainty; it can never
     * turn a certainty into a guess.
     *
     * @param  array<string,int>                       $fileCounts  ID => times it appears in the file
     * @param  array<string,list<array{id:int,sheet:string}>> $candidates  ID => live rows on this list
     * @return array<string,array{id:int,sheet:string}>
     */
    public static function resolveLooseIds(array $fileCounts, array $candidates): array
    {
        $out = [];

        foreach ($candidates as $id => $rows) {
            if (($fileCounts[$id] ?? 0) !== 1) {
                continue;
            }

            $ids = array_values(array_unique(array_column($rows, 'id')));

            if (count($ids) === 1) {
                $out[$id] = ['id' => (int)$ids[0], 'sheet' => (string)$rows[0]['sheet']];
            }
        }

        return $out;
    }

    /**
     * Resolve this file's list IDs once: which register row each one is,
     * and which rows are copies carrying an ID another row already has.
     */
    private static function prepareListIds(string $sheet, array $rows): void
    {
        self::$rowListId = [];
        self::$listIdHits = [];
        self::$listIdRows = [];
        self::$listPlaces = [];
        self::$looseIdHits = [];
        $seen = [];
        foreach ($rows as $index => $raw) {
            $row = norm_row((array)$raw);
            $id = strtoupper(trim(self::get($row, 'legacy_id', self::H['legacy_id'])));
            if (!self::isListId($id)) {
                continue;
            }
            $seen[$id] = ($seen[$id] ?? 0) + 1;
            self::$rowListId[$index] = $seen[$id] > 1 ? $id . '-' . $seen[$id] : $id;
            self::$listPlaces[self::$rowListId[$index]] = [
                self::get($row, 'location', self::H['location']),
                self::get($row, 'territory_name', self::H['territory_name']),
            ];
        }
        self::prepareLooseIds($sheet, $rows);

        if (!self::$rowListId) {
            return;
        }
        foreach (array_chunk(array_values(array_unique(self::$rowListId)), 500) as $chunk) {
            $stmt = Database::pdo()->prepare(
                'SELECT a.id, a.legacy_id, a.source_sheet, a.location, t.name AS territory
                   FROM activities a LEFT JOIN territories t ON t.id = a.territory_id
                  WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND a.legacy_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
                  ORDER BY a.id'
            );
            $stmt->execute(array_merge([Sbu::id()], $chunk));
            foreach ($stmt->fetchAll() as $r) {
                $lid = strtoupper((string)$r['legacy_id']);
                self::$listIdRows[$lid][] = ['id' => (int)$r['id'], 'sheet' => (string)$r['source_sheet'],
                    'location' => (string)$r['location'], 'territory' => (string)$r['territory']];
                self::$listIdHits[$lid] ??= ['id' => (int)$r['id'], 'sheet' => (string)$r['source_sheet']];
            }
        }
    }

    /**
     * Find the register rows this file's hand-typed IDs name.
     *
     * Why this exists: whether an upload UPDATED its rows or inserted
     * them all again hung on fileFamily() -- the file's own name, minus
     * "(1)" and "- copy". "POSM Oct.xlsx" and "POSM October.xlsx" are
     * different files by that measure, so renaming one between uploads
     * duplicated every row in it. Past that gate stood two more: half
     * the IDs had to pair, and half the pairs had to look alike on date
     * or division, or the whole file was read as new. Edit enough dates
     * in one sitting and it flipped from updating to inserting with
     * nothing said.
     *
     * An ID written next to a row is a better answer than the name of
     * the file it arrived in, and it does not change when somebody
     * saves a copy. Template IDs were already treated that way; this
     * does the same for the ones people type, where -- and only where
     * -- the row it means cannot be in doubt. See resolveLooseIds().
     */
    private static function prepareLooseIds(string $sheet, array $rows): void
    {
        $counts = [];

        foreach ($rows as $raw) {
            $id = strtoupper(trim(self::get(norm_row((array)$raw), 'legacy_id', self::H['legacy_id'])));

            /* Template IDs are resolved by prepareListIds() already. */
            if ($id === '' || self::isListId($id)) {
                continue;
            }

            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }

        if (!$counts) {
            return;
        }

        /* Compared by the column's own collation, which ignores case,
           rather than by UPPER() around it -- that would read every
           activity row in the unit instead of using the index on
           legacy_id, on every upload. prepareListIds() matches the
           same way. */
        $base       = self::baseSheet($sheet);
        $candidates = [];

        foreach (array_chunk(array_keys($counts), 500) as $chunk) {
            $stmt = Database::pdo()->prepare(
                'SELECT a.id, a.legacy_id, a.source_sheet
                   FROM activities a
                  WHERE a.sbu_id = ? AND a.deleted_at IS NULL' . self::lineClause('a') . '
                    AND a.legacy_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
                  ORDER BY a.id'
            );
            $stmt->execute(array_merge([Sbu::id()], $chunk));

            foreach ($stmt->fetchAll() as $r) {
                /* Another list's numbering, which starts at 1 as well. */
                if (!self::sameTab((string)$r['source_sheet'], $base)) {
                    continue;
                }

                $candidates[strtoupper((string)$r['legacy_id'])][] =
                    ['id' => (int)$r['id'], 'sheet' => (string)$r['source_sheet']];
            }
        }

        self::$looseIdHits = self::resolveLooseIds($counts, $candidates);
    }

    /* ============================================================
       ONE TEMPLATE, SEVERAL LISTS

       The templates number their own rows. Two shop-sign lists for the
       same month, made from the same template (or from a copy of one
       filled file), therefore carry the same IDs -- and often the same
       planned dates. Read as "the same file again", the second list
       either overwrote the outlets of the first or, once that was
       stopped, was held back row by row with advice to rename its tab.

       Neither is what the person asked for. A file whose IDs land on
       records at OTHER OUTLETS is another list: it is loaded as its own
       list, next to the first, and uploading either file again updates
       only its own records. A file whose IDs land on the SAME outlets is
       the same file again, and updates them -- exactly as before.
    ============================================================ */

    /** Words that say nothing about which outlet it is. */
    private const PLACE_NOISE = [
        'm', 's', 'ms', 'messrs', 'mesars', 'mr', 'mrs', 'md', 'mst', 'the', 'and', 'of', 'new',
        'enterprise', 'enterprises', 'traders', 'trader', 'trading', 'store', 'stores', 'shop', 'house',
        'hardware', 'sanitary', 'electric', 'electronics', 'brothers', 'bros', 'sons', 'co', 'company',
        'ltd', 'limited', 'center', 'centre', 'corner', 'mart', 'point', 'agency',
        'মেসার্স', 'এন্টারপ্রাইজ', 'ট্রেডার্স', 'স্টোর', 'হার্ডওয়্যার', 'স্যানিটারী', 'স্যানিটারি', 'ব্রাদার্স', 'এন্ড', 'হাউস',
    ];

    /** The words of an outlet's name that tell it from the next one. */
    private static function placeWords(string $name): array
    {
        $all  = array_values(array_filter(explode(' ', compare_key($name)), static fn($w) => $w !== ''));
        $kept = array_values(array_diff($all, self::PLACE_NOISE));
        return $kept ?: $all;
    }

    /** Two words that are one word with a slip in it ("Enterprise", "Enterprize"). */
    private static function wordAlike(string $w, string $x): bool
    {
        if ($w === $x) {
            return true;
        }
        $a = mb_str_split($w);
        $b = mb_str_split($x);
        if (min(count($a), count($b)) < 6) {
            return false;                /* Kamal and Jamal are two people */
        }
        /* One byte per letter, so a Bangla word is compared letter by
           letter and not by the bytes its letters happen to share. */
        $code = array_flip(array_values(array_unique(array_merge($a, $b))));
        if (count($code) > 200) {
            return false;
        }
        $enc = static fn(array $letters): string => implode('', array_map(static fn($l) => chr(33 + $code[$l]), $letters));
        similar_text($enc($a), $enc($b), $pct);

        return $pct >= 85;
    }

    /**
     * Are these the same outlet? 1 = yes, -1 = no, 0 = cannot tell.
     *
     * The name decides. The same name, or one corrected (a typo, "M/s"
     * added, the town put after it) is the same outlet; names that share
     * no telling word are two outlets. In between, a different territory
     * settles it.
     *
     * $exact asks for more: every telling word of BOTH names must agree.
     * Used where a wrong "yes" would tie two records together for good.
     */
    private static function samePlace(string $locA, string $terrA, string $locB, string $terrB, bool $exact = false): int
    {
        if (compare_key($locA) === '' || compare_key($locB) === '') {
            return 0;
        }
        if (compare_key($locA) === compare_key($locB)) {
            return 1;
        }
        $a = self::placeWords($locA);
        $b = self::placeWords($locB);
        if (count($a) > count($b)) {
            [$a, $b] = [$b, $a];
        }
        $found = 0;
        foreach ($a as $w) {
            foreach ($b as $x) {
                if (self::wordAlike($w, $x)) { $found++; continue 2; }
            }
        }
        $ta = compare_key($terrA);
        $tb = compare_key($terrB);
        $elsewhere = $ta !== '' && $tb !== '' && $ta !== $tb;

        if ($a && $found === count($a)) {
            if ($exact) {
                return count($a) === count($b) ? 1 : 0;
            }
            /* "Bismillah Traders" in Savar and "Bismillah Hardware" in
               Cumilla share their one telling word and nothing else. */
            return $elsewhere && count($a) < count($b) ? 0 : ($elsewhere && count($a) === 1 ? 0 : 1);
        }
        if ($found === 0) {
            return -1;
        }
        /* Some words shared, not all ("Rahim Store, Savar" and "Karim
           Store, Savar"): another territory, or half the name or less in
           common, is another outlet. */
        if ($elsewhere) {
            return -1;
        }

        return $found <= 0.5 * count($a) ? -1 : 0;
    }

    /** samePlace() for the other services: outlet names only, every telling word agreeing. */
    public static function sameOutlet(string $a, string $b): int
    {
        return self::samePlace($a, '', $b, '', true);
    }

    /** assetPlace() for the other services. */
    public static function placeOf(string $assetName): string
    {
        return self::assetPlace($assetName);
    }

    /**
     * The activity head the work on a standing asset is filed under --
     * the same head the activity importer gives a row of that asset
     * type, so a sign entered from either page lands under one head.
     * Returns the activity type id, or null when the unit has none.
     */
    public static function headForAssetType(string $assetTypeName): ?int
    {
        $types  = self::indexBy(CementSheetMasterService::activityTypes(), 'code');
        $byName = self::indexBy(CementSheetMasterService::activityTypes(), 'name', true);
        $key    = compare_key($assetTypeName);
        $id     = static fn(?string $code): ?int => $code !== null && isset($types[$code]) ? (int)$types[$code]['id'] : null;

        /* 1. What a row saying "Asset Type: Shop Sign" is filed under. */
        foreach (self::SUBTYPE_MAP as $needle => $code) {
            if ($key === $needle || str_contains($key, $needle)) {
                if ($hit = $id(self::unitHead($code, $types, $byName))) {
                    return $hit;
                }
            }
        }
        /* 2. A head of this unit named after the same kind of asset
              ("Shop Sign", "Billboard — production & install"). */
        $want = self::assetTypeCode($assetTypeName);
        $best = null;
        foreach ($types as $code => $t) {
            if (in_array($t['category'] ?? '', ['DIGITAL', 'MEDIA'], true)) {
                continue;
            }
            $name = compare_key((string)$t['name']);
            if ($name === $key) {
                return (int)$t['id'];
            }
            if ($best === null && $want !== null && self::assetTypeCode((string)$t['name']) === $want) {
                $best = (int)$t['id'];
            }
        }
        if ($best !== null) {
            return $best;
        }
        /* 3. The unit's general head for installing assets, then the head
              its POSM & OOH sheet is filed under. */
        if ($hit = $id(self::unitHead('AST_INSTALL', $types, $byName))) {
            return $hit;
        }
        foreach (['POSM & OOH', 'OOH'] as $tab) {
            if ($hit = $id(self::sheetHead($tab, $types, $byName))) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * Is the place what a row of this file IS, or only where it happens?
     *
     * A shop sign is its outlet: another outlet is another sign. A
     * seminar's venue is a detail of the event: a plan uploaded with
     * "Venue: TBD" and again with the real venues is the same plan,
     * corrected, and reading its rows as "other places" would load every
     * seminar twice. So telling lists apart by place is kept to files of
     * outlet-based items -- an "Asset Type" column, or a place column
     * headed Outlet, Shop, Dealer or Site.
     */
    private static bool $placeIsIdentity = false;

    private static function outletFile(array $rows): bool
    {
        $first = (array)($rows[array_key_first($rows)] ?? []);
        foreach (array_keys($first) as $header) {
            $h = compare_key(rtrim((string)$header, ' *'));
            $mapped = self::$map[$header] ?? null;
            if ($h === 'asset type' || $h === 'posm id' || $h === 'ooh id') {
                return true;
            }
            $isPlace = $mapped === 'location'
                || ($mapped === null && in_array($h, array_map('compare_key', self::H['location']), true));
            if ($isPlace && preg_match('/outlet|shop|dealer|retailer|site\b/', $h) && !str_contains($h, 'venue')) {
                return true;
            }
        }

        return false;
    }

    /** A list most of whose shared IDs are other outlets is another file's list. */
    private static function isOtherList(int $hits, int $same, int $diff): bool
    {
        return $hits > 0 && $diff >= max(1, 0.5 * $hits) && $same < 0.3 * $hits;
    }

    /** A tab name no list of this unit uses yet: "<tab> · <file>", then "<tab> · <file> (2)" ... */
    private static function freeListName(string $sheet, ?string $own, string $table = 'activities'): string
    {
        $base = $own ?? mb_substr($sheet . ' · list of ' . date('d M Y'), 0, 120);
        /* Deleted rows count: an asset is matched by tab + ID even when
           deleted, so a reused name would bring a removed list back. */
        $used = Database::pdo()->prepare("SELECT 1 FROM $table WHERE sbu_id = ? AND source_sheet = ? LIMIT 1");
        for ($i = 1; $i < 200; $i++) {
            $name = $i === 1 ? $base : mb_substr($base, 0, 113) . ' (' . $i . ')';
            $used->execute([Sbu::id(), $name]);
            if (!$used->fetchColumn()) {
                return $name;
            }
        }

        return mb_substr($base, 0, 100) . ' ' . date('His');
    }

    /**
     * The same question for a file of current-template IDs
     * (POSM-2610K7QX-0001). Such an ID is unique to one DOWNLOAD of the
     * template -- but one download is often filled, saved, copied and
     * filled again for the next list, and then two files carry it.
     */
    private static function settleListIds(string $sheet, ?string $own): string
    {
        $groups = [];
        foreach (self::$listIdRows as $lid => $found) {
            [$loc, $terr] = self::$listPlaces[$lid] ?? ['', ''];
            foreach ($found as $r) {
                $g = &$groups[$r['sheet']];
                $g ??= ['hits' => 0, 'same' => 0, 'diff' => 0];
                $g['hits']++;
                $v = self::samePlace($loc, $terr, $r['location'], $r['territory']);
                if ($v > 0) $g['same']++;
                if ($v < 0) $g['diff']++;
                unset($g);
            }
        }

        $settled = self::settledList($sheet);
        $inList  = static fn(string $name, string $list): bool => $name === $list || str_starts_with($name, $list . ' · ');

        $others = self::$placeIsIdentity
            ? array_filter($groups, static fn(array $g): bool => self::isOtherList($g['hits'], $g['same'], $g['diff']))
            : [];
        /* Filed as a list of its own (the preview of the whole file said
           so): every other tab holding these IDs is somebody else's. */
        $apart = $settled !== null && $settled !== $sheet;
        $foreign = static fn(string $name): bool => isset($others[$name]) || ($apart && !$inList($name, $settled));
        self::$otherLists = array_values(array_filter(array_map('strval', array_keys($groups)), $foreign));

        if (!$others && !$apart) {
            return $settled ?? $sheet;          /* one list, as it always was */
        }

        /* A row of this file is never an earlier version of a row of another list. */
        self::$listIdHits = [];
        foreach (self::$listIdRows as $lid => $found) {
            [$loc, $terr] = self::$listPlaces[$lid] ?? ['', ''];
            $pick = null;
            foreach ($found as $r) {
                if ($foreign((string)$r['sheet'])) {
                    continue;
                }
                $v = self::samePlace($loc, $terr, $r['location'], $r['territory']);
                if ($v < 0 && !$apart) {
                    continue;
                }
                if ($pick === null || ($v > 0 && !$pick['same'])) {
                    $pick = ['id' => $r['id'], 'sheet' => $r['sheet'], 'same' => $v > 0];
                }
            }
            if ($pick) {
                self::$listIdHits[$lid] = ['id' => $pick['id'], 'sheet' => $pick['sheet']];
            }
        }

        /* The whole file was judged once, by the preview. A piece of a big
           upload, or the few rows corrected after it, is filed where the
           file was. */
        if ($settled !== null) {
            if ($apart) {
                self::$listInfo = ['tab' => $sheet, 'name' => $settled, 'other_records' => 0,
                    'shared_ids' => 0, 'file' => self::$fileName, 'places' => true];
            }
            return $settled;
        }

        /* Loaded before as its own list -- some of its outlets are there to
           prove it: new rows join it. */
        $mine = array_filter(array_diff_key($groups, $others), static fn(array $g): bool => $g['same'] > 0);
        if ($mine) {
            uasort($mine, static fn(array $x, array $y): int => [$y['same'], $y['hits']] <=> [$x['same'], $x['hits']]);
            return (string)array_key_first($mine);
        }

        /* Nothing here is this file's: hits on undecided tabs are not trusted either. */
        self::$listIdHits = [];
        self::$otherLists = array_map('strval', array_keys($groups));

        $name  = self::freeListName($sheet, $own);
        $first = array_key_first($others);
        self::$listInfo = ['tab' => (string)$first, 'name' => $name, 'other_records' => (int)$others[$first]['hits'],
            'shared_ids' => (int)$others[$first]['hits'], 'file' => self::$fileName, 'places' => true];

        return $name;
    }

    /* ============================================================
       THE SAME FILE, UPLOADED AGAIN

       "When we upload the same Excel sheet again, any change on those
       rows must be an update." Before this, a row was only recognised
       by sheet + ID + PLANNED DATE, so a corrected date -- or a brand
       prefix added to the sheet name -- made every such row a NEW
       activity: the Dura Roof calendar re-uploaded on 27 Sep created
       85 copies, and batches 135/139 held 98 rows back as duplicates.

       Now, before anything else, the file is compared with the rows
       earlier uploads of the SAME FILE (same name, ignoring "(1)" and
       " - Copy") put on the register. When most of its IDs land on
       those rows and they are the same records (same region or same
       date), the file is a new version: each ID updates the record it
       made last time -- planned date, region, costs and all -- and the
       rows no longer in the file are offered for removal.

       A different file that happens to reuse the template's IDs (every
       template starts again at 001) is not a new version and is loaded
       exactly as before.
    ============================================================ */

    private static ?string $fileName = null;

    /** Row index in the posted file => the register row it updates. */
    private static array $versionByRow = [];

    /** Live activity ids the earlier uploads of this file own. */
    private static array $versionOwned = [];

    /** What the page is told: which upload this is a new version of. */
    private static ?array $versionInfo = null;

    /** Set when this file is filed as its own list next to another one on the same tab. */
    private static ?array $listInfo = null;

    /** Records earlier parts of this same upload already wrote (a big file is sent in pieces). */
    private static array $writtenBefore = [];

    public static function useWrittenBefore(array $ids): void
    {
        self::$writtenBefore = array_values(array_filter(array_map('intval', $ids)));
    }

    /* "Also add these rows to the asset register" on an activity import. */
    private static bool $alsoAsset = false;
    private static ?int $alsoAssetType = null;

    public static function useAlsoAsset(bool $on, mixed $assetTypeId = null): void
    {
        self::$alsoAsset     = $on;
        self::$alsoAssetType = $on ? Validator::optionalId($assetTypeId) : null;
    }

    /**
     * The list name the preview of the WHOLE file settled on, sent back
     * with each piece of a big upload. A piece judged alone would see the
     * rows the first piece wrote, find the name taken, and start a second
     * list half way down the file.
     */
    private static ?string $listName = null;

    public static function useListName(mixed $name): void
    {
        $name = is_string($name) ? trim($name) : '';
        self::$listName = $name !== '' && mb_strlen($name) <= 120 ? $name : null;
    }

    /** The settled list name, when it is this tab or a list of this tab. */
    private static function settledList(string $sheet): ?string
    {
        return self::$listName !== null && (self::$listName === $sheet || str_starts_with(self::$listName, $sheet . ' · '))
            ? self::$listName : null;
    }

    /* "Also add these rows to the activity register" on an asset import. */
    private static bool $alsoActivity = false;
    private static ?int $alsoActivityType = null;

    public static function useAlsoActivity(bool $on, mixed $activityTypeId = null): void
    {
        self::$alsoActivity     = $on;
        self::$alsoActivityType = $on ? Validator::optionalId($activityTypeId) : null;
    }

    /**
     * The row -> record pairs the preview worked out for the whole file.
     * A big file is written in pieces; deciding "is this a new version?"
     * again on each piece would judge 500 rows instead of the file, so
     * the pieces reuse the preview's answer. Null: not sent.
     */
    private static ?array $versionPairs = null;

    public static function useVersionPairs(mixed $pairs): void
    {
        self::$versionPairs = is_array($pairs) ? $pairs : null;
    }

    public static function useFileName(?string $name): void
    {
        $name = trim((string)$name);
        self::$fileName = $name !== '' && strtolower($name) !== 'pasted' ? $name : null;
    }

    /** "ACSL Carpenter Seminar New Tamplate (1).xlsx" and "...Tamplate.xlsx" are one file. */
    public static function fileFamily(string $name): string
    {
        $n = strtolower(trim($name));
        $n = (string)preg_replace('/\.(xlsx|xlsm|xls|csv|tsv)$/', '', $n);
        do {
            $before = $n;
            $n = (string)preg_replace('/\s*(\(\d+\)|-\s*copy(\s*\(\d+\))?|copy of\s*)\s*$/', '', $n);
            $n = (string)preg_replace('/^copy of\s+/', '', $n);
        } while ($n !== $before);

        return trim((string)preg_replace('/[^a-z0-9]+/', ' ', $n));
    }

    /** The tab name without a brand prefix: "Anwar Dura Roof · Digital Content Calendar" -> "digital content calendar". */
    private static function baseSheet(string $sheet): string
    {
        $parts = explode('·', $sheet);
        return compare_key(trim((string)end($parts)));
    }

    /**
     * Was a row filed under this tab? "Digital Content Calendar · Anwar
     * Cement Sheet Media Buying" is the Digital Content Calendar tab, filed
     * as the list of one file. Compared on the last part only, a file whose
     * list carries its own name never matched its earlier uploads, so every
     * new version of it was read as a new file.
     */
    private static function sameTab(string $filed, string $base): bool
    {
        if (self::baseSheet($filed) === $base) {
            return true;
        }
        foreach (explode('·', $filed) as $part) {
            if ($base !== '' && compare_key(trim($part)) === $base) {
                return true;
            }
        }

        return false;
    }

    /**
     * Decide whether this file is a new version of one uploaded before,
     * and if so which register row each of its rows updates.
     */
    private static function buildVersionMap(string $sheet, array $rows): void
    {
        self::$versionByRow = [];
        self::$versionOwned = [];
        self::$versionInfo  = null;

        /*
         * Another line's records are never an earlier version of this file.
         * Template IDs restart at DIG-001 for Cement Sheet and for Dura Roof
         * alike, so a Cement Sheet upload saved under the name of an earlier
         * Dura Roof upload paired its rows with Dura Roof's records and
         * moved them to Cement Sheet.
         */
        $label = self::$fileName !== null ? self::listLabel(self::$fileName) : '';
        $rowLine = self::lineFor((self::settledList($sheet) ?? $sheet) . ($label !== '' ? ' · ' . $label : ''));
        $lineOk = $rowLine === null ? '' : ' AND (line_id IS NULL OR line_id = ' . (int)$rowLine . ')';

        if (self::$versionPairs !== null) {
            /* Only live activities of this unit (and this line) can be named. */
            $ids = array_values(array_unique(array_filter(array_map('intval', self::$versionPairs))));
            $ok  = [];
            if ($ids) {
                $st = Database::pdo()->prepare(
                    'SELECT id FROM activities WHERE sbu_id = ? AND deleted_at IS NULL' . $lineOk . ' AND id IN ('
                    . implode(',', $ids) . ')'
                );
                $st->execute([Sbu::id()]);
                $ok = array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
            }
            foreach (array_keys($rows) as $index) {
                $no = (int)(self::$rowNumbers[$index] ?? ($index + 2));
                $id = (int)(self::$versionPairs[$no] ?? self::$versionPairs[(string)$no] ?? 0);
                if ($id && isset($ok[$id])) {
                    self::$versionByRow[$index] = $id;
                }
            }
            if (self::$versionByRow) {
                self::$versionInfo = ['file' => (string)self::$fileName, 'uploaded' => '', 'uploads' => 0,
                    'matched' => count(self::$versionByRow), 'rows' => count($rows), 'from_preview' => true];
            }
            return;
        }

        if (self::$fileName === null) {
            return;
        }

        $family = self::fileFamily(self::$fileName);
        if ($family === '') {
            return;
        }

        $pdo = Database::pdo();

        $stmt = $pdo->prepare(
            "SELECT id, file_name, created_at FROM import_batches
              WHERE sbu_id = ? AND target_entity = 'activity' AND file_name IS NOT NULL
              ORDER BY id DESC LIMIT 1000"
        );
        $stmt->execute([Sbu::id()]);

        $batches = [];
        foreach ($stmt->fetchAll() as $b) {
            if (self::fileFamily((string)$b['file_name']) === $family) {
                $batches[(int)$b['id']] = $b;
            }
        }
        if (!$batches) {
            return;
        }

        $in = implode(',', array_map('intval', array_keys($batches)));
        $base = self::baseSheet($sheet);

        /* What each earlier upload of this file loaded, newest upload first. */
        $loaded = $pdo->query(
            "SELECT r.batch_id, r.source_sheet, r.row_no, r.target_id,
                    JSON_UNQUOTE(JSON_EXTRACT(r.staged, '$.legacy_id')) AS lid
               FROM import_rows r
              WHERE r.batch_id IN ($in) AND r.status = 'LOADED' AND r.target_id IS NOT NULL
              ORDER BY r.batch_id DESC, r.row_no"
        )->fetchAll();

        $loaded = array_values(array_filter($loaded, fn(array $r): bool =>
            self::sameTab((string)$r['source_sheet'], $base)));
        if (!$loaded) {
            return;
        }

        $ids = array_values(array_unique(array_map(fn($r) => (int)$r['target_id'], $loaded)));

        /* Only rows whose LATEST load came from this file belong to it: a
           row another file has since taken over is that file's now. */
        $owner = [];
        $idList = implode(',', $ids);
        foreach ($pdo->query(
            "SELECT r.target_id, MAX(r.batch_id) AS last_batch
               FROM import_rows r JOIN import_batches b ON b.id = r.batch_id AND b.target_entity = 'activity'
              WHERE r.target_id IN ($idList) AND r.status = 'LOADED'
              GROUP BY r.target_id"
        )->fetchAll() as $o) {
            $owner[(int)$o['target_id']] = (int)$o['last_batch'];
        }

        $live = [];
        $stmt = $pdo->prepare(
            "SELECT a.id, a.activity_code, a.planned_date, a.division_id, d.name AS division_name,
                    a.location, t.name AS territory
               FROM activities a LEFT JOIN divisions d ON d.id = a.division_id
               LEFT JOIN territories t ON t.id = a.territory_id
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL" . str_replace('line_id', 'a.line_id', $lineOk) . " AND a.id IN ($idList)"
        );
        $stmt->execute([Sbu::id()]);
        foreach ($stmt->fetchAll() as $a) {
            if (isset($batches[$owner[(int)$a['id']] ?? 0])) {
                $live[(int)$a['id']] = $a;
            }
        }
        if (!$live) {
            return;
        }

        /* Legacy id => live rows, from the newest upload that carried that id. */
        $byId = [];
        $firstBatch = [];
        foreach ($loaded as $r) {
            $lid = trim((string)$r['lid']);
            $tid = (int)$r['target_id'];
            if ($lid === '' || $lid === 'null' || !isset($live[$tid])) {
                continue;
            }
            $firstBatch[$lid] ??= (int)$r['batch_id'];
            if ($firstBatch[$lid] !== (int)$r['batch_id']) {
                continue;
            }
            if (!in_array($tid, $byId[$lid] ?? [], true)) {
                $byId[$lid][] = $tid;
            }
        }

        /* Pair the file's rows with those records, in order. */
        $withId = 0;
        $pairs  = [];
        $similar = 0;
        $samePlace = 0;
        $elsewhere = 0;
        $used = [];
        foreach ($rows as $index => $raw) {
            $r   = norm_row((array)$raw);
            $lid = self::get($r, 'legacy_id', self::H['legacy_id']);
            if ($lid === '') {
                continue;
            }
            $withId++;
            foreach ($byId[$lid] ?? [] as $tid) {
                if (isset($used[$tid])) {
                    continue;
                }
                $a  = $live[$tid];
                $pd = self::parseDate(self::get($r, 'planned_date', self::H['planned_date']));
                $dv = self::get($r, 'division_name', self::H['division_name']);

                /* The same ID in another region is another list's record
                   (template IDs restart at 001 in every file), never this row. */
                if ($dv !== '' && $a['division_name'] !== null
                    && compare_key($dv) !== compare_key((string)$a['division_name'])) {
                    continue;
                }
                $used[$tid] = true;
                $pairs[$index] = $tid;

                if (($pd && $pd === $a['planned_date'])
                    || ($dv !== '' && $a['division_name'] !== null && compare_key($dv) === compare_key((string)$a['division_name']))
                    || ($dv === '' && $a['division_id'] === null)) {
                    $similar++;
                }
                $place = self::samePlace(
                    self::get($r, 'location', self::H['location']),
                    self::get($r, 'territory_name', self::H['territory_name']),
                    (string)$a['location'], (string)$a['territory']
                );
                if ($place > 0) $samePlace++;
                if ($place < 0) $elsewhere++;
                break;
            }
        }

        $matched = count($pairs);

        /* A new version: most of its IDs are rows this file made, and
           most of those are recognisably the same records. */
        if ($withId === 0 || $matched < max(1, (int)ceil($withId * 0.5)) || $similar < (int)ceil($matched * 0.5)) {
            return;
        }
        /* The same file name and the same IDs, but other outlets: a second
           list saved under the first one's name, not a correction of it. */
        if (self::$placeIsIdentity && self::isOtherList($matched, $samePlace, $elsewhere)) {
            return;
        }

        self::$versionByRow = $pairs;

        /* The rows "this file" owns, for the not-in-the-file-any-more
           list: only those last written by the same uploads this version
           matched. Another upload that merely shares the file name (two
           people filling the same template) is left alone. */
        $lineage = [];
        foreach ($pairs as $tid) {
            $lineage[$owner[$tid] ?? 0] = true;
        }
        self::$versionOwned = [];
        foreach (array_keys($live) as $tid) {
            if (isset($lineage[$owner[$tid] ?? -1])) {
                self::$versionOwned[$tid] = true;
            }
        }

        $last = $batches[max(array_keys($batches))];
        self::$versionInfo = [
            'file'      => (string)$last['file_name'],
            'uploaded'  => (string)$last['created_at'],
            'uploads'   => count($batches),
            'matched'   => $matched,
            'rows'      => count($rows),
        ];
    }

    /** The register row a staged row updates as part of a new version of its file, or 0. */
    private static function versionTarget(array $s): int
    {
        $id = (int)($s['version_of'] ?? 0);
        return $id > 0 && !self::alreadyTouched('activity', $id) ? $id : 0;
    }

    public static function useBrand(?string $brand): void
    {
        $brand = trim((string)$brand);
        self::$brand = $brand !== '' && compare_key($brand) !== compare_key(Sbu::name()) ? $brand : null;
    }

    public static function useRemoveMissing(bool $on): void
    {
        self::$removeMissing = $on;
    }

    /** The product line (Cement Sheet / Dura Roof) this whole upload belongs to. */
    private static ?int $lineId = null;

    /**
     * One file is one line's records. Required in a unit with lines --
     * the upload is refused before a row is read when it is missing --
     * and NULL in any other unit.
     */
    public static function useLine(mixed $line): void
    {
        self::$lineId = CementSheetProductLine::forWrite($line, 'upload');
    }

    public static function lineId(): ?int
    {
        return self::$lineId;
    }

    /**
     * The line one row belongs to. A list whose own name says which line
     * it is -- "Digital Content Calendar · Anwar Dura Roof Sheet Media
     * Buying", "Cement Sheet · POSM" -- is filed under that line whatever
     * the upload's line is set to. One workbook carrying both brands'
     * lists, uploaded as Cement Sheet, filed all 125 Dura Roof buys under
     * Cement Sheet and the Dura Roof view went to zero. When the list
     * names no line, the item itself may ("Anwar Dura Roof Four Fold
     * Brochure" on a tab called just "POSM & OOH"). Naming none, or
     * both, takes the upload's line as before.
     */
    private static function lineFor(?string $sourceSheet, ?string $item = null): ?int
    {
        if (self::$lineId === null) {
            return null;
        }

        return self::namedLine((string)$sourceSheet)
            ?? ($item !== null && trim($item) !== '' ? self::namedLine($item) : null)
            ?? self::$lineId;
    }

    /** The one line this text names, or null when it names none or more than one. */
    private static function namedLine(string $text): ?int
    {
        $text = ' ' . self::lineWords($text) . ' ';
        $hits = [];
        foreach (CementSheetProductLine::all(Sbu::id()) as $line) {
            foreach ([(string)($line['short_name'] ?? ''), (string)($line['name'] ?? ''), str_replace('_', ' ', (string)$line['code'])] as $label) {
                $w = self::lineWords($label);
                if ($w !== '' && str_contains($text, ' ' . $w . ' ')) {
                    $hits[(int)$line['id']] = true;
                    break;
                }
            }
        }

        return count($hits) === 1 ? (int)array_key_first($hits) : null;
    }

    /** "Anwar Dura Roof-Sheet  Media" -> "anwar dura roof sheet media" */
    private static function lineWords(string $s): string
    {
        $s = (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s, 'UTF-8'));
        return trim((string)preg_replace('/\s+/', ' ', $s));
    }

    /**
     * File an existing record under its line (lineFor(), else this
     * upload's line). Kept apart from the main UPDATE so its "did
     * anything change" test still means what it says -- but a record
     * that only moved line IS a change.
     */
    private static function stampLine(PDO $pdo, string $table, int $id, ?int $line = null): void
    {
        $line ??= self::$lineId;
        if ($line === null) {
            return;
        }

        $st = $pdo->prepare("UPDATE {$table} SET line_id = ? WHERE id = ? AND sbu_id = ? AND (line_id IS NULL OR line_id <> ?)");
        $st->execute([$line, $id, Sbu::id(), $line]);

        if ($st->rowCount() > 0 && self::$lastAction === 'UNCHANGED') {
            self::$lastAction = 'UPDATED';
        }
    }

    /** The source label a sheet is filed under: the tab, prefixed by the brand when there is one. */
    private static function sourceLabel(string $sheet): string
    {
        if (self::$brand === null || str_contains($sheet, ' · ')) {
            return $sheet;
        }

        return self::$brand . ' · ' . $sheet;
    }

    public static function useRowNumbers(array $numbers): void
    {
        self::$rowNumbers = array_values(array_map('intval', $numbers));
    }

    private static function duplicateAllowed(int $rowNumber): bool
    {
        return self::$allowDuplicates || isset(self::$allowRows[$rowNumber]);
    }

    /**
     * Which register fields this file actually has a column for.
     *
     * A re-import used to overwrite EVERY column of a matched record
     * with whatever the file said -- and a file with no Territory
     * column says NULL. Exporting the register, fixing one figure and
     * uploading it again blanked territory, venue, segment and title
     * on every row it touched. Now a field the file never carries is
     * left as it was. Keyed by staged field name.
     */
    private static array $present = [];

    /** Territories this run has already created, so 50 rows naming the same new place create one. */
    private static array $createdTerritories = [];

    /**
     * Work out, from the file's header row, which staged fields it can
     * speak for. A header counts when it is mapped to the field, or when
     * it matches one of the field's aliases and the map does not send it
     * somewhere else.
     */
    private static function detectPresent(array $firstRaw, array $aliasSets): void
    {
        $headers = [];
        foreach (array_keys($firstRaw) as $h) {
            $headers[norm_key((string)$h)] = (string)$h;
        }

        $present = [];

        /*
         * The import screen's column map names fields the way the register
         * does (planned_quantity), the alias lists the short way
         * (planned_qty). Without this a mapped "Installed Qty" column was
         * never counted as present, so re-uploading a file updated the
         * status and dates of every record but never its quantities.
         */
        $asMapped = ['type_code' => 'activity_type_code', 'planned_qty' => 'planned_quantity',
                     'initiated_qty' => 'initiated_quantity', 'actual_qty' => 'actual_quantity'];

        foreach ($aliasSets as $field => $aliases) {
            $mapField = $asMapped[$field] ?? $field;

            if (self::$map) {
                foreach (self::$map as $column => $mapped) {
                    if (($mapped === $mapField || $mapped === $field) && isset($headers[norm_key((string)$column)])) {
                        $present[$field] = true;
                        continue 2;
                    }
                }
            }

            foreach ($aliases as $alias) {
                if (self::$map && array_key_exists($alias, self::$map)) {
                    continue;
                }
                if (isset($headers[norm_key($alias)])) {
                    $present[$field] = true;
                    continue 2;
                }
            }
        }

        self::$present = $present;
    }

    /** Was there a column for this field anywhere in the file? */
    private static function has(string $field): bool
    {
        return isset(self::$present[$field]);
    }

    /**
     * A territory for an imported row -- found, linked, or to be created.
     *
     * Before this, an unrecognised territory name resolved to NULL and
     * the row loaded without one, silently. Anwar Cement's and Ispat's
     * seminars were imported before their territory lists existed, so
     * every one of them lost its territory that way, and the
     * Effectiveness page could only measure them across the whole
     * division.
     *
     * Order:
     *   1. exact name or a confirmed alias (ResolveService)
     *   2. the closest existing spelling IN THE SAME DIVISION, 85%+,
     *      linked and remembered as an alias
     *   3. otherwise the territory is created under the row's division
     *      at commit time -- a territory is only a name under a
     *      division, and the sales-base mapper already creates them the
     *      same way. It is reported on the row, never done quietly.
     *
     * Returns [territory_id|null, create|null, warning|null].
     */
    private static function resolveTerritory(string $raw, ?int $divisionId, ?string $divisionName): array
    {
        $raw = clean_text($raw);

        if ($raw === '') {
            return [null, null, null];
        }

        $r = CementSheetResolveService::resolve('TERRITORY', $raw);

        if ($r['id']) {
            return [(int)$r['id'], null, null];
        }

        /* Territories created earlier in this same run. */
        $runKey = compare_key($raw) . '|' . (int)$divisionId;
        if (isset(self::$createdTerritories[$runKey])) {
            return [self::$createdTerritories[$runKey], null, null];
        }

        if ($divisionId) {
            $c = CementSheetResolveService::nearest(
                'TERRITORY',
                $raw,
                fn(int $id): bool => self::territoryDivision($id) === $divisionId
            );

            if ($c) {
                return [(int)$c['id'], null,
                    "Territory \"$raw\" read as \"{$c['name']}\" (" . round((float)$c['score'] * 100)
                    . '% match, same division). The spelling is remembered.'];
            }

            return [null, ['name' => $raw, 'division_id' => $divisionId],
                "Territory \"$raw\" is not on the list; it will be added under "
                . ($divisionName ?: 'this division') . '.'];
        }

        return [null, null,
            "Territory \"$raw\" is not on the list and the row names no region to file it under, "
            . 'so it is loaded without a territory.'];
    }

    /** Vendors / channels this run has already created. */
    private static array $createdVendors = [];

    /**
     * A vendor, agency or media channel for an imported row.
     *
     * It resolved to NULL whenever the name was not already on the
     * vendor list, and the name was then thrown away -- which on a media
     * sheet is the most important column: WHICH channel the money went
     * to. Now an exact name or confirmed alias links; a spelling within
     * a letter or two of an existing vendor links and is remembered;
     * anything else is added to the vendor list at commit, and the row
     * says so.
     *
     * Returns [vendor_id|null, create|null, note|null].
     */
    private static function resolveVendor(string $raw): array
    {
        $raw = clean_text($raw);

        if ($raw === '') {
            return [null, null, null];
        }

        $r = CementSheetResolveService::resolve('VENDOR', $raw);
        if ($r['id']) {
            return [(int)$r['id'], null, null];
        }

        $key = compare_key($raw);
        if (isset(self::$createdVendors[$key])) {
            return [self::$createdVendors[$key], null, null];
        }

        if ($c = CementSheetResolveService::nearest('VENDOR', $raw)) {
            return [(int)$c['id'], null, "Vendor / channel \"$raw\" read as \"{$c['name']}\" ("
                . round((float)$c['score'] * 100) . '% match). The spelling is remembered.'];
        }

        return [null, ['name' => $raw], "Vendor / channel \"$raw\" is new; it will be added to the vendor list."];
    }

    private static function createVendorFor(array $create): int
    {
        $key = compare_key((string)$create['name']);

        if (isset(self::$createdVendors[$key])) {
            return self::$createdVendors[$key];
        }

        $r = CementSheetResolveService::resolve('VENDOR', (string)$create['name']);
        if ($r['id']) {
            return self::$createdVendors[$key] = (int)$r['id'];
        }

        $id = CementSheetMasterService::createVendor(['name' => $create['name']]);
        CementSheetResolveService::forgetMaster();

        return self::$createdVendors[$key] = $id;
    }

    private static array $territoryDivisionCache = [];

    private static function territoryDivision(int $territoryId): ?int
    {
        if (!array_key_exists($territoryId, self::$territoryDivisionCache)) {
            $stmt = Database::pdo()->prepare('SELECT division_id FROM territories WHERE id = ? AND sbu_id = ?');
            $stmt->execute([$territoryId, Sbu::id()]);
            $v = $stmt->fetchColumn();
            self::$territoryDivisionCache[$territoryId] = $v === false || $v === null ? null : (int)$v;
        }

        return self::$territoryDivisionCache[$territoryId];
    }

    /**
     * Create a territory a row asked for (see resolveTerritory), inside
     * the commit transaction, remembering the spelling as an alias so
     * the next file resolves it without asking.
     */
    private static function createTerritoryFor(array $create): int
    {
        $key = compare_key((string)$create['name']) . '|' . (int)$create['division_id'];

        if (isset(self::$createdTerritories[$key])) {
            return self::$createdTerritories[$key];
        }

        /* Somebody may have added it between preview and commit. */
        $r = CementSheetResolveService::resolve('TERRITORY', (string)$create['name']);
        if ($r['id']) {
            return self::$createdTerritories[$key] = (int)$r['id'];
        }

        $id = CementSheetMasterService::createTerritory([
            'name'        => $create['name'],
            'division_id' => $create['division_id'],
        ]);

        CementSheetResolveService::forgetMaster();
        CementSheetResolveService::confirm('TERRITORY', (string)$create['name'], $id, 1.0);

        Audit::log('TERRITORY_CREATE_IMPORT', 'territory', $id, [
            'name' => $create['name'], 'division_id' => $create['division_id'],
        ]);

        return self::$createdTerritories[$key] = $id;
    }

    /**
     * Is there already a live activity that is, by content, this row?
     *
     * Same head, region, territory, planned date, planned quantity,
     * planned cost, actual cost and title -- but a different identity
     * (another sheet name or source ID, or a typed-in record). Returns
     * its code, or null.
     */
    private static function duplicateOf(array $s): ?array
    {
        if (!$s['activity_type_id'] || !$s['planned_date'] || !empty($s['vendor_create'])) {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            'SELECT id, activity_code, source_sheet, legacy_id
               FROM activities
              WHERE sbu_id = ? AND deleted_at IS NULL
                AND activity_type_id = ?
                AND planned_date = ?
                AND COALESCE(division_id, 0)  = ?
                AND COALESCE(territory_id, 0) = ?
                AND COALESCE(planned_quantity, -1) = ?
                AND COALESCE(planned_cost, -1)     = ?
                AND COALESCE(actual_cost, -1)      = ?
                AND COALESCE(title, "")            = ?
                AND COALESCE(campaign, "")         = ?
                AND COALESCE(vendor_id, 0)         = ?
                AND COALESCE(platform, "")         = ?
                AND COALESCE(content_type, "")     = ?
                AND COALESCE(topic, "")            = ?
                AND COALESCE(boost_amount, -1)     = ?
                AND COALESCE(location, "")         = ?
                AND NOT (source_sheet = ? AND COALESCE(legacy_id, "") = ?)
              ORDER BY id LIMIT 1'
        );
        $stmt->execute([
            Sbu::id(), $s['activity_type_id'], $s['planned_date'],
            (int)($s['division_id'] ?? 0), (int)($s['territory_id'] ?? 0),
            $s['planned_quantity'] ?? -1, $s['planned_cost'] ?? -1, $s['actual_cost'] ?? -1,
            (string)($s['title'] ?? ''),
            (string)($s['campaign'] ?? ''),
            (int)($s['vendor_id'] ?? 0),
            (string)($s['platform'] ?? ''),
            (string)($s['content_type'] ?? ''),
            (string)($s['topic'] ?? ''),
            $s['boost_amount'] ?? -1,
            (string)($s['location'] ?? ''),
            (string)$s['source_sheet'], (string)($s['legacy_id'] ?? ''),
        ]);

        $hit = $stmt->fetch();

        if (!$hit || self::alreadyTouched('activity', (int)$hit['id'])) {
            return null;
        }

        return $hit;
    }

    /**
     * The same row, uploaded again with its ID renamed.
     *
     * Cement Sheet's Carpenter Seminar sheet was loaded as RET-001..252,
     * then again from a new template as PLB-001..385 -- the same
     * seminars, renumbered. Matching on the ID alone created all 252
     * again. Same sheet, same head, same planned date, same division,
     * same quantity and costs, and the same number at the end of the
     * ID is the same row: it is UPDATED, and its ID becomes the new one
     * so the next upload of that template matches directly.
     *
     * Returns ['id','activity_code','legacy_id'] or null.
     */
    private static function renamedMatch(array $s): ?array
    {
        if (!$s['legacy_id'] || !$s['planned_date'] || !$s['activity_type_id']
            || !preg_match('/-(\d+)$/', (string)$s['legacy_id'], $m)) {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT a.id, a.activity_code, a.legacy_id, a.location, t.name AS territory FROM activities a
               LEFT JOIN territories t ON t.id = a.territory_id
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL
                AND a.source_sheet = ? AND a.activity_type_id = ? AND a.planned_date = ?
                AND COALESCE(a.division_id, 0) = ?
                AND COALESCE(a.planned_quantity, -1) = ? AND COALESCE(a.planned_cost, -1) = ?
                AND COALESCE(a.actual_cost, -1) = ?
                AND a.legacy_id <> ?
                AND a.legacy_id REGEXP ?
              ORDER BY a.id DESC"
        );
        $stmt->execute([
            Sbu::id(), $s['source_sheet'], $s['activity_type_id'], $s['planned_date'],
            (int)($s['division_id'] ?? 0),
            $s['planned_quantity'] ?? -1, $s['planned_cost'] ?? -1, $s['actual_cost'] ?? -1,
            $s['legacy_id'],
            '-0*' . ltrim($m[1], '0') . '$',
        ]);

        foreach ($stmt->fetchAll() as $row) {
            /* A record that already has a list ID belongs to that file's list.
               Another file's row with the same number and date is another
               record, never a rename of it. (An old RET-001 record may still
               be renamed to a list ID -- that is a sheet moving to the new
               template.) */
            if (self::isListId((string)$row['legacy_id'])) {
                continue;
            }
            /* Another outlet with the same row number is another record. */
            if (self::$placeIsIdentity && self::samePlace((string)($s['location'] ?? ''), (string)($s['territory_name'] ?? ''),
                    (string)$row['location'], (string)$row['territory']) < 0) {
                continue;
            }
            if (!self::alreadyTouched('activity', (int)$row['id'])) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The same item at the same outlet, on another list.
     *
     * Cement Sheet's 69 shop signs were uploaded as planned from one file
     * and, once installed, from a copy saved as "... (Shop Sign-Completed)"
     * whose POSM IDs had renumbered. Nothing matched by ID, the file was
     * filed as a list of its own, and the 69 planned records stayed beside
     * the 69 installed ones, showing as due on every page.
     *
     * Same unit, line, head, planned date, region, territory, planned
     * quantity and outlet, on another list, not yet written by this file:
     * exactly one such record is this row. Two or more, and nothing is
     * assumed. A row without an outlet never matches this way.
     *
     * Returns ['id','activity_code','source_sheet','legacy_id'] or null.
     */
    private static function outletMatch(array $s): ?array
    {
        $loc = trim((string)($s['location'] ?? ''));
        if ($loc === '' || empty($s['legacy_id']) || !$s['activity_type_id'] || !$s['planned_date']) {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            'SELECT a.id, a.activity_code, a.source_sheet, a.legacy_id, a.location
               FROM activities a
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL
                AND a.activity_type_id = ? AND a.planned_date = ?
                AND COALESCE(a.division_id, 0) = ? AND COALESCE(a.territory_id, 0) = ?
                AND COALESCE(a.planned_quantity, -1) = ?
                AND COALESCE(a.source_sheet, "") <> ?
                AND COALESCE(a.location, "") <> ""' . self::lineClause('a')
        );
        $stmt->execute([
            Sbu::id(), $s['activity_type_id'], $s['planned_date'],
            (int)($s['division_id'] ?? 0), (int)($s['territory_id'] ?? 0),
            $s['planned_quantity'] ?? -1, (string)($s['source_sheet'] ?? ''),
        ]);

        $hits = [];
        foreach ($stmt->fetchAll() as $r) {
            if (self::alreadyTouched('activity', (int)$r['id'])
                || self::sameOutlet($loc, (string)$r['location']) <= 0) {
                continue;
            }
            unset($r['location']);
            $hits[] = $r;
        }

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Does this row already identify a live record of its own -- by
     * sheet + source ID + planned date, or by the register's own code?
     * Such a row is an update, and the duplicate test does not apply to
     * it: three identical seminars loaded last month must be allowed to
     * match themselves again, not each other.
     */
    private static function hasIdentity(array $s): bool
    {
        if (!empty($s['version_of'])) {
            return true;
        }

        if (!$s['legacy_id']) {
            return false;
        }

        $stmt = Database::pdo()->prepare(
            'SELECT 1 FROM activities
              WHERE sbu_id = ? AND deleted_at IS NULL
                AND ((source_sheet = ? AND legacy_id = ? AND planned_date = ?) OR activity_code = ?)
              LIMIT 1'
        );
        $stmt->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id'], $s['planned_date'], $s['legacy_id']]);

        return (bool)$stmt->fetchColumn() || self::renamedMatch($s) !== null
            || self::movedPlan($s) !== null || self::movedSheet($s) !== null
            || self::outletMatch($s) !== null;
    }

    /**
     * A plan whose date moved.
     *
     * The register holds PLB-104 planned for 5 Sept, not yet run; the
     * file now says PLB-104 on 10 Sept and no longer has a 5 Sept row.
     * That is the same plan on a new date -- the register row is moved,
     * not joined by a copy that leaves the old date behind as a ghost.
     * A record already executed is never moved (its date is what it was
     * judged against), a shift of more than a quarter is treated as a
     * template whose numbering started again, and any ambiguity (two
     * candidates) means no move.
     *
     * Returns ['id','activity_code','planned_date'] or null.
     */
    private static function movedPlan(array $s): ?array
    {
        if (!$s['legacy_id'] || !$s['planned_date'] || !$s['activity_type_id']) {
            return null;
        }

        /*
         * A record already executed is the same item too when it is at the
         * same outlet: Cement Sheet's shop signs were marked done, the
         * planned date was then corrected in the sheet, and every re-upload
         * loaded those rows again as new "planned" copies that showed as
         * due. Such a record is updated, and keeps its planned date.
         */
        $stmt = Database::pdo()->prepare(
            "SELECT a.id, a.activity_code, a.planned_date, b.file_name,
                    a.location, t.name AS territory, a.division_id, a.segment,
                    (a.executed_date IS NULL AND a.status = 'PLANNED') AS open_plan
               FROM activities a
               LEFT JOIN import_batches b ON b.id = a.import_batch_id
               LEFT JOIN territories t ON t.id = a.territory_id
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL
                AND a.source_sheet = ? AND a.legacy_id = ? AND a.activity_type_id = ?
                AND a.planned_date <> ?
                AND ABS(DATEDIFF(a.planned_date, ?)) <= 92"
        );
        $stmt->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id'], $s['activity_type_id'],
                        $s['planned_date'], $s['planned_date']]);

        /* The row already exists on its own date: nothing moved. */
        $exact = Database::pdo()->prepare(
            'SELECT 1 FROM activities WHERE sbu_id = ? AND deleted_at IS NULL
                AND source_sheet = ? AND legacy_id = ? AND planned_date = ? LIMIT 1'
        );
        $exact->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id'], $s['planned_date']]);
        if ($exact->fetchColumn()) {
            return null;
        }

        $hits = [];
        foreach ($stmt->fetchAll() as $row) {
            /* Still in the file on its old date: a different event. */
            if (isset(self::$fileKeys[$s['legacy_id'] . '|' . $row['planned_date']])
                || self::alreadyTouched('activity', (int)$row['id'])) {
                continue;
            }
            /*
             * Another list that happens to use the same ID: a different region,
             * a different outlet or a different item is never the same plan.
             * Template IDs restart at POSM-001 in every file, so Cement Sheet's
             * national POSM list (POSM-010 Key Ring) was read as a move of the
             * East shop-paint list's POSM-010 and written over it.
             */
            $place = self::samePlace(
                (string)($s['location'] ?? ''), (string)($s['territory_name'] ?? ''),
                (string)$row['location'], (string)$row['territory']);
            $otherRegion = $row['division_id'] !== null && !empty($s['division_id'])
                && (int)$row['division_id'] !== (int)$s['division_id'];
            $otherItem = trim((string)$row['segment']) !== '' && trim((string)($s['segment'] ?? '')) !== ''
                && compare_key((string)$row['segment']) !== compare_key((string)$s['segment']);
            if ($place < 0 || $otherRegion || $otherItem) {
                continue;
            }
            if (!(int)$row['open_plan'] && $place <= 0) {
                continue;
            }
            unset($row['location'], $row['territory'], $row['open_plan'], $row['division_id'], $row['segment']);
            $hits[] = $row;
        }

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * The same row, loaded earlier under another sheet name.
     *
     * Dura Roof's content was loaded once from a tab called "Dura Roof
     * Content Calendar" and again from a file whose tab is the template's
     * "Digital Content Calendar". Same head, same ID, same planned date,
     * same region, quantities and costs: one record, which is updated and
     * re-filed under the sheet it now arrives from. Different values, or
     * more than one candidate, and nothing is assumed.
     *
     * Returns ['id','activity_code','source_sheet'] or null.
     */
    private static function movedSheet(array $s): ?array
    {
        if (!$s['legacy_id'] || !$s['planned_date'] || !$s['activity_type_id']) {
            return null;
        }
        /* A file filed as a list of its own takes nothing from other tabs. */
        if (self::$listInfo !== null && !empty(self::$listInfo['places'])) {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            'SELECT a.id, a.activity_code, a.source_sheet, a.location, t.name AS territory FROM activities a
               LEFT JOIN territories t ON t.id = a.territory_id
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL
                AND a.legacy_id = ? AND a.planned_date = ? AND a.activity_type_id = ?
                AND COALESCE(a.source_sheet, "") <> ?
                AND COALESCE(a.division_id, 0) = ?
                AND COALESCE(a.planned_quantity, -1) = ? AND COALESCE(a.planned_cost, -1) = ?
                AND COALESCE(a.actual_cost, -1) = ?'
        );
        $stmt->execute([
            Sbu::id(), $s['legacy_id'], $s['planned_date'], $s['activity_type_id'],
            (string)$s['source_sheet'], (int)($s['division_id'] ?? 0),
            $s['planned_quantity'] ?? -1, $s['planned_cost'] ?? -1, $s['actual_cost'] ?? -1,
        ]);

        /* Never a row of another file's list, and never another outlet:
           two shop-sign lists for one month share IDs, dates, region,
           quantity and cost, and differ only in where the sign is. */
        $hits = array_values(array_filter(
            $stmt->fetchAll(),
            fn(array $r): bool => !self::alreadyTouched('activity', (int)$r['id'])
                && !in_array((string)$r['source_sheet'], self::$otherLists, true)
                && (!self::$placeIsIdentity
                    || self::samePlace((string)($s['location'] ?? ''), (string)($s['territory_name'] ?? ''),
                           (string)$r['location'], (string)$r['territory']) > 0
                    || trim((string)($s['location'] ?? '')) === '' || trim((string)$r['location']) === '')
        ));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Live rows of this sheet with a source ID that no row of the file
     * lands on. Only asked of a file that carries IDs itself.
     *
     * @return array<int,array{id:int,activity_code:string,legacy_id:string,planned_date:string,title:?string,status:string,actual_cost:?string}>
     */
    /**
     * " AND a.line_id = N" for the upload's own line. A Dura Roof file
     * says nothing about which Cement Sheet rows are missing, so the
     * "remove what the file no longer has" offer never reaches across.
     */
    private static function lineClause(string $alias = ''): string
    {
        return self::$lineId === null ? '' : ' AND ' . ($alias !== '' ? $alias . '.' : '') . 'line_id = ' . (int)self::$lineId;
    }

    private static function staleRows(string $sheet, array $staged, array $touched): array
    {
        $withIds = 0;
        $rowsIn  = 0;

        foreach ($staged as $line) {
            if ($line['status'] === 'FAILED') {
                continue;
            }
            $rowsIn++;
            if (!empty($line['staged']['legacy_id'])) {
                $withIds++;
            }
        }

        /* A file whose ID column is mostly blank (formulas saved without
           their values, a copy with the column dropped) cannot say what
           it no longer holds: nothing is offered for removal. */
        if ($withIds === 0 || $withIds < 0.8 * $rowsIn) {
            return [];
        }

        /* A file of list IDs speaks for its own list code(s) exactly: what
           carries its code and is not in the file was deleted from it. */
        $prefixes = [];
        foreach ($staged as $line) {
            $lid = (string)($line['staged']['legacy_id'] ?? '');
            if ($line['status'] !== 'FAILED' && self::isListId($lid)) {
                $prefixes[self::listPrefix($lid)] = true;
            }
        }
        if ($prefixes && count(array_filter($staged, fn($l) => $l['status'] !== 'FAILED'
                && self::isListId((string)($l['staged']['legacy_id'] ?? '')))) >= 0.8 * $rowsIn) {
            $out = [];
            foreach (array_keys($prefixes) as $pfx) {
                $stmt = Database::pdo()->prepare(
                    'SELECT id, activity_code, legacy_id, planned_date, title, status, actual_cost, source_sheet
                       FROM activities WHERE sbu_id = ? AND deleted_at IS NULL AND legacy_id LIKE ?'
                    . self::lineClause() . '
                      ORDER BY planned_date, legacy_id'
                );
                $stmt->execute([Sbu::id(), $pfx . '%']);
                foreach ($stmt->fetchAll() as $r) {
                    /* Another file's list that shares the code is not this file's to remove. */
                    $otherList = in_array((string)$r['source_sheet'], self::$otherLists, true)
                        || (self::$listInfo !== null && (string)$r['source_sheet'] !== (string)self::$listInfo['name']);
                    unset($r['source_sheet']);
                    if ($otherList) {
                        continue;
                    }
                    if (!isset($touched[(int)$r['id']])) {
                        $r['id'] = (int)$r['id'];
                        $out[] = $r;
                    }
                }
            }
            return $out;
        }

        /* Only the tab names and heads this file writes: a media plan on the
           content calendar's tab says nothing about the content posts. */
        $sheets = $types = [];
        foreach ($staged as $line) {
            if ($line['status'] === 'FAILED') continue;
            $sheets[(string)($line['staged']['source_sheet'] ?? $sheet)] = true;
            if (!empty($line['staged']['activity_type_id'])) $types[(int)$line['staged']['activity_type_id']] = true;
        }
        $sheets = array_keys($sheets ?: [$sheet => true]);
        $typeSql = $types ? ' AND activity_type_id IN (' . implode(',', array_keys($types)) . ')' : '';
        $stmt = Database::pdo()->prepare(
            'SELECT a.id, a.activity_code, a.legacy_id, a.planned_date, a.title, a.status, a.actual_cost, b.file_name
               FROM activities a LEFT JOIN import_batches b ON b.id = a.import_batch_id
              WHERE a.sbu_id = ? AND a.source_sheet IN (' . implode(',', array_fill(0, count($sheets), '?')) . ')
                AND a.deleted_at IS NULL AND a.legacy_id IS NOT NULL' . str_replace('activity_type_id', 'a.activity_type_id', $typeSql)
                . self::lineClause('a') . '
              ORDER BY a.planned_date, a.legacy_id'
        );
        $stmt->execute(array_merge([Sbu::id()], $sheets));

        /* A new version of a known file speaks for that file's rows only,
           not for every row any other file ever put on the same tab. */
        $sheetRows = self::$versionInfo !== null ? [] : $stmt->fetchAll();

        $out = [];
        foreach ($sheetRows as $r) {
            if (!isset($touched[(int)$r['id']])) {
                unset($r['file_name']);
                $r['id'] = (int)$r['id'];
                $out[]   = $r;
            }
        }

        /* A new version of a file: what the earlier uploads of it put on
           the register and this version no longer has -- including rows
           filed under the tab's old name. */
        $extra = array_diff_key(self::$versionOwned, $touched, array_flip(array_column($out, 'id')));
        if ($extra) {
            $stmt = Database::pdo()->prepare(
                'SELECT id, activity_code, legacy_id, planned_date, title, status, actual_cost
                   FROM activities
                  WHERE sbu_id = ? AND deleted_at IS NULL AND id IN ('
                . implode(',', array_map('intval', array_keys($extra))) . ')
                  ORDER BY planned_date, legacy_id'
            );
            $stmt->execute([Sbu::id()]);
            foreach ($stmt->fetchAll() as $r) {
                $r['id'] = (int)$r['id'];
                $out[]   = $r;
            }
        }

        return $out;
    }

    /**
     * The register row this file row's ID lands on, when that row is a
     * different place: another location AND another territory. A typo
     * fixed in the outlet, or a territory corrected at the same outlet,
     * is an update as always; both changed at once is another record
     * that happens to share the ID.
     *
     * Returns ['id','activity_code','location','territory','file_name'] or null.
     */
    private static function placeClash(array $s): ?array
    {
        $loc = trim((string)($s['location'] ?? ''));

        if (!$s['legacy_id'] || !$s['planned_date'] || $loc === '') {
            return null;
        }

        /* A file row with no territory cannot say it is somewhere else. */
        $newTerr = (int)($s['territory_id'] ?? 0);
        if (!$newTerr && empty($s['territory_create'])) {
            return null;
        }

        $sql = 'SELECT a.id, a.activity_code, a.location, a.territory_id, t.name AS territory, b.file_name
                  FROM activities a
                  LEFT JOIN territories t ON t.id = a.territory_id
                  LEFT JOIN import_batches b ON b.id = a.import_batch_id
                 WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND ';

        $stmt = Database::pdo()->prepare($sql . 'a.source_sheet = ? AND a.legacy_id = ? AND a.planned_date = ? LIMIT 1');
        $stmt->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id'], $s['planned_date']]);
        $hit = $stmt->fetch();

        if (!$hit && ($mv = self::movedPlan($s))) {
            $stmt = Database::pdo()->prepare($sql . 'a.id = ?');
            $stmt->execute([Sbu::id(), (int)$mv['id']]);
            $hit = $stmt->fetch();
        }

        if (!$hit) {
            return null;
        }

        $old = trim((string)$hit['location']);

        if ($old === '' || compare_key($old) === compare_key($loc)) {
            return null;
        }

        /* Same territory, or the register row never had one to compare. */
        if (!(int)$hit['territory_id'] || ($newTerr && $newTerr === (int)$hit['territory_id'])) {
            return null;
        }

        return $hit;
    }

    /**
     * The register row this file row will land on, or 0 for a new one.
     * The same rules as findExistingActivity(), read-only.
     */
    private static function identityOf(array $s): int
    {
        if (!empty($s['version_of'])) {
            return (int)$s['version_of'];
        }

        if (!$s['legacy_id']) {
            return 0;
        }

        $stmt = Database::pdo()->prepare(
            'SELECT id FROM activities
              WHERE sbu_id = ? AND deleted_at IS NULL
                AND ((source_sheet = ? AND legacy_id = ? AND planned_date = ?) OR activity_code = ?)
              LIMIT 1'
        );
        $stmt->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id'], $s['planned_date'], $s['legacy_id']]);

        if ($id = (int)($stmt->fetchColumn() ?: 0)) {
            return $id;
        }

        foreach ([self::renamedMatch($s), self::movedPlan($s), self::movedSheet($s)] as $hit) {
            if ($hit) {
                return (int)$hit['id'];
            }
        }

        return 0;
    }

    /**
     * Was this exact row (sheet + source ID + planned date) removed from
     * the register as a copy of another record (by 007/009 clean-up)?
     * Returns ['deleted_on','reason'] or null. A row deleted for any other
     * reason (a user deleting to re-upload corrected data) is not held.
     */
    private static function removedAsDuplicate(array $s): ?array
    {
        if (!$s['legacy_id'] || !$s['planned_date']) {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT DATE_FORMAT(deleted_at, '%d %b %Y') AS deleted_on, deleted_reason AS reason
               FROM activities
              WHERE sbu_id = ? AND source_sheet = ? AND legacy_id = ? AND planned_date = ?
                AND deleted_at IS NOT NULL
                AND (deleted_reason LIKE 'Duplicate of %' OR deleted_reason LIKE 'Same row uploaded again as %')
              ORDER BY deleted_at DESC LIMIT 1"
        );
        $stmt->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id'], $s['planned_date']]);
        $hit = $stmt->fetch();

        if (!$hit) {
            return null;
        }
        $hit['reason'] = trim(preg_replace('/\s*\(?--?\s*removed by .*$|\s*\(removed by .*$/', '', (string)$hit['reason']));

        return $hit;
    }

    /**
     * The same source ID already on the register from this sheet, but
     * for a different planned date -- the template's auto-numbering
     * has started again. Returns the existing code, or null.
     */
    /**
     * The tab name a row is filed under, per activity head.
     *
     * IDs are only unique within one list. Cement Sheet's content calendar
     * and its media-buying sheet both sit on a tab called "Digital Content
     * Calendar" and both number from DIG-001, so a boost of DIG-112 was
     * reported as "already used" by the content post DIG-112 -- and, on the
     * same date, would have been written over it.
     *
     * A tab already used by other heads only (never by this one) is filed as
     * "<tab> · <head>", so each head keeps its own IDs. A tab that is new, or
     * that this head already uses, keeps its plain name, so every earlier
     * upload still matches exactly as before.
     */
    /** "Dura Roof Content Plan (2).xlsx" -> "Dura Roof Content Plan". */
    private static function listLabel(string $file): string
    {
        $n = trim((string)preg_replace('/\.(xlsx|xlsm|xls|csv|tsv)$/i', '', basename($file)));
        do {
            $before = $n;
            $n = trim((string)preg_replace('/\s*(\(\d+\)|-\s*copy(\s*\(\d+\))?)\s*$/i', '', $n));
            $n = trim((string)preg_replace('/^copy of\s+/i', '', $n));
        } while ($n !== $before);
        $n = (string)preg_replace('/\s+/', ' ', $n);
        return mb_substr($n, 0, 60);
    }

    /**
     * Which list on this tab the file belongs to.
     *
     * Content calendars are made from one template, so every file has a tab
     * called "Digital Content Calendar" and IDs from DIG-001. A second
     * calendar was being read as the first one: each of its rows was told
     * its ID "is already used", and the rows of the first calendar were
     * offered for removal because this file did not have them.
     *
     * A file whose rows match an existing list on (ID, date) belongs to
     * that list, as before. A file that shares the IDs but none of the
     * dates is a different list, and is filed as "<tab> · <file name>" --
     * so its IDs are its own, nothing of the other list is touched, and
     * uploading it again finds it by that name.
     */
    private static function listSheet(string $sheet): string
    {
        self::$listInfo   = null;
        self::$otherLists = [];
        $n = count(self::$fileKeys);
        if ($sheet === '') {
            return $sheet;
        }
        $label = self::$fileName !== null ? self::listLabel(self::$fileName) : '';
        $own   = $label !== '' ? mb_substr($sheet . ' · ' . $label, 0, 120) : null;

        /* IDs from a current template are unique to their download -- but a
           download can be copied and filled twice. */
        if (self::$rowListId && count(self::$rowListId) >= 0.8 * $n) {
            return self::settleListIds($sheet, $own);
        }
        $settled = self::settledList($sheet);
        if ($n < 1) {
            return $settled ?? $sheet;
        }

        /* IDs are matched whatever their case, as the database matches them. */
        $pairs = $places = $ids = $idPlace = [];
        foreach (array_keys(self::$fileKeys) as $k) {
            $cut = (int)strrpos($k, '|');
            $id  = strtoupper(substr($k, 0, $cut));
            $pairs[$id . substr($k, $cut)] = true;
            $places[$id . substr($k, $cut)] = self::$filePlaces[$k] ?? ['', ''];
            $ids[$id] = true;
            $idPlace[$id] ??= self::$filePlaces[$k] ?? ['', ''];
        }

        $stmt = Database::pdo()->prepare(
            "SELECT a.source_sheet, a.legacy_id, a.planned_date, a.location, t.name AS territory
               FROM activities a LEFT JOIN territories t ON t.id = a.territory_id
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND a.legacy_id IS NOT NULL
                AND (a.source_sheet = ? OR a.source_sheet LIKE ?)"
        );
        $stmt->execute([Sbu::id(), $sheet, str_replace(['%', '_'], ['\\%', '\\_'], $sheet) . ' · %']);
        $lists = [];
        foreach ($stmt->fetchAll() as $r) {
            $l = &$lists[(string)$r['source_sheet']];
            $l ??= ['records' => 0, 'exact' => 0, 'same' => 0, 'diff' => 0, 'ids' => [], 'idSame' => 0, 'idDiff' => 0];
            $l['records']++;
            $id  = strtoupper((string)$r['legacy_id']);
            $key = $id . '|' . $r['planned_date'];
            if (isset($pairs[$key])) {
                $l['exact']++;
                $v = self::samePlace($places[$key][0], $places[$key][1], (string)$r['location'], (string)$r['territory']);
                if ($v > 0) $l['same']++;
                if ($v < 0) $l['diff']++;
            }
            if (isset($ids[$id])) {
                $l['ids'][$id] = true;
                $v = self::samePlace($idPlace[$id][0], $idPlace[$id][1], (string)$r['location'], (string)$r['territory']);
                if ($v > 0) $l['idSame']++;
                if ($v < 0) $l['idDiff']++;
            }
            unset($l);
        }

        /* Lists whose (ID, date) pairs this file shares -- at other outlets.
           They belong to another file; see "one template, several lists". */
        $others = self::$placeIsIdentity
            ? array_filter($lists, static fn(array $l): bool => self::isOtherList($l['exact'], $l['same'], $l['diff']))
            : [];
        self::$otherLists = array_map('strval', array_keys($others));

        /* The whole file was judged once, by the preview: a piece of a big
           upload, or the rows corrected after it, is filed where the file was. */
        if ($settled !== null) {
            if ($settled !== $sheet) {
                self::$otherLists = array_values(array_filter(array_map('strval', array_keys($lists)),
                    static fn(string $name): bool => $name !== $settled && !str_starts_with($name, $settled . ' · ')));
                self::$listInfo = ['tab' => $sheet, 'name' => $settled, 'other_records' => 0,
                    'shared_ids' => 0, 'file' => self::$fileName, 'places' => true];
            }
            return $settled;
        }

        /* The rules below judge a share of the file; under three rows that
           share means little, so only the outlets are trusted. */
        $few = $n < 3;

        /* Uploaded before under its own name: stay there. With outlets to go
           by, "its own name" is whichever of "<tab> · <file>", "... (2)",
           "... (3)" holds these outlets -- two files can share a name. */
        if ($own !== null && self::$placeIsIdentity) {
            $family = array_filter($lists, static fn(array $l, string $name): bool =>
                !isset($others[$name]) && ($name === $own || preg_match('/^' . preg_quote($own, '/') . ' \(\d+\)$/u', $name))
                && ($l['idSame'] > 0 || $l['idDiff'] === 0) && !($few && $l['idSame'] < 1), ARRAY_FILTER_USE_BOTH);
            if ($family) {
                uasort($family, static fn(array $x, array $y): int => [$y['idSame'], $y['exact']] <=> [$x['idSame'], $x['exact']]);
                return (string)array_key_first($family);
            }
        } elseif (!$few && $own !== null && isset($lists[$own])) {
            return $own;
        }
        /* Matches a list on (ID, date) -- and, where outlets tell lists
           apart, at the same outlets: it is that list. */
        $best = null;
        foreach ($lists as $name => $l) {
            if (isset($others[$name]) || $l['exact'] < ($few ? 1 : 0.3 * $n)) {
                continue;
            }
            if (($few || $others) && $l['same'] < 1) {
                continue;
            }
            if ($best === null || [$l['same'], $l['exact']] > [$lists[$best]['same'], $lists[$best]['exact']]) {
                $best = $name;
            }
        }
        if ($best !== null) {
            return (string)$best;
        }
        /* A new version of a known file keeps what that file used: its rows
           are paired with the records it made, wherever those are filed now. */
        if (self::$versionOwned) {
            return $sheet;
        }
        /* Same IDs and dates as a list already here, but other outlets:
           another list. Filed under its own name, so every row gets its own
           record and nothing of the first list is touched. */
        if ($others) {
            self::$otherLists = array_map('strval', array_keys($lists));
            $name  = self::freeListName($sheet, $own);
            $first = array_key_first($others);
            self::$listInfo = ['tab' => (string)$first, 'name' => $name, 'other_records' => (int)$others[$first]['records'],
                'shared_ids' => (int)$others[$first]['exact'], 'file' => self::$fileName, 'places' => true];
            return $name;
        }
        if ($few || $own === null) {
            return $sheet;
        }
        $plain = $lists[$sheet] ?? null;
        $shared = $plain ? count($plain['ids']) : 0;
        if ($plain && $shared >= 0.5 * count($ids)) {
            self::$listInfo = ['tab' => $sheet, 'name' => $own, 'other_records' => (int)$plain['records'],
                'shared_ids' => $shared, 'file' => self::$fileName];
            return $own;
        }
        return $sheet;
    }

    /**
     * The one head the list this file was matched to already holds, or
     * null. "Digital Content Calendar · Anwar Cement Sheet Media Buying"
     * holds only Digital Media Buying: a later upload of that list is
     * media buying too, whatever its tab is called.
     */
    private static function listHead(string $sheet): ?int
    {
        if ($sheet === '') {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            'SELECT DISTINCT activity_type_id FROM activities
              WHERE sbu_id = ? AND source_sheet = ? AND deleted_at IS NULL AND legacy_id IS NOT NULL'
            . self::lineClause()
        );
        $stmt->execute([Sbu::id(), $sheet]);
        $heads = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return count($heads) === 1 ? $heads[0] : null;
    }

    /** Row index => the head of the record that row updates as a new version of its file. */
    private static function versionHeads(): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', self::$versionByRow))));
        if (!$ids) {
            return [];
        }

        $stmt = Database::pdo()->prepare(
            'SELECT id, activity_type_id FROM activities WHERE sbu_id = ? AND id IN (' . implode(',', $ids) . ')'
        );
        $stmt->execute([Sbu::id()]);
        $head = [];
        foreach ($stmt->fetchAll() as $r) {
            $head[(int)$r['id']] = (int)$r['activity_type_id'];
        }

        $out = [];
        foreach (self::$versionByRow as $index => $id) {
            if (isset($head[(int)$id])) {
                $out[$index] = $head[(int)$id];
            }
        }

        return $out;
    }

    /**
     * A file called "... Media Buying" saved from the content-calendar
     * template: this unit's one digital media-buying head, or null.
     */
    private static function fileMediaHead(array $types): ?array
    {
        if (self::$fileName === null || !preg_match('/media[\s_-]*buy/i', self::$fileName)) {
            return null;
        }
        $digital = array_values(array_filter($types, static fn(array $t): bool =>
            ($t['category'] ?? '') === 'MEDIA' && stripos((string)$t['name'], 'digital') !== false));

        return count($digital) === 1 ? $digital[0] : null;
    }

    private static function sheetForHead(string $sheet, ?int $typeId, ?string $typeName): string
    {
        if ($sheet === '' || !$typeId || !$typeName) {
            return $sheet;
        }
        $key = $sheet . '|' . $typeId;
        if (isset(self::$sheetByHead[$key])) {
            return self::$sheetByHead[$key];
        }
        $alt = mb_substr($sheet . ' · ' . $typeName, 0, 120);
        $pdo = Database::pdo();

        $own = $pdo->prepare('SELECT 1 FROM activities WHERE sbu_id = ? AND source_sheet = ? AND deleted_at IS NULL LIMIT 1');
        $own->execute([Sbu::id(), $alt]);
        if ($own->fetchColumn()) {
            return self::$sheetByHead[$key] = $alt;
        }

        $heads = $pdo->prepare(
            'SELECT DISTINCT activity_type_id FROM activities
              WHERE sbu_id = ? AND source_sheet = ? AND deleted_at IS NULL AND legacy_id IS NOT NULL'
        );
        $heads->execute([Sbu::id(), $sheet]);
        $used = array_map('intval', $heads->fetchAll(PDO::FETCH_COLUMN));

        return self::$sheetByHead[$key] = (!$used || in_array($typeId, $used, true)) ? $sheet : $alt;
    }

    private static function reusedId(array $s): ?string
    {
        if (!$s['legacy_id'] || !$s['planned_date']) {
            return null;
        }

        /* The row is already on the register on this date: it is an
           update of that record, not a new one, whatever else shares
           the ID. */
        $exact = Database::pdo()->prepare(
            'SELECT 1 FROM activities WHERE sbu_id = ? AND deleted_at IS NULL
                AND source_sheet = ? AND legacy_id = ? AND planned_date = ? LIMIT 1'
        );
        $exact->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id'], $s['planned_date']]);
        if ($exact->fetchColumn()) {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            'SELECT a.activity_code, a.planned_date, b.file_name FROM activities a
               LEFT JOIN import_batches b ON b.id = a.import_batch_id
              WHERE a.sbu_id = ? AND a.source_sheet = ? AND a.legacy_id = ? AND a.deleted_at IS NULL
                AND a.activity_type_id <=> ? AND a.planned_date <> ? ORDER BY a.id DESC LIMIT 1'
        );
        /* Only the same head counts: a content post and a media buy may share a number. */
        $stmt->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id'], $s['activity_type_id'], $s['planned_date']]);
        $hit = $stmt->fetch();

        return $hit ? $hit['activity_code'] . ' (planned ' . $hit['planned_date']
            . ($hit['file_name'] ? ', from "' . $hit['file_name'] . '"' : '') . ')' : null;
    }

    /** Read a field through the active map, falling back to the aliases. */
    private static function get(array $row, string $field, array $aliases): string
    {
        if (self::$map) {
            $named = false;

            foreach (self::$map as $column => $mapped) {
                if ($mapped === $field) {
                    $named = true;
                    $v = pick($row, [$column]);
                    if ($v !== '') {
                        return $v;
                    }
                }
            }

            /* The field HAS a column and that column is blank on this
               row: blank is the answer. Falling through to the aliases
               here read "Design ID" as the activity's ID on every row
               whose Content ID was empty. */
            if ($named) {
                return '';
            }

            /*
             * The map is authoritative about the columns it NAMES. It
             * is not evidence about the ones it never mentions.
             *
             * This returned '' the moment a map existed and had no
             * entry for the field, on the reasoning that the person had
             * decided the field was absent. They had not. The wizard
             * posts a map on every import, built by its own
             * auto-matcher, and a field that matcher never proposed is
             * a field nobody was ever asked about.
             *
             * Ispat's POP sheet is what that cost. 187 rows carried
             * "Budget Plan" and "Actual Spend" columns holding 18,360,
             * 28,560, 8,160 and so on -- headers already in the alias
             * list, which would have matched on their own. The map
             * mentioned neither column, so both read as empty and 187
             * rows committed with no money at all. Every one was
             * reported loaded, because every one was.
             *
             * An unmentioned field now falls back to the aliases, and
             * the fallback is recorded so the preview can say which
             * columns it read that the mapping did not cover. A column
             * the person explicitly cleared still maps to '' -- that
             * entry exists, names the field as nothing, and is still
             * honoured.
             */
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, self::$map)) {
                    /* Mentioned and pointed elsewhere, or deliberately
                       cleared. Either way the person has spoken. */
                    continue;
                }

                $v = pick($row, [$alias]);

                if ($v !== '') {
                    self::$mapGaps[$field] = $alias;

                    return $v;
                }
            }

            return '';
        }

        return pick($row, $aliases);
    }

    /**
     * Columns the map claimed for nothing — kept, never discarded.
     *
     * This reads the RAW row, not the normalised one. norm_row rewrites
     * every key through norm_key, so comparing those against a map keyed
     * on the file's own header text matches nothing at all.
     */
    private static function leftovers(array $raw): ?array
    {
        if (!self::$map) {
            return null;
        }

        $extra = [];

        foreach ($raw as $column => $value) {
            $column = trim((string)$column);

            if ($column === '' || !is_scalar($value)) {
                continue;
            }

            if (empty(self::$map[$column]) && trim((string)$value) !== '') {
                $extra[$column] = clean_text((string)$value);
            }
        }

        return $extra ?: null;
    }

    /* ============================================================
       IS THIS ACTUALLY A HEADING ROW?

       The single most damaging import failure this system has had was
       not a rejected file. It was an accepted one.

       On a real POSM sheet the header row was detected one row too
       low, so every column was named after a value in it. The staged
       rows came back keyed
       {"1":"", "21600":"27360", "Lighting signboard":"Lighting
       signboard", "7/26/26":"8/31/26", "July":"August"} -- and the
       importer did not object. It matched "7/26/26" to a date field
       by shape, loaded a month name into proof_link, and reported
       "Planned date is missing or unreadable" 287 times. Every one of
       those messages was true and not one of them was the problem.

       A heading row and a data row look different, and the difference
       is worth checking once at the top rather than inferring it 287
       times at the bottom. This runs on the same header names every
       importer already posts, so all four intake screens are covered
       by the one check.
    ============================================================ */

    /** Column names that would have to be a coincidence in a data row. */
    private const HEADING_WORDS = [
        'id','sl','code','date','planned','actual','execution','install','due',
        'region','division','zone','territory','city','location','outlet','venue',
        'segment','type','status','owner','vendor','agency','supplier','qty',
        'quantity','attendees','budget','cost','spend','amount','boost','platform',
        'link','proof','remark','note','issue','action','month','priority',
        'workstream','topic','title','designer','requested','timeliness','name',
        'target','completed','reach','hook','brief','approval','stage',

        /* Gift and media stock sheets. Adding words here can only make
           the "this is a data row, not a heading" test less likely to
           fire, never more, so a stock sheet cannot be refused for
           carrying vocabulary the tracker never used. */
        'item','stock','opening','closing','received','issued','rate',
        'value','category','measure','unit','balance','uom',
    ];

    /**
     * A save failure, said in words the person can act on.
     *
     * The alternative is what the FY26 register actually recorded
     * against 25 rows:
     *
     *   SQLSTATE[23000]: Integrity constraint violation: 1062
     *   Duplicate entry '1-Plumber Seminars-PLB-027' for key
     *   'uq_activities_legacy'
     *
     * which tells the person nothing except that something is broken.
     * It is not broken. That row was loaded by an earlier upload and
     * the file is being loaded twice, which is a thing to know and a
     * thing to shrug at.
     *
     * The raw driver text is kept only in debug, where a developer is
     * the one reading it.
     */
    /** The database's own words, without the SQLSTATE prefix or the query. */
    private static function dbReason(string $raw): string
    {
        $r = (string)preg_replace('/^SQLSTATE\[[^\]]*\]:\s*[^:]*:\s*(\d+\s*)?/', '', $raw);
        $r = (string)preg_replace('/\s+/', ' ', $r);

        return rtrim(mb_substr(trim($r), 0, 220), '.');
    }

    private static function explainSaveFailure(Throwable $e): string
    {
        $raw = $e->getMessage();

        /* The database's own reason goes on every message: "clashes"
           on its own left nobody able to say what was wrong. */
        $suffix = ' [' . self::dbReason($raw) . ']';

        if ($e instanceof PDOException && (int)$e->getCode() === 23000) {
            /* 1062: a unique key already holds this value. */
            if (str_contains($raw, '1062')) {
                if (preg_match("/Duplicate entry '([^']+)'/", $raw, $m)) {
                    $parts = explode('-', $m[1]);
                    $ref   = trim((string)end($parts));

                    return 'This row is already in the register'
                        . ($ref !== '' ? ' as "' . $ref . '"' : '')
                        . '. It was loaded by an earlier upload of the same '
                        . 'sheet, so nothing has been lost — the row was '
                        . 'skipped rather than duplicated.' . $suffix;
                }

                return 'This row is already in the register from an earlier '
                    . 'upload, so it was skipped rather than duplicated.' . $suffix;
            }

            /* 1452: a foreign key points at something that is not there. */
            if (str_contains($raw, '1452')) {
                return 'This row refers to a division, territory, vendor or '
                    . 'activity type that is not on the master list. Add it '
                    . 'under Admin, then load the row again.' . $suffix;
            }

            return 'The database refused this row: ' . self::dbReason($raw) . '.';
        }

        if ($e instanceof PDOException) {
            /* 1406 / 1265 / 1264: a value does not fit its column. */
            if (str_contains($raw, '1406') || str_contains($raw, 'Data too long')) {
                return 'One of the values in this row is too long for the field '
                    . 'it was mapped to. Check the column matching — a long note '
                    . 'mapped to a short field is the usual cause.' . $suffix;
            }

            if (str_contains($raw, '1264') || str_contains($raw, '1265')
                || str_contains($raw, 'Incorrect')) {
                return 'One of the values in this row is not the kind of value '
                    . 'its column expects — text where a number or a date was '
                    . 'wanted. Check the column matching for this row.' . $suffix;
            }

            if (str_contains($raw, '1048') || str_contains($raw, 'cannot be null')) {
                return 'This row is missing something the register requires. '
                    . 'Check that the date and the workstream are both mapped.' . $suffix;
            }

            return 'The database refused this row: ' . self::dbReason($raw)
                . '. Nothing else in the file was affected.';
        }

        /* Our own RuntimeExceptions already read as English. */
        return $raw;
    }

    /**
     * Which activity head a sheet is, from its tab name.
     *
     * A tracker tab carries no head column, because the tab WAS the
     * head -- you were looking at it. So the tab name has to be read
     * as the answer.
     *
     * The hardcoded map is tried first and is not enough on its own.
     * It lists eight tab names in the shapes the original tracker
     * used, and a unit that adds its own head under Admin, or exports
     * a tab named after that head, matches none of them. Heads are
     * per-unit master data now; the tab names people use follow the
     * heads they created, not a list written before those heads
     * existed.
     *
     * So the unit's own heads are matched too -- by name, by code,
     * and through the alias table an admin already maintains. Adding
     * a head called "Dealer Meet" and exporting a tab called "Dealer
     * Meet" now works without anybody editing this file.
     *
     * Order matters: the fixed map wins, so a rename in master data
     * cannot silently repoint an established tracker tab.
     */
    /*
     * One of this file's hardcoded codes, expressed in THIS unit's
     * vocabulary. Returns null when the unit genuinely has no head for
     * that workstream.
     *
     * Three passes, narrowest first:
     *
     *   1. The unit uses the same code. A1 Polymer always does; a unit
     *      set up from 005_seed_unit_master_data.sql does too.
     *   2. The unit has a head with the same NAME under its own code.
     *      This is the common case for a unit that was set up by hand
     *      through Admin: Cement Sheet's 'Digital Content' is
     *      DIGITAL_CONTENT, not DIG_CONTENT, and the two are the same
     *      workstream by any reading.
     *   3. The codes differ only by a listed abbreviation --
     *      DIG_CONTENT against DIGITAL_CONTENT. Abbreviations are
     *      enumerated in CODE_ABBREVIATION rather than inferred from
     *      prefixes, because a prefix rule turns OOH_OTHER into
     *      OOH_OTHERTHING without anybody noticing.
     *
     * Matching stops at the first pass that hits. It never invents a
     * head and never falls back to 'Other' -- a wrong head is worse
     * than an unmapped one, because nobody looks at it again.
     */
    private static function unitHead(
        string $canonicalCode,
        array $types,
        array $typesByName
    ): ?string {
        $canonicalCode = strtoupper($canonicalCode);

        /* 1. same code */
        if (isset($types[$canonicalCode])) {
            return $canonicalCode;
        }

        /* 2. same name, this unit's code */
        $name = self::CANONICAL_NAME[$canonicalCode]
            ?? self::ASSET_CANONICAL_NAME[$canonicalCode]
            ?? null;

        if ($name !== null) {
            $hit = $typesByName[compare_key($name)] ?? null;

            if ($hit !== null) {
                return strtoupper((string)$hit['code']);
            }
        }

        /* 3. same code, abbreviated differently */
        return self::looseCodeMatch($canonicalCode, $types);
    }

    /*
     * The only abbreviations this file will accept between two codes.
     *
     * A prefix rule is tempting and wrong: OTHER is a prefix of
     * OTHERTHING, so OOH_OTHER would quietly resolve to OOH_OTHERTHING
     * and rows would be filed under a head nobody chose. Abbreviations
     * are therefore listed, not inferred. Short form on the left.
     */
    private const CODE_ABBREVIATION = [
        'DIG'    => 'DIGITAL',
        'SEM'    => 'SEMINAR',
        'AST'    => 'ASSET',
        'MKT'    => 'MARKET',
        'DIST'   => 'DISTRIBUTION',
        'PROD'   => 'PRODUCTION',
        'REQ'    => 'REQUEST',
        'MERCH'  => 'MERCHANDISE',
        'QTY'    => 'QUANTITY',
    ];

    /**
     * DIG_CONTENT and DIGITAL_CONTENT are the same head written two
     * ways. OOH_OTHER and OOH_OTHERTHING are not. The rule that keeps
     * them apart: identical part count, and every part either matches
     * exactly or is a listed abbreviation of the other.
     *
     * This runs only after an exact-code and an exact-name match have
     * both missed, so it decides very little -- which is the point.
     */
    private static function looseCodeMatch(string $code, array $types): ?string
    {
        $want = preg_split('/[^A-Z0-9]+/', strtoupper($code), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($want) < 2) {
            /* A one-part code carries too little to match on. */
            return null;
        }

        $found = null;

        foreach (array_keys($types) as $have) {
            $parts = preg_split('/[^A-Z0-9]+/', strtoupper((string)$have), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if (count($parts) !== count($want)) {
                continue;
            }

            $ok = true;

            foreach ($want as $i => $w) {
                $h = $parts[$i];

                if ($w === $h) {
                    continue;
                }

                $expandsTo = (self::CODE_ABBREVIATION[$w] ?? null) === $h
                    || (self::CODE_ABBREVIATION[$h] ?? null) === $w;

                if (!$expandsTo) {
                    $ok = false;
                    break;
                }
            }

            if (!$ok) {
                continue;
            }

            if ($found !== null) {
                /* Two heads answer to the same abbreviation. Guessing
                   between them is worse than declining: the person is
                   asked instead. */
                return null;
            }

            $found = strtoupper((string)$have);
        }

        return $found;
    }

    /** The canonical code a tab name implies, before any unit is involved. */
    private static function canonicalForSheet(string $sheet): ?string
    {
        $key = compare_key($sheet);

        if (isset(self::SHEET_TYPE[$key])) {
            return self::SHEET_TYPE[$key];
        }

        $trimmed = trim((string)preg_replace(
            '/\b(19|20)\d{2}\b|\(.*\)|\bq[1-4]\b|\bfy\d{2}\b/i', '', $key
        ));

        $trimmed = (string)preg_replace('/\s+/', ' ', $trimmed);

        return self::SHEET_TYPE[$trimmed] ?? null;
    }

    /**
     * The one region a territory name sits under, or null when the name
     * is blank, unknown, or used under more than one region.
     *
     * @return array{id:int,name:string}|null
     */
    /** This unit's National division, if it has one. @return array{id:int,name:string}|null */
    private static function nationalDivision(): ?array
    {
        static $cache = [];
        $sbu = Sbu::id();
        if (!array_key_exists($sbu, $cache)) {
            $stmt = Database::pdo()->prepare(
                "SELECT id, name FROM divisions
                  WHERE sbu_id = ? AND status = 'ACTIVE' AND (is_national = 1 OR name = 'National')
                  ORDER BY name = 'National' DESC, id LIMIT 1"
            );
            $stmt->execute([$sbu]);
            $r = $stmt->fetch();
            $cache[$sbu] = $r ? ['id' => (int)$r['id'], 'name' => (string)$r['name']] : null;
        }
        return $cache[$sbu];
    }

    private static function divisionOfTerritory(string $territory): ?array
    {
        $territory = trim($territory);
        if ($territory === '') {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            'SELECT DISTINCT d.id, d.name
               FROM territories t JOIN divisions d ON d.id = t.division_id AND d.sbu_id = t.sbu_id
              WHERE t.sbu_id = ? AND LOWER(TRIM(t.name)) = LOWER(?)'
        );
        $stmt->execute([Sbu::id(), $territory]);
        $hits = $stmt->fetchAll();

        return count($hits) === 1 ? ['id' => (int)$hits[0]['id'], 'name' => (string)$hits[0]['name']] : null;
    }

    private static function sheetHead(
        string $sheet,
        array $types,
        array $typesByName
    ): ?string {
        /* "Anwar Dura Roof · Digital Content Calendar": the tab is the
           part after the brand. */
        if (str_contains($sheet, ' · ')) {
            $tab = trim((string)substr($sheet, (int)strrpos($sheet, ' · ') + 3));
            if ($tab !== '' && ($hit = self::sheetHead($tab, $types, $typesByName)) !== null) {
                return $hit;
            }
        }

        $key = compare_key($sheet);

        if ($key === '') {
            return null;
        }

        /* 1. The tracker's own tab names, translated into this unit's
              own code for that workstream. Returning SHEET_TYPE's code
              raw was the bug: 'Digital Content Calendar' resolved to
              DIG_CONTENT for every unit, and every unit but A1 Polymer
              was then told it had no such head. */
        if (isset(self::SHEET_TYPE[$key])) {
            $mine = self::unitHead(self::SHEET_TYPE[$key], $types, $typesByName);

            if ($mine !== null) {
                return $mine;
            }

            /* Not a dead end -- the tab may still match one of this
               unit's heads by name below. Fall through rather than
               return a code that does not exist here. */
        }

        /* 2. This unit's heads, by name. */
        if (isset($typesByName[$key])) {
            return (string)$typesByName[$key]['code'];
        }

        /* 2b. The same name, singular or plural: a tab called
               "IHB Seminar" is the "IHB Seminars" head. */
        $alt = str_ends_with($key, 's') ? substr($key, 0, -1) : $key . 's';
        if (isset($typesByName[$alt])) {
            return (string)$typesByName[$alt]['code'];
        }

        /* 3. By code, for a tab named POSM_DIST or SEM_RETAIL. */
        $upper = strtoupper(str_replace(' ', '_', $key));

        if (isset($types[$upper])) {
            return $upper;
        }

        /* 4. The alias table, which is where "Halkhata means Printing"
              already lives. Reusing it means one place to teach the
              system a word, not two. */
        $alias = self::aliasForType($sheet);

        if ($alias && isset($types[$alias])) {
            return $alias;
        }

        /* 5. Tabs are often named for the file rather than the head:
              "POSM & OOH 2026", "Retail Seminars (Q3)". Strip a
              trailing year or bracketed note and try once more. */
        $trimmed = trim((string)preg_replace(
            '/\b(19|20)\d{2}\b|\(.*\)|\bq[1-4]\b|\bfy\d{2}\b/i', '', $key
        ));

        $trimmed = (string)preg_replace('/\s+/', ' ', $trimmed);

        if ($trimmed !== '' && $trimmed !== $key) {
            if (isset(self::SHEET_TYPE[$trimmed])) {
                $mine = self::unitHead(self::SHEET_TYPE[$trimmed], $types, $typesByName);

                if ($mine !== null) {
                    return $mine;
                }
            }

            if (isset($typesByName[$trimmed])) {
                return (string)$typesByName[$trimmed]['code'];
            }
        }

        /* 6. Excel cuts a tab name at 31 characters, so the template for
              "Billboard — production & installation" arrives as a tab
              called "Billboard — production & instal". A long tab name
              that is the start of exactly one head's name is that head. */
        if (mb_strlen($key) >= 20) {
            $hits = array_values(array_filter(
                array_keys($typesByName),
                static fn($name): bool => str_starts_with((string)$name, $key)
            ));

            if (count($hits) === 1) {
                return (string)$typesByName[$hits[0]]['code'];
            }
        }

        return null;
    }

    private static function assertHeadingsAreHeadings(array $rows, string $sheet): void
    {
        $headers = array_keys((array)reset($rows));

        $names = array_values(array_filter(
            array_map(static fn($h): string => clean_text((string)$h), $headers),
            static fn(string $h): bool => $h !== ''
        ));

        if (count($names) < 3) {
            return;
        }

        $dateLike    = 0;
        $numberLike  = 0;
        $knownWords  = 0;

        foreach ($names as $name) {
            /* mbstring is not guaranteed. helpers.php guards every
               call; this one did not, and on a server without the
               extension it turned the header check into a fatal on
               every single import. */
            $low = function_exists('mb_strtolower')
                ? mb_strtolower($name, 'UTF-8')
                : strtolower($name);

            /* 7/26/26, 2026-01-03, 26-Jan-26 */
            if (preg_match('~^\d{1,4}[/-]\d{1,2}([/-]\d{1,4})?$~', $name)
                || preg_match('~^\d{1,2}[- ][a-z]{3}[- ]\d{2,4}$~i', $name)) {
                $dateLike++;
                continue;
            }

            /* 21600, 1, 113,700.00 */
            if (preg_match('~^-?[\d,. ]+$~', $name)) {
                $numberLike++;
                continue;
            }

            foreach (self::HEADING_WORDS as $word) {
                if (str_contains($low, $word)) {
                    $knownWords++;
                    break;
                }
            }
        }

        $total   = count($names);
        $notWord = $dateLike + $numberLike;

        /*
         * Two independent signals, and the file has to fail both.
         *
         * A real heading row can carry a stray number ('2026 Target')
         * or a month column, so neither test alone is safe. What no
         * heading row does is combine several literal dates or bare
         * numbers as column names WITH almost nothing the importer
         * recognises.
         */
        $looksLikeData = $notWord >= 2
            && ($notWord / $total) >= 0.25
            && ($knownWords / $total) < 0.35;

        if (!$looksLikeData) {
            return;
        }

        $examples = array_slice(array_map(
            static fn(string $n): string => '"' . (function_exists('mb_substr')
                ? mb_substr($n, 0, 28)
                : substr($n, 0, 28)) . '"',
            $names
        ), 0, 4);

        throw new InvalidArgumentException(
            'The header row looks wrong on "' . $sheet . '".' . "\n\n"
            . 'These were read as column names: ' . implode(', ', $examples)
            . ' — those are values, not headings. It usually means the '
            . 'heading row number is off by a row or two, or that the sheet '
            . 'has a summary block above the real table.' . "\n\n"
            . 'Set "Headings on row" to the row that holds Planned Date, '
            . 'Region, Status and so on, then read the sheet again. '
            . 'Nothing has been staged or loaded.'
        );
    }

    /**
     * preview(), plus the held rows packaged for the on-screen grid.
     *
     * The grid needs the same shape whether it is showing rows that were
     * refused before a commit or rows that failed during one, so both
     * paths build it with reviewRow() and neither builds it twice.
     */
    public static function previewWithReview(
        string $targetEntity,
        string $sheet,
        array $rows
    ): array {
        $preview = self::preview($targetEntity, $sheet, $rows);

        $preview['review'] = array_values(array_map(
            static fn(array $r): array => self::reviewRow($r, $preview['unresolved'] ?? []),
            array_filter(
                $preview['rows'] ?? [],
                static fn(array $r): bool => ($r['status'] ?? '') !== 'PENDING'
            )
        ));

        return $preview;
    }

    public static function preview(string $targetEntity, string $sheet, array $rows): array
    {
        if (!$rows) {
            throw new InvalidArgumentException('The sheet contained no rows.');
        }

        /* The wrong header row poisons everything below it. Stop here
           rather than report the damage 287 rows at a time. */
        self::assertHeadingsAreHeadings($rows, $sheet);

        /* Day-first or month-first, decided once from the whole file. */
        self::sniffDateOrder($rows);

        $sheet = self::sourceLabel($sheet);

        if ($targetEntity === 'asset') {
            return self::previewAssets($sheet, $rows);
        }

        if ($targetEntity === 'design') {
            return self::previewDesigns($sheet, $rows);
        }

        if ($targetEntity === 'gift') {
            return self::previewGifts($sheet, $rows);
        }

        if ($targetEntity !== 'activity') {
            throw new InvalidArgumentException(
                "No importer for '$targetEntity' yet. Activities, assets, design "
                . 'approvals and gift stock can be imported.'
            );
        }

        $types       = self::indexBy(CementSheetMasterService::activityTypes(), 'code');
        $typesByName = self::indexBy(CementSheetMasterService::activityTypes(), 'name', true);

        /* The sheet name is the strongest signal of workstream. */
        $sheetType = self::sheetHead($sheet, $types, $typesByName);

        /* Records this file moves to a new date (see movedPlan). */
        $moving = [];

        /* Every (ID, planned date) the file holds, so a plan whose date
           moved can be told from a numbering that started again. */
        self::$fileKeys = [];
        self::$filePlaces = [];
        self::$otherLists = [];
        self::$placeIsIdentity = self::outletFile($rows);
        self::$sheetByHead = [];
        self::prepareListIds($sheet, $rows);
        foreach ($rows as $raw) {
            $r  = norm_row((array)$raw);
            $id = self::get($r, 'legacy_id', self::H['legacy_id']);
            $pd = self::parseDate(self::get($r, 'planned_date', self::H['planned_date']));
            if ($id !== '' && $pd) {
                self::$fileKeys[$id . '|' . $pd] = true;
                self::$filePlaces[$id . '|' . $pd] ??= [
                    self::get($r, 'location', self::H['location']),
                    self::get($r, 'territory_name', self::H['territory_name']),
                ];
            }
        }

        /* Is this file a new version of one uploaded before? */
        self::buildVersionMap($sheet, $rows);

        /* Or a different list that happens to use the same tab and IDs? */
        $sheet = self::listSheet($sheet);

        /*
         * The sheet named a head, but this unit does not have it.
         *
         * Anwar Cement, Ispat and Cement Sheet started with no
         * activity_types at all -- every row in the table belonged to
         * A1 Polymer. Uploading a perfectly good POSM file to one of
         * those units then failed on every row with "No column says
         * which head this is", which is not what happened: the sheet
         * said exactly which head it was, and the unit had never been
         * given one.
         *
         * Saying so once, plainly, is worth more than repeating the
         * wrong reason two hundred and fifty times.
         */
        /*
         * The tab names a workstream and this unit has nothing for it.
         *
         * Only a real dead end reaches here now. unitHead() has already
         * tried this unit's own code, this unit's own name for the
         * workstream, and an abbreviated spelling of the code. And if
         * the person has chosen a head for the whole file, that answers
         * the question -- the old check threw before the default was
         * ever read, so the dropdown the wizard offers for exactly this
         * situation could not be used.
         *
         * The message names the heads this unit actually has. Pointing
         * at a .sql file was no help to the person holding the
         * spreadsheet, and the copy that file performs is a decision
         * about how the unit is organised, not a fix for a failed
         * upload.
         */
        $canonical = self::canonicalForSheet($sheet);

        if ($sheetType === null && $canonical !== null && self::$defaultType === null) {
            $label = self::CANONICAL_NAME[$canonical] ?? $canonical;

            $heads = array_values(array_map(
                static fn(array $t): string => (string)$t['name'],
                CementSheetMasterService::activityTypes()
            ));

            throw new InvalidArgumentException(
                'The tab "' . $sheet . '" is a ' . $label . ' sheet, but '
                . Sbu::name() . ' has no activity head for it.'
                . "\n\n"
                . ($heads === []
                    ? Sbu::name() . ' has no activity heads at all yet. Add them under '
                      . 'Admin → Activity heads first.'
                    : 'Either pick a head for the whole file above, or add one under '
                      . 'Admin → Activity heads. ' . Sbu::name()
                      . ' currently has: ' . implode(', ', $heads) . '.')
                . "\n\n"
                . 'Nothing has been staged or loaded.'
            );
        }

        $staged     = [];
        $unresolved = [];

        /*
         * The head a re-uploaded list already has.
         *
         * Cement Sheet's media-buying files are the content-calendar
         * template: the tab is "Digital Content Calendar" and there is no
         * Media Head column, so the tab name read every row as Digital
         * Content. The first upload was filed as Digital Media Buying; each
         * later upload of the same file was read as another head, filed as
         * a separate "· Digital Content" list and loaded as new records.
         * The Media Buying page kept showing the first upload -- executed
         * dates and spend typed in since never reached it -- and the
         * Digital page counted the same boosts twice.
         *
         * A row that does not name its head itself now keeps the head of
         * the records it updates (the earlier uploads of this file, or the
         * list this file was matched to). A head picked for the whole file
         * in the wizard wins over both, and a column that names the head
         * wins over everything.
         */
        $typesById = [];
        foreach ($types as $t) {
            $typesById[(int)$t['id']] = $t;
        }
        $listHead     = self::listHead($sheet);
        $versionHeads = self::versionHeads();
        $mediaHead    = self::fileMediaHead($types);
        $keptNoted    = false;

        /* Which fields this file can speak for -- see $present. */
        self::detectPresent((array)($rows[array_key_first($rows)] ?? []), self::H);
        self::$createdTerritories = [];

        $divisionNames = [];
        foreach (CementSheetMasterService::divisions() as $d) {
            $divisionNames[(int)$d['id']] = (string)$d['name'];
        }

        /* Content fingerprints seen in THIS file, for the in-file warning. */
        $seenContent = [];
        $seenIds     = [];
        $vendorNoted = [];
        $headNoted   = [];

        /* Heads already reported as landing on no page of their own,
           so the note is made once per head and not once per row. */
        $strandedNoted = [];

        foreach ($rows as $index => $raw) {
            $row       = norm_row((array)$raw);
            $errors    = [];
            $questions = [];
            $warnings  = [];

            $line = ['row_number' => (int)(self::$rowNumbers[$index] ?? ($index + 2)), 'raw' => $raw];

            /* --- activity type: row sub-type, then sheet, then column --- */
            $subRaw  = pick($row, ['Asset Type', 'Content Type', 'Workstream']);
            $subCode = self::SUBTYPE_MAP[compare_key($subRaw)] ?? null;

            /*
             * SUBTYPE_MAP holds A1 Polymer's codes too, and a sub-type
             * outranks the sheet's head -- so an untranslated one did
             * not merely fail to help, it displaced a head that would
             * have worked. A Digital Content sheet whose Content Type
             * column reads "Video" resolved to DIG_VIDEO, which Cement
             * Sheet does not have, and the row then failed with
             * "nothing says which activity head" while the tab said so
             * plainly. Translate it; where the unit has no equivalent,
             * drop it and let the sheet's own head stand.
             */
            if ($subCode !== null) {
                $subCode = self::unitHead($subCode, $types, $typesByName);
            }

            /* The mapped field is called activity_type_code by the shape
               editor; H calls the same idea 'type_code'. Reading it
               through get() keeps a confirmed mapping authoritative. */
            $typeRaw = self::get($row, 'activity_type_code', self::H['type_code']);

            /*
             * A column that names the head outright -- "Media Head",
             * "Activity Head" -- is the row saying what it is, and it
             * wins over a sub-type guessed from Content Type. Otherwise
             * a TV / ATL row whose content type is "Video" was filed
             * as a Video Post.
             */
            $explicitRaw  = pick($row, ['Media Head', 'Activity Head']);
            $explicitCode = null;
            if ($explicitRaw !== '') {
                $explicitCode = isset($types[strtoupper($explicitRaw)])
                    ? strtoupper($explicitRaw)
                    : (isset($typesByName[compare_key($explicitRaw)])
                        ? (string)$typesByName[compare_key($explicitRaw)]['code']
                        : self::aliasForType($explicitRaw));
                if ($explicitCode !== null && !isset($types[$explicitCode])) {
                    $explicitCode = null;
                }
            }

            $code = $explicitCode
                ?? $subCode
                ?? $sheetType
                ?? (isset($types[strtoupper($typeRaw)]) ? strtoupper($typeRaw) : null);

            $type = $code
                ? ($types[$code] ?? null)
                : ($typesByName[compare_key($typeRaw)] ?? null);

            /*
             * Then the alias table.
             *
             * A sheet says "Halkhata" and the register calls it Printing.
             * Rather than force one vocabulary onto the other, a
             * confirmed alias links them — and an admin can add the next
             * one without a developer.
             */
            if (!$type && $typeRaw !== '') {
                $aliasCode = self::aliasForType($typeRaw);

                if ($aliasCode && isset($types[$aliasCode])) {
                    $type = $types[$aliasCode];
                }
            }

            /* Last resort: the head the person chose for the whole file.
               Deliberately last, so it only fills a genuine gap and never
               overrides what a row actually says. */
            if (!$type && self::$defaultType) {
                $defaultCode = self::unitHead(self::$defaultType, $types, $typesByName);
                $type        = $defaultCode ? ($types[$defaultCode] ?? null) : null;
            }

            /* No column names this row's head: the head picked for the
               file, else the head its records already have -- see
               $listHead above. Only the tab name was saying otherwise. */
            if ($explicitCode === null && $typeRaw === '') {
                $keep = null;
                if (self::$defaultType) {
                    $chosen = self::unitHead(self::$defaultType, $types, $typesByName);
                    $keep   = $chosen ? ($types[$chosen] ?? null) : null;
                }
                $keep ??= $typesById[$versionHeads[$index] ?? $listHead ?? 0] ?? null;
                if ($keep === null && $mediaHead !== null && ($type['category'] ?? '') === 'DIGITAL') {
                    $keep = $mediaHead;
                }
                if ($keep !== null && (int)$keep['id'] !== (int)($type['id'] ?? 0)) {
                    if ($type && !$keptNoted) {
                        $keptNoted  = true;
                        $warnings[] = ['field' => 'type', 'message' =>
                            'Filed under "' . $keep['name'] . '", the head of the records this file updates, '
                            . 'not "' . $type['name'] . '" as the tab name suggests. Add a Media Head or '
                            . 'Activity Head column to choose row by row.'];
                    }
                    $type = $keep;
                }
            }

            if (!$type) {
                $errors[] = ['field' => 'type', 'message' => $typeRaw === ''
                    ? 'Nothing says which activity head these rows are. The tab is '
                      . 'called "' . $sheet . '", which does not match any head in '
                      . Sbu::name() . '. Either rename the tab to the head name, map '
                      . 'a column to "Activity head", or pick a head for the whole '
                      . 'file above.'
                    : "\"$typeRaw\" is not a known head. Add it under Admin, or pick a "
                      . 'head for the whole file above.'];
            }

            /*
             * Will these rows be anywhere but the activity register?
             *
             * A row can import perfectly and then be looked for on the
             * page its work belongs to and not be there, because the
             * page decides what it shows from the head's name and that
             * head's name reads as nothing in particular. Found weeks
             * later, if at all, and indistinguishable from the import
             * having failed.
             *
             * Said here instead, while the file is still on screen and
             * nothing has been written. A note, not an error: the
             * register is a legitimate home for a head that belongs to
             * no page, and only the person uploading knows which this
             * is. Visibility heads only -- the ones with a page to miss.
             */
            if ($type && ($type['category'] ?? '') === 'VISIBILITY'
                && !isset($strandedNoted[(int)$type['id']])) {

                $claim = CementSheetPosmService::classify($type);

                if (!$claim['posm'] && !$claim['ooh']) {
                    $strandedNoted[(int)$type['id']] = true;
                    $warnings[] = ['field' => 'type', 'message' =>
                        '"' . $type['name'] . '" is not claimed by the POSM page or the OOH page, '
                        . 'so these rows will show on the activity register and nowhere else. '
                        . 'If they belong on one of those pages, set this head\'s budget head to '
                        . 'POSM, OOH or "POSM & OOH" under Admin -> Activity heads. Importing '
                        . 'is not affected.'];
                }
            }

            /* --- division: never guessed --- */
            $divisionRaw = self::get($row, 'division_name', self::H['division_name']);
            $division    = ['id' => null, 'candidates' => []];

            /* "Yes" / "No" in a Region column is a column filled one
               place off (Design Required?), not a region. */
            if (in_array(compare_key($divisionRaw), ['yes', 'no', 'y', 'n', 'na', 'n a'], true)) {
                $warnings[]  = ['field' => 'division', 'message' => 'Region reads "' . $divisionRaw
                    . '", which is not a region; treated as blank.'];
                $divisionRaw = '';
            }

            if ($divisionRaw !== '') {
                $division = CementSheetResolveService::resolve('DIVISION', $divisionRaw);
            }

            /*
             * A region the master list has not met yet.
             *
             * This used to fail the row outright. On one POSM file that
             * silently discarded 21 of 42 lines over the single word
             * "Dhaka", which is ambiguous between Dhaka-East, -West and
             * -Out and so matched none of them. The file reported
             * itself loaded and the register stayed half empty.
             *
             * A name nobody has confirmed is a question, not a fault in
             * the row: everything else about it is already parsed. It
             * is raised as one, the wizard offers the candidates, and
             * one answer resolves it for every row and every future
             * upload.
             *
             * A blank region stays an error — there is nothing to ask.
             */
            $divisionBlank = false;

            /* No region, but a territory the list knows under exactly one
               region: that region. Only a blank region with nothing to go
               on is left for a person. */
            if ($divisionRaw === '' && !$division['id']) {
                $fromTerritory = self::divisionOfTerritory(
                    self::get($row, 'territory_name', self::H['territory_name'])
                );
                if ($fromTerritory) {
                    $division    = ['id' => $fromTerritory['id'], 'candidates' => []];
                    $divisionRaw = $fromTerritory['name'];
                    $warnings[]  = ['field' => 'division', 'message' => 'Region was blank; taken as "'
                        . $fromTerritory['name'] . '" from the territory.'];
                }
            }

            if ($type && (int)$type['requires_region'] === 1 && !$division['id']) {
                if ($divisionRaw === '') {
                    /* Decided below, once the row's identity is known: a
                       file with no Region column that corrects an
                       existing record keeps that record's region. */
                    $divisionBlank = true;
                } else {
                    $questions[] = [
                        'field'       => 'division',
                        'entity_type' => 'DIVISION',
                        'message'     => "Region \"$divisionRaw\" is not on the master list yet.",
                        'raw'         => $divisionRaw,
                        'candidates'  => $division['candidates'] ?? [],
                    ];

                    $unresolved['DIVISION'][$divisionRaw] = $division['candidates'] ?? [];
                }
            }

            /* --- dates --- */
            $plannedDate = self::parseDate(self::get($row, 'planned_date', self::H['planned_date']));

            if (!$plannedDate) {
                $errors[] = ['field' => 'planned_date',
                             'message' => 'Planned date is missing or unreadable.'];
            }

            $executedDate = self::parseDate(self::get($row, 'executed_date', self::H['executed_date']));

            /* Lateness basis comes from the type, so a work order is not
               judged against the day it was raised. */
            $dueDate = self::parseDate(self::get($row, 'due_date', self::H['due_date']));

            $basis = match ($type['lateness_mode'] ?? 'PLANNED_DATE') {
                'DUE_DATE' => 'DUE',
                'NONE'     => 'NONE',
                default    => 'PLANNED',
            };

            /*
             * A DUE basis with no due date measures nothing.
             *
             * activities.deadline, days_late and is_late are all
             * generated from lateness_basis: with 'DUE' and a null
             * due_date every one of them comes out NULL. On the FY26
             * register that was 364 of 467 rows -- four whole
             * workstreams -- and the dashboard reported 0 overdue
             * while 238 activities sat past their planned date with
             * nothing executed. A blank column silently switched the
             * lateness reporting off.
             *
             * Most tracker sheets have no Due Date column at all, so
             * this is the normal case, not the edge one. When the file
             * gives no due date the planned date is the only agreed
             * date there is, and it is what the business means by
             * late. Types set to NONE still opt out.
             */
            if ($basis === 'DUE' && $dueDate === null) {
                /*
                 * A head that declares a turnaround already has its
                 * deadline: the planned date plus that many days.
                 *
                 * Falling straight through to PLANNED judged a shop
                 * sign against the day the job was raised. "Production
                 * and install" carries a 30-day lead precisely because
                 * nobody expects it done that afternoon, so an install
                 * ten days later was reported late when it was three
                 * weeks early. Users reported it as the system calling
                 * ordinary work late, and they were right.
                 *
                 * The lead time is not invented here -- it is the value
                 * the head itself declares in default_lead_days, the
                 * same number CementSheetActivityService::suggestedDueDate() puts
                 * in front of anyone raising one of these by hand.
                 *
                 * A head with no lead time still falls through to
                 * PLANNED, which keeps the behaviour that stopped 364
                 * rows reporting no lateness at all.
                 */
                $lead = (int)($type['default_lead_days'] ?? 0);

                /* The lead time runs from when the work order was
                   actually raised. A sign initiated three weeks after
                   its planned date and installed a week later was being
                   reported late against a clock that started before the
                   order existed. No initiation date: the planned date. */
                $leadFrom = self::parseDate(self::get($row, 'initiated_date', self::H['initiated_date']))
                    ?: $plannedDate;

                if ($lead > 0 && $leadFrom) {
                    $dueDate = date('Y-m-d', strtotime($leadFrom . ' +' . $lead . ' days'));
                } else {
                    $basis = 'PLANNED';
                }
            }

            /* --- territory: found, linked, or created under the region --- */
            $territoryRaw = self::get($row, 'territory_name', self::H['territory_name']);
            /* "National" in the Territory column, or the region's own name
               repeated there, is not a territory: it made a territory
               called "National" under the National region. */
            if ($territoryRaw !== '' && (in_array(compare_key($territoryRaw), ['national', 'all', 'all bangladesh', 'bangladesh', 'n a', 'na'], true)
                || compare_key($territoryRaw) === compare_key($divisionRaw))) {
                $territoryRaw = '';
            }

            /* Under the National region there are no territories. A name
               there on a POSM / printing row is the ITEM (Ispat's sheet:
               Territory "PVC Festoon", "Vinyl Sticker"), not a place to
               create -- kept as the row's item instead. */
            $itemFromTerritory = null;
            $national = self::nationalDivision();
            if ($territoryRaw !== '' && $national && (int)($division['id'] ?? 0) === $national['id']
                && ($type['category'] ?? '') === 'VISIBILITY'
                && self::divisionOfTerritory($territoryRaw) === null) {
                $itemFromTerritory = $territoryRaw;
                $territoryRaw      = '';
                $warnings[] = ['field' => 'territory', 'message' => '"' . $itemFromTerritory
                    . '" in the Territory column of a National row is read as the item, not a place.'];
            }
            [$territoryId, $territoryCreate, $territoryNote] = self::resolveTerritory(
                $territoryRaw,
                $division['id'] ? (int)$division['id'] : null,
                $division['id'] ? ($divisionNames[(int)$division['id']] ?? null) : null
            );
            if ($territoryNote !== null) {
                $warnings[] = ['field' => 'territory', 'message' => $territoryNote];
            }

            /*
             * A type column that named no head is still information.
             * "Seminar Type: Small Contractor Meet" on a sheet whose tab
             * already says which head it is describes the KIND of
             * seminar -- that is what the segment field is for. It was
             * being read, found not to be a head, and dropped.
             */
            $segment = self::get($row, 'segment', self::H['segment']) ?: $itemFromTerritory;
            if ($segment === null && $typeRaw !== '' && $type
                && compare_key($typeRaw) !== compare_key((string)$type['name'])
                && compare_key($typeRaw) !== compare_key((string)$type['code'])) {
                $segment = $typeRaw;
            }

            /* --- vendor / channel: found, linked, or added --- */
            [$vendorId, $vendorCreate, $vendorNote] = self::resolveVendor(
                self::get($row, 'vendor_name', self::H['vendor_name'])
            );
            /* Said once per file, on the first row that names it -- not on all 200. */
            if ($vendorNote !== null && !isset($vendorNoted[$vendorNote])) {
                $vendorNoted[$vendorNote] = true;
                $warnings[] = ['field' => 'vendor', 'message' => $vendorNote];
            }

            $title       = self::get($row, 'title', self::H['title']) ?: null;
            $description = self::get($row, 'description', self::H['description']) ?: null;
            if ($description !== null && $title !== null && compare_key($description) === compare_key($title)) {
                $description = null;
            }

            $line['staged'] = [
                'legacy_id'          => self::get($row, 'legacy_id', self::H['legacy_id']) ?: null,
                'activity_type_id'   => $type ? (int)$type['id'] : null,
                'title'              => $title,
                'description'        => $description,
                'division_id'        => $division['id'],
                'territory_id'       => $territoryId,
                'territory_create'   => $territoryCreate,
                'territory_name'     => $territoryRaw ?: null,
                'location'           => self::get($row, 'location', self::H['location']) ?: null,
                'segment'            => $segment,
                'owner_role'         => self::get($row, 'owner_name', self::H['owner_name']) ?: null,
                'owner_id'           => self::softResolve('STAFF',  self::get($row, 'owner_name', self::H['owner_name'])),
                'vendor_id'          => $vendorId,
                'vendor_create'      => $vendorCreate,
                'campaign'           => self::get($row, 'campaign', self::H['campaign'])
                                        ?: (self::$brand !== null && in_array($type['category'] ?? '', ['MEDIA', 'DIGITAL'], true)
                                            ? self::$brand : null),
                'planned_date'       => $plannedDate,
                'initiated_date'     => self::parseDate(self::get($row, 'initiated_date', self::H['initiated_date'])),
                'due_date'           => $dueDate,
                'executed_date'      => $executedDate,
                'lateness_basis'     => $basis,
                'planned_quantity'   => self::parseNumber(self::get($row, 'planned_quantity', self::H['planned_qty'])),
                'initiated_quantity' => self::parseNumber(self::get($row, 'initiated_quantity', self::H['initiated_qty'])),
                'actual_quantity'    => self::parseNumber(self::get($row, 'actual_quantity', self::H['actual_qty'])),
                'planned_cost'       => self::parseNumber(self::get($row, 'planned_cost', self::H['planned_cost'])),
                'actual_cost'        => self::parseNumber(self::get($row, 'actual_cost', self::H['actual_cost'])),
                'boost_amount'       => self::parseNumber(self::get($row, 'boost_amount', self::H['boost_amount'])),
                'boost_reach'        => self::parseNumber(self::get($row, 'boost_reach', self::H['boost_reach'])),
                'topic'              => self::get($row, 'topic', self::H['topic']) ?: null,
                'status'             => self::parseStatus(self::get($row, 'status', self::H['status']), $executedDate),
                'priority'           => self::parsePriority(self::get($row, 'priority', self::H['priority'])),
                'platform'           => self::get($row, 'platform', self::H['platform']) ?: null,
                'content_type'       => self::get($row, 'content_type', self::H['content_type']) ?: null,
                'proof_link'         => self::get($row, 'proof_link', self::H['proof_link']) ?: null,
                'remarks'            => self::get($row, 'remarks', self::H['remarks']) ?: null,
                'source_sheet'       => $sheet,
                'extra_fields'       => self::leftovers((array)$raw),
            ];

            /*
             * A media buy or content post that is done -- actual date in,
             * status completed or published -- but has no "Actual Qty"
             * counts what was planned: the row is the buy. Cement Sheet's
             * media buying files fill Actual Publish Date and Actual Spend
             * and leave Actual Qty empty, so 292 finished buys showed no
             * quantity anywhere.
             */
            if (in_array($type['category'] ?? '', ['MEDIA', 'DIGITAL'], true)
                && $line['staged']['actual_quantity'] === null
                && $line['staged']['planned_quantity'] !== null
                && $line['staged']['executed_date'] !== null
                && in_array($line['staged']['status'], ['COMPLETED', 'PUBLISHED', 'INSTALLED'], true)) {
                $line['staged']['actual_quantity'] = $line['staged']['planned_quantity'];
                $line['staged']['actual_quantity_filled'] = true;
            }

            if (isset(self::$versionByRow[$index])) {
                $line['staged']['version_of'] = (int)self::$versionByRow[$index];
            }
            /* Always, updates included: an update must stay on the list it was filed under. */
            $line['staged']['source_sheet'] = self::sheetForHead($sheet, $line['staged']['activity_type_id'], $type['name'] ?? null);
            if (empty($line['staged']['version_of'])) {
                if ($line['staged']['source_sheet'] !== $sheet && !isset($headNoted[$line['staged']['source_sheet']])) {
                    $headNoted[$line['staged']['source_sheet']] = true;
                    $warnings[] = ['field' => 'legacy_id', 'message' =>
                        "Tab \"$sheet\" already holds another head's list with its own IDs, so these "
                        . ($type['name'] ?? '') . " rows are kept as a separate list (\"{$line['staged']['source_sheet']}\"). "
                        . 'Nothing is overwritten.'];
                }
            }

            /*
             * A list ID (DIG-2609K7QX-0001) is the record's identity on its
             * own: found on the register, this row updates that record --
             * a changed date included -- and it stays on the tab it was
             * filed under. A second row carrying the same ID (a row copied
             * in Excel) is loaded as ID-2, so neither overwrites the other.
             */
            if (isset(self::$rowListId[$index])) {
                $lid = self::$rowListId[$index];
                if ($lid !== strtoupper((string)$line['staged']['legacy_id'])) {
                    $warnings[] = ['field' => 'legacy_id', 'message' =>
                        'ID "' . $line['staged']['legacy_id'] . '" is on an earlier row of this file too (a copied row), '
                        . "so this row is kept as \"$lid\". Give it an empty row's ID in Excel to make that permanent."];
                }
                $line['staged']['legacy_id'] = $lid;
                if (isset(self::$listIdHits[$lid])) {
                    $line['staged']['version_of']   = self::$listIdHits[$lid]['id'];
                    $line['staged']['source_sheet'] = self::$listIdHits[$lid]['sheet'];
                }
            } else {
                /*
                 * No template ID on this row. If the reference it does
                 * carry names one live record on this list, and the file
                 * uses that reference once, then that is the record this
                 * row is -- whatever the file has been renamed to since.
                 * Only replaces a guess made from the file name; a
                 * template ID above has already decided and is left be.
                 */
                $lid = strtoupper(trim((string)($line['staged']['legacy_id'] ?? '')));

                if ($lid !== '' && isset(self::$looseIdHits[$lid])) {
                    $line['staged']['version_of']   = self::$looseIdHits[$lid]['id'];
                    $line['staged']['source_sheet'] = self::$looseIdHits[$lid]['sheet'];
                }
            }

            /*
             * A media buy with no title or no channel cannot be told
             * apart from the next one on the Media Buying page, and the
             * channel is the whole point of the record. The template
             * marks both required; this is where that is held to.
             */
            if ($type && ($type['category'] ?? '') === 'MEDIA') {
                /* Loaded either way -- a blank here is a gap to fill in
                   later, not a reason to lose the row. */
                if (!$line['staged']['vendor_id'] && empty($line['staged']['vendor_create'])) {
                    $warnings[] = ['field' => 'vendor', 'message' => 'Channel / Publication is blank, so this buy '
                        . 'shows under "No channel" on Media Buying. Fill it in when known.'];
                }
                if (!$line['staged']['title']) {
                    $line['staged']['title'] = trim((string)$type['name'] . ' '
                        . ($line['staged']['campaign'] ?? '') . ' ' . ($line['staged']['planned_date'] ?? ''));
                    $warnings[] = ['field' => 'title', 'message' => 'Title / Placement was blank; named "'
                        . $line['staged']['title'] . '".'];
                }
            }

            /*
             * A blank region is an error -- unless the file has no Region
             * column at all and the row updates a record that already has
             * one. The export -> correct -> upload round trip carries only
             * the columns somebody kept, and "Region is blank" on every
             * row was the wall it hit.
             */
            if ($divisionBlank) {
                $keepsRegion = !self::has('division_name') && self::hasIdentity($line['staged']);

                $national = $keepsRegion ? null : self::nationalDivision();

                if ($national) {
                    /* Loaded under the unit's National region rather than
                       lost; flagged so it can be corrected in the grid. */
                    $line['staged']['division_id'] = $national['id'];
                    $warnings[] = ['field' => 'division', 'message' => 'Region is blank, so this row is filed '
                        . 'under "' . $national['name'] . '". Type the region here if it belongs to one.'];
                } elseif (!$keepsRegion) {
                    $errors[] = [
                        'field'   => 'division',
                        'message' => 'Region is blank and this workstream needs one. Type the region '
                                   . '(a division of ' . Sbu::name() . ').',
                    ];
                }
            }

            /*
             * An ID that already belongs to a different place.
             *
             * The templates number their IDs from the row number, so every
             * file made from one starts again at POSM-001. A1 uploaded its
             * shop-sign list as two such files on the same tab; the second
             * was read as an update of the first and 116 outlets were
             * overwritten with other outlets. Same tab, same ID, same date
             * but another outlet in another territory is not a correction
             * -- it is a different record, and it is held back with the
             * way out rather than written over the one already there.
             */
            if (!$errors && empty($line['staged']['version_of']) && ($clash = self::placeClash($line['staged']))) {
                $s = $line['staged'];
                $errors[] = ['field' => 'legacy_id', 'message' =>
                    "ID {$s['legacy_id']} on tab \"{$s['source_sheet']}\" already belongs to another place: "
                    . "{$clash['activity_code']} at \"{$clash['location']}\""
                    . ($clash['territory'] ? " ({$clash['territory']})" : '')
                    . ($clash['file_name'] ? ", from {$clash['file_name']}" : '')
                    . ". This row is \"{$s['location']}\". Loading it would overwrite that record, so it is held back. "
                    . 'Two lists are using the same IDs (the template numbers them from the row, so every new file '
                    . 'starts again at 001). Upload this file with its tab renamed, e.g. "'
                    . $s['source_sheet'] . ' 2", or give the row an ID that is not used yet.'];
            }

            /*
             * Identity and duplicates -- only worth asking of a row that
             * is otherwise loadable.
             */
            $isDuplicate = false;

            if (!$errors) {
                $s = $line['staged'];

                if (!empty($s['version_of'])) {
                    $was = Database::pdo()->prepare('SELECT activity_code, planned_date FROM activities WHERE id = ?');
                    $was->execute([(int)$s['version_of']]);
                    $was = $was->fetch() ?: ['activity_code' => '#' . $s['version_of'], 'planned_date' => null];
                    $warnings[] = ['field' => 'version', 'message' => self::isListId((string)$s['legacy_id'])
                        ? "Updates {$was['activity_code']} (same ID {$s['legacy_id']})."
                        : "Updates {$was['activity_code']}, which your earlier upload of this file created."];
                    if ($was['planned_date'] && $s['planned_date'] && $was['planned_date'] !== $s['planned_date']) {
                        $warnings[] = ['field' => 'planned_date', 'message' =>
                            "Planned date changes from {$was['planned_date']} to {$s['planned_date']} on {$was['activity_code']}."];
                    }
                } elseif ($ren = self::renamedMatch($s)) {
                    $warnings[] = ['field' => 'legacy_id', 'message' =>
                        "Same seminar as {$ren['activity_code']} (loaded earlier as {$ren['legacy_id']}) -- only the ID "
                        . "changed, so that record is updated and renamed {$s['legacy_id']}; no copy is made."];
                } elseif ($mv = self::movedPlan($s)) {
                    $moving[(int)$mv['id']] = true;
                    $warnings[] = ['field' => 'planned_date', 'message' =>
                        "Plan {$s['legacy_id']} ({$mv['activity_code']}) was dated {$mv['planned_date']} and is now "
                        . "{$s['planned_date']}: the planned record is moved to the new date, not copied."];
                } elseif ($ms = self::movedSheet($s)) {
                    $warnings[] = ['field' => 'legacy_id', 'message' =>
                        "Same record as {$ms['activity_code']}, loaded earlier from sheet \"{$ms['source_sheet']}\": "
                        . 'it is updated and now filed under this sheet; no copy is made.'];
                } elseif ($om = self::outletMatch($s)) {
                    $warnings[] = ['field' => 'legacy_id', 'message' =>
                        "Same item, outlet and planned date as {$om['activity_code']} (list \"{$om['source_sheet']}\""
                        . ($om['legacy_id'] ? ", ID {$om['legacy_id']}" : '') . '): that record is updated and '
                        . 'filed under this list; no copy is made.'];
                } elseif ($reused = self::reusedId($s)) {
                    $warnings[] = ['field' => 'legacy_id', 'message' =>
                        "ID \"{$s['legacy_id']}\" is also used on tab \"{$s['source_sheet']}\" by $reused. "
                        . 'This row has a different date, so it is added as its own record -- nothing is '
                        . 'overwritten and it is not a duplicate. Only if you meant to move that record to '
                        . 'this date, edit it instead.'];
                }

                $identified = self::hasIdentity($s);
                $allowed    = self::duplicateAllowed($line['row_number']);

                /* A row that carries its own ID is its own record. On a content
                   calendar or media plan the ID names the post: two posts on the
                   same day, same vendor, same theme are still two posts. */
                $ownId    = trim((string)($s['legacy_id'] ?? ''));
                $mediaRow = in_array($type['category'] ?? '', ['DIGITAL', 'MEDIA'], true)
                    || $s['platform'] || $s['content_type'] || $s['boost_amount'] !== null;

                if (!$identified && $ownId !== '' && $mediaRow && ($dup = self::duplicateOf($s))) {
                    $warnings[] = ['field' => 'repeat', 'message' =>
                        "Same details as {$dup['activity_code']}" . ($dup['legacy_id'] ? " (ID {$dup['legacy_id']})" : '')
                        . " already on the register, but this row has its own ID \"$ownId\", so it is added as a "
                        . 'separate record.'];
                } elseif (!$identified && ($dup = self::duplicateOf($s))) {
                    $isDuplicate = true;
                    $line['dup_id'] = (int)$dup['id'];
                    $where = $dup['legacy_id']
                        ? "{$dup['activity_code']} (from sheet \"{$dup['source_sheet']}\", ID {$dup['legacy_id']})"
                        : $dup['activity_code'];
                    $warnings[] = ['field' => 'duplicate', 'message' => $allowed
                        ? "Looks the same as $where -- kept on your say-so."
                        : "Looks the same as $where already on the register: same head, region, territory, "
                          . 'planned date, quantity, cost and title. Held back. Use "Keep anyway" if both really happened.'];
                } elseif (!$identified && ($gone = self::removedAsDuplicate($s))) {
                    /* This exact row (sheet, ID, planned date) was taken off
                       the register by a clean-up as a copy of another record.
                       Uploading the same file again must not bring it back. */
                    $isDuplicate = true;
                    $warnings[] = ['field' => 'duplicate', 'message' => $allowed
                        ? "Was removed on {$gone['deleted_on']} as a copy -- loaded again on your say-so."
                        : "This row was removed from the register on {$gone['deleted_on']} as a copy "
                          . "(\"{$gone['reason']}\"). Held back so the copy does not come back. "
                          . 'Use "Keep anyway" if it is a separate event.'];
                }

                /* Everything that can tell two rows apart. A content calendar or a
                   media plan has many posts a day with the same theme and no cost;
                   vendor, platform, format, boost and link separate them, and on
                   those lists the content ID is the post's own identity. */
                $fp = implode('|', [
                    $s['activity_type_id'], $s['planned_date'], (int)$s['division_id'],
                    (int)$s['territory_id'], $s['territory_create']['name'] ?? '',
                    $s['planned_quantity'], $s['planned_cost'], $s['actual_cost'], $s['title'],
                    (int)$s['vendor_id'], $s['vendor_create']['name'] ?? '', $s['platform'], $s['content_type'],
                    $s['topic'], $s['boost_amount'], $s['boost_reach'], $s['proof_link'], $s['location'],
                    $s['executed_date'], $s['actual_quantity'], $s['campaign'],
                ]);
                $firstId = isset($seenContent[$fp]) ? ($seenIds[$fp] ?? '') : '';
                if (isset($seenContent[$fp]) && $ownId !== '' && strcasecmp($ownId, $firstId) !== 0) {
                    /* Different IDs: two records. Said once, never held back. */
                    $warnings[] = ['field' => 'repeat', 'message' =>
                        "Same details as row {$seenContent[$fp]}" . ($firstId !== '' ? " ($firstId)" : '')
                        . ", but this row has its own ID \"$ownId\", so it is loaded as a separate record. "
                        . 'If it is really a copy, remove it here.'];
                } elseif (isset($seenContent[$fp])) {
                    if ($identified) {
                        // Both already on the register (kept earlier on purpose): just a note.
                        $warnings[] = ['field' => 'repeat', 'message' =>
                            "Identical to row {$seenContent[$fp]} of this file apart from the ID. Both are already "
                            . 'on the register, so both are kept.'];
                    } elseif (!$isDuplicate) {
                        $isDuplicate = true;
                        $warnings[] = ['field' => 'duplicate', 'message' => $allowed
                            ? "Identical to row {$seenContent[$fp]} of this file apart from the ID -- loaded as a "
                              . 'second event on your say-so.'
                            : "Identical to row {$seenContent[$fp]} of this file apart from the ID: same head, region, "
                              . 'territory, date, quantity and cost. Held back as a copy. Use "Keep anyway" if two '
                              . 'events really happened that day.'];
                    }
                } else {
                    $seenContent[$fp] = $line['row_number'];
                    $seenIds[$fp]     = $ownId;
                }
            }

            $line['errors']    = $errors;
            $line['questions'] = $questions;
            $line['warnings']  = $warnings;

            /* FAILED  — cannot be written, and no answer would change it.
               ASKING  — complete but for a name nobody has confirmed.
               WARNED  — a copy of something already loaded; held unless allowed.
               PENDING — ready (possibly with warnings attached). */
            $line['status'] = $errors ? 'FAILED'
                : ($questions ? 'ASKING'
                : ($isDuplicate && !self::duplicateAllowed($line['row_number']) ? 'WARNED' : 'PENDING'));

            $staged[] = $line;
        }

        /*
         * Register rows from this sheet that the file no longer has.
         *
         * A file is usually the whole list for its sheet, so a row on the
         * register that is not in the file is a row somebody deleted or
         * renumbered in Excel. They are listed for the person, who can
         * tick "remove them" -- never removed on their own.
         */
        /*
         * A row held as a copy of a planned record that ANOTHER row of
         * this file moves to a new date is not a copy: once that row
         * lands, the record it looked like is on a different day.
         */
        $claimed = [];
        foreach ($staged as $line) {
            if ($line['status'] !== 'FAILED' && !empty($line['staged']['legacy_id'])
                && ($id = self::identityOf($line['staged']))) {
                $claimed[$id] = true;
            }
        }
        foreach ($staged as &$line) {
            if ($line['status'] === 'WARNED' && !empty($line['dup_id']) && isset($moving[$line['dup_id']])) {
                $line['status']   = 'PENDING';
                $line['warnings'] = array_values(array_filter(
                    $line['warnings'], fn($w) => ($w['field'] ?? '') !== 'duplicate'
                ));
            }
            unset($line['dup_id']);
        }
        unset($line);

        $stale = self::staleRows($sheet, $staged, $claimed);

        return [
            'sheet'      => $sheet,
            'rows'       => $staged,
            'stale'      => $stale,
            'version'    => self::$versionInfo,
            'separate_list' => self::$listInfo,
            'date_order' => self::dateOrder(),
            'summary'    => [
                'total'      => count($staged),
                'ready'      => count(array_filter($staged, fn($r) => $r['status'] === 'PENDING')),
                'asking'     => count(array_filter($staged, fn($r) => $r['status'] === 'ASKING')),
                'failed'     => count(array_filter($staged, fn($r) => $r['status'] === 'FAILED')),
                'duplicates' => count(array_filter($staged, fn($r) => $r['status'] === 'WARNED')),
                'warned'     => count(array_filter($staged, fn($r) => $r['status'] === 'PENDING'
                                    && array_filter($r['warnings'], fn($w) => !in_array($w['field'], ['repeat', 'version'], true)))),
                'updates'    => count(array_filter($staged, fn($r) => $r['status'] === 'PENDING'
                                    && !empty($r['staged']['version_of']))),
                'repeats'    => count(array_filter($staged, fn($r) => $r['status'] === 'PENDING'
                                    && array_filter($r['warnings'], fn($w) => $w['field'] === 'repeat'))),
                'territories_new' => count(array_unique(array_filter(array_map(
                    fn($r) => $r['staged']['territory_create']
                        ? compare_key((string)$r['staged']['territory_create']['name']) . '|' . $r['staged']['territory_create']['division_id']
                        : null,
                    $staged
                )))),
            ],
            'present'    => array_keys(self::$present),
            'unresolved' => $unresolved,

            /* Columns the mapping did not cover, read from the file's
               own headers instead. Empty on a mapping that covers
               everything, which is the normal case. */
            'map_gaps'   => self::mapGaps(),
        ];
    }


    /* ============================================================
       ASSETS

       Same staging contract as activities: nothing reaches the
       register without being parsed, resolved and shown to a human
       first. The asset sheet's own words — "Asset Type", "Size
       (sft)", "Dealer" — are what the columns are matched on.
    ============================================================ */

    private const AH = [
        /* "POSM ID" is what the tracker calls the ID on the sheet the
           assets actually come from. Without it every asset imported
           with a null legacy_id and could never be matched again, so a
           second import created a duplicate of every sign. */
        'legacy_id'    => ['Asset ID','POSM ID','OOH ID','ID','Code','Sl'],
        'type_code'    => ['Asset Type','Type'],
        'name'         => ['Asset Name','Name','Description','Location / Outlet'],
        'division'     => ['Region','Division','Zone'],
        'territory'    => ['Territory / City','Territory','City'],
        'partner'      => ['Dealer','Retailer','Trade Partner','Outlet','Shop Name'],
        'address'      => ['Address','Location','Site'],
        'vendor'       => ['Vendor','Supplier','Agency'],
        'install_date' => ['Install Date','Actual Install Date','Installation Date','Date'],
        'planned_date' => ['Planned Date','Planned Install Date','Plan Date','Target Date'],
        'expiry_date'  => ['Expiry Date','Contract End','Valid Till'],
        'lifetime'     => ['Lifetime (months)','Contract Months','Duration'],
        'size_sqft'    => ['Size (sft)','Size Sqft','Sqft','SFT','Size'],
        /* What it cost; for a sign not up yet, what it is budgeted to cost. */
        'fabrication'  => ['Fabrication Cost','Making Cost','Cost','Actual Spend','Actual Cost',
                           'Budget Plan','Planned Cost','Estimated Cost','Budget'],
        'rental'       => ['Rental','Rent','Rental Amount'],
        'status'       => ['Status'],
        'condition'    => ['Condition'],
        'contract_ref' => ['Contract Ref','Agreement No','Contract'],
        'latitude'     => ['Latitude','Lat'],
        'longitude'    => ['Longitude','Lng','Long'],
    ];

    /*
     * Which "Asset Type" values in the POSM & OOH sheet are standing
     * assets rather than consumables.
     *
     * That sheet feeds two registers at once. A Shop Sign can be found
     * on a wall next year and needs renewing; a Sticker is handed out
     * and gone. Importing stickers as assets would fill the renewal
     * pipeline with things that cannot be renewed.
     */
    private const ASSET_TYPE_VALUES = [
        'shop sign'   => 'AST_SHOPSIGN',
        'billboard'   => 'AST_BILLBOARD',
        'light box'   => 'AST_LIGHTBOX',
        'backlit box' => 'AST_LIGHTBOX',
        'neon sign'   => 'AST_NEONSIGN',
        'gantry'      => 'AST_GANTRY',
        'unipole'     => 'AST_UNIPOLE',
        'wall painting' => 'AST_WALLPAINT',
        'name plate'  => 'AST_NAMEPLATE',
        'kiosk'       => 'AST_KIOSK',
        'bus shelter' => 'AST_BUSSHELTER',
        'road sign'   => 'AST_ROADSIGN',
        'banner'      => 'AST_BANNER',
        'vehicle'     => 'AST_VEHICLE',
    ];

    /** Match loosely: "Backlit Box Gabtoli. (renewal)" is a backlit box. */
    /**
     * Is this row a standing asset, and which kind?
     *
     * The built-in keyword list came first and covers the obvious
     * words. It did not know "Lighting signboard", which is what 278
     * rows of a real shop sign file call a shop sign — so every one of
     * them was skipped as a consumable and the asset register stayed
     * empty.
     *
     * The alias list on asset_types is consulted first, because it is
     * the part an admin can edit. The keywords remain as the fallback.
     */
    private static function assetTypeCode(string $raw): ?string
    {
        if (trim($raw) === '') {
            return null;
        }

        if ($alias = self::aliasForType($raw, 'asset_types')) {
            return $alias;
        }

        $key = compare_key($raw);

        foreach (self::ASSET_TYPE_VALUES as $needle => $code) {
            if (str_contains($key, $needle)) {
                return $code;
            }
        }

        return null;
    }

    /** The asset type code a free-text name suggests (Shop Sign, Billboard ...), or null. */
    public static function assetTypeFor(string $raw): ?string
    {
        return self::assetTypeCode($raw);
    }

    public static function previewAssetsPublic(string $sheet, array $rows): array
    { self::sniffDateOrder($rows); return self::previewAssets($sheet, $rows); }

    private static function previewAssets(string $sheet, array $rows): array
    {
        $types = self::indexBy(CementSheetMasterService::assetTypes(), 'code');
        $byName = self::indexBy(CementSheetMasterService::assetTypes(), 'name', true);

        $staged = [];
        $unresolved = [];
        $skipped = [];

        /* Does this file say when things were installed? Then a row with
           no install date is one still to be done -- see assetStatus(). */
        $tracksInstall = false;
        foreach ($rows as $raw) {
            if (self::parseDate(self::get(norm_row((array)$raw), 'install_date', self::AH['install_date']))) {
                $tracksInstall = true;
                break;
            }
        }

        foreach ($rows as $index => $raw) {
            $row = norm_row((array)$raw);
            $errors = [];

            $typeRaw = self::get($row, 'asset_type_code', self::AH['type_code']);

            /* Consumables share the sheet with assets. Skip them here
               rather than reporting them as failures — they are not
               errors, they simply belong in the activity register. */
            $code = self::assetTypeCode($typeRaw);

            /*
             * ASSET_TYPE_VALUES holds A1 Polymer's codes, same as
             * SHEET_TYPE does on the activity side. A unit that entered
             * its own asset types through Admin will have called a shop
             * sign SHOPSIGN or SHOP_SIGN rather than AST_SHOPSIGN, and
             * an untranslated code would send a perfectly good row down
             * the "unknown asset type" path. Translate before use.
             */
            if ($code !== null) {
                $code = self::unitHead($code, $types, $byName) ?? $code;
            }

            if (!$code && $typeRaw !== '') {
                $skipped[$typeRaw] = ($skipped[$typeRaw] ?? 0) + 1;
                continue;
            }

            $type = ($code ? ($types[$code] ?? null) : null)
                 ?? $types[strtoupper($typeRaw)]
                 ?? $byName[compare_key($typeRaw)]
                 ?? null;

            if (!$type) {
                $errors[] = ['field' => 'asset_type',
                             'message' => "Unknown asset type '$typeRaw'. Add it under Admin first."];
            }

            $divRaw = self::get($row, 'division_name', self::AH['division']);
            $division = $divRaw !== ''
                ? CementSheetResolveService::resolve('DIVISION', $divRaw)
                : ['id' => null, 'candidates' => []];

            $questions = [];

            if ($divRaw !== '' && !$division['id']) {
                $questions[] = [
                    'field'       => 'division',
                    'entity_type' => 'DIVISION',
                    'message'     => "Region \"$divRaw\" is not on the master list yet.",
                    'raw'         => $divRaw,
                    'candidates'  => $division['candidates'] ?? [],
                ];

                $unresolved['DIVISION'][$divRaw] = $division['candidates'] ?? [];
            }

            /* The POSM sheet has no asset-name column; the site is in
               "Location / Outlet". Build a readable name from the type
               and the place rather than demanding a column that does
               not exist. */
            $place = pick($row, ['Location / Outlet', 'Location', 'Outlet', 'Site']);
            $name  = self::get($row, 'name', ['Asset Name', 'Name', 'Description']);

            if ($name === '') {
                $name = trim(($typeRaw !== '' ? $typeRaw : 'Asset')
                       . ($place !== '' ? ' — ' . $place : ''));
            }

            if (trim($name) === '') {
                $errors[] = ['field' => 'name', 'message' => 'The asset needs a name or a location.'];
            }

            $partnerRaw = self::get($row, 'partner_name', self::AH['partner']) ?: $place;
            $partnerId  = $partnerRaw !== ''
                ? CementSheetResolveService::resolve('TRADE_PARTNER', $partnerRaw)['id'] : null;

            /*
             * A shop sign belongs to a dealer — but the POSM sheet has
             * no dealer column, only "Location / Outlet". Refusing the
             * row would reject every shop sign in the file, which is
             * the opposite of useful.
             *
             * So the place is recorded as the site owner and the row
             * loads. The dealer link is a data-quality gap to close
             * later, not a reason to lose fourteen signs today.
             */
            $warnings = [];

            if ($type && (int)$type['requires_partner'] === 1 && !$partnerId) {
                $warnings[] = $partnerRaw !== '' || $place !== ''
                    ? 'Dealer not matched to the master list; the location is recorded instead.'
                    : 'No dealer or location named for this sign.';
            }

            $staged[] = [
                'row_number' => (int)(self::$rowNumbers[$index] ?? ($index + 2)),
                'raw'        => $raw,
                'staged'     => [
                    'legacy_id'        => self::get($row, 'legacy_id', self::AH['legacy_id']) ?: null,
                    'asset_type_id'    => $type ? (int)$type['id'] : null,
                    'name'             => $name ?: null,
                    'division_id'      => $division['id'],
                    'territory_id'     => self::softResolve('TERRITORY', self::get($row, 'territory_name', self::AH['territory'])),
                    'trade_partner_id' => $partnerId,
                    'site_owner_name'  => $partnerRaw ?: null,
                    'address'          => (self::get($row, 'address', self::AH['address']) ?: $place) ?: null,
                    'vendor_id'        => self::softResolve('VENDOR', self::get($row, 'vendor_name', self::AH['vendor'])),
                    'install_date'     => self::parseDate(self::get($row, 'install_date', self::AH['install_date'])),
                    'planned_date'     => self::parseDate(self::get($row, 'planned_date', self::AH['planned_date'])),
                    'expiry_date'      => self::parseDate(self::get($row, 'expiry_date', self::AH['expiry_date'])),
                    'lifetime_months'  => (int)self::parseNumber(self::get($row, 'lifetime_months', self::AH['lifetime'])) ?: null,
                    'size_sqft'        => self::parseNumber(self::get($row, 'size_sqft', self::AH['size_sqft'])),
                    'fabrication_cost' => self::parseNumber(self::get($row, 'fabrication_cost', self::AH['fabrication'])),
                    'rental_amount'    => self::parseNumber(self::get($row, 'rental_amount', self::AH['rental'])),
                    'contract_ref'     => self::get($row, 'contract_ref', self::AH['contract_ref']) ?: null,
                    'latitude'         => self::parseNumber(self::get($row, 'latitude', self::AH['latitude'])),
                    'longitude'        => self::parseNumber(self::get($row, 'longitude', self::AH['longitude'])),
                    'status'           => self::assetStatus(
                        self::get($row, 'status', self::AH['status']),
                        self::parseDate(self::get($row, 'install_date', self::AH['install_date'])),
                        self::parseDate(self::get($row, 'planned_date', self::AH['planned_date'])),
                        $tracksInstall
                    ),
                    'source_sheet'     => $sheet,
                ],
                'errors'    => $errors,
                'questions' => $questions,
                'warnings'  => $warnings,
                'status'    => $errors ? 'FAILED' : ($questions ? 'ASKING' : 'PENDING'),
            ];
        }

        /* The same template filled for another set of outlets is another list. */
        $list = self::assetList($sheet, $staged);
        if ($list !== null) {
            $sheet = $list['sheet'];
        }

        return [
            'sheet'      => $sheet,
            'rows'       => $staged,
            'separate_list' => $list['info'] ?? null,
            'date_order' => self::dateOrder(),
            'summary'    => [
                'total'  => count($staged),
                'planned' => count(array_filter($staged, fn($r) => $r['status'] !== 'FAILED'
                                && in_array($r['staged']['status'], ['REQUESTED', 'APPROVED', 'IN_FABRICATION'], true))),
                'live'    => count(array_filter($staged, fn($r) => $r['status'] !== 'FAILED'
                                && !in_array($r['staged']['status'], ['REQUESTED', 'APPROVED', 'IN_FABRICATION'], true))),
                'ready'  => count(array_filter($staged, fn($r) => $r['status'] === 'PENDING')),
                'asking' => count(array_filter($staged, fn($r) => $r['status'] === 'ASKING')),
                'failed' => count(array_filter($staged, fn($r) => $r['status'] === 'FAILED')),
            ],
            'unresolved' => $unresolved,
            'skipped'    => $skipped,

            /* Rows the file contained, before anything was set aside.
               commit() reconciles against this so a row cannot leave
               without being counted somewhere. */
            'considered' => count($rows),
        ];
    }

    /**
     * What a row's Status says about the asset.
     *
     * Done (installed, completed, live) is a standing asset. Anything
     * still to come -- planned, pending, in progress -- is recorded as
     * planned (REQUESTED), not as a sign already on the wall: 247 "live"
     * assets with no install date came from a blank Status being read as
     * LIVE on job-tracker rows that were not installed yet.
     *
     * A blank Status follows the dates: installed on a date is live; a
     * planned date with no install date, or a blank row in a file that
     * gives install dates for others, is planned; a file with no dates
     * at all is an inventory of what is standing, as before.
     */
    private static function assetStatus(string $value, ?string $installDate = null, ?string $plannedDate = null,
                                        bool $fileTracksInstall = false): string
    {
        $v = compare_key($value);
        $has = static fn(string ...$words): bool => (bool)array_filter($words, static fn($w) => str_contains($v, $w));

        return match (true) {
            /* What became of a sign that was up. */
            $has('renew')                                                => 'RENEWED',
            $has('expire')                                               => 'EXPIRED',
            $has('remove', 'cancel')                                     => 'REMOVED',
            $has('damage', 'broken')                                     => 'DAMAGED',
            /* A recorded install date outranks any wording. */
            $installDate !== null                                        => 'LIVE',
            /* "Not installed", "Incomplete", "Undelivered": not done. */
            $has('not install', 'not complete', 'not done', 'not start', 'not deliver', 'not yet', 'yet to',
                 'incomplete', 'uninstall', 'undeliver', 'unfinish')     => 'REQUESTED',
            $has('install', 'live', 'complete', 'done', 'deliver', 'execut', 'finish', 'active', 'standing',
                 'existing', 'running', 'good')                          => 'LIVE',
            $has('pending', 'plan', 'upcoming', 'to be', 'tbd', 'request', 'schedul', 'progress', 'ongoing',
                 'on going', 'initiat', 'fabric', 'production', 'wip', 'in design', 'printing', 'processing',
                 'approve', 'hold', 'block')                             => 'REQUESTED',
            $plannedDate !== null || $fileTracksInstall                  => 'REQUESTED',
            default                                                      => 'LIVE',
        };
    }

    /** Asset tabs holding another file's list that reuses this file's IDs (see "one template, several lists"). */
    private static array $otherAssetLists = [];

    /** The outlet in an asset's name: "Shop Sign — Saha Enterprise" -> "Saha Enterprise". */
    private static function assetPlace(?string $name): string
    {
        $parts = preg_split('/\s+[—–-]\s+/u', (string)$name) ?: [];
        return trim((string)end($parts));
    }

    /**
     * Which list on this tab an asset file belongs to. The asset register
     * knows a row by tab + ID, and the templates start every file at
     * POSM-001: a second list of signs on the same tab used to be written
     * over the first, sign by sign. Returns null when nothing changes.
     */
    private static function assetList(string $sheet, array &$staged): ?array
    {
        self::$otherAssetLists = [];
        $byId = [];
        foreach ($staged as $i => $line) {
            $lid = strtoupper((string)($line['staged']['legacy_id'] ?? ''));
            if ($lid !== '' && $line['status'] !== 'FAILED') {
                $byId[$lid][] = $i;
            }
        }
        if (!$byId) {
            return null;
        }
        $listIds = count(array_filter(array_keys($byId), [self::class, 'isListId'])) >= 0.8 * count($byId);

        $groups = [];
        foreach (array_chunk(array_map('strval', array_keys($byId)), 500) as $chunk) {
            $sql = 'SELECT source_sheet, legacy_id, name, address, site_owner_name FROM assets
                     WHERE sbu_id = ? AND deleted_at IS NULL AND legacy_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';
            $args = array_merge([Sbu::id()], $chunk);
            if (!$listIds) {
                $sql .= ' AND (source_sheet = ? OR source_sheet LIKE ?)';
                $args[] = $sheet;
                $args[] = str_replace(['%', '_'], ['\\%', '\\_'], $sheet) . ' · %';
            }
            $stmt = Database::pdo()->prepare($sql);
            $stmt->execute($args);
            foreach ($stmt->fetchAll() as $r) {
                $g = &$groups[(string)$r['source_sheet']];
                $g ??= ['hits' => 0, 'same' => 0, 'diff' => 0];
                foreach ($byId[strtoupper((string)$r['legacy_id'])] ?? [] as $i) {
                    $f = $staged[$i]['staged'];
                    $g['hits']++;
                    /* The same sign if its name, its address or its owner agrees
                       (any one of them); another sign only if none does. */
                    $votes = [
                        compare_key((string)($f['name'] ?? '')) !== '' && compare_key((string)($f['name'] ?? '')) === compare_key((string)$r['name']) ? 1 : 0,
                        self::samePlace((string)($f['site_owner_name'] ?? ''), '', (string)$r['site_owner_name'], ''),
                        self::samePlace((string)($f['address'] ?? ''), '', (string)$r['address'], ''),
                        self::samePlace(self::assetPlace($f['name'] ?? ''), '', self::assetPlace($r['name']), ''),
                    ];
                    $v = in_array(1, $votes, true) ? 1 : (in_array(-1, $votes, true) ? -1 : 0);
                    if ($v > 0) $g['same']++;
                    if ($v < 0) $g['diff']++;
                    break;
                }
                unset($g);
            }
        }
        $others = array_filter($groups, static fn(array $g): bool => self::isOtherList($g['hits'], $g['same'], $g['diff']));
        self::$otherAssetLists = array_map('strval', array_keys($others));
        /* "Mine" needs proof: some of its signs are these signs. */
        $mine = array_filter(array_diff_key($groups, $others), static fn(array $g): bool => $g['same'] > 0);
        uasort($mine, static fn(array $x, array $y): int => [$y['same'], $y['hits']] <=> [$x['same'], $x['hits']]);
        $home = $mine ? (string)array_key_first($mine) : null;

        $info = null;
        $settled = self::settledList($sheet);
        if ($settled !== null) {
            if ($settled === $sheet && !$others) {
                return null;
            }
            $name = $settled;                    /* where the preview of the whole file put it */
            self::$otherAssetLists = array_values(array_filter(array_map('strval', array_keys($groups)),
                static fn(string $g): bool => $g !== $settled));
        } elseif ($home !== null && ($others || ($home !== $sheet && $mine[$home]['hits'] >= 0.3 * count($byId)))) {
            $name = $home;                       /* loaded before as its own list: stay there */
            self::$otherAssetLists = array_values(array_filter(array_map('strval', array_keys($groups)),
                static fn(string $g): bool => $g !== $home));
        } elseif ($others && $home === null) {
            self::$otherAssetLists = array_map('strval', array_keys($groups));
            $label = self::$fileName !== null ? self::listLabel(self::$fileName) : '';
            $name  = self::freeListName($sheet, $label !== '' ? mb_substr($sheet . ' · ' . $label, 0, 120) : null, 'assets');
            $first = array_key_first($others);
            $info  = ['tab' => (string)$first, 'name' => $name, 'other_records' => (int)$others[$first]['hits'],
                'shared_ids' => (int)$others[$first]['hits'], 'file' => self::$fileName, 'places' => true];
        } else {
            return null;
        }

        foreach ($staged as &$line) {
            $line['staged']['source_sheet'] = $name;
        }
        unset($line);

        return ['sheet' => $name, 'info' => $info];
    }

    /** The live asset an activity with this ID at this outlet already made, or 0. */
    private static function assetMadeByActivity(PDO $pdo, array $s): int
    {
        $stmt = $pdo->prepare(
            'SELECT x.id, a.location, x.address, x.site_owner_name, x.name
               FROM activities a JOIN assets x ON x.source_activity_id = a.id AND x.sbu_id = a.sbu_id
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND x.deleted_at IS NULL
                AND a.legacy_id = ? AND x.legacy_id IS NULL AND x.asset_type_id = ?'
        );
        $stmt->execute([Sbu::id(), $s['legacy_id'], (int)$s['asset_type_id']]);
        $hits = [];
        foreach ($stmt->fetchAll() as $r) {
            foreach ([[$s['site_owner_name'] ?? '', $r['location']], [$s['address'] ?? '', $r['location']],
                      [$s['address'] ?? '', $r['address']], [self::assetPlace($s['name'] ?? ''), self::assetPlace($r['name'])]] as [$mine, $theirs]) {
                if (self::samePlace((string)$mine, '', (string)$theirs, '') > 0) {
                    if (!self::alreadyTouched('asset', (int)$r['id'])) {
                        $hits[(int)$r['id']] = true;
                    }
                    break;
                }
            }
        }

        return count($hits) === 1 ? (int)array_key_first($hits) : 0;
    }

    private static function upsertAsset(PDO $pdo, array $s, int $batchId): int
    {
        $existing = 0;

        if ($s['legacy_id']) {
            /*
             * deleted_at IS NULL, and it has to be here.
             *
             * Without it this matched rows that had been removed. Clear
             * the asset register and re-upload the same sheet -- which
             * is the ordinary way to correct a bad import -- and every
             * row found its own tombstone, updated it, and reported
             * "already identical". The record stayed deleted, so it was
             * not on the register and not on any report, while the
             * import called it loaded.
             *
             * verifyWritten() caught it, because that one does filter
             * on deleted_at: 159 written, 159 not readable afterwards.
             * That is exactly the alarm it exists to raise, and it
             * raised it on the first real occasion.
             *
             * Excluding deleted rows here is NOT the answer, and the
             * test that proved it is worth recording: with the filter
             * on, all 158 rows failed instead, because the unique key
             * (sbu_id, source_sheet, legacy_id) spans deleted rows too.
             * A second POSM-046 cannot exist whether the first is on
             * the books or not.
             *
             * So the row IS matched, deleted or not, and the update
             * below clears deleted_at. Re-importing a sheet after
             * clearing the register puts those assets back, which is
             * what somebody who deletes and re-uploads is asking for.
             */
            /* Since 006 the unique key ignores deleted rows, so a live
               match is preferred and a deleted one is only resurrected
               when there is no live record for the ID. */
            $stmt = $pdo->prepare(
                'SELECT id FROM assets
                 WHERE sbu_id = ? AND source_sheet = ? AND legacy_id = ?
                 ORDER BY (deleted_at IS NULL) DESC, id DESC LIMIT 1');
            $stmt->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id']]);
            $existing = (int)($stmt->fetchColumn() ?: 0);

            /* A list ID is unique to its file: found under any tab -- except a
               tab that holds another file's list using the same IDs. */
            if (!$existing && self::isListId($s['legacy_id'])) {
                $not = self::$otherAssetLists
                    ? ' AND source_sheet NOT IN (' . implode(',', array_fill(0, count(self::$otherAssetLists), '?')) . ')' : '';
                $stmt = $pdo->prepare(
                    'SELECT id FROM assets WHERE sbu_id = ? AND legacy_id = ?' . $not . '
                     ORDER BY (deleted_at IS NULL) DESC, id DESC LIMIT 1');
                $stmt->execute(array_merge([Sbu::id(), $s['legacy_id']], self::$otherAssetLists));
                $existing = (int)($stmt->fetchColumn() ?: 0);
            }

            /*
             * The same row, already on the asset register because it was
             * uploaded on the Activities page with "also add to Assets"
             * ticked. That asset has no ID of its own (it is known by its
             * activity), so matching on tab + ID alone made a second sign
             * at the same outlet. Same ID, same outlet: it is that asset,
             * and it takes this row's ID so the next upload finds it.
             */
            if (!$existing && ($via = self::assetMadeByActivity($pdo, $s))) {
                $existing = $via;
                $pdo->prepare('UPDATE assets SET source_sheet = ?, legacy_id = ? WHERE id = ? AND sbu_id = ? AND legacy_id IS NULL')
                    ->execute([$s['source_sheet'], $s['legacy_id'], $existing, Sbu::id()]);
            }
        }

        /*
         * The natural key is for sheets with NO ID column, and only for
         * those.
         *
         * It matches on type, name and division. The POSM sheet has no
         * asset-name column, so the name is built as
         * "<type> - <outlet>" -- which makes two lighted signs at the
         * same shop generate the same name. Ispat's POP sheet has eight
         * such shops; M/S Mannan Enterprise has three lit signs, each
         * with its own POSM ID.
         *
         * Falling through to that guess when the row DOES carry an ID
         * threw away the better evidence. POSM-115 is not on the
         * register, which settles it: it is a new sign. Instead it
         * matched the record POSM-076 had just created, the
         * already-touched guard caught it, and eight genuine assets
         * were refused.
         *
         * The guard was right to refuse -- without it POSM-115 would
         * have overwritten POSM-076 and both would have counted as
         * loaded. But the fall-through should not have happened at all.
         * An ID that matches nothing means create.
         */
        if (!$existing && !$s['legacy_id'] && $s['name']) {
            $stmt = $pdo->prepare(
                'SELECT id FROM assets
                 WHERE sbu_id = ? AND source_sheet = ? AND asset_type_id = ? AND name = ?
                   AND COALESCE(division_id, 0) = ? AND deleted_at IS NULL
                 LIMIT 1'
            );
            $stmt->execute([
                Sbu::id(), $s['source_sheet'], $s['asset_type_id'], $s['name'],
                (int)($s['division_id'] ?? 0),
            ]);
            $existing = (int)($stmt->fetchColumn() ?: 0);
        }

        /* The expiry rule lives in AssetService and is reused here, so an
           imported asset and a typed one derive their expiry identically. */
        $typeStmt = $pdo->prepare(
            'SELECT default_lifetime_months FROM asset_types WHERE id = ? AND sbu_id = ?'
        );
        $typeStmt->execute([(int)$s['asset_type_id'], Sbu::id()]);

        $typeRow = $typeStmt->fetch();

        [$expiry, $lifetime, $derived] = CementSheetAssetService::resolveExpiry(
            $s['install_date'], $s['expiry_date'], $s['lifetime_months'],
            $typeRow ? (int)$typeRow['default_lifetime_months'] : null
        );

        $cols = [$s['asset_type_id'], $s['name'], $s['division_id'], $s['territory_id'],
                 $s['trade_partner_id'], $s['site_owner_name'], $s['address'],
                 $s['latitude'], $s['longitude'], $s['size_sqft'], $s['vendor_id'],
                 $s['install_date'], $lifetime, $expiry, $derived ? 1 : 0,
                 $s['fabrication_cost'], $s['rental_amount'], $s['contract_ref'], $s['status']];

        if ($existing) {
            if (self::alreadyTouched('asset', $existing)) {
                self::refuseDuplicate('the asset', (string)($s['legacy_id'] ?: $s['name']));
            }

            self::touch('asset', $existing);

            $update = $pdo->prepare(
                'UPDATE assets SET asset_type_id=?, name=?, division_id=?, territory_id=?,
                   trade_partner_id=?, site_owner_name=?, address=?, latitude=?, longitude=?,
                   size_sqft=?, vendor_id=?, install_date=?, lifetime_months=?, expiry_date=?,
                   expiry_is_derived=?, fabrication_cost=?, rental_amount=?, contract_ref=?,
                   status=?, planned_date=COALESCE(?, planned_date), deleted_at=NULL, deleted_reason=NULL WHERE id=?'
            );

            $update->execute(array_merge($cols, [$s['planned_date'] ?? null, $existing]));

            /* Bookkeeping apart from the change test -- see the note in
               upsertActivity(). */
            self::$lastAction = $update->rowCount() > 0 ? 'UPDATED' : 'UNCHANGED';

            $pdo->prepare(
                'UPDATE assets SET import_batch_id=?, source_channel=? WHERE id=?'
            )->execute([$batchId, 'EXCEL', $existing]);

            self::stampLine($pdo, 'assets', $existing, self::lineFor($s['source_sheet'] ?? null, $s['name'] ?? null));

            self::syncActivity($pdo, $existing);

            return $existing;
        }

        $short = strtoupper(substr(preg_replace('/[^A-Z0-9]/i', '',
            (string)$pdo->query('SELECT code FROM asset_types
                 WHERE id=' . (int)$s['asset_type_id'] . ' AND ' . Sbu::sql())
                        ->fetchColumn()), 0, 6));

        $divCode = 'NAT';

        if ($s['division_id']) {
            $st = $pdo->prepare('SELECT code FROM divisions WHERE id = ? AND sbu_id = ?');
            $st->execute([$s['division_id'], Sbu::id()]);
            $divCode = (string)($st->fetchColumn() ?: 'NAT');
        }

        $year = CementSheetMetricsService::yearOf($s['install_date'] ?: date('Y-m-d'));
        $code = next_sequence($pdo, 'assets', 'asset_code', "$short-$divCode-$year");

        $pdo->prepare(
            'INSERT INTO assets
             (asset_code, asset_type_id, name, division_id, territory_id, trade_partner_id,
              site_owner_name, address, latitude, longitude, size_sqft, vendor_id,
              install_date, lifetime_months, expiry_date, expiry_is_derived,
              fabrication_cost, rental_amount, contract_ref, status,
              source_sheet, legacy_id, source_channel, import_batch_id, created_by, planned_date, line_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute(array_merge([$code], $cols, [
            $s['source_sheet'], $s['legacy_id'], 'EXCEL', $batchId, $_SESSION['user_id'] ?? null,
            $s['planned_date'] ?? null,
            self::lineFor($s['source_sheet'] ?? null, $s['name'] ?? null),
        ]));

        $new = (int)$pdo->lastInsertId();

        self::touch('asset', $new);
        self::$lastAction = 'CREATED';

        self::syncActivity($pdo, $new);

        return $new;
    }


    /* ============================================================
       GIFT AND MEDIA STOCK

       The sheet is a stock COUNT. It says what was on the shelf on one
       date; it does not say what moved to get there. The register is
       the opposite -- stock on hand is never stored, only the
       movements that add up to it, so a balance and its own history
       cannot drift apart.

       Bridging the two is the whole of this importer. Each row becomes
       exactly one dated stock-take movement: the difference between
       what the ledger already says and what the sheet declares. A
       closing figure of 1,521 against a ledger reading 1,725 writes a
       204 OUT on that date, and the register now reads 1,521 -- with
       the arithmetic on record rather than asserted.

       Three consequences worth knowing about:

       1. Re-uploading the same date REPLACES that date's count rather
          than adding a second one. The row is keyed on (unit, item,
          date, STOCKTAKE:<date>), so a corrected sheet corrects the
          register instead of doubling it. The template promises this
          and the key is what keeps the promise.

       2. Correcting an OLD date re-derives every later count for that
          item, because each one measured itself against the baseline
          the old count set. Left alone, fixing March would quietly
          make April wrong -- and nothing would say so.

       3. A count that agrees with the ledger still writes a row, as an
          ADJUST of zero. v_gift_stock counts IN and OUT only, so it
          moves no balance, and "somebody counted that day and the
          books were right" is worth keeping.

       Opening, Received and Issued are read and written into the
       movement's remarks, but nothing is derived from them. That is
       why a depot sheet carrying only a closing figure still uploads
       cleanly, which is the whole reason the template has the shape
       it has.
    ============================================================ */

    private const GH = [
        'stock_date'   => ['Reporting Date','Stock Date','As On','As On Date','Count Date','Date'],
        'unit_name'    => ['Unit','Business Unit','Unit Name','SBU','Company','Factory'],
        'category'     => ['Category','G&M','Gift/Media','Item Category','Head'],
        'item_code'    => ['Item Code','Material Code','Product Code','SKU','Code'],
        'item_name'    => ['Item Name','Item','Particulars','Product','Description','Material'],
        'uom'          => ['Unit of Measure','Unit of Measurement','UOM','Measure'],
        'opening_qty'  => ['Opening Stock','Opening Balance','Opening Qty','Opening'],
        'received_qty' => ['Received','Received Qty','Receipt','Inward','In'],
        'issued_qty'   => ['Issued','Issued Qty','Issue','Outward','Delivered','Out'],
        'closing_qty'  => ['Closing Stock','Closing Balance','Closing Qty','Current Stock',
                           'Closing','Balance','On Hand','Stock'],
        'rate'         => ['Rate','Unit Cost','Unit Price','Price'],
        'value'        => ['Value','Stock Value','Total Value','Amount'],
        'location'     => ['Location','Store','Depot','Warehouse','Godown'],
        'source_ref'   => ['Source Ref','Challan','Doc Ref','Reference','Ref'],
        'remarks'      => ['Remarks','Note','Notes','Comment','Comments'],
    ];

    /**
     * What a "Unit" column holds when it means the measure, not the
     * company.
     *
     * The group store sheet's Unit column names the business unit; the
     * depot sheet's names pcs, set or box. The header is the same word
     * on both, so the VALUE has to settle it.
     */
    private const UOM_WORDS = [
        'pcs','pc','piece','pieces','set','sets','box','boxes','pkt','packet',
        'pack','packs','kg','gm','gram','grams','litre','liter','ltr','ft','feet',
        'sft','sqft','roll','rolls','bag','bags','dozen','nos','no','unit','units',
    ];

    /**
     * Spellings of a business unit that no column in `sbu` carries.
     *
     * The store sheet writes AOPL and ACSL; the sbu table holds
     * A1POLYMER and ANSHEET. Matching on code, name, short name and
     * prefix covers most of it; this covers the rest. Matched on the
     * whole compared string, never a substring, so "Cement" and
     * "Cement Sheet" stay two different units.
     */
    private const UNIT_ALIASES = [
        'aopl' => 'A1POLYMER', 'aop' => 'A1POLYMER', 'a one polymer' => 'A1POLYMER',
        'a one polymer limited' => 'A1POLYMER', 'a 1 polymer' => 'A1POLYMER',
        'polymer' => 'A1POLYMER',
        'acl' => 'ANCEMENT', 'anwar cement limited' => 'ANCEMENT',
        'ail' => 'ANISPAT', 'anwar ispat limited' => 'ANISPAT',
        'acsl' => 'ANSHEET', 'anwar cement sheet limited' => 'ANSHEET',
        'group' => 'HEADOFFICE', 'anwar group' => 'HEADOFFICE', 'ho' => 'HEADOFFICE',
        'head office' => 'HEADOFFICE', 'corporate' => 'HEADOFFICE',
    ];

    /** The marker that tells a counted row apart from a typed one. */
    private const STOCKTAKE_REF = 'STOCKTAKE:';

    private static function previewGifts(string $sheet, array $rows): array
    {
        /*
         * Head Office reads every unit and writes to none, which the
         * guard triggers enforce whatever a page believes. Saying so
         * here, once, is better than three hundred identical
         * "cross-unit insert refused" errors from the database.
         */
        if (Sbu::isGroup()) {
            throw new InvalidArgumentException(
                'Head Office holds no stock of its own, so there is nothing here for '
                . 'these rows to load into. Sign in to the unit the sheet belongs to '
                . 'and upload it there.' . "\n\n"
                . 'Nothing has been staged or loaded.'
            );
        }

        $units    = self::unitIndex();
        $items    = self::giftCatalogue();
        $staged   = [];
        $skipped  = [];
        $skippedRows = [];
        $newItems = [];

        foreach ($rows as $index => $raw) {
            $row      = norm_row((array)$raw);
            $errors   = [];
            $warnings = [];
            $rowNo    = (int)(self::$rowNumbers[$index] ?? ($index + 2));

            $name     = self::get($row, 'item_name', self::GH['item_name']);
            $code     = self::get($row, 'item_code', self::GH['item_code']);
            $uom      = self::get($row, 'uom', self::GH['uom']);
            $unitRaw  = self::get($row, 'unit_name', self::GH['unit_name']);
            $category = self::giftCategory(self::get($row, 'category', self::GH['category']));

            /* A "Unit" column holding "Pcs" on a sheet with no measure
               column is the measure, not a company nobody has heard of. */
            if ($unitRaw !== '' && $uom === ''
                && !isset($units[compare_key($unitRaw)])
                && in_array(compare_key($unitRaw), self::UOM_WORDS, true)) {
                $uom     = $unitRaw;
                $unitRaw = '';
            }

            /* --------------------------------------------------------
               Whose stock is this?
            -------------------------------------------------------- */
            if ($unitRaw !== '') {
                $unit = $units[compare_key($unitRaw)] ?? null;

                /*
                 * "AOPL-Meida" is one cell doing two jobs.
                 *
                 * The group store sheet has a single G&M column holding
                 * "AOPL-Meida" and "AIL-Meida", and folding it into this
                 * template means splitting it across Unit and Category.
                 * Whoever does that by hand sometimes pastes the whole
                 * value into one of the two. Read the unit out of it
                 * rather than refuse a row that plainly says AOPL -- and
                 * take the category from it too, if the sheet gave none.
                 */
                if (!$unit) {
                    [$stripped, $impliedCategory] = self::splitUnitAndCategory($unitRaw);

                    if ($stripped !== '' && isset($units[$stripped])) {
                        $unit = $units[$stripped];

                        if ($impliedCategory !== '' && $category === '') {
                            $category = $impliedCategory;
                        }
                    }
                }

                if (!$unit) {
                    $errors[] = [
                        'field'   => 'unit',
                        'message' => '"' . $unitRaw . '" is not a business unit on this '
                            . 'system, so there is no telling whose stock this row is. '
                            . 'The units are: '
                            . implode(', ', array_column(Sbu::all(), 'name')) . '.',
                    ];
                } elseif ((int)$unit['id'] !== Sbu::id()) {
                    /*
                     * Not a failure. The group store sheet carries every
                     * unit's stock in one file, and a row belonging to
                     * Anwar Ispat is a perfectly good row -- just not
                     * one this session may write, and the database
                     * would refuse it anyway.
                     *
                     * Set aside, counted, and named by unit, so the
                     * same file can be uploaded again from there. The
                     * one thing that must not happen is it vanishing
                     * without a number attached to it.
                     */
                    $label           = (string)$unit['name'];
                    $skipped[$label] = ($skipped[$label] ?? 0) + 1;
                    $skippedRows[$rowNo] = $label;
                    continue;
                }
            }

            /* --------------------------------------------------------
               When was it counted?
            -------------------------------------------------------- */
            $date = self::parseDate(self::get($row, 'stock_date', self::GH['stock_date']))
                 ?? self::$defaultDate;

            if (!$date) {
                $errors[] = [
                    'field'   => 'stock_date',
                    'message' => 'No reporting date on this row, and none set for the '
                        . 'file. A count with no date cannot be filed against one.',
                ];
            }

            /* --------------------------------------------------------
               The only figure that counts.
            -------------------------------------------------------- */
            $closingRaw = self::get($row, 'closing_qty', self::GH['closing_qty']);

            if ($closingRaw === '') {
                $closingRaw = self::giftDatedColumn($row, self::GH['closing_qty']);
            }

            $closing = self::parseNumber($closingRaw);

            if ($closingRaw === '' || $closing === null) {
                $errors[] = [
                    'field'   => 'closing_qty',
                    'message' => 'No closing stock on this row. It is the only figure '
                        . 'the register treats as the balance, so a row without it '
                        . 'reports nothing.',
                ];
            } elseif ($closing < 0) {
                $errors[] = [
                    'field'   => 'closing_qty',
                    'message' => 'Closing stock reads "' . $closingRaw . '". A shelf '
                        . 'cannot hold less than nothing, so this is a typing error '
                        . 'rather than a balance.',
                ];
            }

            if ($name === '') {
                $errors[] = [
                    'field'   => 'item_name',
                    'message' => 'The row has no item name, so there is nothing to '
                        . 'count it against.',
                ];
            }

            /* --------------------------------------------------------
               Which item?
            -------------------------------------------------------- */
            $match = null;

            if ($code !== '') {
                $match = $items['code'][strtoupper($code)] ?? null;
            }

            if (!$match && $name !== '') {
                $match = $items['name'][compare_key($name)] ?? null;
            }

            if (!$match && $name !== '') {
                /*
                 * "Cap (AOP)", "Cap ( ACSL)" and "Cap (ACL)" are three
                 * spellings of one item on the group sheet. Nothing
                 * here merges them -- deciding that two items are the
                 * same item is exactly the guess this system does not
                 * make -- but the person is told before a second "Cap"
                 * joins the catalogue.
                 */
                if ($close = self::closestGiftItem($name, $items['name'])) {
                    $warnings[] = 'Nothing on the catalogue is called "' . $name
                        . '" yet; the closest is "' . $close . '". If they are the '
                        . 'same thing, use one spelling. If not, this adds a second item.';
                }

                $newItems[$name] = true;
            }

            /* --------------------------------------------------------
               Rate: the price of ONE unit.

               The stock page values an item at on-hand x rate, so a
               line total typed into the Rate column multiplies itself:
               200 lunch pots at "1,30,000" read as Tk 2.60 crore. A
               rate that cannot be right is held for a person to check
               instead of being written into the valuation.
            -------------------------------------------------------- */
            $received = self::giftFigure($row, 'received_qty', self::GH['received_qty']);
            $issued   = self::giftFigure($row, 'issued_qty', self::GH['issued_qty']);
            $opening  = self::giftFigure($row, 'opening_qty', self::GH['opening_qty']);
            $rateRaw  = self::get($row, 'rate', self::GH['rate']);
            $valueRaw = self::get($row, 'value', self::GH['value']);
            $rate     = $rateRaw === '' ? null : self::parseNumber($rateRaw);
            $value    = $valueRaw === '' ? null : self::parseNumber($valueRaw);
            $basis    = ($received ?? 0) > 0 ? (float)$received
                      : (($closing ?? 0) > 0 ? (float)$closing : (float)($opening ?? 0));
            $basisOf  = ($received ?? 0) > 0 ? 'received' : (($closing ?? 0) > 0 ? 'closing' : 'opening');
            $uomLabel = $uom !== '' ? $uom : 'unit';
            $tk       = static fn(float $v): string => 'Tk ' . ($v >= 1e7
                ? number_format($v / 1e7, 2) . ' crore'
                : number_format($v, $v == floor($v) ? 0 : 2));
            $held     = false;

            if ($rateRaw !== '' && ($rate === null || $rate < 0)) {
                $errors[] = ['field' => 'rate', 'message' => 'Rate reads "' . $rateRaw
                    . '", which is not a price. Type the price of one ' . $uomLabel . ', or leave it blank.'];
            } elseif ($valueRaw !== '' && ($value === null || $value < 0)) {
                $errors[] = ['field' => 'value', 'message' => 'Value reads "' . $valueRaw
                    . '", which is not an amount. Correct it or leave it blank.'];
            } elseif ($rate === null && $value > 0 && $basis > 0) {
                /* The template's Value is Closing x Rate, so Closing is the
                   quantity to divide by when there is one. */
                [$q, $qOf] = ($closing ?? 0) > 0 ? [(float)$closing, 'closing'] : [$basis, $basisOf];
                $rate = round($value / $q, 2);
                $warnings[] = 'No Rate given, so it is worked out from Value: ' . $tk($value) . ' / '
                    . number_format($q) . ' ' . $qOf . ' = ' . $tk($rate) . ' per ' . $uomLabel . '.';
            } elseif ($rate > 0 && $value > 0 && $basis > 0
                      && !array_filter([$closing, $received, $opening, $issued],
                             static fn($q) => $q !== null && $q > 0
                                 && abs($rate * (float)$q - $value) <= max(1.0, 0.02 * $value))) {
                /* The template's Value is Closing x Rate; a sheet's own may be
                   Received x Rate. Any quantity on the row that explains the
                   value is fine -- only a value none of them explains is held. */
                $held = true;
                $warnings[] = ['field' => 'rate', 'hold' => true, 'message' =>
                    'Rate and Value disagree: ' . $tk($rate) . ' x ' . number_format($basis) . ' ' . $basisOf
                    . ' = ' . $tk($rate * $basis) . ', but Value says ' . $tk($value) . '. '
                    . (abs($rate - $value) <= 0.01 * $value
                        ? 'The Rate column holds the line total; the price of one ' . $uomLabel . ' is '
                          . $tk(round($value / $basis, 2)) . '. '
                        : '')
                    . 'Correct the Rate (price of ONE ' . $uomLabel . ') or the Value.'];
            } elseif ($rate > 0 && $basis > 0 && ($rate >= 20000 || $rate * $basis >= 1e7)) {
                $held = true;
                $warnings[] = ['field' => 'rate', 'hold' => true, 'message' =>
                    'Rate ' . $tk($rate) . ' per ' . $uomLabel . ' x ' . number_format($basis) . ' ' . $basisOf
                    . ' = ' . $tk($rate * $basis) . ' for this one line. If ' . $tk($rate)
                    . ' is the TOTAL for the line, the rate is ' . $tk(round($rate / $basis, 2))
                    . ' per ' . $uomLabel . '. Correct the Rate, or use "Keep anyway" if it is right.'];
            }

            if ($held && self::duplicateAllowed($rowNo)) {
                $held = false;
                foreach ($warnings as &$w) {
                    if (is_array($w) && ($w['field'] ?? '') === 'rate') {
                        $w['hold'] = false;
                        $w['message'] .= ' -- kept on your say-so.';
                    }
                }
                unset($w);
            }

            $staged[] = [
                'row_number' => $rowNo,
                'raw'        => $raw,
                'staged'     => [
                    'stock_date'   => $date,
                    'item_id'      => $match ? (int)$match['id'] : null,
                    'item_code'    => $code !== '' ? strtoupper($code) : null,
                    'item_name'    => $name ?: null,
                    'category'     => $category ?: null,
                    'uom'          => $uom !== '' ? $uom : null,
                    'opening_qty'  => $opening,
                    'received_qty' => $received,
                    'issued_qty'   => $issued,
                    'closing_qty'  => $closing,
                    'rate'         => $rate,
                    'value'        => $value,
                    'location'     => self::get($row, 'location', self::GH['location']) ?: null,
                    'source_ref'   => self::get($row, 'source_ref', self::GH['source_ref']) ?: null,
                    'remarks'      => self::get($row, 'remarks', self::GH['remarks']) ?: null,
                    'is_new_item'  => $match ? 0 : 1,
                    'source_sheet' => $sheet,
                ],
                'errors'    => $errors,
                'questions' => [],
                'warnings'  => $warnings,
                'status'    => $errors ? 'FAILED' : ($held ? 'WARNED' : 'PENDING'),
            ];
        }

        /* --------------------------------------------------------
           The same item, twice, on the same date.

           The depot counts one item in two lots -- old stock at 310
           and new stock at 420 -- and writes a row for each. Both are
           real stock and both have to be enlisted, so each becomes a
           lot of the one item rather than the second being refused and
           its quantity lost from the count.

           Two rows identical in both lot label and rate are not two
           lots; they are the same line written twice, and those are
           added together.

           Two rows sharing a CODE but naming different products are
           neither -- that is a coding error in the sheet, and filing
           447 vacuum flasks as a lot of hampers would bury it. Those
           are left alone, reach the write guard, and are refused by
           name.
        -------------------------------------------------------- */
        /* One code, two products: the second one gets a code of its own. */
        [$staged, $split] = self::splitSharedGiftCodes($staged, $items);

        [$staged, $merged, $lots] = self::assignGiftStockLots($staged);

        /* One shape for every warning. Plain-text notes used to sit
           beside {field, message} ones, and the commit reads
           $w['field'] -- a string there stopped the whole upload. */
        $mergedRows = [];

        foreach ($staged as &$line) {
            foreach ($line['folded'] ?? [] as $f) {
                $mergedRows[$f] = (int)$line['row_number'];
            }
            unset($line['folded']);
            $line['warnings'] = array_map(
                static fn($w) => is_array($w) ? $w : ['field' => 'note', 'message' => (string)$w],
                $line['warnings'] ?? []
            );
        }
        unset($line);

        return [
            'sheet'      => $sheet,
            'rows'       => $staged,
            'date_order' => self::dateOrder(),
            'summary'    => [
                'total'  => count($staged),
                'ready'  => count(array_filter($staged, fn($r) => $r['status'] === 'PENDING')),
                'asking' => 0,
                'failed' => count(array_filter($staged, fn($r) => $r['status'] === 'FAILED')),
                'checks' => count(array_filter($staged, fn($r) => $r['status'] === 'WARNED')),
                'merged' => $merged,
                'lots'   => $lots,
                'split'  => $split,
            ],
            'unresolved' => [],
            'skipped'    => $skipped,

            /* Which sheet rows went where, so the page can list every row
               of the file -- none of them simply disappears from view. */
            'skipped_rows' => (object)$skippedRows,
            'merged_rows'  => (object)$mergedRows,

            /* Rows folded into an earlier row. Counted, because every
               row in the file has to be accounted for and "added to
               another row" is a disposition, not a disappearance. */
            'merged'     => $merged,

            /* Rows enlisted as an extra lot of an item already counted
               on this date. They are loaded rows, not folded ones --
               named so the count is read rather than discovered. */
            'lots'       => $lots,

            /* Rows whose factory code already belonged to a different
               product, now catalogued under a code of their own. The
               catalogue gaining an entry is never allowed to be quiet. */
            'split'      => $split,

            /* Named before anything is written, so "this file adds 37
               items" is a sentence the person reads BEFORE committing
               rather than a discovery afterwards. */
            'new_items'  => array_keys($newItems),

            'considered' => count($rows),
        ];
    }

    /**
     * A quantity column whose heading carries the count date.
     *
     * The depot sheet renames its stock column every single time:
     * "Closing Stock-29.05.2024", "Opening Stock-13.03.20", "Current
     * Stock". Alias matching is exact on purpose -- fuzzy headings are
     * how a Content Type column ends up read as a workstream -- so
     * none of those match, and the row fails complaining that a figure
     * sitting right there in the file is missing.
     *
     * So: an exact alias first, and only if nothing matched, a heading
     * that BEGINS with one and continues in digits and separators.
     * "Closing Stock-29.05.2024" qualifies. "Stock Value" does not,
     * because "value" is a word, and that is the whole distinction --
     * a dated column and a differently-named column are not the same
     * problem.
     */
    /**
     * One factory code, two different products.
     *
     * 990070 is Gift (Hamper) on one row and Gift (Vacuum Flask) on the
     * next. Reading the code alone would file 447 vacuum flasks against
     * the hampers, so the second product is given a catalogue entry of
     * its own under a derived code -- the same way a row that arrives
     * with no code at all gets one.
     *
     * Only ever done when the file itself proves the clash: two rows,
     * one code, two different names. A single row whose name has
     * changed since last month is a rename, the code is still the
     * truth, and nothing here touches it.
     *
     * The name the catalogue already holds for that code keeps it, so
     * the same row keeps the same code on every upload from here on.
     *
     * @return array{0:array,1:int} rows, and how many were given their own code
     */
    private static function splitSharedGiftCodes(array $staged, array $items): array
    {
        $byCode = [];

        foreach ($staged as $i => $row) {
            if (!empty($row['errors'])) {
                continue;
            }

            $code = strtoupper((string)($row['staged']['item_code'] ?? ''));
            $name = compare_key((string)($row['staged']['item_name'] ?? ''));

            if ($code === '' || $name === '') {
                continue;
            }

            $byCode[$code][$name][] = $i;
        }

        $split = 0;

        foreach ($byCode as $code => $names) {
            if (count($names) < 2) {
                continue;
            }

            $held  = isset($items['code'][$code])
                ? compare_key((string)$items['code'][$code]['name'])
                : null;
            $keeper = $held !== null && isset($names[$held]) ? (string)$held : (string)array_key_first($names);

            foreach ($names as $name => $positions) {
                if ((string)$name === $keeper) {
                    continue;
                }

                foreach ($positions as $i) {
                    $s = $staged[$i]['staged'];
                    $kept = $held !== null && isset($items['code'][$code])
                        ? (string)$items['code'][$code]['name']
                        : (string)$staged[$positions[0] ?? $i]['staged']['item_name'];

                    $staged[$i]['warnings'][] = 'Code ' . $code . ' is already "'
                        . ($items['code'][$code]['name'] ?? $kept) . '" and this row is a '
                        . 'different product, so it is being registered as a catalogue item '
                        . 'of its own with a code worked out from its name. If the two are '
                        . 'the same thing under two spellings, or this one has a factory code '
                        . 'of its own, put that right in the sheet and upload again.';

                    /* No code and no match: the write path derives a free
                       code from the name, exactly as it does for a row
                       that never had one. Next month the name finds it. */
                    $s['item_code']   = null;
                    $s['item_id']     = null;
                    $s['is_new_item'] = 1;

                    $staged[$i]['staged'] = $s;
                    $split++;
                }
            }
        }

        return [$staged, $split];
    }

    /**
     * Sort the rows of one file that count the same item on one date
     * into the lots they are.
     *
     * Identity is the item AND its name. A code reused for a second
     * product is not a lot split, and nothing here turns two differently
     * named things into lots of one item -- that is exactly the guess
     * this system does not make, and those rows go on to be refused.
     *
     * Within one item and date:
     *
     *   same lot label AND same rate   one line written twice; added together
     *   anything else                  a second lot, enlisted in its own right
     *
     * The FIRST row of an item on a date keeps the empty lot, so it
     * still carries the whole item's balance the way every count did
     * before lots existed. Extra lots are exact and additive on top of
     * it. That ordering is what keeps the item's total equal to the
     * sum of the lots declared, whatever else moved in between.
     *
     * @return array{0:array,1:int,2:int} rows, rows added together, extra lots
     */
    private static function assignGiftStockLots(array $staged): array
    {
        $groups = [];
        $out    = [];
        $merged = 0;
        $lots   = 0;

        $label = static fn(array $s): string => compare_key((string)($s['remarks'] ?? ''));
        $rate  = static fn(array $s): ?float => $s['rate'] === null ? null : round((float)$s['rate'], 4);

        foreach ($staged as $row) {
            $s = $row['staged'];

            /* A row that already fails is nobody's lot: leave it where
               it is, so the person reads the real complaint. */
            if (!empty($row['errors']) || ($row['status'] ?? 'PENDING') !== 'PENDING'
                || (string)($s['item_name'] ?? '') === '' || $s['closing_qty'] === null) {
                $out[] = $row;
                continue;
            }

            $identity = !empty($s['item_id'])
                ? 'item:' . (int)$s['item_id']
                : (((string)($s['item_code'] ?? '')) !== ''
                    ? 'code:' . strtoupper((string)$s['item_code'])
                    : 'name:' . compare_key((string)$s['item_name']));

            $key = (string)$s['stock_date'] . '|' . $identity
                 . '|' . compare_key((string)$s['item_name']);

            $group = $groups[$key] ?? [];

            /* The same line twice over: same label, same price. */
            $twin = null;

            foreach ($group as $pos) {
                $o = $out[$pos]['staged'];

                if ($label($o) === $label($s) && $rate($o) === $rate($s)) {
                    $twin = $pos;
                    break;
                }
            }

            if ($twin !== null) {
                $out[$twin] = self::mergeGiftStockRow($out[$twin], $row);
                $merged++;
                continue;
            }

            if (!$group) {
                /* The balancing row. Empty lot, item-wide, unchanged. */
                $s['lot_ref'] = '';
            } else {
                $taken = [];

                foreach ($group as $pos) {
                    $taken[(string)($out[$pos]['staged']['lot_ref'] ?? '')] = true;
                }

                $s['lot_ref'] = self::giftLotRef($label($s), $taken, count($group) + 1);
                $lots++;

                $row['warnings'][] = 'The same item was already counted on this date, so '
                    . 'this row is enlisted as a separate lot ("' . $s['lot_ref'] . '") with its '
                    . 'own closing stock and rate. Both lots count towards the item\'s balance.'
                    . ($label($s) === ''
                        ? ' Nothing in this row names the lot, so it is told apart by its rate '
                          . 'and its position in the file -- put a word in Remarks (Old, New) to '
                          . 'keep the two lots apart from one count to the next.'
                        : '');
            }

            $row['staged'] = $s;
            $groups[$key]  = array_merge($group, [count($out)]);
            $out[]         = $row;
        }

        return [$out, $merged, $lots];
    }

    /**
     * A lot's name within one item and date.
     *
     * The Remarks word where the sheet gives one, because "Old" and
     * "New" mean the same lots next month and a position in a file does
     * not. Where it gives none there is nothing stable to hold on to,
     * and an ordinal is honest about that.
     */
    private static function giftLotRef(string $label, array $taken, int $ordinal): string
    {
        $base = $label !== ''
            ? mb_substr(str_replace(' ', '-', $label), 0, 48)
            : 'lot-' . $ordinal;

        $ref = $base;

        for ($n = 2; isset($taken[$ref]); $n++) {
            $ref = $base . '-' . $n;
        }

        return $ref;
    }

    /** Two counts of one item on one date, as the single balance they are. */
    private static function mergeGiftStockRow(array $keep, array $fold): array
    {
        $x = $keep['staged'];
        $y = $fold['staged'];

        $add = static function (?float $p, ?float $q): ?float {
            return $p === null && $q === null ? null : (float)$p + (float)$q;
        };

        $qtyX  = (float)$x['closing_qty'];
        $qtyY  = (float)$y['closing_qty'];
        $total = $qtyX + $qtyY;

        /*
         * Rate is cost per unit, so two lots at different rates are one
         * balance at the value-weighted rate: 43 at 310 plus 749 at 420
         * is 792 at 414.0278, and the value the register carries comes
         * out unchanged. With a rate missing on either side there is no
         * value to weigh, and a made-up rate would read as a fact, so
         * the merged row carries none.
         */
        $rate = null;

        if ($x['rate'] !== null && $y['rate'] !== null) {
            $rate = $total > 0
                ? round(((float)$x['rate'] * $qtyX + (float)$y['rate'] * $qtyY) / $total, 4)
                : (float)$x['rate'];
        }

        $notes = array_values(array_unique(array_filter(
            [(string)($x['remarks'] ?? ''), (string)($y['remarks'] ?? '')],
            static fn(string $v): bool => trim($v) !== ''
        )));

        $x['opening_qty']  = $add($x['opening_qty'], $y['opening_qty']);
        $x['received_qty'] = $add($x['received_qty'], $y['received_qty']);
        $x['issued_qty']   = $add($x['issued_qty'], $y['issued_qty']);
        $x['closing_qty']  = $total;
        $x['rate']         = $rate;
        $x['remarks']      = $notes ? implode(' + ', $notes) : null;
        $x['uom']          = $x['uom'] ?: $y['uom'];
        $x['category']     = $x['category'] ?: $y['category'];
        $x['location']     = $x['location'] ?: $y['location'];
        $x['source_ref']   = $x['source_ref'] ?: $y['source_ref'];

        $trim = static fn(float $v, int $dp): string =>
            rtrim(rtrim(number_format($v, $dp, '.', ''), '0'), '.') ?: '0';

        $keep['staged']   = $x;
        $keep['folded']   = array_merge($keep['folded'] ?? [], [(int)$fold['row_number']], $fold['folded'] ?? []);
        $keep['warnings'] = array_merge($keep['warnings'] ?? [], [
            'Row ' . $fold['row_number'] . ' counts "' . $y['item_name'] . '" on the same '
            . 'date as this row, so the two were added: closing stock ' . $trim($qtyX, 3)
            . ' + ' . $trim($qtyY, 3) . ' = ' . $trim($total, 3)
            . ($rate !== null
                ? ', at the value-weighted rate ' . $trim($rate, 4) . '.'
                : ', with no rate carried, because one of the two rows had none.'),
        ]);

        return $keep;
    }

    private static function giftDatedColumn(array $row, array $aliases): string
    {
        foreach ($aliases as $alias) {
            $stem = norm_key($alias);

            if ($stem === '') {
                continue;
            }

            foreach ($row as $key => $value) {
                if ($key === $stem || !str_starts_with((string)$key, $stem)) {
                    continue;
                }

                $tail = substr((string)$key, strlen($stem));

                if ($tail !== '' && preg_match('/^[0-9]+$/', $tail)
                    && clean_text((string)$value) !== '') {
                    return clean_text((string)$value);
                }
            }
        }

        return '';
    }

    /** A gift quantity, read through a dated heading if it has one. */
    private static function giftFigure(array $row, string $field, array $aliases): ?float
    {
        $raw = self::get($row, $field, $aliases);

        if ($raw === '') {
            $raw = self::giftDatedColumn($row, $aliases);
        }

        return self::parseNumber($raw);
    }

    /**
     * "AOPL-Meida" read as a unit and a category.
     *
     * @return array{0:string,1:string} compared unit key, category label
     */
    private static function splitUnitAndCategory(string $raw): array
    {
        $key      = compare_key($raw);
        $category = '';

        foreach (['meida' => 'Media', 'media' => 'Media', 'gift' => 'Gift'] as $word => $label) {
            $shorter = trim((string)preg_replace(
                '/\\s*\\b' . $word . '\\b\\s*/u', ' ', $key
            ));

            if ($shorter !== $key) {
                $key      = $shorter;
                $category = $label;
            }
        }

        /* "G&M" folds to "g m" and carries no unit of its own. */
        $key = trim((string)preg_replace('/\\s*\\bg m\\b\\s*/u', ' ', $key));

        return [trim((string)preg_replace('/\\s+/u', ' ', $key)), $category];
    }

    /** Every active unit, keyed by every spelling it answers to. */
    private static function unitIndex(): array
    {
        $index = [];

        foreach (Sbu::all() as $unit) {
            foreach (['code', 'name', 'short_name', 'code_prefix'] as $column) {
                $key = compare_key((string)($unit[$column] ?? ''));

                if ($key !== '' && !isset($index[$key])) {
                    $index[$key] = $unit;
                }
            }
        }

        foreach (self::UNIT_ALIASES as $alias => $code) {
            if (isset($index[$alias])) {
                continue;
            }

            foreach (Sbu::all() as $unit) {
                if ((string)$unit['code'] === $code) {
                    $index[$alias] = $unit;
                    break;
                }
            }
        }

        return $index;
    }

    /**
     * This unit's gift catalogue, indexed by code and by compared name.
     *
     * Retired items are included deliberately. Leaving them out would
     * let an upload create a second "Umbrella" alongside the one
     * somebody switched off last year, and the register would then
     * carry two of everything that was ever retired.
     */
    private static function giftCatalogue(): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT id, code, name, category, unit, unit_cost
             FROM gift_items WHERE sbu_id = ?'
        );
        $stmt->execute([Sbu::id()]);

        $byCode = [];
        $byName = [];

        foreach ($stmt->fetchAll() as $item) {
            $byCode[strtoupper((string)$item['code'])] = $item;
            $byName[compare_key((string)$item['name'])] = $item;
        }

        return ['code' => $byCode, 'name' => $byName];
    }

    /** The catalogue name near enough to this one to be worth a look. */
    private static function closestGiftItem(string $name, array $byName): ?string
    {
        $key  = compare_key($name);
        $best = null;
        $high = 0.0;

        if ($key === '') {
            return null;
        }

        foreach ($byName as $candidate => $item) {
            if ($candidate === '') {
                continue;
            }

            similar_text($key, (string)$candidate, $percent);

            if ($percent > $high) {
                $high = (float)$percent;
                $best = (string)$item['name'];
            }
        }

        return $high >= 82.0 ? $best : null;
    }

    /**
     * Gift or Media, whichever the sheet was trying to say.
     *
     * The group sheet spells it "AIL-Meida" and "AOPL-Meida" in places.
     * That typo is exactly why matching on the raw text fails, and it
     * is cheaper to read through it than to correct four hundred cells.
     */
    private static function giftCategory(string $raw): string
    {
        $key = compare_key($raw);

        if ($key === '') {
            return '';
        }

        if (str_contains($key, 'meida') || str_contains($key, 'media')) {
            return 'Media';
        }

        if (str_contains($key, 'gift')) {
            return 'Gift';
        }

        return clean_text($raw);
    }

    /**
     * One counted row, written as the movement it implies.
     */
    private static function upsertGiftStock(PDO $pdo, array $s, int $batchId): int
    {
        $itemId = self::giftItemId($pdo, $s);
        $date   = (string)$s['stock_date'];
        $ref    = self::STOCKTAKE_REF . $date;
        $lot    = (string)($s['lot_ref'] ?? '');

        /*
         * A lot needs somewhere to be recorded. Without database/011
         * the column is not there, and a second lot has no way of
         * being told from the first -- so it is refused by name rather
         * than written over the row already in the register.
         */
        if ($lot !== '' && !self::giftLotsAvailable($pdo)) {
            throw new RuntimeException(
                'This row counts a second lot of "' . (string)($s['item_name'] ?? 'that item')
                . '" on ' . $date . ', and the register cannot hold lots yet. Ask the '
                . 'administrator to import database/011_gift_stock_lots.sql, then upload '
                . 'this file again. Nothing of this row has been written.'
            );
        }

        $guard = 'giftstock:' . $itemId . '|' . $date . '|' . $lot;

        /*
         * Two rows in one file for the same item, date AND lot.
         *
         * Staging adds together the rows that are the same line twice
         * over and gives a genuine second lot its own name, so anything
         * still colliding here is two rows the importer could not tell
         * apart. Letting the second win is data loss that reports
         * itself as success: both rows count as loaded, one row's
         * figure survives, and nothing says which.
         */
        if (self::alreadyTouchedKey($guard)) {
            self::refuseDuplicate(
                'the stock line',
                ((string)($s['item_name'] ?? 'that item')) . ' on ' . $date
                . ($lot !== '' ? ' (lot ' . $lot . ')' : '')
            );
        }

        self::touchKey($guard);

        $lotSql = self::giftLotsAvailable($pdo) ? " AND COALESCE(lot_ref, '') = ?" : '';
        $lotArg = self::giftLotsAvailable($pdo) ? [$lot] : [];

        $stmt = $pdo->prepare(
            'SELECT id, move_type, quantity, balance_after, unit_cost
             FROM gift_stock_moves
             WHERE sbu_id = ? AND gift_item_id = ? AND moved_on = ? AND reference = ?'
             . $lotSql . ' LIMIT 1'
        );
        $stmt->execute(array_merge([Sbu::id(), $itemId, $date, $ref], $lotArg));

        $before = $stmt->fetch() ?: null;

        /*
         * Received and Issued are movements, not notes.
         *
         * They used to be kept only as text on the count row, with
         * Closing Stock the single figure the register believed. A sheet
         * that reads "received 2,000, issued 2,000, closing 0" -- every
         * row of Ispat's gift file -- then loaded as nothing at all: one
         * adjustment of zero per item, and the stock page showed 0
         * received, 0 issued, 0 on hand for Tk 1.84 crore of gifts.
         *
         * Each is now written as its own IN / OUT on the count date,
         * keyed by date and lot so a re-upload corrects it instead of
         * adding it twice. The count then only files whatever those
         * movements do not explain -- usually nothing.
         */
        $movesChanged = self::syncSheetMove($pdo, $itemId, $date, $lot, self::SHEET_IN_REF,  'IN',
                            $s['received_qty'] ?? null, $s)
                      | self::syncSheetMove($pdo, $itemId, $date, $lot, self::SHEET_OUT_REF, 'OUT',
                            $s['issued_qty'] ?? null, $s);

        [$type, $qty] = self::stockTakeDelta(
            $pdo, $itemId, $date, (float)$s['closing_qty'],
            $before ? (int)$before['id'] : 0, $lot
        );

        $note = self::stockTakeNote($s);

        if ($before) {
            $pdo->prepare(
                'UPDATE gift_stock_moves
                 SET move_type = ?, quantity = ?, unit_cost = ?, balance_after = ?,
                     source = ?, remarks = ?
                 WHERE id = ? AND sbu_id = ?'
            )->execute([
                $type, $qty, $s['rate'], $s['closing_qty'],
                $s['location'], $note, (int)$before['id'], Sbu::id(),
            ]);

            $id = (int)$before['id'];
        } else {
            $lots = self::giftLotsAvailable($pdo);

            $pdo->prepare(
                'INSERT INTO gift_stock_moves
                 (gift_item_id, move_type, quantity, unit_cost, moved_on, source,
                  balance_after, reference, remarks, created_by'
                 . ($lots ? ', lot_ref' : '') . ')
                 VALUES (?,?,?,?,?,?,?,?,?,?' . ($lots ? ',?' : '') . ')'
            )->execute(array_merge([
                $itemId, $type, $qty, $s['rate'], $date, $s['location'],
                $s['closing_qty'], $ref, $note, $_SESSION['user_id'] ?? null,
            ], $lots ? [$lot !== '' ? $lot : null] : []));

            $id = (int)$pdo->lastInsertId();
        }

        /*
         * Every later count for this item measured itself against the
         * baseline this one sets. Correct March and April has to be
         * re-derived, or April silently becomes wrong and stays wrong.
         */
        self::rebalanceStockTakes($pdo, $itemId, $date);
        self::revalueGiftItem($pdo, $itemId);

        if (!$before) {
            self::$lastAction = 'CREATED';

            return $id;
        }

        /*
         * Read back rather than compare what we believe we wrote.
         * MySQL returns decimals in its own formatting, and comparing a
         * PHP float against a column string is how a re-upload of an
         * unchanged sheet ends up reported as five hundred updates.
         */
        $after = $pdo->prepare(
            'SELECT move_type, quantity, balance_after, unit_cost
             FROM gift_stock_moves WHERE id = ?'
        );
        $after->execute([$id]);

        $now = $after->fetch() ?: [];

        $same = ($before['move_type'] ?? null) === ($now['move_type'] ?? null)
             && ($before['quantity'] ?? null) === ($now['quantity'] ?? null)
             && ($before['balance_after'] ?? null) === ($now['balance_after'] ?? null)
             && ($before['unit_cost'] ?? null) === ($now['unit_cost'] ?? null);

        self::$lastAction = $same && !$movesChanged ? 'UNCHANGED' : 'UPDATED';

        return $id;
    }

    private const SHEET_IN_REF  = 'SHEETIN:';
    private const SHEET_OUT_REF = 'SHEETOUT:';

    /**
     * Keep one IN or OUT movement per item, date and lot in step with the
     * sheet's Received / Issued figure. Created, corrected, or removed
     * when the figure is now blank or zero. Returns true if anything moved.
     */
    private static function syncSheetMove(
        PDO $pdo, int $itemId, string $date, string $lot, string $prefix, string $type, $qty, array $s
    ): bool {
        $ref  = $prefix . $date;
        $lots = self::giftLotsAvailable($pdo);
        $qty  = $qty === null || $qty === '' ? 0.0 : round((float)$qty, 2);

        $find = $pdo->prepare(
            'SELECT id, quantity, unit_cost FROM gift_stock_moves
              WHERE sbu_id = ? AND gift_item_id = ? AND moved_on = ? AND reference = ?'
            . ($lots ? " AND COALESCE(lot_ref, '') = ?" : '') . ' LIMIT 1'
        );
        $find->execute(array_merge([Sbu::id(), $itemId, $date, $ref], $lots ? [$lot] : []));
        $row = $find->fetch() ?: null;

        if ($qty <= 0) {
            if ($row) {
                $pdo->prepare('DELETE FROM gift_stock_moves WHERE id = ? AND sbu_id = ?')
                    ->execute([(int)$row['id'], Sbu::id()]);
                return true;
            }
            return false;
        }

        $note = $type === 'IN' ? 'Received, from stock sheet' : 'Issued, from stock sheet';

        if ($row) {
            if (round((float)$row['quantity'], 2) === $qty
                && ($row['unit_cost'] === null ? $s['rate'] === null : (float)$row['unit_cost'] === (float)$s['rate'])) {
                return false;
            }
            $pdo->prepare('UPDATE gift_stock_moves SET quantity = ?, unit_cost = ? WHERE id = ? AND sbu_id = ?')
                ->execute([$qty, $s['rate'], (int)$row['id'], Sbu::id()]);
            return true;
        }

        $pdo->prepare(
            'INSERT INTO gift_stock_moves
             (gift_item_id, move_type, quantity, unit_cost, moved_on, source, issued_to,
              balance_after, reference, remarks, created_by' . ($lots ? ', lot_ref' : '') . ')
             VALUES (?,?,?,?,?,?,?,NULL,?,?,?' . ($lots ? ',?' : '') . ')'
        )->execute(array_merge([
            $itemId, $type, $qty, $s['rate'], $date,
            $type === 'IN' ? ($s['source_ref'] ?? null) : null,
            $type === 'OUT' ? ($s['location'] ?? null) : null,
            $ref, $note, $_SESSION['user_id'] ?? null,
        ], $lots ? [$lot !== '' ? $lot : null] : []));

        return true;
    }

    /**
     * The movement a declared balance implies on a given date.
     *
     * @return array{0:string,1:float} move type and a positive quantity
     */
    private static function stockTakeDelta(
        PDO $pdo,
        int $itemId,
        string $date,
        float $closing,
        int $exceptId = 0,
        string $lot = ''
    ): array {
        /*
         * Every lot is measured against its own history, the empty one
         * included. Measure a lot against everything the item has done
         * and the second lot subtracts the first instead of adding to
         * it: 43 + 749 comes out as 749 on the first count, and as a
         * negative balance on the next.
         *
         * The empty lot is still the balancing row, because an issue
         * booked through the Gifts page carries no lot and therefore
         * belongs to it. It absorbs those, the count stays the last
         * word, and an item that has never been split into lots
         * behaves exactly as it did before lots existed -- everything
         * it owns is in the empty lot.
         */
        $scope = self::giftLotsAvailable($pdo) ? " AND COALESCE(lot_ref, '') = ?" : '';
        $args  = self::giftLotsAvailable($pdo) ? [$lot] : [];

        /* The count row itself is excluded, or re-reading a date would
           measure itself against its own correction and never settle. */
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN move_type = 'IN'  THEN quantity
                                      WHEN move_type = 'OUT' THEN -quantity
                                      ELSE 0 END), 0)
             FROM gift_stock_moves
             WHERE sbu_id = ? AND gift_item_id = ? AND moved_on <= ? AND id <> ?" . $scope
        );
        $stmt->execute(array_merge([Sbu::id(), $itemId, $date, $exceptId], $args));

        $delta = round($closing - (float)$stmt->fetchColumn(), 2);

        return [$delta > 0 ? 'IN' : ($delta < 0 ? 'OUT' : 'ADJUST'), abs($delta)];
    }

    /** Re-derive every count for this item after the given date, lot by lot. */
    private static function rebalanceStockTakes(PDO $pdo, int $itemId, string $after): void
    {
        $lots = self::giftLotsAvailable($pdo);

        $stmt = $pdo->prepare(
            'SELECT id, moved_on, balance_after' . ($lots ? ", COALESCE(lot_ref, '') AS lot_ref" : '') . '
             FROM gift_stock_moves
             WHERE sbu_id = ? AND gift_item_id = ? AND moved_on > ?
               AND reference LIKE ? AND balance_after IS NOT NULL
             ORDER BY moved_on, id'
        );
        $stmt->execute([Sbu::id(), $itemId, $after, self::STOCKTAKE_REF . '%']);

        /* Only the derived half of the row is touched. The rate, the
           store it was counted in and the remarks came off a sheet
           somebody filled in, and nothing here knows better than they
           did. */
        $update = $pdo->prepare(
            'UPDATE gift_stock_moves SET move_type = ?, quantity = ?
             WHERE id = ? AND sbu_id = ?'
        );

        /* Ordered by id within a date, so a date's balancing row is
           re-derived before the lots that sit on top of it -- the same
           order the file was written in. */
        foreach ($stmt->fetchAll() as $later) {
            [$type, $qty] = self::stockTakeDelta(
                $pdo,
                $itemId,
                (string)$later['moved_on'],
                (float)$later['balance_after'],
                (int)$later['id'],
                (string)($later['lot_ref'] ?? '')
            );

            $update->execute([$type, $qty, (int)$later['id'], Sbu::id()]);
        }
    }

    /**
     * An item counted in lots needs one rate that values all of them.
     *
     * The stock pages value an item at quantity x gift_items.unit_cost.
     * With 43 pans at 310 and 749 at 420 there is no single rate that
     * is true, and the first lot's 310 valued the whole 792 at 246,000
     * against a real 327,910 -- an 82,000 taka understatement that
     * nothing on the page could have shown.
     *
     * So an item with more than one lot in its latest count is valued
     * at the rate that reproduces the lots: the value-weighted average.
     *
     * An item counted as a single line is left alone. Its rate is
     * filled in only when blank, and a figure somebody set by hand
     * stays theirs -- which is exactly the rule this cannot follow for
     * a lotted item, because there the hand-set single rate is the
     * thing that is wrong.
     */
    private static function revalueGiftItem(PDO $pdo, int $itemId): void
    {
        if (!self::giftLotsAvailable($pdo)) {
            return;
        }

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS lots,
                    SUM(CASE WHEN unit_cost IS NULL THEN 1 ELSE 0 END) AS unpriced,
                    SUM(balance_after) AS qty,
                    SUM(balance_after * COALESCE(unit_cost, 0)) AS value
             FROM gift_stock_moves
             WHERE sbu_id = ? AND gift_item_id = ?
               AND reference LIKE ? AND balance_after IS NOT NULL
               AND moved_on = (SELECT MAX(moved_on) FROM gift_stock_moves
                               WHERE sbu_id = ? AND gift_item_id = ?
                                 AND reference LIKE ? AND balance_after IS NOT NULL)"
        );
        $stmt->execute([
            Sbu::id(), $itemId, self::STOCKTAKE_REF . '%',
            Sbu::id(), $itemId, self::STOCKTAKE_REF . '%',
        ]);

        $r = $stmt->fetch() ?: [];

        /* A single line: the item is valued at the rate of its latest
           priced count, so correcting a wrong rate on the sheet and
           uploading it again corrects the stock value too. (It used to
           be filled only when blank, so a line total once typed into
           Rate stayed in the valuation for ever.) An item no sheet has
           ever priced keeps the figure set by hand. */
        if ((int)($r['lots'] ?? 0) < 2) {
            $latest = $pdo->prepare(
                "SELECT unit_cost FROM gift_stock_moves
                  WHERE sbu_id = ? AND gift_item_id = ? AND reference LIKE ?
                    AND unit_cost IS NOT NULL
                  ORDER BY moved_on DESC, id DESC LIMIT 1"
            );
            $latest->execute([Sbu::id(), $itemId, self::STOCKTAKE_REF . '%']);
            $rate = $latest->fetchColumn();

            if ($rate !== false && $rate !== null) {
                $pdo->prepare('UPDATE gift_items SET unit_cost = ? WHERE id = ? AND sbu_id = ?')
                    ->execute([$rate, $itemId, Sbu::id()]);
            }

            return;
        }

        /* Several lots, one of them unpriced, or a count of nothing:
           there is no weighted rate to work out, and the catalogue's
           own figure is left exactly as it is. */
        if ((int)($r['unpriced'] ?? 1) > 0 || (float)($r['qty'] ?? 0) <= 0) {
            return;
        }

        $pdo->prepare('UPDATE gift_items SET unit_cost = ? WHERE id = ? AND sbu_id = ?')
            ->execute([round((float)$r['value'] / (float)$r['qty'], 2), $itemId, Sbu::id()]);
    }

    /**
     * Does the register have somewhere to put a lot?
     *
     * database/011 adds the column. Asked once per request, and the
     * importer keeps working without it -- a file with no second lot in
     * it behaves exactly as it always did.
     */
    private static function giftLotsAvailable(PDO $pdo): bool
    {
        static $has = null;

        if ($has === null) {
            try {
                /* Asking for the column is the portable test, and it
                   answers on any engine the app is ever pointed at. */
                $pdo->query('SELECT lot_ref FROM gift_stock_moves LIMIT 0');
                $has = true;
            } catch (Throwable $e) {
                $has = false;
            }
        }

        return $has;
    }

    /** Opening, received and issued, kept where they can be read back. */
    private static function stockTakeNote(array $s): string
    {
        $figure = static function (mixed $v): string {
            return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
        };

        $bits = ['Counted ' . $s['stock_date']];

        foreach (['opening_qty' => 'opening',
                  'received_qty' => 'received',
                  'issued_qty' => 'issued'] as $key => $word) {
            if (($s[$key] ?? null) !== null) {
                $bits[] = $word . ' ' . $figure($s[$key]);
            }
        }

        $bits[] = 'closing ' . $figure($s['closing_qty']);

        if (!empty($s['source_ref'])) {
            $bits[] = 'ref ' . $s['source_ref'];
        }

        if (!empty($s['remarks'])) {
            $bits[] = (string)$s['remarks'];
        }

        $note = implode(' · ', $bits);

        /* remarks is varchar(255). Truncating by characters rather than
           bytes, so a Bangla remark does not end in half a letter. */
        return function_exists('mb_substr')
            ? mb_substr($note, 0, 255)
            : substr($note, 0, 255);
    }

    /** The catalogue item this row counts, creating it if it is new. */
    private static function giftItemId(PDO $pdo, array $s): int
    {
        /* The preview matched one. Re-read rather than trust an id that
           crossed the wire -- the browser posts the rows back, and a
           row is not evidence about which record it belongs to. */
        if (!empty($s['item_id'])) {
            $stmt = $pdo->prepare('SELECT id FROM gift_items WHERE id = ? AND sbu_id = ?');
            $stmt->execute([(int)$s['item_id'], Sbu::id()]);

            if ($id = (int)($stmt->fetchColumn() ?: 0)) {
                self::fillGiftItemBlanks($pdo, $id, $s);

                return $id;
            }
        }

        if (!empty($s['item_code'])) {
            $stmt = $pdo->prepare('SELECT id FROM gift_items WHERE sbu_id = ? AND code = ?');
            $stmt->execute([Sbu::id(), $s['item_code']]);

            if ($id = (int)($stmt->fetchColumn() ?: 0)) {
                self::fillGiftItemBlanks($pdo, $id, $s);

                return $id;
            }
        }

        /* Matched on the compared name, because the factory writes
           "Blanket" one month and "blanket " the next, and those are
           one item however the spreadsheet feels about it. */
        $stmt = $pdo->prepare('SELECT id, name FROM gift_items WHERE sbu_id = ?');
        $stmt->execute([Sbu::id()]);

        $wanted = compare_key((string)$s['item_name']);

        foreach ($stmt->fetchAll() as $item) {
            if (compare_key((string)$item['name']) === $wanted) {
                self::fillGiftItemBlanks($pdo, (int)$item['id'], $s);

                return (int)$item['id'];
            }
        }

        return self::createGiftItem($pdo, $s);
    }

    private static function createGiftItem(PDO $pdo, array $s): int
    {
        $code = $s['item_code']
            ?: self::giftItemCode($pdo, (string)$s['item_name'], (string)($s['category'] ?? ''));

        $pdo->prepare(
            'INSERT INTO gift_items (code, name, category, unit, unit_cost, line_id)
             VALUES (?,?,?,?,?,?)'
        )->execute([
            $code,
            (string)$s['item_name'],
            $s['category'],
            $s['uom'] ?: 'pcs',
            $s['rate'],
            self::$lineId,
        ]);

        $id = (int)$pdo->lastInsertId();

        /* gift_items carries no change-log trigger, so the audit log is
           the only place a catalogue addition is recorded. */
        Audit::log('GIFT_ITEM_IMPORT', 'gift_item', $id, [
            'code' => $code,
            'name' => $s['item_name'],
        ]);

        return $id;
    }

    /**
     * A readable code for an item the sheet did not number.
     *
     * Derived from the name, so the same item gets the same code on
     * every upload, and suffixed only where two different names fold
     * down to one code.
     */
    private static function giftItemCode(PDO $pdo, string $name, string $category): string
    {
        $stem = strtoupper((string)preg_replace('/[^A-Za-z0-9]+/', '-', $name));
        $stem = trim((string)preg_replace('/-+/', '-', $stem), '-');

        /* A Bangla name leaves nothing behind here, so fall back to a
           stable hash of it rather than to an empty code. */
        if ($stem === '') {
            $stem = strtoupper(substr(md5(compare_key($name)), 0, 8));
        }

        $base = substr(
            (str_starts_with(strtoupper($category), 'MEDIA') ? 'MED-' : 'GFT-') . $stem,
            0,
            36
        );

        $stmt = $pdo->prepare('SELECT 1 FROM gift_items WHERE sbu_id = ? AND code = ?');
        $code = $base;

        for ($n = 2; $n < 100; $n++) {
            $stmt->execute([Sbu::id(), $code]);

            if (!$stmt->fetchColumn()) {
                return $code;
            }

            $code = $base . '-' . $n;
        }

        return substr($base . '-' . strtoupper(substr(md5($name . microtime()), 0, 4)), 0, 40);
    }

    /**
     * Fill what the catalogue is missing. Overwrite nothing.
     *
     * A stock sheet is a count, not a catalogue edit. If somebody has
     * set a unit cost or a category by hand, a monthly upload does not
     * get to change it behind them -- but a blank one is worth filling
     * in from the file that knows.
     */
    private static function fillGiftItemBlanks(PDO $pdo, int $id, array $s): void
    {
        $sets = [];
        $args = [];

        if (($s['category'] ?? null) !== null) {
            $sets[] = 'category = COALESCE(category, ?)';
            $args[] = $s['category'];
        }

        if (($s['uom'] ?? null) !== null) {
            /* 'pcs' is the column default, so it means "nobody said",
               not "somebody chose pieces". */
            $sets[] = "unit = CASE WHEN unit IN ('', 'pcs') THEN ? ELSE unit END";
            $args[] = $s['uom'];
        }

        if (($s['rate'] ?? null) !== null) {
            $sets[] = 'unit_cost = COALESCE(unit_cost, ?)';
            $args[] = $s['rate'];
        }

        if (!$sets) {
            return;
        }

        $args[] = $id;
        $args[] = Sbu::id();

        $pdo->prepare(
            'UPDATE gift_items SET ' . implode(', ', $sets) . ' WHERE id = ? AND sbu_id = ?'
        )->execute($args);
    }


    /* ============================================================
       DESIGN APPROVALS

       The tracker's Design Approvals tab. Ageing and timeliness in
       that sheet are formulas, so they are read but never stored —
       the system recomputes them from the dates, which means they
       cannot drift out of date the way a pasted number does.
    ============================================================ */

    private const DH = [
        'legacy_id'      => ['Design ID', 'ID', 'Code'],
        'title'          => ['Design Name / Brief', 'Design Name', 'Title', 'Brief'],
        'design_for'     => ['Asset Type', 'Design For', 'Output'],
        'workstream'     => ['Workstream', 'Campaign', 'Module'],
        'linked_ref'     => ['Linked ID', 'Linked Ref', 'Reference'],
        'purpose'        => ['Purpose', 'Reason', 'Justification'],
        'division_name'  => ['Region', 'Division', 'Zone'],
        'requested_name' => ['Requested By', 'Requester', 'Raised By'],
        'designer_name'  => ['Designer', 'Assigned To'],
        'approval_owner' => ['Approval Owner', 'Approver'],
        'created_date'   => ['Request Date', 'Raised Date'],
        'needed_by'      => ['Due Date', 'Needed By'],
        'submitted_date' => ['Submitted Date', 'Submission Date'],
        'approved_date'  => ['Approved Date', 'Approval Date'],
        'status'         => ['Status', 'Stage'],
        'priority'       => ['Priority', 'Urgency'],
        'file_link'      => ['File / Proof Link', 'File Link', 'Proof Link', 'Link'],
        'blocker'        => ['Blocker / Next Action', 'Blocker', 'Next Action'],
    ];

    /* The tracker's own Asset Type words, mapped to what a design is for. */
    private const DESIGN_FOR_MAP = [
        'shop sign' => 'SHOP_SIGN', 'billboard' => 'BILLBOARD',
        'light box' => 'SHOP_SIGN', 'backlit box' => 'SHOP_SIGN',
        'poster' => 'POSM', 'sticker' => 'POSM', 'dangling' => 'POSM',
        'leaflet' => 'PRINT_AD', 'catalogue' => 'PRINT_AD', 'banner' => 'POSM',
        'social post' => 'DIGITAL_POST', 'video' => 'VIDEO',
        'press ad' => 'PRINT_AD', 'gift' => 'GIFT',
        'digital content' => 'DIGITAL_POST', 'merchandise' => 'MERCHANDISE',
    ];

    private const DESIGN_STATUS_MAP = [
        'not started' => 'NOT_STARTED', 'brief pending' => 'BRIEF_PENDING',
        'in design' => 'IN_DESIGN', 'submitted for approval' => 'SUBMITTED',
        'submitted' => 'SUBMITTED', 'revision required' => 'REVISION_REQUIRED',
        'changes requested' => 'CHANGES_REQUESTED', 'approved' => 'APPROVED',
        'rejected' => 'REJECTED', 'cancelled' => 'CANCELLED', 'blocked' => 'BLOCKED',
    ];

    private static function previewDesigns(string $sheet, array $rows): array
    {
        $staged = [];
        $unresolved = [];

        foreach ($rows as $index => $raw) {
            $row    = norm_row((array)$raw);
            $errors = [];

            $title = self::get($row, 'title', self::DH['title']);

            /* A design with no name is not a request anybody can act on. */
            if ($title === '') {
                $title = self::get($row, 'legacy_id', self::DH['legacy_id']);
            }

            if ($title === '') {
                $errors[] = ['field' => 'title',
                             'message' => 'The row has no design name and no ID, so there is nothing to identify it by.'];
            }

            $requested = self::get($row, 'created_date', self::DH['created_date']);
            $forRaw    = self::get($row, 'design_for', self::DH['design_for']);
            $workRaw   = self::get($row, 'workstream', self::DH['workstream']);

            $designFor = self::DESIGN_FOR_MAP[compare_key($forRaw)]
                      ?? self::DESIGN_FOR_MAP[compare_key($workRaw)]
                      ?? 'OTHER';

            $divisionRaw = self::get($row, 'division_name', self::DH['division_name']);
            $division    = $divisionRaw !== ''
                ? CementSheetResolveService::resolve('DIVISION', $divisionRaw)
                : ['id' => null, 'candidates' => []];

            if ($divisionRaw !== '' && !$division['id']) {
                $unresolved['DIVISION'][$divisionRaw] = $division['candidates'] ?? [];
            }

            $staged[] = [
                'row_number' => (int)(self::$rowNumbers[$index] ?? ($index + 2)),
                'raw'        => $raw,
                'staged'     => [
                    'legacy_id'      => self::get($row, 'legacy_id', self::DH['legacy_id']) ?: null,
                    'title'          => $title ?: null,
                    'design_for'     => $designFor,
                    'workstream'     => $workRaw ?: null,
                    'linked_ref'     => self::get($row, 'linked_ref', self::DH['linked_ref']) ?: null,
                    'purpose'        => self::get($row, 'purpose', self::DH['purpose'])
                                        ?: ($workRaw !== '' ? "For $workRaw" : 'Imported from the tracker'),
                    'division_id'    => $division['id'],
                    'requested_name' => self::get($row, 'requested_name', self::DH['requested_name']) ?: null,
                    'designer_name'  => self::get($row, 'designer_name', self::DH['designer_name']) ?: null,
                    'approval_owner' => self::get($row, 'approval_owner', self::DH['approval_owner']) ?: null,
                    'created_date'   => self::parseDate($requested),
                    'needed_by'      => self::parseDate(self::get($row, 'needed_by', self::DH['needed_by'])),
                    'submitted_date' => self::parseDate(self::get($row, 'submitted_date', self::DH['submitted_date'])),
                    'approved_date'  => self::parseDate(self::get($row, 'approved_date', self::DH['approved_date'])),
                    'status'         => self::designStatus(
                                          self::get($row, 'status', self::DH['status']),
                                          self::get($row, 'approved_date', self::DH['approved_date'])),
                    'priority'       => self::parsePriority(self::get($row, 'priority', self::DH['priority'])),
                    'file_link'      => self::get($row, 'file_link', self::DH['file_link']) ?: null,
                    'blocker'        => self::get($row, 'blocker', self::DH['blocker']) ?: null,
                    'source_sheet'   => $sheet,
                    'extra_fields'   => self::leftovers((array)$raw),
                ],
                'errors' => $errors,
                'status' => $errors ? 'FAILED' : 'PENDING',
            ];
        }

        return [
            'sheet'   => $sheet,
            'rows'    => $staged,
            'summary' => [
                'total'  => count($staged),
                'ready'  => count(array_filter($staged, fn($r) => $r['status'] === 'PENDING')),
                'failed' => count(array_filter($staged, fn($r) => $r['status'] === 'FAILED')),
            ],
            'unresolved' => $unresolved,
        ];
    }

    /**
     * A head name the register does not use, looked up in the alias
     * table. Cached because a sheet of two hundred rows would otherwise
     * ask the same question two hundred times.
     */
    private static array $typeAliases = [];

    private static function aliasForType(string $raw, string $table = 'activity_types'): ?string
    {
        /*
         * Kept per unit, not per process.
         *
         * One cache for the whole run was safe while only a web request
         * asked -- a request never changes unit. A command that walks
         * every unit in one go (scripts/standing-assets-backfill.php)
         * would otherwise resolve the second unit's heads against the
         * first unit's aliases: exactly the cross-unit mixing the query
         * below is scoped to prevent.
         */
        $sbu = Sbu::id();

        if (!isset(self::$typeAliases[$sbu])) {
            self::$typeAliases[$sbu] = ['activity_types' => [], 'asset_types' => []];

            foreach (['activity_types', 'asset_types'] as $t) {
                try {
                    /* Scoped to this unit. An alias records a spelling a
                       person confirmed against one unit's master list;
                       read unscoped, Cement's word for a head could
                       return a code that happens to exist in Polymer's
                       list too, and the row would be filed under a head
                       nobody at that unit chose. */
                    $stmt = Database::pdo()->prepare(
                        "SELECT code, aliases FROM `$t`
                         WHERE sbu_id = ? AND aliases IS NOT NULL AND aliases <> ''"
                    );
                    $stmt->execute([Sbu::id()]);
                } catch (Throwable $e) {
                    /* The column arrives with migration 010. Without it
                       the importer simply has no aliases to consult,
                       which is how it behaved before. */
                    continue;
                }

                foreach ($stmt->fetchAll() as $row) {
                    foreach (explode(',', (string)$row['aliases']) as $name) {
                        $key = compare_key(trim($name));

                        if ($key !== '') {
                            self::$typeAliases[$sbu][$t][$key] = $row['code'];
                        }
                    }
                }
            }
        }

        return self::$typeAliases[$sbu][$table][compare_key($raw)] ?? null;
    }

    private static function designStatus(string $value, string $approved): string
    {
        $key = compare_key($value);

        if (isset(self::DESIGN_STATUS_MAP[$key])) {
            return self::DESIGN_STATUS_MAP[$key];
        }

        /* An approval date is evidence it was approved, whatever the
           status column was left saying. */
        return trim($approved) !== '' ? 'APPROVED' : 'NOT_STARTED';
    }

    private static function upsertDesign(PDO $pdo, array $s, int $batchId): int
    {
        $existing = 0;

        if ($s['legacy_id']) {
            $stmt = $pdo->prepare(
                'SELECT id FROM design_requests
                 WHERE sbu_id = ? AND source_sheet = ? AND legacy_id = ? LIMIT 1');
            $stmt->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id']]);
            $existing = (int)($stmt->fetchColumn() ?: 0);

            if (!$existing && self::isListId($s['legacy_id'])) {
                $stmt = $pdo->prepare('SELECT id FROM design_requests WHERE sbu_id = ? AND legacy_id = ? LIMIT 1');
                $stmt->execute([Sbu::id(), $s['legacy_id']]);
                $existing = (int)($stmt->fetchColumn() ?: 0);
            }
        }

        $cols = [
            $s['title'], $s['design_for'], $s['workstream'], $s['linked_ref'], $s['purpose'],
            $s['division_id'], $s['requested_name'], $s['designer_name'], $s['approval_owner'],
            $s['needed_by'], $s['submitted_date'], $s['approved_date'],
            $s['status'], $s['priority'], $s['file_link'], $s['blocker'],
            $s['extra_fields'] ? json_encode($s['extra_fields']) : null,
        ];

        if ($existing) {
            if (self::alreadyTouched('design', $existing)) {
                self::refuseDuplicate('the design ID', (string)$s['legacy_id']);
            }

            self::touch('design', $existing);

            $update = $pdo->prepare(
                'UPDATE design_requests SET
                   title=?, design_for=?, workstream=?, linked_ref=?, purpose=?,
                   division_id=?, requested_name=?, designer_name=?, approval_owner=?,
                   needed_by=?, submitted_at=?, approved_date=?,
                   status=?, priority=?, file_link=?, blocker=?, extra_fields=?
                 WHERE id=?'
            );

            $update->execute(array_merge($cols, [$existing]));

            self::$lastAction = $update->rowCount() > 0 ? 'UPDATED' : 'UNCHANGED';

            $pdo->prepare(
                'UPDATE design_requests SET import_batch_id=? WHERE id=?'
            )->execute([$batchId, $existing]);

            self::stampLine($pdo, 'design_requests', $existing, self::lineFor($s['source_sheet'] ?? null, $s['title'] ?? null));

            return $existing;
        }

        $code = $s['legacy_id']
            ?: next_sequence($pdo, 'design_requests', 'request_code', 'DSN-' . date('Y'));

        /* Keep the request code unique even when two sheets reuse an ID. */
        $stmt = $pdo->prepare(
            'SELECT 1 FROM design_requests WHERE request_code = ? AND sbu_id = ?'
        );
        $stmt->execute([$code, Sbu::id()]);

        if ($stmt->fetchColumn()) {
            $code = next_sequence($pdo, 'design_requests', 'request_code', 'DSN-' . date('Y'));
        }

        $pdo->prepare(
            'INSERT INTO design_requests
             (request_code, title, design_for, workstream, linked_ref, purpose,
              division_id, requested_name, designer_name, approval_owner,
              needed_by, submitted_at, approved_date, status, priority,
              file_link, blocker, extra_fields, import_batch_id,
              legacy_id, source_sheet, created_at, line_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute(array_merge([$code], $cols, [
            $batchId, $s['legacy_id'], $s['source_sheet'],
            $s['created_date'] ?: date('Y-m-d H:i:s'),
            self::lineFor($s['source_sheet'] ?? null, $s['title'] ?? null),
        ]));

        $new = (int)$pdo->lastInsertId();

        self::touch('design', $new);
        self::$lastAction = 'CREATED';

        return $new;
    }

    /* ============================================================
       COMMIT
    ============================================================ */

    /**
     * Load a validated sheet.
     *
     * The file is validated again here rather than trusting whatever
     * the browser sends back from the preview -- the two must not be
     * able to disagree.
     *
     * Nothing is written unless every row passes. A sheet where four
     * rows in two hundred are wrong is a sheet somebody needs to fix,
     * not a reason to load a hundred and ninety-six rows and file the
     * rest in a queue nobody reads. The fixed sheet re-imported is one
     * action; hunting four rows through an exception queue afterwards
     * is several, and in practice never happens.
     *
     * $partial=true is the deliberate override: the caller has seen
     * the invalid rows listed on screen and asked for the good ones
     * anyway. Only then are the rest recorded for review.
     */
    public static function commit(
        string $targetEntity,
        string $sheet,
        array $rows,
        ?string $fileName = null,
        bool $partial = false
    ): array {
        self::beginRun();

        $preview = self::preview($targetEntity, $sheet, $rows);
        $sheet   = (string)($preview['sheet'] ?? $sheet);   /* the label the rows were filed under */

        /* Rows held for a check (a gift rate that cannot be right) block
           a full import exactly like a failed row: nothing is ever left
           out unless the person chose "import the ready rows only". */
        $blocked = $preview['summary']['failed'] + $preview['summary']['asking']
                 + (int)($preview['summary']['checks'] ?? 0);

        if ($blocked > 0 && !$partial) {
            /* Deliberately before the transaction: no batch row, no
               import_rows, nothing in the exception queue. The sheet
               was not imported, so there is nothing to review. */
            return [
                'committed'  => false,
                'blocked'    => true,
                'loaded'     => 0,
                'failed'     => $preview['summary']['failed'],
                'asking'     => $preview['summary']['asking'],
                'total'      => $preview['summary']['total'],
                'ready'      => $preview['summary']['ready'],
                'rows'       => array_values(array_filter(
                    $preview['rows'],
                    static fn(array $r): bool => $r['status'] !== 'PENDING'
                )),

                /* The same rows again, packaged for the on-screen review
                   grid: the original cells, what is wrong with each, and
                   the answers this unit has confirmed before. */
                'review'     => array_values(array_map(
                    static fn(array $r): array => self::reviewRow(
                        $r,
                        $preview['unresolved'] ?? []
                    ),
                    array_filter(
                        $preview['rows'],
                        static fn(array $r): bool => $r['status'] !== 'PENDING'
                    )
                )),

                'unresolved' => $preview['unresolved'] ?? [],
                'date_order' => $preview['date_order'] ?? null,
                'tone'       => 'warning',
                'message'    => sprintf(
                    '%d of %d rows need attention, so nothing was imported. '
                    . 'Correct them below and apply, or load only the rows that '
                    . 'are ready.',
                    $blocked,
                    $preview['summary']['total']
                ),
            ];
        }

        $committed = Database::tx(function (PDO $pdo) use ($preview, $targetEntity, $sheet, $fileName): array {
            $pdo->prepare(
                'INSERT INTO import_batches
                 (source_channel, target_entity, file_name, file_hash, row_count,
                  status, started_at, created_by, line_id)
                 VALUES (?,?,?,?,?,?,NOW(),?,?)'
            )->execute([
                'EXCEL',
                $targetEntity,
                $fileName,
                hash('sha256', json_encode($preview['rows'])),
                count($preview['rows']),
                'RUNNING',
                $_SESSION['user_id'] ?? null,
                self::$lineId,
            ]);

            $batchId = (int)$pdo->lastInsertId();

            /*
             * Four counters, not one.
             *
             * "Loaded" used to mean "the upsert did not throw", which is
             * true of a row that created a record, a row that changed one,
             * and a row that changed nothing whatsoever. Reporting all
             * three as the same number is what made a re-upload say
             * "142 rows loaded" over a register that had not moved.
             */
            $created    = 0;
            $updated    = 0;
            $unchanged  = 0;
            $failed     = 0;
            $asking     = 0;
            $duplicates = 0;   /* held back as copies of loaded records */
            $checks     = 0;   /* held for a person to check (gift rate) */
            $warned     = 0;   /* loaded, with something to say about the row */

            $targets = [];
            $review  = [];

            $rowStmt = $pdo->prepare(
                'INSERT INTO import_rows
                 (batch_id, source_sheet, row_no, raw, staged, status, errors, warnings, target_id)
                 VALUES (?,?,?,?,?,?,?,?,?)'
            );

            foreach ($preview['rows'] as $line) {
                $targetId = null;
                $action   = null;

                if ($line['status'] === 'WARNED') {
                    /* A copy of something already on the register, or a
                       figure that needs a person's eye. Kept in the batch
                       so the person can see what was held back, written
                       nowhere. */
                    if (array_filter($line['warnings'] ?? [], fn($w) => is_array($w) && !empty($w['hold']))) {
                        $checks++;
                    } else {
                        $duplicates++;
                    }
                } elseif ($line['status'] === 'PENDING') {
                    if (array_filter($line['warnings'] ?? [], fn($w) => !is_array($w) || !in_array($w['field'] ?? '', ['repeat', 'version'], true))) {
                        $warned++;
                    }
                    /* Each row is its own savepoint: a row that fails half way
                       (item added, movement refused) leaves nothing behind,
                       and what this run remembers is put back with it. */
                    $memo = [self::$touchedThisRun, self::$createdTerritories,
                             self::$createdVendors, self::$territoryDivisionCache];
                    $pdo->exec('SAVEPOINT import_row');
                    try {
                        $targetId = match ($targetEntity) {
                            'asset'  => self::upsertAsset($pdo, $line['staged'], $batchId),
                            'design' => self::upsertDesign($pdo, $line['staged'], $batchId),
                            'gift'   => self::upsertGiftStock($pdo, $line['staged'], $batchId),
                            default  => self::upsertActivity($pdo, $line['staged'], $batchId),
                        };
                        $pdo->exec('RELEASE SAVEPOINT import_row');

                        $action = self::$lastAction;

                        if ($action === 'CREATED') {
                            $created++;
                        } elseif ($action === 'UPDATED') {
                            $updated++;
                        } else {
                            $unchanged++;
                        }

                        $targets[$targetId] = $action;
                        $line['status']     = 'LOADED';
                    } catch (Throwable $e) {
                        try {
                            $pdo->exec('ROLLBACK TO SAVEPOINT import_row');
                        } catch (Throwable $ignored) {
                        }
                        [self::$touchedThisRun, self::$createdTerritories,
                         self::$createdVendors, self::$territoryDivisionCache] = $memo;
                        error_log('Import row ' . ($line['row_number'] ?? '?') . ' (' . $targetEntity . '): '
                            . $e->getMessage());
                        $failed++;
                        $line['status']   = 'FAILED';
                        $line['errors'][] = [
                            'field'   => 'save',
                            'message' => self::explainSaveFailure($e),
                        ];
                    }
                } elseif ($line['status'] === 'ASKING') {
                    $asking++;
                } else {
                    $failed++;
                }

                if ($line['status'] !== 'LOADED') {
                    $review[] = self::reviewRow($line, $preview['unresolved'] ?? []);
                }

                $rowStmt->execute([
                    $batchId,
                    $sheet,
                    $line['row_number'],
                    json_encode($line['raw']),
                    json_encode($line['staged']),
                    $line['status'],
                    $line['errors'] ? json_encode($line['errors']) : null,
                    !empty($line['warnings']) ? json_encode($line['warnings']) : null,
                    $targetId,
                ]);
            }

            /*
             * Read back what was just written, inside the same transaction.
             *
             * Everything above is what the importer BELIEVES it did. This
             * is the only line that knows. If a guard trigger, a soft
             * delete or a unit mismatch swallowed a row, the difference
             * shows up here and is reported rather than assumed away.
             */
            /*
             * Rows of this sheet the file no longer has, removed only
             * because the person ticked the box after seeing the list.
             * Soft-deleted with the file named, so Admin can restore them.
             */
            $retired = 0;
            if (self::$removeMissing && !empty($preview['stale'])) {
                $gone = $pdo->prepare(
                    'UPDATE activities SET deleted_at = NOW(), deleted_reason = ?
                      WHERE id = ? AND sbu_id = ? AND deleted_at IS NULL'
                );
                $why = 'Not in the file "' . ($fileName ?: $sheet) . '" uploaded on ' . date('d M Y')
                     . ' -- removed at the uploader\'s request';
                foreach ($preview['stale'] as $st) {
                    $gone->execute([$why, (int)$st['id'], Sbu::id()]);
                    $retired += $gone->rowCount();
                }
            }

            $verified = self::verifyWritten($pdo, $targetEntity, array_keys($targets));

            $loaded  = $created + $updated + $unchanged;
            $held    = $failed + $asking + $checks;

            /*
             * Every row in the file has to end up somewhere.
             *
             * Loaded, held, or set aside -- and the three must add up to
             * the rows the file contained. They did not, and nothing
             * noticed: the asset importer drops a row it does not
             * recognise with a `continue`, so 59 Police Box and
             * Footover Bridge rows and 21 Pena Change rows left without
             * appearing in any total. A grey footnote under the preview
             * was the only trace.
             *
             * verifyWritten() catches rows written and lost. It cannot
             * catch rows never attempted. This is that gap closed:
             * the arithmetic is done, and a remainder is reported as
             * loudly as a failure, because losing a row quietly is
             * worse than failing on it noisily.
             */
            $setAside   = array_sum($preview['skipped'] ?? []);

            /* Rows added into an earlier row for the same item and date.
               They are accounted for -- their figures are in the count --
               but they are no longer rows, so the arithmetic has to know
               about them or it reports quiet data loss that did not happen. */
            $mergedRows = (int)($preview['merged'] ?? 0);

            $inFile     = (int)($preview['considered'] ?? ($loaded + $held + $setAside + $mergedRows + $duplicates));
            $unaccounted = max(0, $inFile - $loaded - $held - $setAside - $mergedRows - $duplicates);
            $message = self::commitMessage(
                $created, $updated, $unchanged, $failed, $asking, $verified,
                $targetEntity, $setAside, $unaccounted, $mergedRows,
                (int)($preview['lots'] ?? 0), (int)($preview['split'] ?? 0),
                $duplicates, (int)($preview['summary']['territories_new'] ?? 0)
            );

            /* Where the rows landed, so "I imported it but the dashboard
               does not show it" answers itself: the dashboard shows one
               year at a time. */
            $years = [];
            if ($targetEntity === 'activity' && $verified['ids']) {
                $yr = $pdo->query(
                    'SELECT YEAR(planned_date) AS y, COUNT(*) AS n, COALESCE(SUM(actual_cost),0) AS spend
                       FROM activities WHERE id IN (' . implode(',', array_map('intval', $verified['ids'])) . ')
                      GROUP BY YEAR(planned_date) ORDER BY y DESC'
                )->fetchAll();
                foreach ($yr as $y) {
                    $years[] = ['year' => (int)$y['y'], 'records' => (int)$y['n'], 'spend' => (float)$y['spend']];
                }
                if ($years && ($created || $updated)) {
                    $message .= ' Planned in ' . implode(', ', array_map(
                        static fn(array $y): string => $y['year'] . ' (' . $y['records'] . ')', $years
                    )) . ' -- pick that year on the dashboard to see them.';
                }
            }

            if (self::$assetsLinked || self::$assetsSkipped) {
                $message .= ' ' . self::$assetsLinked . ' of them ' . (self::$assetsLinked === 1 ? 'is' : 'are')
                    . ' also on the asset register (one asset per activity, never a copy'
                    . (self::$assetsNew ? '; ' . self::$assetsNew . ' asset' . (self::$assetsNew === 1 ? '' : 's') . ' added now' : '') . ')'
                    . (self::$assetsSkipped ? '; ' . self::$assetsSkipped . ' could not be matched to an asset type -- choose one in the import and upload again' : '')
                    . '.';
            }

            if (self::$activitiesLinked || self::$activitiesSkipped) {
                $message .= ' ' . self::$activitiesLinked . ' of them ' . (self::$activitiesLinked === 1 ? 'is' : 'are')
                    . ' also on the activity register (one activity per asset, never a copy'
                    . (self::$activitiesNew ? '; ' . self::$activitiesNew . ' activit' . (self::$activitiesNew === 1 ? 'y' : 'ies') . ' added now' : '') . ')'
                    . (self::$activitiesSkipped ? '; ' . self::$activitiesSkipped . ' were left out -- no activity head fits (choose one in the import), or the asset is marked completed with no install date to date the activity by' : '')
                    . '.';
            }

            if ($checks) {
                $message .= ' ' . $checks . ($checks === 1 ? ' row was' : ' rows were')
                    . ' held for a check (see the list below) and not loaded.';
            }
            if ($retired) {
                $message .= ' ' . $retired . ($retired === 1 ? ' record' : ' records')
                    . ' not in this file ' . ($retired === 1 ? 'was' : 'were')
                    . ' removed from the register, as you asked (restorable from Admin).';
            }

            $pdo->prepare(
                "UPDATE import_batches
                 SET loaded_count = ?, failed_count = ?, warned_count = ?, status = ?, finished_at = NOW(),
                     summary = ?, error_message = ?
                 WHERE id = ?"
            )->execute([
                $loaded,
                $held,
                $warned + $duplicates,
                $held && !$loaded ? 'FAILED' : 'COMPLETED',
                json_encode([
                    'created'    => $created,
                    'updated'    => $updated,
                    'unchanged'  => $unchanged,
                    'failed'     => $failed,
                    'asking'     => $asking,
                    'duplicates' => $duplicates,
                    'checks'     => $checks,
                    'retired'    => $retired,
                    'warned'     => $warned,
                    'verified'   => $verified['found'],
                    'considered' => $preview['summary']['total'],
                    'sheet'      => $sheet,
                ]),
                $verified['missing'] ? 'Records written but not found again: '
                    . implode(',', $verified['missing']) : null,
                $batchId,
            ]);

            Audit::log('IMPORT_COMMIT', 'import_batch', $batchId, [
                'created'   => $created,
                'updated'   => $updated,
                'unchanged' => $unchanged,
                'failed'    => $failed,
                'verified'  => $verified['found'],
            ]);

            return [
                'committed'  => true,
                'blocked'    => false,
                'batch_id'   => $batchId,
                'entity'     => $targetEntity,
                'sheet'      => $sheet,

                /* What actually happened, told apart. */
                'created'    => $created,
                'updated'    => $updated,
                'unchanged'  => $unchanged,

                /* Kept so nothing older than this file breaks: every row
                   that reached the register, however it got there. */
                'loaded'     => $loaded,

                'failed'     => $failed,
                'asking'     => $asking,
                'held'       => $held,

                /* Rows held back as copies of records already loaded, and
                   rows loaded with a note attached (territory added, ID
                   reused). Both are listed in `review`. */
                'duplicates' => $duplicates,
                'checks'     => $checks,
                'retired'    => $retired,
                'warned'     => $warned,
                'territories_new' => (int)($preview['summary']['territories_new'] ?? 0),

                'years'      => $years,
                'version'    => $preview['version'] ?? null,
                'assets_linked'  => self::$assetsLinked,
                'assets_new'     => self::$assetsNew,
                'assets_skipped' => self::$assetsSkipped,
                'activities_linked'  => self::$activitiesLinked,
                'activities_new'     => self::$activitiesNew,
                'activities_skipped' => self::$activitiesSkipped,
                'separate_list'  => $preview['separate_list'] ?? null,

                /* Proof, not belief. */
                'verified'   => $verified['found'],
                'missing'    => $verified['missing'],

                /* The ids the page highlights, newest first. */
                'target_ids' => array_values($verified['ids']),

                /* The rows that did not make it, ready to be corrected on
                   screen and sent back through. */
                'review'     => $review,

                'date_order' => $preview['date_order'] ?? null,
                'unresolved' => $preview['unresolved'] ?? [],

                /*
                 * Rows the importer set aside before it even looked at
                 * them - a consumable on the asset sheet, say. They are
                 * not errors, but they were in the file, and a report
                 * that says "277 loaded, 13 held" out of 294 leaves four
                 * rows unexplained. Silence about a row nobody can
                 * account for is how quiet data loss looks.
                 */
                'skipped'    => $preview['skipped'] ?? [],

                /* Items this file put on the catalogue that were not on
                   it before. A stock sheet is allowed to introduce an
                   item -- that is how the catalogue gets built -- but
                   it is never allowed to do so quietly. */
                'new_items'  => $preview['new_items'] ?? [],

                /* The arithmetic, so the screen can show it and the
                   person can check it. */
                'set_aside'   => $setAside,
                'in_file'     => $inFile,
                'unaccounted' => $unaccounted,

                /* The preview's own total, not count($rows) - $rows is
                   outside this closure, and the preview already knows
                   how many rows it considered. */
                'considered' => $preview['summary']['total'],

                'message'    => $message,
                'tone'       => $verified['missing'] || $unaccounted || ($held && !$loaded)
                    ? 'danger'
                    : ($held || $duplicates || !$created && !$updated ? 'warning' : 'success'),
            ];
        });

        /*
         * Whatever an upload may have left behind -- a copy of a row loaded
         * under another name, a done buy with no quantity, an executed row
         * still marked planned -- is put right now, in this unit, rather
         * than found next month. See DataHealthService; copies are set aside
         * and can be restored on Admin -> Data health.
         */
        if (!empty($committed['committed']) && class_exists('DataHealthService')) {
            try {
                $committed['tidied'] = DataHealthService::afterImport();
            } catch (Throwable $e) {
                error_log('Data health after import: ' . $e->getMessage());
            }
        }

        return $committed;
    }

    /* ============================================================
       TELLING THE TRUTH ABOUT WHAT HAPPENED
    ============================================================ */

    /**
     * Read the written records back before the transaction closes.
     *
     * Returns the ids that are genuinely there, and the ids the importer
     * thought it wrote but cannot find. The second list should always be
     * empty; the day it is not, the person uploading is told, instead of
     * being shown a success message over a register that did not move.
     */
    private static function verifyWritten(PDO $pdo, string $entity, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($ids))));

        if (!$ids) {
            return ['found' => 0, 'ids' => [], 'missing' => []];
        }

        $table = match ($entity) {
            'asset'  => 'assets',
            'design' => 'design_requests',
            'gift'   => 'gift_stock_moves',
            default  => 'activities',
        };

        /* Neither design_requests nor gift_stock_moves has a soft
           delete. A movement is never deleted -- it is corrected by
           another movement -- so there is nothing to filter on. */
        $alive = in_array($table, ['design_requests', 'gift_stock_moves'], true)
            ? '' : ' AND deleted_at IS NULL';

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $stmt = $pdo->prepare(
            "SELECT id FROM {$table}
             WHERE id IN ({$placeholders}) AND sbu_id = ?{$alive}
             ORDER BY id DESC"
        );
        $stmt->execute(array_merge($ids, [Sbu::id()]));

        $found = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return [
            'found'   => count($found),
            'ids'     => $found,
            'missing' => array_values(array_diff($ids, $found)),
        ];
    }

    /**
     * One sentence a person can act on.
     *
     * The rule it follows: never say a number went up unless it did.
     */
    private static function commitMessage(
        int $created,
        int $updated,
        int $unchanged,
        int $failed,
        int $asking,
        array $verified,
        string $entity,
        int $setAside = 0,
        int $unaccounted = 0,
        int $merged = 0,
        int $lots = 0,
        int $split = 0,
        int $duplicates = 0,
        int $territoriesNew = 0
    ): string {
        $noun = match ($entity) {
            'asset'  => 'asset',
            'design' => 'design request',
            'gift'   => 'stock count',
            default  => 'activity',
        };

        /* "5 new activitys" is the kind of detail that makes a person
           trust the rest of the sentence less than they should. */
        $plurals = [
            'activity'       => 'activities',
            'asset'          => 'assets',
            'design request' => 'design requests',
            'stock count'    => 'stock counts',
            'row'            => 'rows',
        ];

        $plural = static fn(int $n, string $word): string => $n . ' '
            . ($n === 1 ? $word : ($plurals[$word] ?? $word . 's'));

        if ($unaccounted > 0) {
            return 'Something is unaccounted for: ' . $unaccounted . ' of the rows in '
                . 'that file were neither loaded, held, nor set aside, so nobody can '
                . 'say what became of them. Do not treat this import as complete.';
        }

        if ($verified['missing']) {
            return 'Something went wrong: ' . count($verified['missing'])
                . ' rows were written but could not be read back, so they are not '
                . 'in the register. Nothing here should be trusted until that is '
                . 'looked at. No further uploads until then.';
        }

        $parts = [];

        if ($created) {
            $parts[] = $plural($created, $noun) . ' added';
        }

        if ($updated) {
            $parts[] = $plural($updated, $noun) . ' updated';
        }

        if ($unchanged) {
            $parts[] = $plural($unchanged, 'row') . ' already matched a record '
                . 'with the same values, so nothing changed there';
        }

        if ($asking) {
            $parts[] = $plural($asking, 'row') . ' waiting on a name nobody has confirmed';
        }

        if ($failed) {
            $parts[] = $plural($failed, 'row') . ' could not be loaded';
        }

        /* Copies of records already on the register, held back. The
           person asked why the same seminar kept appearing twice; this
           is where the answer is given rather than the copy made. */
        if ($duplicates) {
            $parts[] = $plural($duplicates, 'row') . ' looked identical to '
                . ($duplicates === 1 ? 'a record' : 'records') . ' already on the register and '
                . ($duplicates === 1 ? 'was' : 'were') . ' held back as '
                . ($duplicates === 1 ? 'a duplicate' : 'duplicates');
        }

        if ($territoriesNew) {
            $parts[] = $territoriesNew . ' new ' . ($territoriesNew === 1 ? 'territory was' : 'territories were')
                . ' added to the master list from this file';
        }

        /* A row that was added into another row is neither loaded nor
           lost, and it is the difference between the totals adding up
           and not. Named, so the figure is never a surprise. */
        $were = static fn(int $n): string => $n === 1 ? 'was' : 'were';

        if ($merged) {
            $parts[] = $plural($merged, 'row') . ' repeated an earlier row exactly, '
                . 'lot and rate alike, and ' . $were($merged) . ' added into it';
        }

        /* An extra lot IS a loaded row, so it is already inside the
           created / updated figures. It is named anyway: "37 loaded"
           reads differently once you know 3 of them are second lots of
           an item counted twice in the same file. */
        if ($lots) {
            $parts[] = $plural($lots, 'row') . ' counted a second lot of an item already '
                . 'in this file and ' . $were($lots) . ' enlisted as a lot of its own';
        }

        /* A new catalogue entry made because a code was already taken
           by another product. The person has to see this: it is the
           only sign that the factory sheet numbers two things alike. */
        if ($split) {
            $parts[] = $plural($split, 'row') . ' shared a factory code with a different '
                . 'product and ' . $were($split) . ' catalogued under a code of its own';
        }

        /* Rows set aside are as consequential as rows that failed, and
           were nowhere near as visible. They are named in the sentence
           now, not left to a footnote. */
        if ($setAside) {
            /*
             * The gift sheet sets rows aside for a different reason
             * than the asset sheet does, and saying "set aside as not
             * stock counts" over rows that are perfectly good stock
             * counts for Anwar Ispat would be a lie about what
             * happened. Name the real reason.
             */
            $parts[] = $entity === 'gift'
                ? $plural($setAside, 'row') . ' set aside as another unit\'s stock'
                : $plural($setAside, 'row') . ' set aside as not '
                  . ($entity === 'asset' ? 'standing assets' : $noun . 's');
        }

        if (!$parts) {
            return 'That file had nothing in it to load.';
        }

        if (!$created && !$updated) {
            return 'Nothing in the register changed. '
                . ucfirst(implode('. ', $parts)) . '.';
        }

        return ucfirst(implode(', ', $parts)) . '.';
    }

    /**
     * A held row, packaged so it can be corrected on screen.
     *
     * The cells go back exactly as they came out of the file, keyed by the
     * header they sat under, because that is what the person is looking at
     * in Excel. Alongside each cell that an error named goes the list of
     * values this unit has confirmed before, so the usual fix is a pick
     * from a dropdown rather than retyping.
     */
    private static function reviewRow(array $line, array $unresolved): array
    {
        $messages = [];
        $fields   = [];

        foreach (array_merge($line['errors'] ?? [], $line['questions'] ?? [], $line['warnings'] ?? []) as $problem) {
            $messages[] = (string)($problem['message'] ?? '');

            $field = (string)($problem['field'] ?? '');

            if ($field !== '' && !in_array($field, $fields, true)) {
                $fields[] = $field;
            }
        }

        /* Which spreadsheet columns feed the fields that complained. */
        $columns = [];

        foreach ((array)(self::$map ?? []) as $column => $mapped) {
            if (in_array((string)$mapped, $fields, true)) {
                $columns[] = (string)$column;
            }
        }

        /* Values this unit has already answered for, offered as options. */
        $options = [];

        foreach ($unresolved as $entity => $values) {
            foreach ((array)$values as $raw => $candidates) {
                $options[(string)$raw] = [
                    'entity'     => (string)$entity,
                    'candidates' => array_map(
                        static fn(array $c): array => [
                            'id'    => (int)($c['id'] ?? 0),
                            'name'  => (string)($c['name'] ?? ''),
                            'score' => isset($c['score']) ? (float)$c['score'] : null,
                        ],
                        (array)$candidates
                    ),
                ];
            }
        }

        return [
            'row_number' => $line['row_number'] ?? 0,

            /* Where this row sits in the array the browser posted, so an
               edit on screen lands on the right row when the file is sent
               back through. Row 2 of a sheet is index 0 of the payload. */
            'index'      => ($i = array_search((int)($line['row_number'] ?? 0), self::$rowNumbers, true)) !== false
                                ? (int)$i : max(0, ((int)($line['row_number'] ?? 2)) - 2),
            'status'     => $line['status'] ?? 'FAILED',
            'raw'        => (array)($line['raw'] ?? []),
            'staged'     => (array)($line['staged'] ?? []),
            'messages'   => array_values(array_filter(array_unique($messages))),
            'fields'     => $fields,
            'columns'    => $columns,
            'options'    => $options,
        ];
    }

    /**
     * Idempotent by (source_sheet, legacy_id). A corrected re-upload
     * updates the same row instead of creating a duplicate — which is
     * the whole reason that unique key exists.
     */
    /**
     * Find the row this sheet line already created, if any.
     *
     * The ID column is the reliable way, but the tracker's tabs do not
     * all have one — the seminar sheets identify a row by what it is
     * and when it was planned, and nothing else.
     *
     * Without a fallback, every re-import of such a sheet created a
     * fresh copy of every row: import three times, get three registers.
     * The assets importer already worked this way; activities did not,
     * and that is where the duplicates came from.
     *
     * Type, planned date, division and place together identify the same
     * piece of work closely enough. Two genuinely different seminars of
     * the same kind, in the same town, on the same day, at the same
     * venue are one seminar entered twice.
     */
    /**
     * Rows already written during THIS import.
     *
     * The natural key is for recognising a row across imports, never
     * within one. A sheet can legitimately hold two runs of the same
     * item, on the same day, in the same region, with no venue and no
     * ID to tell them apart — the POSM sheet does exactly that. Matching
     * on the key alone folded three such rows into one and kept only the
     * last quantity, which is data loss rather than de-duplication.
     *
     * So a row may only match something that existed before this import
     * began.
     */
    private static array $touchedThisRun = [];

    /**
     * What the upsert that just ran actually did to the register.
     *
     * CREATED  a new record exists that did not before.
     * UPDATED  an existing record was matched and at least one column moved.
     * UNCHANGED an existing record was matched and every column already held
     *           the same value, so the database changed nothing.
     *
     * The third case is the one that caused the complaint this exists to
     * answer: re-uploading the same sheet reported "142 rows loaded" and
     * the register looked identical, because it WAS identical. Counting
     * all three separately is the difference between a report that is
     * true and one that only sounds true.
     */
    private static string $lastAction = 'CREATED';

    public static function beginRun(): void
    {
        self::$assetsLinked           = 0;
        self::$assetsNew              = 0;
        self::$assetsSkipped          = 0;
        self::$activitiesLinked       = 0;
        self::$activitiesNew          = 0;
        self::$activitiesSkipped      = 0;
        self::$touchedThisRun         = [];
        /* Written by an earlier piece of the same upload: this file's own
           rows, so nothing later in the file may take them for another. */
        foreach (self::$writtenBefore as $id) {
            self::$touchedThisRun['activity:' . $id] = true;
        }
        self::$lastAction             = 'CREATED';
        self::$createdTerritories     = [];
        self::$createdVendors         = [];
        self::$territoryDivisionCache = [];
    }

    /** Mark a record as already written by THIS file. */
    private static function touch(string $kind, int $id): void
    {
        self::$touchedThisRun[$kind . ':' . $id] = true;
    }

    private static function alreadyTouched(string $kind, int $id): bool
    {
        return isset(self::$touchedThisRun[$kind . ':' . $id]);
    }

    /*
     * The same guard, for a record identified by more than an id.
     *
     * A stock line is one item on one date, so neither number alone
     * identifies it. Same array, same reset in beginRun(), so a stock
     * import cannot forget to clear it between files.
     */
    private static function touchKey(string $key): void
    {
        self::$touchedThisRun[$key] = true;
    }

    private static function alreadyTouchedKey(string $key): bool
    {
        return isset(self::$touchedThisRun[$key]);
    }

    /**
     * Two rows in one file that resolve to the same record.
     *
     * Silently letting the second overwrite the first is data loss that
     * reports itself as success: both rows count as loaded, one row's
     * numbers survive. It is refused and named instead.
     */
    private static function refuseDuplicate(string $what, string $id): never
    {
        throw new RuntimeException(
            'This row repeats ' . $what . ' "' . $id . '", which an earlier row in '
            . 'this same file already loaded. Only one of them can be right, so '
            . 'neither is guessed at. Give the two rows different identifiers, or '
            . 'delete the duplicate, and upload again.'
        );
    }

    private static function findExistingActivity(PDO $pdo, array $s): int
    {
        /* A new version of a file updates the row it made last time. */
        if ($v = self::versionTarget($s)) {
            return $v;
        }

        if ($s['legacy_id']) {
            /*
             * Sheet + source ID + PLANNED DATE, among live rows.
             *
             * The templates number their own rows, so "PLB-001" is the
             * first row of every file ever saved from the plumber
             * template, not one seminar. Matching on the ID alone made
             * a new month's PLB-001 overwrite last month's, and the
             * person watching saw the new event "not taken". The
             * planned date is what the row is judged against and the
             * one thing a re-import never rewrites, which makes it the
             * natural third part of the identity: same ID and same
             * planned date is the same event, corrected; same ID and a
             * different date is a different event.
             *
             * Deleted rows are out of the match AND out of the unique
             * key (activity_live_key, 006), so removing a bad record no
             * longer makes its ID unusable for ever.
             */
            $stmt = $pdo->prepare(
                'SELECT id FROM activities
                 WHERE sbu_id = ? AND source_sheet = ? AND legacy_id = ? AND planned_date = ?
                   AND deleted_at IS NULL LIMIT 1'
            );
            $stmt->execute([Sbu::id(), $s['source_sheet'], $s['legacy_id'], $s['planned_date']]);

            if ($hit = (int)($stmt->fetchColumn() ?: 0)) {
                return $hit;
            }

            /*
             * The register's own code, come back in.
             *
             * Exporting the register, correcting fifty rows in Excel
             * and uploading it again is how bulk editing is meant to
             * work. The ID column in that export is activity_code, and
             * matching it only against legacy_id — which is the SOURCE
             * sheet's id, and null on everything typed in — meant every
             * such round trip created a second copy of the register
             * rather than updating it.
             *
             * The code identifies the row on its own, whichever sheet
             * name it arrives under -- within one business unit. It is
             * unique per unit rather than per table now, so the unit is
             * part of the match: RET-001 exists in all four companies.
             */
            $stmt = $pdo->prepare(
                'SELECT id FROM activities
                 WHERE sbu_id = ? AND activity_code = ? AND deleted_at IS NULL LIMIT 1'
            );
            $stmt->execute([Sbu::id(), $s['legacy_id']]);

            if ($hit = (int)($stmt->fetchColumn() ?: 0)) {
                return $hit;
            }

            /* The same row under a renamed ID: adopt the new ID. */
            if ($ren = self::renamedMatch($s)) {
                $pdo->prepare('UPDATE activities SET legacy_id = ? WHERE id = ? AND sbu_id = ?')
                    ->execute([$s['legacy_id'], (int)$ren['id'], Sbu::id()]);

                return (int)$ren['id'];
            }

            /* A plan whose date moved: the one deliberate rewrite of
               planned_date, and only for a record not yet executed. */
            if ($mv = self::movedPlan($s)) {
                $pdo->prepare("UPDATE activities SET planned_date = ? WHERE id = ? AND sbu_id = ?
                                  AND executed_date IS NULL AND status = 'PLANNED'")
                    ->execute([$s['planned_date'], (int)$mv['id'], Sbu::id()]);

                return (int)$mv['id'];
            }

            /* The same row from a renamed sheet: file it under this one. */
            if ($ms = self::movedSheet($s)) {
                $pdo->prepare('UPDATE activities SET source_sheet = ? WHERE id = ? AND sbu_id = ?')
                    ->execute([$s['source_sheet'], (int)$ms['id'], Sbu::id()]);

                return (int)$ms['id'];
            }

            /* The same item at the same outlet, uploaded again from a file
               with other IDs: take it over, under this list and ID. */
            if ($om = self::outletMatch($s)) {
                $pdo->prepare('UPDATE activities SET source_sheet = ?, legacy_id = ? WHERE id = ? AND sbu_id = ?')
                    ->execute([$s['source_sheet'], $s['legacy_id'], (int)$om['id'], Sbu::id()]);

                return (int)$om['id'];
            }

            return 0;
        }

        if (!$s['activity_type_id'] || !$s['planned_date']) {
            return 0;
        }

        $stmt = $pdo->prepare(
            'SELECT id FROM activities
             WHERE sbu_id = ?
               AND source_sheet = ?
               AND activity_type_id = ?
               AND planned_date = ?
               AND COALESCE(division_id, 0) = ?
               AND COALESCE(location, "") = ?
               AND legacy_id IS NULL
               AND deleted_at IS NULL
             ORDER BY id'
        );
        $stmt->execute([
            Sbu::id(),
            $s['source_sheet'],
            $s['activity_type_id'],
            $s['planned_date'],
            (int)($s['division_id'] ?? 0),
            (string)($s['location'] ?? ''),
        ]);

        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $candidate) {
            if (!self::alreadyTouched('activity', (int)$candidate)) {
                return (int)$candidate;
            }
        }

        return 0;
    }

    /*
     * Staged field => [activities column, the header group in H that
     * feeds it]. A column is only rewritten on re-import when the file
     * had a header for it -- see $present.
     */
    private const UPDATABLE = [
        'title'              => ['title',              'title'],
        'description'        => ['description',        'description'],
        'division_id'        => ['division_id',        'division_name'],
        'territory_id'       => ['territory_id',       'territory_name'],
        'location'           => ['location',           'location'],
        'segment'            => ['segment',            'segment'],
        'owner_id'           => ['owner_id',           'owner_name'],
        'owner_role'         => ['owner_role',         'owner_name'],
        'vendor_id'          => ['vendor_id',          'vendor_name'],
        'initiated_date'     => ['initiated_date',     'initiated_date'],
        'due_date'           => ['due_date',           'due_date'],
        'executed_date'      => ['executed_date',      'executed_date'],
        'planned_quantity'   => ['planned_quantity',   'planned_qty'],
        'initiated_quantity' => ['initiated_quantity', 'initiated_qty'],
        'actual_quantity'    => ['actual_quantity',    'actual_qty'],
        'planned_cost'       => ['planned_cost',       'planned_cost'],
        'actual_cost'        => ['actual_cost',        'actual_cost'],
        'boost_amount'       => ['boost_amount',       'boost_amount'],
        'boost_reach'        => ['boost_reach',        'boost_reach'],
        'status'             => ['status',             'status'],
        'priority'           => ['priority',           'priority'],
        'platform'           => ['platform',           'platform'],
        'content_type'       => ['content_type',       'content_type'],
        'topic'              => ['topic',              'topic'],
        'proof_link'         => ['proof_link',         'proof_link'],
        'remarks'            => ['remarks',            'remarks'],
        'campaign'           => ['campaign',           'campaign'],
    ];

    private static function upsertActivity(PDO $pdo, array $s, int $batchId): int
    {
        /* A territory the preview said would be created. Done here, in
           the transaction, once per distinct name. */
        if (!$s['territory_id'] && !empty($s['territory_create'])) {
            $s['territory_id'] = self::createTerritoryFor($s['territory_create']);
        }

        if (!$s['vendor_id'] && !empty($s['vendor_create'])) {
            $s['vendor_id'] = self::createVendorFor($s['vendor_create']);
        }

        /* Segment came from a type column that named a kind, not a head:
           only worth writing where the file had such a column. */
        $segmentPresent = self::has('segment') || self::has('type_code');

        {
            if ($id = self::findExistingActivity($pdo, $s)) {
                /* The ID path can hand back a record this same file has
                   already written. The natural-key path cannot -- it skips
                   touched rows -- so this is the only place the check is
                   needed, and it was the only place it was missing. */
                if (self::alreadyTouched('activity', $id)) {
                    self::refuseDuplicate('the ID', (string)($s['legacy_id'] ?? $id));
                }

                self::touch('activity', $id);

                /*
                 * Work marked done is not undone by a blank cell. A sheet
                 * saved before the shop signs were installed has no install
                 * date; uploading it again turned installed records back
                 * into plans that showed as due. A row that gives no
                 * executed date leaves the executed date, the status and any
                 * actual it leaves blank as they are. A row that says
                 * Cancelled, On hold and so on still changes the status.
                 */
                $was = $pdo->prepare('SELECT executed_date FROM activities WHERE id = ?');
                $was->execute([$id]);
                $keepDone = !empty($was->fetchColumn()) && empty($s['executed_date']);

                /*
                 * planned_date is NOT in this list, on purpose.
                 *
                 * The planned date is the commitment a record is
                 * judged against. Letting a re-import rewrite it
                 * means a sheet edited after the fact silently
                 * changes whether past work was late — and the
                 * report moves without anybody deciding it should.
                 *
                 * Everything else about a row can be corrected by
                 * re-importing -- but only the columns the file
                 * actually has. A file with no Territory column is not
                 * saying "no territory"; it is saying nothing, and a
                 * record's territory, venue, segment and title were
                 * being blanked by every narrower re-upload.
                 *
                 * activity_type_id and lateness_basis always follow
                 * the file: the head is decided by the sheet, and the
                 * basis is derived from the head.
                 */
                $set    = ['activity_type_id = ?', 'lateness_basis = ?'];
                $params = [$s['activity_type_id'], $s['lateness_basis']];

                foreach (self::UPDATABLE as $field => [$column, $group]) {
                    $carried = $field === 'segment' ? $segmentPresent : self::has($group);

                    /* A territory or vendor found or created for this row
                       is always written. */
                    if (($field === 'territory_id' && $s['territory_id'])
                        || ($field === 'vendor_id' && $s['vendor_id'])) {
                        $carried = true;
                    }
                    /* Status is derived from the executed date too, so a
                       file with either column can move it. */
                    if ($field === 'status' && self::has('executed_date')) {
                        $carried = true;
                    }
                    /* A brand read off the workbook is written as the
                       campaign, so the Media Buying list can show it. */
                    if ($field === 'campaign' && self::$brand !== null && ($s['campaign'] ?? null) !== null) {
                        $carried = true;
                    }

                    if ($carried && $keepDone && (
                            $field === 'executed_date'
                            || ($field === 'status' && in_array($s['status'] ?? '', ['PLANNED', 'SCHEDULED'], true))
                            || (in_array($field, ['actual_quantity', 'actual_cost'], true) && ($s[$field] ?? null) === null))) {
                        $carried = false;
                    }

                    /* Filled from the planned quantity (a done buy with no
                       Actual Qty): written only where the record has none,
                       never over a count someone entered. */
                    if ($field === 'actual_quantity' && !empty($s['actual_quantity_filled'])) {
                        if (!$keepDone) {
                            $set[]    = 'actual_quantity = COALESCE(actual_quantity, ?)';
                            $params[] = $s['actual_quantity'];
                        }
                        continue;
                    }

                    if ($carried) {
                        $set[]    = "$column = ?";
                        $params[] = $s[$field] ?? null;
                    }
                }

                /*
                 * A new version of the same file is the one case where the
                 * planned date follows the file: the person corrected it
                 * in their sheet and uploaded it again, which is exactly
                 * the change they asked to see. The sheet label and ID
                 * follow too, so the next upload matches directly. The
                 * change-log trigger records the old date either way.
                 */
                if ((int)($s['version_of'] ?? 0) === $id) {
                    $clash = $pdo->prepare(
                        'SELECT 1 FROM activities WHERE sbu_id = ? AND deleted_at IS NULL AND id <> ?
                            AND source_sheet = ? AND legacy_id = ? AND planned_date = ? LIMIT 1'
                    );
                    $clash->execute([Sbu::id(), $id, $s['source_sheet'], $s['legacy_id'], $s['planned_date']]);

                    if (!$clash->fetchColumn()) {
                        $set[]    = 'planned_date = ?';
                        $params[] = $s['planned_date'];
                        $set[]    = 'source_sheet = ?';
                        $params[] = $s['source_sheet'];
                        if ($s['legacy_id']) {
                            $set[]    = 'legacy_id = ?';
                            $params[] = $s['legacy_id'];
                        }
                    }
                }

                $params[] = $id;
                $update = $pdo->prepare(
                    'UPDATE activities SET ' . implode(', ', $set) . ' WHERE id = ?'
                );
                $update->execute($params);

                /*
                 * MySQL reports rows CHANGED, not rows matched, so zero
                 * here means the record already held every one of these
                 * values. That is a real outcome and gets its own name.
                 *
                 * Which is exactly why import_batch_id and source_channel
                 * are not in the statement above. They change on every
                 * upload by definition, so including them made every row
                 * look changed and "nothing actually moved" could never be
                 * reported -- the bug this whole exercise exists to fix,
                 * reintroduced one line lower down.
                 */
                self::$lastAction = $update->rowCount() > 0 ? 'UPDATED' : 'UNCHANGED';

                /* Bookkeeping, written separately. The change-log trigger
                   watches status, dates, cost and quantity only, so this
                   records no spurious history. */
                $pdo->prepare(
                    'UPDATE activities SET import_batch_id = ?, source_channel = ?
                     WHERE id = ?'
                )->execute([$batchId, 'EXCEL', $id]);

                self::stampLine($pdo, 'activities', $id, self::lineFor($s['source_sheet'] ?? null, ($s['segment'] ?? '') . ' ' . ($s['title'] ?? '')));

                self::syncAsset($pdo, $id);

                return $id;
            }
        }

        $typeCode = (string)$pdo->query(
            'SELECT code FROM activity_types
             WHERE id = ' . (int)$s['activity_type_id'] . ' AND ' . Sbu::sql()
        )->fetchColumn();

        $divisionCode = 'NAT';

        if ($s['division_id']) {
            $stmt = $pdo->prepare('SELECT code FROM divisions WHERE id = ? AND sbu_id = ?');
            $stmt->execute([$s['division_id'], Sbu::id()]);
            $divisionCode = (string)($stmt->fetchColumn() ?: 'NAT');
        }

        $short  = strtoupper(substr(preg_replace('/[^A-Z0-9]/i', '', $typeCode), 0, 6));
        $year   = CementSheetMetricsService::yearOf($s['planned_date']);
        $code   = next_sequence($pdo, 'activities', 'activity_code', "$short-$divisionCode-$year");

        $pdo->prepare(
            'INSERT INTO activities
             (activity_code, activity_type_id, title, description, division_id, territory_id, location,
              segment, owner_id, owner_role, vendor_id,
              planned_date, initiated_date, due_date, executed_date, lateness_basis,
              planned_quantity, initiated_quantity, actual_quantity,
              planned_cost, actual_cost, boost_amount, boost_reach,
              status, priority, platform, content_type, topic, proof_link, remarks,
              campaign, extra_fields,
              source_sheet, legacy_id, source_channel, import_batch_id, created_by, line_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $code, $s['activity_type_id'], $s['title'], $s['description'] ?? null, $s['division_id'], $s['territory_id'],
            $s['location'], $s['segment'], $s['owner_id'], $s['owner_role'], $s['vendor_id'],
            $s['planned_date'], $s['initiated_date'], $s['due_date'], $s['executed_date'],
            $s['lateness_basis'],
            $s['planned_quantity'], $s['initiated_quantity'], $s['actual_quantity'],
            $s['planned_cost'], $s['actual_cost'], $s['boost_amount'], $s['boost_reach'],
            $s['status'], $s['priority'], $s['platform'], $s['content_type'], $s['topic'],
            $s['proof_link'], $s['remarks'],
            $s['campaign'] ?? null,
            isset($s['extra_fields']) && $s['extra_fields'] ? json_encode($s['extra_fields']) : null,
            $s['source_sheet'], $s['legacy_id'], 'EXCEL',
            $batchId, $_SESSION['user_id'] ?? null,
            self::lineFor($s['source_sheet'] ?? null, ($s['segment'] ?? '') . ' ' . ($s['title'] ?? '')),
        ]);

        $new = (int)$pdo->lastInsertId();

        /* A row created now must not be matched by a later row in the
           same file. */
        self::touch('activity', $new);
        self::$lastAction = 'CREATED';

        self::syncAsset($pdo, $new);

        return $new;
    }

    /**
     * The asset side of an imported activity: kept in step on every
     * later upload of an activity that already has one. Never a second
     * asset for the same activity -- see CementSheetAssetService::syncFromActivity.
     *
     * Doing this automatically for a standing-asset head was tried and
     * taken back out -- see CementSheetActivityService::create(). An import is the
     * worst place for it: one upload of the POSM & OOH tracker would
     * have added a second sign for every row it could not match, which
     * on A1 Polymer is most of them.
     */
    private static function syncAsset(PDO $pdo, int $activityId): void
    {
        $linked = $pdo->prepare('SELECT 1 FROM assets WHERE sbu_id = ? AND source_activity_id = ? AND deleted_at IS NULL');
        $linked->execute([Sbu::id(), $activityId]);

        if (self::$alsoAsset || $linked->fetchColumn()) {
            $asset = CementSheetAssetService::syncFromActivity($pdo, $activityId, self::$alsoAssetType, false);
            if ($asset) {
                self::$assetsLinked++;
                if (CementSheetAssetService::$lastSyncCreated) {
                    self::$assetsNew++;
                }
            } else {
                self::$assetsSkipped++;
            }
        }
    }

    private static int $assetsLinked = 0;
    private static int $assetsNew = 0;
    private static int $assetsSkipped = 0;

    /**
     * The activity side of an imported asset: made when the person ticked
     * "also add to the activity register", and told that the sign is up on
     * every later upload of an asset that already has one. Never a second
     * activity for the same asset -- see CementSheetActivityService::syncFromAsset.
     */
    private static function syncActivity(PDO $pdo, int $assetId): void
    {
        /* Linked to a LIVE activity: one that was deleted is not made again
           behind the person's back. */
        $linked = $pdo->prepare(
            'SELECT 1 FROM assets s WHERE s.id = ? AND s.sbu_id = ?
                AND EXISTS (SELECT 1 FROM activities a WHERE a.deleted_at IS NULL
                               AND (a.id = s.source_activity_id OR a.asset_id = s.id))'
        );
        $linked->execute([$assetId, Sbu::id()]);

        if (self::$alsoActivity || $linked->fetchColumn()) {
            $activity = CementSheetActivityService::syncFromAsset($pdo, $assetId, self::$alsoActivityType, false);
            if ($activity) {
                self::$activitiesLinked++;
                if (CementSheetActivityService::$lastSyncCreated) {
                    self::$activitiesNew++;
                }
            } else {
                self::$activitiesSkipped++;
            }
        }
    }

    private static int $activitiesLinked = 0;
    private static int $activitiesNew = 0;
    private static int $activitiesSkipped = 0;

    /* ============================================================
       BATCH HISTORY
    ============================================================ */

    /**
     * Everything the review grid needs to offer a choice instead of a
     * blank box: this unit's master lists, plus every spelling somebody
     * has already confirmed, so a name answered once never has to be
     * answered again.
     */
    public static function reviewOptions(): array
    {
        $named = static fn(array $rows): array => array_values(array_map(
            static fn(array $r): array => [
                'id'   => (int)$r['id'],
                'name' => (string)($r['name'] ?? $r['code'] ?? ''),
            ],
            $rows
        ));

        $lists = [
            'DIVISION'      => $named(CementSheetMasterService::divisions()),
            'TERRITORY'     => $named(CementSheetMasterService::territories()),
            'VENDOR'        => $named(CementSheetMasterService::vendors()),
            'STAFF'         => $named(CementSheetMasterService::staff()),
            'TRADE_PARTNER' => $named(CementSheetMasterService::tradePartners()),
        ];

        /* value_aliases stores the answer as an id in one of five
           columns. Turning it back into a name here means the grid can
           show "Chittagon DIvision means Chattogram" without another
           round trip. */
        $column = [
            'DIVISION'      => 'division_id',
            'TERRITORY'     => 'territory_id',
            'VENDOR'        => 'vendor_id',
            'STAFF'         => 'staff_id',
            'TRADE_PARTNER' => 'trade_partner_id',
        ];

        $confirmed = [];

        foreach (CementSheetResolveService::aliases() as $alias) {
            $type = (string)$alias['entity_type'];
            $id   = (int)($alias[$column[$type] ?? ''] ?? 0);

            if (!$id) {
                continue;
            }

            $name = '';

            foreach ($lists[$type] ?? [] as $option) {
                if ($option['id'] === $id) {
                    $name = $option['name'];
                    break;
                }
            }

            $confirmed[$type][] = [
                'raw'  => (string)$alias['raw_value'],
                'id'   => $id,
                'name' => $name,
            ];
        }

        return [
            'division'      => $named(CementSheetMasterService::divisions()),
            'territory'     => $named(CementSheetMasterService::territories()),
            'activity_type' => $named(CementSheetMasterService::activityTypes()),
            'asset_type'    => $named(CementSheetMasterService::assetTypes()),
            'vendor'        => $named(CementSheetMasterService::vendors()),
            'staff'         => $named(CementSheetMasterService::staff()),
            'status'        => array_values(array_map(
                static fn(string $c): array => ['id' => $c, 'name' => $c],
                CementSheetActivityService::STATUSES
            )),
            'confirmed'     => $confirmed,

            /* Which spreadsheet header a field usually arrives under, so
               the grid can put the right dropdown on the right cell even
               when the error names the field rather than the column. */
            'headers'       => [
                'division_id'      => ['Region', 'Division', 'Zone', 'Area'],
                'territory_id'     => ['Territory', 'District', 'Upazila'],
                'activity_type_id' => ['Type', 'Activity Type', 'Workstream', 'Head'],
                'asset_type_id'    => ['Asset Type', 'Type'],
                'vendor_id'        => ['Vendor', 'Supplier', 'Agency'],
                'owner_id'         => ['Owner', 'Responsible', 'Assigned To'],
                'status'           => ['Status'],
            ],
        ];
    }

    /**
     * One import, with its rows, for the history panel.
     *
     * The counts come out of the batch's own summary rather than being
     * recomputed, so what the history shows a week later is what the
     * person was told at the time.
     */
    public static function batchDetail(int $batchId): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT b.*, u.full_name AS created_by_name
             FROM import_batches b
             LEFT JOIN users u ON u.id = b.created_by
             WHERE b.id = ? AND b.sbu_id = ?
             LIMIT 1"
        );
        $stmt->execute([$batchId, Sbu::id()]);

        $batch = $stmt->fetch();

        if (!$batch) {
            throw new RuntimeException('That import was not found.');
        }

        $batch['summary'] = $batch['summary']
            ? (json_decode((string)$batch['summary'], true) ?: [])
            : [];

        $rows = self::batchRows($batchId);

        /* The ids this batch put in the register, so the page can show
           exactly those rows rather than "everything, somewhere". */
        $targets = array_values(array_unique(array_filter(array_map(
            static fn(array $r): int => (int)($r['target_id'] ?? 0),
            $rows
        ))));

        return [
            'batch'      => $batch,
            'rows'       => $rows,
            'target_ids' => $targets,
        ];
    }

    public static function batches(int $limit = 50): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT b.*, u.full_name AS created_by_name
             FROM import_batches b
             LEFT JOIN users u ON u.id = b.created_by
             WHERE b.sbu_id = ?
             ORDER BY b.id DESC
             LIMIT " . (int)$limit
        );
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }

    public static function batchRows(int $batchId, ?string $status = null): array
    {
        /*
         * row_number is backquoted, and has to be.
         *
         * It is a reserved word in MariaDB 10.2+ and MySQL 8 -- the same
         * reason the column itself was named row_no in the first place.
         * Unquoted, this statement never prepared, so "show me the rows
         * of that import" has failed with a syntax error since the day
         * it was written. Nothing called it until the history panel did.
         */
        $sql    = 'SELECT *, row_no AS `row_number` FROM import_rows
                   WHERE batch_id = ? AND sbu_id = ?';
        $params = [$batchId, Sbu::id()];

        if ($status) {
            $sql     .= ' AND status = ?';
            $params[] = strtoupper($status);
        }

        $sql .= ' ORDER BY row_no LIMIT 1000';

        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /* ============================================================
       PARSERS
    ============================================================ */

    /**
     * Excel hands over dates three ways: a real date string, a serial
     * number (45292), or something a human typed. All three appear in
     * the FY26 tracker.
     */
    /**
     * Which way round a slashed date reads in THIS file.
     *
     * 3/8/26 is the eighth of March here and the third of August in
     * Redmond, and nothing in the cell says which. Deciding cell by
     * cell is how half a sheet ends up five months out while the other
     * half is right, and then every lateness figure is wrong in a way
     * nobody can see.
     *
     * So the file votes once. A single 26/02/26 anywhere proves
     * day-first; a single 2/26/26 proves month-first. With no evidence
     * either way it stays day-first, which is how the sheets here are
     * written.
     */
    private static ?bool $monthFirst = null;

    public static function sniffDateOrder(array $rows): void
    {
        $dayFirst = $monthFirst = 0;
        self::$slashDates = 0;

        foreach ($rows as $raw) {
            foreach ((array)$raw as $value) {
                if (!is_scalar($value)) {
                    continue;
                }

                if (!preg_match('#^\s*(\d{1,2})[/-](\d{1,2})[/-](\d{2,4})\s*$#',
                                (string)$value, $m)) {
                    continue;
                }

                $a = (int)$m[1];
                $b = (int)$m[2];
                self::$slashDates++;

                if ($a > 12 && $b <= 12) {
                    $dayFirst++;
                } elseif ($b > 12 && $a <= 12) {
                    $monthFirst++;
                }
            }
        }

        self::$monthFirst = $monthFirst > $dayFirst
            ? true
            : ($dayFirst > $monthFirst ? false : null);
    }

    private static int $slashDates = 0;

    /** What the preview tells the person it decided -- nothing when the
        file has no dd/mm-style dates to be ambiguous about. */
    public static function dateOrder(): string
    {
        if (self::$slashDates === 0) {
            return '';
        }

        return match (self::$monthFirst) {
            true    => 'month/day/year',
            false   => 'day/month/year',
            default => 'day/month/year (assumed — nothing in the file settled it)',
        };
    }

    public static function parseDate(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        /* Excel serial: days since 1899-12-30. */
        if (is_numeric($value) && (float)$value > 20000 && (float)$value < 60000) {
            return (new DateTimeImmutable('1899-12-30'))
                ->add(new DateInterval('P' . (int)$value . 'D'))
                ->format('Y-m-d');
        }

        $slashed = self::$monthFirst === true
            ? ['m/d/Y', 'm-d-Y', 'm/d/y', 'm-d-y']
            : ['d/m/Y', 'd-m-Y', 'd/m/y', 'd-m-y'];

        $formats = array_merge(
            ['Y-m-d', 'Y/m/d'],
            $slashed,
            ['j-M-y', 'd-M-y', 'j-M-Y', 'd-M-Y', 'd M Y', 'j M Y', 'd.m.Y']
        );

        foreach ($formats as $format) {
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $value);

            /* createFromFormat rolls 31 February over into March
               without complaint. The warning count is what catches it —
               and on PHP 8 getLastErrors() returns false, not an empty
               array, when there is nothing to report. */
            $errors = DateTimeImmutable::getLastErrors() ?: [];

            if ($dt && (int)$dt->format('Y') > 1990
                && empty($errors['warning_count']) && empty($errors['error_count'])) {
                return $dt->format('Y-m-d');
            }
        }

        /*
         * strtotime is the last resort and a dangerous one here: it
         * reads 3/8/26 as American whatever the rest of the file says.
         * Anything it could misread is refused instead, so the row is
         * held for a person rather than loaded with a wrong date.
         */
        if (preg_match('#^\d{1,2}[/-]\d{1,2}[/-]\d{2,4}$#', $value)) {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp ? date('Y-m-d', $timestamp) : null;
    }

    public static function parseNumber(string $value): ?float
    {
        $value = trim(str_replace([',', 'Tk', 'BDT', '৳'], '', $value));

        if ($value === '' || !is_numeric($value)) {
            return null;
        }

        return round((float)$value, 2);
    }

    private static function parseStatus(string $value, ?string $executedDate): string
    {
        $key = compare_key($value);

        if (isset(self::STATUS_MAP[$key])) {
            $mapped = self::STATUS_MAP[$key];

            /* "Planned" left in the Status column of a row that has an
               execution date already past is out of date, not a plan:
               Ispat's 1.2 crore of TV was loaded as planned that way and
               counted as not done on every page. */
            if (in_array($mapped, ['PLANNED', 'SCHEDULED'], true)
                && $executedDate !== null && $executedDate <= date('Y-m-d')) {
                return 'COMPLETED';
            }

            return $mapped;
        }

        return match (true) {
            str_contains($key, 'complete') || str_contains($key, 'done') => 'COMPLETED',
            str_contains($key, 'install')                               => 'INSTALLED',
            str_contains($key, 'publish')                               => 'PUBLISHED',
            str_contains($key, 'initiat')                               => 'INITIATED',
            str_contains($key, 'progress')                              => 'IN_PROGRESS',
            str_contains($key, 'cancel')                                => 'CANCELLED',
            str_contains($key, 'block')                                 => 'BLOCKED',
            str_contains($key, 'hold')                                  => 'ON_HOLD',
            /* A date in the execution column is evidence it happened,
               whatever the status column was left saying. */
            $executedDate !== null                                      => 'COMPLETED',
            default                                                     => 'PLANNED',
        };
    }

    private static function parsePriority(string $value): string
    {
        return match (compare_key($value)) {
            'low' => 'LOW', 'high' => 'HIGH', 'critical' => 'CRITICAL',
            default => 'MEDIUM',
        };
    }

    /**
     * Soft resolve: used for owner, vendor and territory, where a blank
     * is acceptable. Division deliberately does NOT use this — a region
     * is never silently dropped, it becomes an exception.
     */
    private static function softResolve(string $type, string $raw): ?int
    {
        if (trim($raw) === '') {
            return null;
        }

        return CementSheetResolveService::resolve($type, $raw)['id'];
    }

    private static function indexBy(array $rows, string $column, bool $normalise = false): array
    {
        $out = [];

        foreach ($rows as $row) {
            $key = (string)$row[$column];
            $out[$normalise ? compare_key($key) : strtoupper($key)] = $row;
        }

        return $out;
    }
}