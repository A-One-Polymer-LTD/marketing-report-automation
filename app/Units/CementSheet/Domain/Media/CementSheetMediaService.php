<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of MediaService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Media\MediaService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetMediaService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to MediaService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Media buying: the row-level list behind the Media Buying page, and
 * its Excel export.
 *
 * Media buys live in the activity register under heads whose category
 * is MEDIA: TV / electronic, press / print, and Digital Media Buying
 * (Facebook / YouTube boosts, display and portal ads). Digital CONTENT
 * -- the posts themselves, category DIGITAL -- is a different thing
 * and never appears here; it belongs to the Digital page. A post and
 * the money paid to promote it are two records, counted apart.
 *
 * The export is written with EXACTLY the headings
 * of the Media Buying template, and the Media ID column carries the
 * register's own code -- so a person can export, correct figures in
 * Excel and upload the same file back: every row finds its record by
 * code and is updated, never duplicated.
 */
final class CementSheetMediaService
{
    /** The template's headings, in its order. The export must match. */
    public const HEADINGS = [
        'Media ID', 'Media Head', 'Campaign', 'Title / Placement', 'Channel / Publication',
        'Platform', 'Content Type', 'Start Date', 'End Date', 'Region',
        'Planned Spots', 'Spots Aired', 'Budget Plan', 'Actual Spend',
        'Reach', 'Status', 'Proof Link', 'Remarks',
    ];

    /** Media buying only. Digital content is never a media buy. */
    public const CATEGORY = 'MEDIA';

    /**
     * Where a buy ran. The channel or publication for TV and press;
     * for a digital buy with no channel named, the platform it ran on
     * (YT and FB spelled out), so 316 Facebook boosts are not filed
     * under "No channel".
     */
    public const CHANNEL_SQL = "COALESCE(v.name,
            CASE LOWER(TRIM(a.platform))
                 WHEN '' THEN NULL WHEN 'yt' THEN 'YouTube' WHEN 'youtube' THEN 'YouTube'
                 WHEN 'fb' THEN 'Facebook' WHEN 'facebook' THEN 'Facebook'
                 ELSE TRIM(a.platform) END,
            'No channel recorded')";

    private static function where(array $f): array
    {
        /* Always MEDIA, whatever the query string asks for: this list
           is media buying and nothing else. */
        $f['category'] = self::CATEGORY;

        return CementSheetActivityService::filters($f);
    }

    private const SELECT = "
        SELECT a.id, a.activity_code, t.name AS head, t.category, a.campaign, a.title,
               v.name AS channel, a.platform, a.content_type, t.code AS head_code,
               a.planned_date, a.executed_date, d.name AS region,
               a.planned_quantity, a.actual_quantity, a.planned_cost, a.actual_cost,
               a.boost_amount, a.boost_reach, a.status, a.proof_link, a.remarks
          FROM activities a
          JOIN activity_types t ON t.id = a.activity_type_id
          LEFT JOIN vendors v   ON v.id = a.vendor_id
          LEFT JOIN divisions d ON d.id = a.division_id";

    /*
     * Biggest spend first, then biggest budget (planned buys), then the
     * newest. A buy with no figure at all is still listed, but at the
     * end, never at the top of the page.
     */
    private const ORDER = "
        ORDER BY COALESCE(a.actual_cost, 0) DESC,
                 COALESCE(a.planned_cost, 0) DESC,
                 COALESCE(a.executed_date, a.planned_date) DESC, a.id DESC";

    /** One page of media records, plus totals and a by-channel roll-up. */
    public static function records(array $f, int $page = 1, int $perPage = 50): array
    {
        [$where, $params] = self::where($f);
        $pdo = Database::pdo();

        $count = $pdo->prepare('SELECT COUNT(*) FROM activities a WHERE ' . $where);
        $count->execute($params);
        $total = (int)$count->fetchColumn();

        $page   = max(1, $page);
        $offset = ($page - 1) * $perPage;

        $stmt = $pdo->prepare(self::SELECT . ' WHERE ' . $where . self::ORDER
            . ' LIMIT ' . (int)$perPage . ' OFFSET ' . (int)$offset);
        $stmt->execute($params);

        /* Where the money went, by channel -- only channels with a figure. */
        $by = $pdo->prepare(
            "SELECT " . self::CHANNEL_SQL . " AS channel,
                    COUNT(*) AS buys,
                    COALESCE(SUM(a.planned_cost), 0) AS budget,
                    COALESCE(SUM(a.actual_cost), 0)  AS spend
               FROM activities a
               LEFT JOIN vendors v ON v.id = a.vendor_id
              WHERE $where
              GROUP BY 1
             HAVING budget > 0 OR spend > 0
              ORDER BY spend DESC, budget DESC"
        );
        $by->execute($params);

        return [
            'items'      => $stmt->fetchAll(),
            'total'      => $total,
            'page'       => $page,
            'pages'      => max(1, (int)ceil($total / $perPage)),
            'by_channel' => $by->fetchAll(),
        ];
    }

    /** Every matching record, as template rows. */
    public static function exportRows(array $f): array
    {
        [$where, $params] = self::where($f);

        $stmt = Database::pdo()->prepare(self::SELECT . ' WHERE ' . $where . self::ORDER . ' LIMIT 20000');
        $stmt->execute($params);

        $status = static fn(string $s): string => ucwords(strtolower(str_replace('_', ' ', $s)));
        $num    = static fn($v) => $v === null ? '' : (float)$v;

        $rows = [];
        foreach ($stmt->fetchAll() as $r) {
            $rows[] = [
                $r['activity_code'], $r['head'], $r['campaign'] ?? '', $r['title'] ?? '', $r['channel'] ?? '',
                $r['platform'] ?? '', $r['content_type'] ?? '', $r['planned_date'] ?? '', $r['executed_date'] ?? '',
                $r['region'] ?? '',
                $num($r['planned_quantity']), $num($r['actual_quantity']),
                $num($r['planned_cost']), $num($r['actual_cost']),
                $num($r['boost_reach']),
                $status((string)$r['status']), $r['proof_link'] ?? '', $r['remarks'] ?? '',
            ];
        }

        return $rows;
    }

    /** Send the export as an .xlsx download. */
    public static function sendExport(array $f): void
    {
        $rows = self::exportRows($f);

        $meta = json_encode([
            'unit'     => Sbu::name(),
            'filters'  => array_filter($f, static fn($v) => $v !== '' && $v !== null),
            'rows'     => count($rows),
            'exported' => date('Y-m-d H:i'),
            'note'     => 'Same headings as the Media Buying template. Edit and upload back through '
                        . 'Media Buying -> Import Excel: rows are matched by Media ID and updated.',
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        $body = XlsxWriter::report(self::HEADINGS, $rows, (string)$meta, 'Media Buying');

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . Sbu::prefix() . '-media-buying-' . date('Y-m-d') . '.xlsx"');
        header('Content-Length: ' . strlen($body));
        echo $body;
        exit;
    }
}