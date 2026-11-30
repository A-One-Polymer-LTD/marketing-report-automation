<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of TerritoryRepairService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Territory\TerritoryRepairService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetTerritoryRepairService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to TerritoryRepairService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Re-link activities to territories after the fact.
 *
 * Anwar Cement's and Ispat's seminar files were imported on 12-14
 * September 2026; their territory lists were only created on the 24th,
 * from the sales-base mapper. The importer of the day resolved
 * "Khulna" to nothing and loaded the row without a territory -- 425
 * activities across the four units, most of them the seminars the
 * Effectiveness page is meant to measure. With no territory they can
 * only be measured across the whole division, so the territory table
 * on that page stayed empty.
 *
 * The name each row carried is still in import_rows.staged, so the
 * link can be made now, with the same rules the importer applies today:
 *
 *   1. exact name or a confirmed alias           -> link
 *   2. closest spelling in the same division, 85%+ -> link, remember alias
 *   3. otherwise, when the activity has a geographic division
 *                                                 -> create it there, link
 *   4. no division to file it under               -> left alone, listed
 *
 * preview() changes nothing and says what apply() would do.
 */
final class CementSheetTerritoryRepairService
{
    /** Rows that need a territory and the name each one carried. */
    private static function candidates(): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT a.id, a.activity_code, a.division_id, d.name AS division_name,
                    d.is_geographic,
                    COALESCE(
                        NULLIF(JSON_UNQUOTE(JSON_EXTRACT(r.staged, '$.territory_name')), 'null'),
                        NULLIF(JSON_UNQUOTE(JSON_EXTRACT(r.raw, '$.\"Territory / City\"')), 'null'),
                        NULLIF(JSON_UNQUOTE(JSON_EXTRACT(r.raw, '$.\"Territory \\\\/ City\"')), 'null'),
                        NULLIF(JSON_UNQUOTE(JSON_EXTRACT(r.raw, '$.Territory')), 'null'),
                        NULLIF(JSON_UNQUOTE(JSON_EXTRACT(r.raw, '$.City')), 'null')
                    ) AS territory_name
               FROM activities a
               /* Only rows of ACTIVITY uploads. import_rows.target_id is
                  the id in whichever table the upload wrote to, so asset,
                  design and gift rows share numbers with activities --
                  and 228 of A1 Polymer's candidates were a sign's row,
                  not the activity's. */
               JOIN import_rows r
                 ON r.target_id = a.id AND r.status = 'LOADED'
                AND r.id = (SELECT MAX(r2.id) FROM import_rows r2
                              JOIN import_batches b2 ON b2.id = r2.batch_id AND b2.target_entity = 'activity'
                             WHERE r2.target_id = a.id AND r2.status = 'LOADED')
               LEFT JOIN divisions d ON d.id = a.division_id
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND a.territory_id IS NULL
              ORDER BY a.id"
        );
        $stmt->execute([Sbu::id()]);

        return array_values(array_filter(
            $stmt->fetchAll(),
            static fn(array $r): bool => trim((string)$r['territory_name']) !== ''
        ));
    }

    /**
     * Decide, for every candidate row, what would happen.
     *
     * @return array{rows: array, counts: array, territories_to_create: array}
     */
    private static function plan(): array
    {
        $rows      = self::candidates();
        $out       = [];
        $counts    = ['link' => 0, 'link_fuzzy' => 0, 'create' => 0, 'skip' => 0];
        $toCreate  = [];
        $divCache  = [];

        $divisionOf = static function (int $territoryId) use (&$divCache): ?int {
            if (!array_key_exists($territoryId, $divCache)) {
                $s = Database::pdo()->prepare('SELECT division_id FROM territories WHERE id = ? AND sbu_id = ?');
                $s->execute([$territoryId, Sbu::id()]);
                $v = $s->fetchColumn();
                $divCache[$territoryId] = $v === false || $v === null ? null : (int)$v;
            }
            return $divCache[$territoryId];
        };

        foreach ($rows as $r) {
            $name  = clean_text((string)$r['territory_name']);
            $divId = $r['division_id'] ? (int)$r['division_id'] : null;
            $geo   = $divId && (int)$r['is_geographic'] === 1;

            $res = CementSheetResolveService::resolve('TERRITORY', $name);

            $decision = null;

            if ($res['id']) {
                $decision = ['action' => 'link', 'territory_id' => (int)$res['id'],
                             'territory_name' => self::territoryLabel((int)$res['id'])];
                $counts['link']++;
            } elseif ($divId) {
                $c = CementSheetResolveService::nearest('TERRITORY', $name, fn(int $id): bool => $divisionOf($id) === $divId);

                if ($c) {
                    $decision = ['action' => 'link_fuzzy', 'territory_id' => (int)$c['id'],
                                 'territory_name' => (string)$c['name'], 'score' => (float)$c['score']];
                    $counts['link_fuzzy']++;
                }
            }

            if ($decision === null) {
                if ($geo) {
                    $key = compare_key($name) . '|' . $divId;
                    $toCreate[$key] = ['name' => $name, 'division_id' => $divId,
                                       'division_name' => (string)$r['division_name']];
                    $decision = ['action' => 'create', 'territory_id' => null, 'territory_name' => $name];
                    $counts['create']++;
                } else {
                    $decision = ['action' => 'skip', 'territory_id' => null, 'territory_name' => $name,
                                 'reason' => $divId
                                     ? 'its region "' . $r['division_name'] . '" is not geographic'
                                     : 'it has no region to file the territory under'];
                    $counts['skip']++;
                }
            }

            $out[] = [
                'id'             => (int)$r['id'],
                'activity_code'  => (string)$r['activity_code'],
                'division_id'    => $divId,
                'division_name'  => (string)($r['division_name'] ?? ''),
                'raw'            => $name,
            ] + $decision;
        }

        return ['rows' => $out, 'counts' => $counts, 'territories_to_create' => array_values($toCreate)];
    }

    private static array $labels = [];

    private static function territoryLabel(int $id): string
    {
        if (!isset(self::$labels[$id])) {
            $s = Database::pdo()->prepare('SELECT name FROM territories WHERE id = ?');
            $s->execute([$id]);
            self::$labels[$id] = (string)($s->fetchColumn() ?: '#' . $id);
        }
        return self::$labels[$id];
    }

    /** What apply() would do. Changes nothing. */
    public static function preview(): array
    {
        $plan = self::plan();

        $stmt = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM activities WHERE sbu_id = ? AND deleted_at IS NULL AND territory_id IS NULL'
        );
        $stmt->execute([Sbu::id()]);

        return [
            'without_territory' => (int)$stmt->fetchColumn(),
            'with_a_name'       => count($plan['rows']),
            'counts'            => $plan['counts'],
            'territories_to_create' => $plan['territories_to_create'],
            'sample'            => array_slice($plan['rows'], 0, 60),
        ];
    }

    /** Do it, in one transaction. Returns the same shape plus what was written. */
    public static function apply(): array
    {
        Access::need('admin_data', Access::EDIT);

        return Database::tx(function (): array {
            $plan    = self::plan();
            $created = [];
            $linked  = 0;

            $upd = Database::pdo()->prepare(
                'UPDATE activities SET territory_id = ? WHERE id = ? AND sbu_id = ? AND territory_id IS NULL'
            );

            foreach ($plan['rows'] as $row) {
                $tid = $row['territory_id'];

                if ($row['action'] === 'create') {
                    $key = compare_key($row['raw']) . '|' . (int)$row['division_id'];

                    if (!isset($created[$key])) {
                        $spec = null;
                        foreach ($plan['territories_to_create'] as $t) {
                            if (compare_key($t['name']) . '|' . $t['division_id'] === $key) {
                                $spec = $t;
                                break;
                            }
                        }
                        if (!$spec) {
                            continue;
                        }
                        /* Somebody may have added it since the preview. */
                        $again = CementSheetResolveService::resolve('TERRITORY', $spec['name']);
                        $newId = $again['id']
                            ? (int)$again['id']
                            : CementSheetMasterService::createTerritory(['name' => $spec['name'], 'division_id' => $spec['division_id']]);
                        CementSheetResolveService::forgetMaster();
                        $created[$key] = $newId;
                    }
                    $tid = $created[$key];
                } elseif ($row['action'] === 'link_fuzzy') {
                    CementSheetResolveService::confirm('TERRITORY', $row['raw'], (int)$tid, (float)($row['score'] ?? 0));
                } elseif ($row['action'] === 'skip') {
                    continue;
                }

                if ($tid) {
                    $upd->execute([$tid, $row['id'], Sbu::id()]);
                    $linked += $upd->rowCount();
                }
            }

            Audit::log('TERRITORY_RELINK', 'activity', null, [
                'linked' => $linked, 'created' => count($created), 'counts' => $plan['counts'],
            ]);

            return [
                'linked'              => $linked,
                'territories_created' => count($created),
                'skipped'             => $plan['counts']['skip'],
                'counts'              => $plan['counts'],
                'skipped_rows'        => array_values(array_filter(
                    $plan['rows'], static fn(array $r): bool => $r['action'] === 'skip'
                )),
            ];
        });
    }

}