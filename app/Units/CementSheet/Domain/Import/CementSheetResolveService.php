<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of ResolveService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Import\ResolveService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetResolveService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to ResolveService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The permanent fix for the taxonomy mess.
 *
 * The FY26 tracker records regions three incompatible ways — 24 distinct
 * raw strings for ~10 real divisions ('Rajshahi DIvision', 'Comilla',
 * 'Chittagon'). Vendors have the same problem ('Vertex Media' vs
 * 'VARTEX MEDIA').
 *
 * The rule, unchanged from the Postgres design:
 *
 *   A region is NEVER silently guessed. An unrecognised spelling is
 *   fuzzy-matched, CONFIRMED ONCE BY A HUMAN, then resolves silently
 *   for ever. Unresolvable values become hard errors in the exception
 *   queue — they do not get a default.
 *
 * Postgres did the fuzzy matching with pg_trgm. MySQL has no trigram
 * index, so scoring happens in PHP over the master list, which is a few
 * hundred rows at most. Exact and alias lookups still hit an index.
 */
final class CementSheetResolveService
{
    private const TYPES = ['DIVISION', 'TERRITORY', 'VENDOR', 'STAFF', 'TRADE_PARTNER'];

    /** Master lists, read once per request. */
    private static array $masterCache = [];

    /**
     * The active master rows for one entity type.
     *
     * resolve() and candidates() both need the whole list, and both are
     * called once per imported row. Reading it 3,000 times for a
     * 3,000-row file is the difference between an import that takes a
     * second and one that times out.
     */
    private static function master(string $type): array
    {
        $cacheKey = $type . ':' . Sbu::id();

        if (isset(self::$masterCache[$cacheKey])) {
            return self::$masterCache[$cacheKey];
        }

        [$table, $nameColumn] = self::source($type);

        $stmt = Database::pdo()->prepare(
            "SELECT id, $nameColumn AS name FROM $table
             WHERE sbu_id = ? AND status = 'ACTIVE'"
        );
        $stmt->execute([Sbu::id()]);

        return self::$masterCache[$cacheKey] = $stmt->fetchAll();
    }

    /** Drop the cache when the master list is edited mid-request. */
    public static function forgetMaster(): void
    {
        self::$masterCache = [];
    }

    /**
     * compare_key as it behaved before punctuation was folded, so
     * aliases confirmed under the old rule are still found.
     */
    private static function legacyKey(string $value): string
    {
        $clean = clean_text($value);

        return function_exists('mb_strtolower')
            ? mb_strtolower($clean, 'UTF-8')
            : strtolower($clean);
    }

    /** Which table and columns each entity type resolves against. */
    private static function source(string $type): array
    {
        return match ($type) {
            'DIVISION'      => ['divisions',      'name', 'division_id'],
            'TERRITORY'     => ['territories',    'name', 'territory_id'],
            'VENDOR'        => ['vendors',        'name', 'vendor_id'],
            'STAFF'         => ['staff',          'name', 'staff_id'],
            'TRADE_PARTNER' => ['trade_partners', 'name', 'trade_partner_id'],
            default         => throw new InvalidArgumentException("Unknown entity type: $type"),
        };
    }

    /**
     * Resolve one raw string.
     *
     * Returns ['id' => int|null, 'how' => 'EXACT'|'ALIAS'|'UNRESOLVED',
     *          'candidates' => [...]]
     *
     * `id` is null whenever a human has not confirmed the mapping. The
     * caller must treat that as an exception, never as a default.
     */
    public static function resolve(string $type, string $raw): array
    {
        $type = Validator::inSet($type, self::TYPES, 'Entity type');
        $key  = compare_key($raw);

        if ($key === '') {
            return ['id' => null, 'how' => 'UNRESOLVED', 'candidates' => []];
        }

        [$table, $nameColumn, $aliasColumn] = self::source($type);

        $pdo = Database::pdo();

        /*
         * 1. Exact match on the master name.
         *
         * Compared through compare_key on both sides rather than in
         * SQL. compare_key folds punctuation, and MySQL has no cheap
         * way to express that -- LOWER(TRIM(name)) reads 'Dhaka-East'
         * as a different division from 'Dhaka East', which is how 148
         * rows of one import failed for a region that was on the
         * master list all along.
         *
         * The master lists are small (14 divisions, ~150 territories)
         * and candidates() already reads them in full, so the cost is
         * one query that was going to happen anyway.
         */
        foreach (self::master($type) as $row) {
            if (compare_key((string)$row['name']) === $key) {
                return ['id' => (int)$row['id'], 'how' => 'EXACT', 'candidates' => []];
            }
        }

        /*
         * 2. A confirmed alias. This is the path that makes the mess
         *    a one-time cost rather than a recurring one.
         *
         * Aliases confirmed before compare_key folded punctuation were
         * stored with their hyphens intact, so the new key would miss
         * them and a person would be asked to confirm a mapping they
         * already confirmed. Both forms are looked up until 005 has
         * re-normalised the stored rows.
         */
        $legacyKey = self::legacyKey($raw);

        $stmt = $pdo->prepare(
            "SELECT $aliasColumn FROM value_aliases
             WHERE entity_type = ? AND raw_normalised IN (?, ?)
               AND sbu_id = ?
               AND confirmed_at IS NOT NULL
             ORDER BY raw_normalised = ? DESC
             LIMIT 1"
        );
        $stmt->execute([$type, $key, $legacyKey, Sbu::id(), $key]);

        if ($id = (int)($stmt->fetchColumn() ?: 0)) {
            return ['id' => $id, 'how' => 'ALIAS', 'candidates' => []];
        }

        /* 3. Unresolved. Offer candidates; commit to nothing. */
        return [
            'id'         => null,
            'how'        => 'UNRESOLVED',
            'candidates' => self::candidates($type, $raw),
        ];
    }

    /**
     * Ranked suggestions for a human to confirm.
     *
     * similar_text() gives a percentage; levenshtein() breaks ties on
     * short strings where similar_text is generous. Both are cheap over
     * a few hundred master rows.
     */
    public static function candidates(string $type, string $raw, int $limit = 5): array
    {
        $type = Validator::inSet($type, self::TYPES, 'Entity type');
        $key  = compare_key($raw);

        $rows = self::master($type);

        $keyCore = self::stripNoise($key);
        $scored  = [];

        foreach ($rows as $row) {
            $candidate     = compare_key((string)$row['name']);
            $candidateCore = self::stripNoise($candidate);

            /*
             * Score the full string AND the string with its noise words
             * removed, then keep the better of the two.
             *
             * This is not a refinement, it is the whole point. The tracker
             * writes 'Chittagon DIvision' for Chattogram: scored whole that
             * is 36% similar and falls below any sane threshold, while the
             * meaningful part alone is 53%. Without this step the matcher
             * fails on precisely the values it exists to catch.
             */
            similar_text($key, $candidate, $percentFull);
            similar_text($keyCore, $candidateCore, $percentCore);

            $percent = max($percentFull, $percentCore);

            /* Containment: 'rajshahi' inside 'rajshahi division'. */
            if (
                $candidateCore !== '' && $keyCore !== ''
                && (str_contains($candidateCore, $keyCore) || str_contains($keyCore, $candidateCore))
            ) {
                $percent = max($percent, 85.0);
            }

            $scored[] = [
                'id'       => (int)$row['id'],
                'name'     => $row['name'],
                'score'    => round($percent / 100, 4),
                'distance' => levenshtein(
                    substr($keyCore, 0, 255),
                    substr($candidateCore, 0, 255)
                ),
            ];
        }

        usort($scored, function (array $a, array $b): int {
            return $b['score'] <=> $a['score'] ?: $a['distance'] <=> $b['distance'];
        });

        return array_slice(
            array_values(array_filter($scored, fn(array $r): bool => $r['score'] >= 0.40)),
            0,
            $limit
        );
    }

    /**
     * The one master row that is, near enough, this place name -- or null.
     *
     * candidates() is built for a person to choose from, so it is
     * generous: 'CTG' is offered for 'Lohagara_CTG' because one contains
     * the other. That generosity is wrong for anything automatic, where
     * 'Bogura' linked to 'Sherpur_Bogura' and 'Pabna' to 'Paba' would be
     * silently wrong on every report.
     *
     * This is the strict form, for automatic linking:
     *   - 'Rajshahi' and 'Rajshahi Sadar', 'Cumilla Zone' and 'Cumilla',
     *     'Lalmonirhatsadar' and 'Lalmonirhat' are the same place: the
     *     administrative suffixes are dropped before comparing;
     *   - after that, plain similarity with no containment bonus, and a
     *     higher bar for short names, where one letter is a large share
     *     of the word ('Pabna' / 'Paba' fails, 'Barisal' / 'Barishal'
     *     passes).
     *
     * $accept, when given, is asked about each master id first -- used
     * to keep the match inside the row's own division.
     */
    public static function nearest(string $type, string $raw, ?callable $accept = null): ?array
    {
        $type = Validator::inSet($type, self::TYPES, 'Entity type');
        $key  = self::placeKey($raw);

        if ($key === '') {
            return null;
        }

        $min  = mb_strlen($key) < 8 ? 0.90 : 0.85;
        $best = null;

        foreach (self::master($type) as $row) {
            if ($accept !== null && !$accept((int)$row['id'])) {
                continue;
            }

            $cand = self::placeKey((string)$row['name']);

            if ($cand === $key) {
                return ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'score' => 1.0];
            }

            similar_text($key, $cand, $pct);
            $score = $pct / 100;

            if ($score >= $min && ($best === null || $score > $best['score'])) {
                $best = ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'score' => round($score, 4)];
            }
        }

        return $best;
    }

    /** compare_key with the administrative suffixes removed: 'Khulna Sadar' -> 'khulna'. */
    public static function placeKey(string $value): string
    {
        $k = compare_key($value);
        $k = (string)preg_replace(
            '/\b(sadar|sador|zone|zones|town|district|dist|area|areas|region|regions|division|divisions|city|upazila|upazilla|thana|pourashava|paurashava|municipality)\b/u',
            ' ',
            $k
        );
        /* The same suffix glued on: 'lalmonirhatsadar'. */
        $k = (string)preg_replace('/(?<=\p{L})(sadar|sador|zone|town)$/u', '', $k);

        return trim((string)preg_replace('/\s+/u', ' ', $k));
    }

    /**
     * Remove the words that carry no identifying information. 'Rajshahi
     * Division', 'Rajshahi Zone' and 'Rajshahi' are one place, and the
     * suffix is what stops a plain similarity score from seeing it.
     */
    private static function stripNoise(string $value): string
    {
        $stripped = preg_replace(
            '/\\b(division|divisions|zone|zones|region|regions|area|areas|district|dist|territory)\\b/u',
            ' ',
            $value
        );

        return trim((string)preg_replace('/\\s+/u', ' ', (string)$stripped));
    }


    /**
     * A human confirms a mapping. From here the spelling resolves
     * silently for ever, including in every future import.
     */
    public static function confirm(string $type, string $raw, int $targetId, ?float $score = null): int
    {
        $type = Validator::inSet($type, self::TYPES, 'Entity type');
        $key  = compare_key($raw);

        if ($key === '') {
            throw new InvalidArgumentException('Nothing to alias.');
        }

        [$table, , $aliasColumn] = self::source($type);

        $pdo = Database::pdo();

        $exists = $pdo->prepare(
            "SELECT 1 FROM $table WHERE id = ? AND sbu_id = ? AND status = 'ACTIVE'"
        );
        $exists->execute([$targetId, Sbu::id()]);

        if (!$exists->fetchColumn()) {
            throw new RuntimeException('The selected master record does not exist.');
        }

        $pdo->prepare(
            "INSERT INTO value_aliases
             (entity_type, raw_value, raw_normalised, $aliasColumn,
              match_score, confirmed_by, confirmed_at)
             VALUES (?,?,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE
               $aliasColumn = VALUES($aliasColumn),
               match_score  = VALUES(match_score),
               confirmed_by = VALUES(confirmed_by),
               confirmed_at = NOW()"
        )->execute([
            $type,
            clean_text($raw),
            $key,
            $targetId,
            $score,
            $_SESSION['user_id'] ?? null,
        ]);

        $id = (int)$pdo->lastInsertId();

        Audit::log('ALIAS_CONFIRM', 'value_alias', $id ?: null, [
            'entity_type' => $type,
            'raw'         => $raw,
            'target_id'   => $targetId,
        ]);

        return $id;
    }

    public static function aliases(?string $type = null): array
    {
        $sql = "SELECT a.*, u.full_name AS confirmed_by_name
                FROM value_aliases a
                LEFT JOIN users u ON u.id = a.confirmed_by
                WHERE a.sbu_id = ?";

        $params = [Sbu::id()];

        if ($type) {
            $sql .= ' AND a.entity_type = ?';
            $params[] = Validator::inSet($type, self::TYPES, 'Entity type');
        }

        $sql .= ' ORDER BY a.entity_type, a.raw_value';

        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public static function deleteAlias(int $id): void
    {
        Database::pdo()
            ->prepare('DELETE FROM value_aliases WHERE id = ? AND sbu_id = ?')
            ->execute([$id, Sbu::id()]);

        Audit::log('ALIAS_DELETE', 'value_alias', $id);
    }

    /**
     * The exception queue: every import row that failed to resolve,
     * grouped by the raw string so one confirmation clears all of them.
     */
    public static function exceptionQueue(int $limit = 200): array
    {
        return Database::pdo()->query(
            "SELECT r.id,
                    r.batch_id,
                    r.source_sheet,
                    r.row_no AS `row_number`,
                    r.errors,
                    r.raw,
                    b.file_name,
                    b.target_entity,
                    b.created_at
             FROM import_rows r
             JOIN import_batches b ON b.id = r.batch_id
             WHERE " . self::openExceptionSql('r', 'b') . "
             ORDER BY r.batch_id DESC, r.row_no
             LIMIT " . (int)$limit
        )->fetchAll();
    }

    /**
     * What still counts as an open exception.
     *
     * A failed row stayed in the queue -- and in the sidebar count --
     * for ever: after its spelling was confirmed, after the sheet was
     * fixed and uploaded again, after its batch was abandoned. Two
     * things now close one:
     *
     *   - someone dismisses it (dismissed_at, migration 006);
     *   - a LATER upload of the same sheet loaded that same row, which
     *     means whatever was wrong with it has already been dealt with.
     */
    public static function openExceptionSql(string $r = 'r', string $b = 'b'): string
    {
        return "$r.status = 'FAILED' AND $r.sbu_id = " . Sbu::id() . "
                AND $r.dismissed_at IS NULL
                AND NOT EXISTS (
                  SELECT 1 FROM import_rows r2
                  JOIN import_batches b2 ON b2.id = r2.batch_id
                  WHERE r2.sbu_id = $r.sbu_id
                    AND b2.id > $r.batch_id
                    AND b2.target_entity = $b.target_entity
                    AND r2.source_sheet = $r.source_sheet
                    AND r2.row_no = $r.row_no
                    AND r2.status IN ('LOADED', 'WARNED'))";
    }

    /** How many open exceptions this unit has -- the sidebar badge. */
    public static function openExceptionCount(): int
    {
        return (int)Database::pdo()->query(
            'SELECT COUNT(*) FROM import_rows r JOIN import_batches b ON b.id = r.batch_id WHERE '
            . self::openExceptionSql('r', 'b')
        )->fetchColumn();
    }

    /**
     * Clear exceptions: by row id, by upload, or every open one.
     *
     * Dismissed, not deleted. The row and its error stay attached to
     * the upload's history; they just stop asking for attention.
     *
     * @return int rows dismissed
     */
    public static function dismiss(array $ids = [], ?int $batchId = null, bool $all = false): int
    {
        $where  = ["status = 'FAILED'", 'dismissed_at IS NULL', 'sbu_id = ?'];
        $params = [Sbu::id()];

        if ($all) {
            /* nothing more to narrow */
        } elseif ($batchId) {
            $where[]  = 'batch_id = ?';
            $params[] = $batchId;
        } else {
            $ids = array_values(array_filter(array_map('intval', $ids)));

            if (!$ids) {
                return 0;
            }

            $where[] = 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }

        array_unshift($params, $_SESSION['user_id'] ?? null);

        $stmt = Database::pdo()->prepare(
            'UPDATE import_rows SET dismissed_at = NOW(), dismissed_by = ? WHERE ' . implode(' AND ', $where)
        );
        $stmt->execute($params);

        $n = $stmt->rowCount();

        Audit::log('EXCEPTIONS_DISMISS', 'import_rows', $batchId, [
            'rows' => $n, 'all' => $all, 'ids' => array_slice($ids, 0, 50),
        ]);

        return $n;
    }
}