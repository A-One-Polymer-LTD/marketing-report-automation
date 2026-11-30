<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of PosmService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Asset\PosmService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetPosmService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to PosmService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * POSM -- point-of-sale material: stickers, festoons, leaflets, catalogues,
 * calendars, printed books, display racks, gift items and branded merchandise.
 *
 * One page serves every business unit. What differs between the units is how
 * each one filed this work in the activity register:
 *
 *   A1 Polymer     POSM Distribution, POSM Production, Printing, Gift Items,
 *                  Branded Merchandise, and printed items filed under their
 *                  own name (Sticker, Leaflet, Catalogue, Slip Pad ...)
 *   Anwar Cement   POSM & Gifts, Annual Calendar
 *   Anwar Ispat    POP, Printing Collaterals, Printing C. and Gifts, Gift
 *   Cement Sheet   POSM & OOH (one head for both), and Dura Roof inside it
 *
 * So the page does not hard-code head ids (they differ in every unit). It looks
 * at the unit's own activity heads and keeps the ones that are POSM:
 *
 *   1. a head whose budget head is "POSM"; or
 *   2. a head whose name or code reads as printed / give-away material
 *      (see PATTERN_IN), unless it reads as outdoor signage (PATTERN_OUT).
 *
 * Seminars, digital content and media buying are never swept in by name.
 * To force a head in or out, add its code to INCLUDE_CODES / EXCLUDE_CODES.
 *
 * Reading only. Nothing here writes, and every figure goes through
 * CementSheetActivityService::filters(), the same WHERE clause the Activities register
 * uses, so the unit, the Cement Sheet / Dura Roof switch and a division
 * login's scope are applied exactly as they are everywhere else.
 */
final class CementSheetPosmService
{
    /** Heads that always count as POSM, whatever they are called. Codes, upper case. */
    public const INCLUDE_CODES = [];

    /** Heads that never count as POSM. Codes, upper case. */
    public const EXCLUDE_CODES = [];

    private const PATTERN_IN = '/posm|\bpop\b|print|merch|gift|sticker|leaflet|flyer|brochure|broschure|catalog|'
        . 'slip[ _]?pad|order[ _]?book|visit[ _]?book|note[ _]?book|display[ _]?rack|\brack\b|festoon|calendar|'
        . 'certificate|invitation|halkhata|poster|dangler|dangling|\bcard\b/i';

    private const PATTERN_OUT = '/ooh|billboard|shop[ _]?sign|shop[ _]?paint|outdoor|signboard|\bbike\b|vehicle|gantry/i';

    /** Items that are outdoor signage even when filed under a POSM head. */
    private const PATTERN_OOH_ITEM = 'shop[ _-]?(paint|sign)|signboard|sign board|billboard|wall[ _-]?paint|gantry|'
        . 'unipole|hoarding|neon|bus shelter|vehicle|rickshaw|bike';

    public const DONE = ['COMPLETED', 'INSTALLED', 'PUBLISHED'];

    private const STATUSES = ['PLANNED', 'INITIATED', 'IN_PROGRESS', 'IN_DESIGN', 'APPROVED', 'SCHEDULED',
                              'PUBLISHED', 'INSTALLED', 'COMPLETED', 'CANCELLED', 'ON_HOLD', 'BLOCKED'];

    /** What a row is called on this page: the item, else the title, else the head. */
    private const ITEM_SQL = "COALESCE(NULLIF(TRIM(a.segment), ''), NULLIF(TRIM(a.title), ''), t.name)";

    private const FROM_SQL = ' FROM activities a
            JOIN activity_types t        ON t.id  = a.activity_type_id
            LEFT JOIN divisions d        ON d.id  = a.division_id
            LEFT JOIN territories te     ON te.id = a.territory_id
            LEFT JOIN vendors v          ON v.id  = a.vendor_id ';

    private static ?array $heads = null;

    /**
     * Which page this is: 'posm' (printed material) or 'ooh' (shop signs,
     * shop paint, billboards and other outdoor work). The same filters,
     * figures, register and Excel serve both; only the heads differ.
     */
    private static string $kind = 'posm';

    public static function useKind(?string $kind): void
    {
        $kind = $kind === 'ooh' ? 'ooh' : 'posm';
        if ($kind !== self::$kind) {
            self::$kind  = $kind;
            self::$heads = null;
        }
    }

    public static function kind(): string
    {
        return self::$kind;
    }

    /* ============================================================
       WHICH HEADS ARE POSM
    ============================================================ */

    /**
     * This unit's POSM heads.
     *
     * @return array<int,array{id:int,code:string,name:string,category:string,budget_head:?string,unit_label:?string,records:int}>
     */
    public static function heads(): array
    {
        if (self::$heads !== null) {
            return self::$heads;
        }

        $params = [];
        $sbu    = Sbu::where('t', $params);

        $stmt = Database::pdo()->prepare(
            "SELECT t.id, t.code, t.name, t.category, t.budget_head, t.unit_label,
                    (SELECT COUNT(*) FROM activities x
                      WHERE x.activity_type_id = t.id AND x.deleted_at IS NULL) AS records
               FROM activity_types t
              WHERE $sbu
              ORDER BY t.sort_order, t.name"
        );
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            /* One reading of the head, used for both sides. The OOH
               side used to be worked out again here from the name,
               which meant a budget head saying "OOH" moved it onto one
               page without moving it off the other. */
            $is = self::classify($r);

            /* "POSM & OOH": one head for both. Its signage rows belong to the
               OOH page, its printed items to this one -- see headClause(). */
            $mixed = $is['posm'] && $is['ooh'];
            $keep  = self::$kind === 'ooh' ? $is['ooh'] : $is['posm'];

            if ($keep) {
                $out[(int)$r['id']] = [
                    'mixed'       => $mixed,
                    'explicit'    => $is['explicit'],
                    'id'          => (int)$r['id'],
                    'code'        => (string)$r['code'],
                    'name'        => (string)$r['name'],
                    'category'    => (string)$r['category'],
                    'budget_head' => $r['budget_head'] !== null ? (string)$r['budget_head'] : null,
                    'unit_label'  => $r['unit_label'] !== null ? (string)$r['unit_label'] : null,
                    'records'     => (int)$r['records'],
                ];
            }
        }

        return self::$heads = $out;
    }

    /**
     * Which of these two pages claims a head, and on what grounds.
     *
     * Nothing in the database says which page an activity head belongs
     * to, so this page worked it out from the head's name. That reads
     * most of them correctly and cannot read all of them: Cement Sheet
     * files its printed material under a head called "POSM & OOH",
     * which matches the words this page looks for AND the words it
     * rules out, so neither page claimed it. The rows imported, showed
     * on the activity register, and appeared nowhere else -- with no
     * setting anywhere to say otherwise.
     *
     * So the budget head now answers it outright where it is set:
     *
     *   POSM          this page
     *   OOH           the OOH page
     *   POSM & OOH    both, split by item (see headClause)
     *   NONE          neither
     *
     * and the name is read only when it is blank, which is how every
     * head behaves today. Setting one is the way to correct a head the
     * reading gets wrong; admin.php offers the field.
     *
     * Pure, and public, so the routing can be tested without a
     * database -- being wrong here hides somebody's work.
     *
     * @param  array{code:string,name:string,category:string,budget_head:?string} $t
     * @return array{posm:bool,ooh:bool,explicit:bool}
     */
    public static function classify(array $t): array
    {
        $code   = strtoupper(trim((string)($t['code'] ?? '')));
        $budget = strtoupper(trim((string)($t['budget_head'] ?? '')));
        $budget = (string)preg_replace('/\s*&\s*|\s+AND\s+/', ' & ', $budget);

        $said = match ($budget) {
            'POSM & OOH', 'BOTH' => ['posm' => true,  'ooh' => true],
            'OOH'                => ['posm' => false, 'ooh' => true],
            'NONE', '-'          => ['posm' => false, 'ooh' => false],
            default              => null,
        };

        if ($said !== null) {
            return $said + ['explicit' => true];
        }

        $text    = $t['code'] . ' ' . $t['name'];
        $notOoh  = in_array((string)$t['category'], ['ENGAGEMENT', 'DIGITAL', 'MEDIA'], true);
        $readsOoh = !$notOoh && (bool)preg_match(self::PATTERN_OUT, $text);

        /* "POSM" leaves the OOH side to the name, so a head that is
           both keeps both halves -- the behaviour before this existed. */
        if ($budget === 'POSM') {
            return ['posm' => true, 'ooh' => $readsOoh, 'explicit' => true];
        }

        if (in_array($code, self::EXCLUDE_CODES, true)) {
            return ['posm' => false, 'ooh' => $readsOoh, 'explicit' => true];
        }

        if (in_array($code, self::INCLUDE_CODES, true)) {
            return ['posm' => true, 'ooh' => $readsOoh, 'explicit' => true];
        }

        if ($notOoh) {
            return ['posm' => false, 'ooh' => false, 'explicit' => false];
        }

        return [
            'posm'     => (bool)preg_match(self::PATTERN_IN, $text) && !$readsOoh,
            'ooh'      => $readsOoh,
            'explicit' => false,
        ];
    }

    private static function isPosm(array $t): bool
    {
        return self::classify($t)['posm'];
    }

    /**
     * The heads of this page as SQL, for a query over activities a (joined to
     * nothing else). A head that holds both POSM and signage counts only its
     * signage rows on the OOH page, and only its other rows on the POSM page
     * unless $showOoh asks for everything.
     *
     * @return array{0:string,1:array}
     */
    private static function headClause(bool $showOoh = false): array
    {
        $heads = self::heads();
        if (!$heads) {
            return ['1 = 0', []];
        }

        $pure = $mixed = [];
        foreach ($heads as $id => $h) {
            if (!empty($h['mixed']) && !(self::$kind === 'posm' && $showOoh)) {
                $mixed[] = $id;
            } else {
                $pure[] = $id;
            }
        }

        $parts  = [];
        $params = [];
        if ($pure) {
            $parts[] = 'a.activity_type_id IN (' . implode(',', array_fill(0, count($pure), '?')) . ')';
            array_push($params, ...$pure);
        }
        if ($mixed) {
            $signage = "CONCAT_WS(' ', COALESCE(a.segment, ''), COALESCE(a.title, '')) REGEXP '" . self::PATTERN_OOH_ITEM . "'";
            $parts[] = '(a.activity_type_id IN (' . implode(',', array_fill(0, count($mixed), '?')) . ') AND '
                     . (self::$kind === 'ooh' ? $signage : "NOT ($signage)") . ')';
            array_push($params, ...$mixed);
        }

        return ['(' . implode(' OR ', $parts) . ')', $params];
    }

    /* ============================================================
       THE WHERE CLAUSE
    ============================================================ */

    /**
     * Filters this page understands, on top of everything the Activities
     * register already accepts (q, division_id, territory_id, status, stage,
     * activity_type_id ...):
     *
     *   from, to       the period, read on date_basis:
     *                    activity  executed date, else planned date (default)
     *                    planned | executed
     *   item           one item exactly, as the Items table names it
     *   vendor_id      one vendor
     *   hide_ooh       leave out signage items filed under a POSM head
     *
     * @return array{0:string,1:array}  WHERE (alias a, joined to t) and its parameters
     */
    public static function filters(array $f): array
    {
        $basis = (string)($f['date_basis'] ?? 'activity');
        $from  = !empty($f['from']) ? Validator::date($f['from'], 'From date') : null;
        $to    = !empty($f['to'])   ? Validator::date($f['to'], 'To date') : null;

        /* The register's own from/to read the planned date. This page
           picks the date itself, so they are taken out before it runs. */
        unset($f['from'], $f['to'], $f['category'], $f['budget_head']);

        [$where, $params] = CementSheetActivityService::filters($f);

        [$headSql, $headParams] = self::headClause(!empty($f['show_ooh']));
        $where .= ' AND ' . $headSql;
        array_push($params, ...$headParams);

        $dateSql = match ($basis) {
            'planned'  => 'a.planned_date',
            'executed' => 'a.executed_date',
            default    => 'COALESCE(a.executed_date, a.planned_date)',
        };

        if ($from !== null) {
            $where   .= " AND $dateSql >= ?";
            $params[] = $from;
        }
        if ($to !== null) {
            $where   .= " AND $dateSql <= ?";
            $params[] = $to;
        }

        if (isset($f['item']) && trim((string)$f['item']) !== '') {
            $where   .= ' AND ' . self::ITEM_SQL . ' = ?';
            $params[] = trim((string)$f['item']);
        }

        if (!empty($f['vendor_id'])) {
            $where   .= ' AND a.vendor_id = ?';
            $params[] = (int)$f['vendor_id'];
        }

        if (!empty($f['hide_ooh']) && self::$kind === 'posm') {
            $where .= " AND NOT (CONCAT_WS(' ', COALESCE(a.segment, ''), COALESCE(a.title, '')) REGEXP '"
                    . self::PATTERN_OOH_ITEM . "')";
        }

        /* Cost: what was spent, else what was planned. */
        foreach ([['cost_min', '>='], ['cost_max', '<=']] as [$key, $op]) {
            $v = isset($f[$key]) && is_scalar($f[$key]) ? str_replace(',', '', trim((string)$f[$key])) : '';
            if ($v !== '' && is_numeric($v) && is_finite((float)$v)) {
                $where   .= " AND COALESCE(a.actual_cost, a.planned_cost, 0) $op ?";
                $params[] = (float)$v;
            }
        }

        $open = "a.executed_date IS NULL AND a.status NOT IN ('COMPLETED','INSTALLED','PUBLISHED','CANCELLED')";
        switch (is_scalar($f['timing'] ?? null) ? (string)$f['timing'] : '') {
            case 'overdue':  $where .= " AND $open AND a.planned_date < CURDATE()"; break;
            case 'upcoming': $where .= " AND $open AND a.planned_date >= CURDATE()"; break;
            case 'late':     $where .= ' AND a.executed_date > a.planned_date'; break;
            case 'ontime':   $where .= ' AND a.executed_date IS NOT NULL AND a.executed_date <= a.planned_date'; break;
        }

        switch (is_scalar($f['proof'] ?? null) ? (string)$f['proof'] : '') {
            case 'with':    $where .= " AND COALESCE(a.proof_link, '') <> ''"; break;
            case 'without': $where .= " AND COALESCE(a.proof_link, '') = ''"; break;
        }

        if (!empty($f['done'])) {
            // a.status IN (done) / NOT IN (done): the "Executed" and "Planned" tabs
            $where .= $f['done'] === 'executed'
                ? " AND a.status IN ('COMPLETED','INSTALLED','PUBLISHED')"
                : " AND a.status NOT IN ('COMPLETED','INSTALLED','PUBLISHED','CANCELLED')";
        }

        return [$where, $params, $dateSql];
    }

    /* ============================================================
       THE REGISTER
    ============================================================ */

    public static function search(array $f): array
    {
        [$where, $params] = self::filters($f);

        $page    = max(1, (int)($f['page'] ?? 1));
        $perPage = min(500, max(10, (int)($f['per_page'] ?? 100)));
        $offset  = ($page - 1) * $perPage;
        $pdo     = Database::pdo();

        $count = $pdo->prepare('SELECT COUNT(*)' . self::FROM_SQL . 'WHERE ' . $where);
        $count->execute($params);
        $total = (int)$count->fetchColumn();

        $stmt = $pdo->prepare(
            self::selectSql() . self::FROM_SQL . 'WHERE ' . $where
            . ' ORDER BY ' . self::orderBy($f) . " LIMIT $perPage OFFSET $offset"
        );
        $stmt->execute($params);

        return [
            'items'    => array_map([self::class, 'shape'], $stmt->fetchAll()),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => (int)max(1, ceil($total / $perPage)),
        ];
    }

    /** Every row that matches, for the Excel file. Capped so one request cannot run away. */
    public static function all(array $f, int $cap = 20000): array
    {
        [$where, $params] = self::filters($f);

        $stmt = Database::pdo()->prepare(
            self::selectSql() . self::FROM_SQL . 'WHERE ' . $where
            . ' ORDER BY ' . self::orderBy($f) . " LIMIT $cap"
        );
        $stmt->execute($params);

        return array_map([self::class, 'shape'], $stmt->fetchAll());
    }

    private static function selectSql(): string
    {
        return 'SELECT a.id, a.activity_code, a.title, a.segment, a.location, a.status, a.remarks,
                       a.planned_date, a.executed_date, a.due_date,
                       a.planned_quantity, a.initiated_quantity, a.actual_quantity,
                       a.planned_cost, a.actual_cost, a.proof_link, a.division_id, a.territory_id,
                       a.is_late, a.days_late,
                       t.id AS type_id, t.name AS head_name, t.unit_label,
                       d.name AS division_name, te.name AS territory_name, v.name AS vendor_name, '
            . self::ITEM_SQL . ' AS item ';
    }

    private static function orderBy(array $f): string
    {
        $dir = strtoupper((string)($f['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

        $map = [
            'item'          => 'item',
            'head'          => 'head_name',
            'division'      => 'division_name',
            'region'        => 'territory_name',
            'vendor'        => 'vendor_name',
            'planned_date'  => 'a.planned_date',
            'executed_date' => 'a.executed_date',
            'planned_qty'   => 'a.planned_quantity',
            'actual_qty'    => 'a.actual_quantity',
            'planned_cost'  => 'a.planned_cost',
            'actual_cost'   => 'a.actual_cost',
            'status'        => 'a.status',
        ];

        $key = (string)($f['sort'] ?? '');
        if (isset($map[$key])) {
            return $map[$key] . " $dir, a.id DESC";
        }

        /* The order a register is read in: work done first, newest on top,
           then what is still to come, soonest first. */
        return '(a.executed_date IS NULL) ASC, a.executed_date DESC, a.planned_date ASC, a.id DESC';
    }

    private static function shape(array $r): array
    {
        foreach (['planned_quantity', 'initiated_quantity', 'actual_quantity', 'planned_cost', 'actual_cost'] as $k) {
            $r[$k] = $r[$k] === null ? null : (float)$r[$k];
        }
        $r['id']      = (int)$r['id'];
        $r['is_late'] = (int)$r['is_late'];
        $r['done']    = in_array((string)$r['status'], self::DONE, true);

        return $r;
    }

    /* ============================================================
       THE TOTALS
    ============================================================ */

    /**
     * Executed, planned and total, then the same split by item, head,
     * division, region, vendor, status and month.
     *
     * "Executed" is work marked completed, installed or published, at its
     * actual quantity and actual cost. "Planned" is work still to do (not
     * cancelled) at its planned quantity and planned cost. "Total" is the
     * two added together. Cancelled work is counted apart and added to
     * neither.
     */
    public static function totals(array $f): array
    {
        [$where, $params, $dateSql] = self::filters($f);
        $pdo = Database::pdo();

        $done = "a.status IN ('COMPLETED','INSTALLED','PUBLISHED')";
        $open = "a.status NOT IN ('COMPLETED','INSTALLED','PUBLISHED','CANCELLED')";

        $measures = "COUNT(*)                                                   AS records,
                     SUM($done)                                                AS exec_n,
                     COALESCE(SUM(CASE WHEN $done THEN a.actual_quantity END), 0)  AS exec_qty,
                     COALESCE(SUM(CASE WHEN $done THEN a.planned_quantity END), 0) AS exec_plan_qty,
                     COALESCE(SUM(CASE WHEN $done THEN a.actual_cost END), 0)      AS exec_cost,
                     COALESCE(SUM(CASE WHEN $done THEN a.planned_cost END), 0)     AS exec_plan_cost,
                     SUM($open)                                                AS open_n,
                     COALESCE(SUM(CASE WHEN $open THEN a.planned_quantity END), 0) AS open_qty,
                     COALESCE(SUM(CASE WHEN $open THEN a.planned_cost END), 0)     AS open_cost,
                     SUM(a.status = 'CANCELLED')                               AS cancelled_n";

        $one = $pdo->prepare("SELECT $measures " . self::FROM_SQL . "WHERE $where");
        $one->execute($params);
        $sum = self::numbers($one->fetch() ?: []);

        $by = static function (string $labelSql, string $idSql, string $order = 'cost', ?int $limit = 40)
            use ($pdo, $where, $params, $measures): array {
            $stmt = $pdo->prepare(
                "SELECT $labelSql AS label, $idSql AS ref, $measures "
                . self::FROM_SQL . "WHERE $where GROUP BY label, ref"
            );
            $stmt->execute($params);

            $rows = array_map([self::class, 'numbers'], $stmt->fetchAll());
            usort($rows, static function (array $x, array $y) use ($order): int {
                if ($order === 'label') {
                    return strcmp((string)$x['label'], (string)$y['label']);
                }
                return [$y['total_cost'], $y['records']] <=> [$x['total_cost'], $x['records']];
            });

            return $limit ? array_slice($rows, 0, $limit) : $rows;
        };

        $itemSql = self::ITEM_SQL;

        $out = [
            'summary'  => $sum,
            'heads'    => array_values(array_map(
                static fn(array $h): array => ['id' => $h['id'], 'name' => $h['name']],
                array_filter(self::heads(), static fn(array $h): bool => $h['records'] > 0)
            )),
            'by' => [
                'item'     => $by($itemSql, 'NULL'),
                'head'     => $by('t.name', 't.id'),
                'division' => $by("COALESCE(d.name, 'No division')", 'a.division_id'),
                'region'   => $by("COALESCE(te.name, 'No region')", 'a.territory_id'),
                'vendor'   => $by("COALESCE(v.name, 'No vendor')", 'a.vendor_id'),
                'status'   => $by('a.status', 'NULL', 'cost', null),
                'month'    => $by("COALESCE(DATE_FORMAT($dateSql, '%Y-%m'), 'No date')", 'NULL', 'label', null),
            ],
        ];

        /* A line with nothing in it says nothing: left out. */
        foreach ($out['by'] as $k => $rows) {
            $out['by'][$k] = array_values(array_filter(
                $rows,
                static fn(array $r): bool => $r['records'] > 0
            ));
        }

        return $out;
    }

    /** Cast the DECIMAL strings, and add the "total" columns. */
    private static function numbers(array $r): array
    {
        $n = static fn(string $k): float => (float)($r[$k] ?? 0);

        $out = [
            'label'         => isset($r['label']) ? (string)$r['label'] : null,
            'ref'           => $r['ref'] ?? null,
            'records'       => (int)($r['records'] ?? 0),
            'exec_n'        => (int)($r['exec_n'] ?? 0),
            'open_n'        => (int)($r['open_n'] ?? 0),
            'cancelled_n'   => (int)($r['cancelled_n'] ?? 0),
            'exec_qty'      => $n('exec_qty'),
            'exec_plan_qty' => $n('exec_plan_qty'),
            'exec_cost'     => $n('exec_cost'),
            'exec_plan_cost'=> $n('exec_plan_cost'),
            'open_qty'      => $n('open_qty'),
            'open_cost'     => $n('open_cost'),
        ];

        $out['total_qty']  = $out['exec_qty'] + $out['open_qty'];
        $out['total_cost'] = $out['exec_cost'] + $out['open_cost'];

        if ($out['label'] === null) {
            unset($out['label'], $out['ref']);
        }

        return $out;
    }

    /* ============================================================
       THE LISTS A FILTER BAR NEEDS
    ============================================================ */

    /** The items on record for this unit's POSM heads, with a count each. */
    public static function items(): array
    {
        $heads = self::heads();
        if (!$heads) {
            return [];
        }

        $params = [];
        $sbu    = Sbu::where('a', $params);
        [$headSql, $headParams] = self::headClause();
        array_push($params, ...$headParams);

        $scope = Auth::divisionScope();
        $div   = '';
        if ($scope !== null) {
            $div      = ' AND a.division_id = ?';
            $params[] = $scope;
        }

        $stmt = Database::pdo()->prepare(
            'SELECT ' . self::ITEM_SQL . " AS item, COUNT(*) AS n
               FROM activities a JOIN activity_types t ON t.id = a.activity_type_id
              WHERE a.deleted_at IS NULL AND $sbu AND " . CementSheetProductLine::sql('a')
            . " AND $headSql$div
              GROUP BY item ORDER BY n DESC, item LIMIT 200"
        );
        $stmt->execute($params);

        return array_map(static fn(array $r): array => ['item' => (string)$r['item'], 'n' => (int)$r['n']], $stmt->fetchAll());
    }

    /** A sentence for the page and the Excel file: what the filters selected. */
    public static function describe(array $f): array
    {
        $out = [];
        $pdo = Database::pdo();

        $name = static function (string $sql, int $id) use ($pdo): string {
            $s = $pdo->prepare($sql);
            $s->execute([$id]);
            return (string)($s->fetchColumn() ?: '');
        };

        if (!empty($f['q']))                $out[] = 'Search: ' . trim((string)$f['q']);
        if (!empty($f['activity_type_id'])) $out[] = 'Head: ' . ($name('SELECT name FROM activity_types WHERE id = ?', (int)$f['activity_type_id']) ?: '#' . (int)$f['activity_type_id']);
        if (!empty($f['item']))             $out[] = 'Item: ' . trim((string)$f['item']);
        if (!empty($f['division_id']))      $out[] = 'Division: ' . ($name('SELECT name FROM divisions WHERE id = ?', (int)$f['division_id']) ?: '#' . (int)$f['division_id']);
        if (!empty($f['territory_id']))     $out[] = 'Region: ' . ($name('SELECT name FROM territories WHERE id = ?', (int)$f['territory_id']) ?: '#' . (int)$f['territory_id']);
        if (!empty($f['vendor_id']))        $out[] = 'Vendor: ' . ($name('SELECT name FROM vendors WHERE id = ?', (int)$f['vendor_id']) ?: '#' . (int)$f['vendor_id']);
        if (!empty($f['status']))           $out[] = 'Status: ' . str_replace('_', ' ', ucfirst(strtolower((string)$f['status'])));
        if (($f['done'] ?? '') === 'executed') $out[] = 'Executed work only';
        if (($f['done'] ?? '') === 'planned')  $out[] = 'Planned (not yet done) only';
        if (!empty($f['show_ooh']) && self::$kind === 'posm') $out[] = 'Shop-paint / signage items included';
        if (isset($f['cost_min']) && $f['cost_min'] !== '') $out[] = 'Cost from Tk ' . $f['cost_min'];
        if (isset($f['cost_max']) && $f['cost_max'] !== '') $out[] = 'Cost up to Tk ' . $f['cost_max'];
        $timing = ['overdue' => 'Due: date passed, not done', 'upcoming' => 'Coming up, not done yet',
                   'late' => 'Done late', 'ontime' => 'Done on time'][(string)($f['timing'] ?? '')] ?? null;
        if ($timing)                        $out[] = $timing;
        if (($f['proof'] ?? '') === 'with')    $out[] = 'With proof link';
        if (($f['proof'] ?? '') === 'without') $out[] = 'No proof link yet';

        $basis = ['planned' => 'planned date', 'executed' => 'executed date'][(string)($f['date_basis'] ?? '')] ?? 'executed date, else planned date';
        if (!empty($f['from']) || !empty($f['to'])) {
            $out[] = 'Period (' . $basis . '): ' . (!empty($f['from']) ? $f['from'] : 'start') . ' to ' . (!empty($f['to']) ? $f['to'] : 'today and later');
        }

        return $out;
    }
}
