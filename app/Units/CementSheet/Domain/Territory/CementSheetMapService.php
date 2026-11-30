<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of MapService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Territory\MapService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetMapService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to MapService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The Regional Map — A1 Polymer only.
 *
 * The map follows AOPL's eight official divisions, not the country's
 * administrative ones: Sylhet sits inside Cumilla, Rangpur inside
 * Rajshahi, Mymensingh inside Dhaka-Out. That structure is AOPL's alone,
 * so the other units do not get this page.
 *
 * Two views, both built here:
 *
 *   DIVISIONS   each of the 64 districts is shaded as the AOPL division
 *               its territories actually belong to. Where a district has
 *               no territory yet, the official mapping decides.
 *
 *   TERRITORIES every territory is placed in the district it sits in, so
 *               the work can be seen below division level.
 *
 * A territory is placed by reading its name: "Boalkhali, CTG-Outer",
 * "Kishoreganj sadar Lion", "Nilphamari, Rangpur". The last part after a
 * comma is treated as the district when it is one. Upazila, thana and
 * market names come from app/Data/bd_places.php. When a name fits more
 * than one district (Durgapur is in Netrokona and in Rajshahi) the one
 * inside the territory's own division wins. An admin can pin the
 * district by hand; that always wins.
 */
final class CementSheetMapService
{
    public const UNIT_CODE = 'A1POLYMER';

    private static ?array $data  = null;
    private static ?array $index = null;

    /**
     * Every operating unit has the map. Head Office is a view across the
     * units, not a unit with territories of its own, so it does not.
     */
    public static function available(): bool
    {
        try {
            return !Sbu::isGroup() && Sbu::idOrNull() !== null;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * A1 Polymer's eight official divisions are A1 Polymer's alone. The
     * other units are drawn on their own regions instead.
     */
    public static function isAopl(): bool
    {
        try {
            return strtoupper((string)(Sbu::current()['code'] ?? '')) === self::UNIT_CODE;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function requireAvailable(): void
    {
        if (!self::available()) {
            throw new RuntimeException(
                'The Regional Map is drawn for one business unit at a time. Switch to a unit to see it.'
            );
        }
    }

    /* ============================================================
       GAZETTEER
    ============================================================ */

    private static function data(): array
    {
        return self::$data ??= require Paths::app('Data/bd_places.php');
    }

    /** District names exactly as the map geometry spells them. */
    public static function districtNames(): array
    {
        return array_keys(self::data()['districts']);
    }

    /** Lowercase letters and digits only. */
    private static function key(string $s): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($s)) ?? '';
    }

    /**
     * A spelling-tolerant key for Bangla place names written in English.
     *
     * Gonj/ganj, Bh/V, Ph/F, sh/s, doubled letters and the vowels that
     * move around between spellings all collapse, so "Bhoirob" meets
     * "Bhairab" and "Munsiganj" meets "Munshiganj".
     */
    private static function sound(string $s): string
    {
        $k = preg_replace('/[^a-z]/', '', strtolower($s)) ?? '';

        $k = strtr($k, [
            'gonj' => 'ganj', 'gong' => 'ganj', 'gang' => 'ganj',
            'bh' => 'b', 'v' => 'b', 'ph' => 'f', 'sh' => 's', 'kh' => 'k',
            'gh' => 'g', 'dh' => 'd', 'th' => 't', 'jh' => 'j', 'ch' => 'c',
            'z' => 'j', 'w' => 'o', 'y' => 'i',
        ]);

        $k = preg_replace('/(.)\1+/', '$1', $k) ?? $k;

        return preg_replace('/[aeiou]+/', 'a', $k) ?? $k;
    }

    /** Words that describe a territory rather than locate it. */
    private const NOISE = [
        'sadar', 'sador', 'sodor', 'city', 'outer', 'inner', 'town', 'upazila', 'district',
        'lion', 'tiger', 'party', 'tparty', 't', 'north', 'south', 'east', 'west',
        'zone', 'area', 'market', 'bazar',
    ];

    private static function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }

        $districtsExact = $districtsSound = $placesExact = $placesSound = [];

        foreach (self::data()['districts'] as $name => $info) {
            foreach (array_merge([$name], $info['aliases']) as $spelling) {
                $districtsExact[self::key($spelling)][$name]   = true;
                $districtsSound[self::sound($spelling)][$name] = true;
            }
        }

        foreach (self::data()['places'] as $place => $districts) {
            foreach ($districts as $d) {
                $placesExact[self::key($place)][$d]   = true;
                $placesSound[self::sound($place)][$d] = true;
            }
        }

        return self::$index = compact('districtsExact', 'districtsSound', 'placesExact', 'placesSound');
    }

    /** Remove the descriptive words and numbers from one part of a name. */
    private static function stripNoise(string $part): string
    {
        $words = preg_split('/[^a-z]+/i', strtolower($part), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, static fn(string $w): bool => !in_array($w, self::NOISE, true));

        return implode(' ', $words);
    }

    /**
     * Candidate districts for a territory name, best first.
     *
     * @return array<string,float> district => score
     */
    public static function candidates(string $name, ?string $divisionCode = null, ?array $homes = null): array
    {
        $idx   = self::index();
        $parts = preg_split('/[,(\/\\\\]|\s-\s|\r|\n/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $parts = array_values(array_filter(array_map('trim', $parts), static fn($p) => $p !== ''));
        $score = [];

        $bump = static function (array $hits, float $points) use (&$score): void {
            foreach (array_keys($hits) as $d) {
                $score[$d] = max($score[$d] ?? 0, $points);
            }
        };

        $last      = count($parts) - 1;
        $districts = self::data()['districts'];
        $adminKeys = ['barisal' => 'Barishal', 'chittagong' => 'Chattogram'];

        foreach ($districts as $info) {
            $adminKeys[self::key($info['admin'])] = $info['admin'];
        }

        /* "Chhatak, Sylhet" names the division, not Sylhet district: when
           the qualifier is also a division name it narrows the search to
           that division instead of claiming the territory for itself. */
        $withinAdmin = null;

        if ($last > 0) {
            $withinAdmin = $adminKeys[self::key(self::stripNoise($parts[$last]))] ?? null;
        }

        foreach ($parts as $i => $part) {
            $isQualifier = ($i === $last && $last > 0);
            $lift = $isQualifier ? ($withinAdmin === null ? 1.0 : -2.0) : 0.0;

            /* The part as written first ("City Gate", "Coxs Bazar"), then
               without the words that only describe it. */
            foreach (array_unique([strtolower(trim($part)), self::stripNoise($part)]) as $clean) {
                if ($clean === '') {
                    continue;
                }

                $k = self::key($clean);
                $s = self::sound($clean);

                $bump($idx['districtsExact'][$k] ?? [], 6 + $lift);
                $bump($idx['placesExact'][$k]    ?? [], 5 + $lift);
                $bump($idx['districtsSound'][$s] ?? [], 4 + $lift);
                $bump($idx['placesSound'][$s]    ?? [], 3 + $lift);
            }

            /* Word by word, for "Rampura Basabo" or "Sreenagar Mawa". */
            foreach (explode(' ', self::stripNoise($part)) as $word) {
                if (strlen($word) < 4) {
                    continue;
                }

                $bump($idx['districtsExact'][self::key($word)]   ?? [], 2.5 + $lift);
                $bump($idx['placesExact'][self::key($word)]      ?? [], 2 + $lift);
                $bump($idx['districtsSound'][self::sound($word)] ?? [], 1.5 + $lift);
                $bump($idx['placesSound'][self::sound($word)]    ?? [], 1 + $lift);
            }
        }

        foreach ($score as $d => $points) {
            if ($withinAdmin !== null && ($districts[$d]['admin'] ?? null) === $withinAdmin) {
                $score[$d] += 1;
            }

            if ($divisionCode === null) {
                continue;
            }

            /* A place inside the territory's own division beats a namesake
               elsewhere. The three Dhaka divisions share one city, so a
               Dhaka-West territory in Mirpur is still Dhaka, not Kushtia. */
            $home = (string)($homes !== null ? ($homes[$d] ?? '') : ($districts[$d]['aopl'] ?? ''));

            if ($home === $divisionCode) {
                $score[$d] += 2;
            } elseif ($homes === null && str_starts_with($home, 'DH') && str_starts_with($divisionCode, 'DH')) {
                $score[$d] += 1.5;
            }
        }

        arsort($score);

        return $score;
    }

    /** The single best district, or null when nothing fits. */
    public static function resolveDistrict(string $name, ?string $divisionCode = null, ?array $homes = null): ?string
    {
        $c = self::candidates($name, $divisionCode, $homes);

        return $c ? (string)array_key_first($c) : null;
    }

    /* ============================================================
       MAP DATA
    ============================================================ */

    /**
     * Everything the page draws, for one date range.
     *
     * @return array{
     *   districts: array<string,array>, divisions: array<int,array>,
     *   territories: array<int,array>, review: array<int,array>,
     *   unplaced_records: int, no_territory_records: int
     * }
     */
    public static function build(array $f = []): array
    {
        self::requireAvailable();

        $pdo = Database::pdo();

        /* Divisions of this unit that are real places. */
        $stmt = $pdo->prepare(
            "SELECT id, code, name, status, is_national, is_geographic, sort_order
             FROM divisions WHERE sbu_id = ? ORDER BY sort_order"
        );
        $stmt->execute([Sbu::id()]);
        $allDivisions = $stmt->fetchAll();

        $divById   = [];
        $divByCode = [];

        foreach ($allDivisions as $d) {
            $divById[(int)$d['id']] = $d;
            $divByCode[$d['code']]  = $d;
        }

        /* "National" and "Bangladesh" are buckets, not places, whether or
           not somebody ticked the flag on them. */
        $isNational = static fn(?array $d): bool => $d !== null && (
            (int)$d['is_national']
            || in_array(strtoupper((string)$d['code']), ['NAT', 'NATIONAL', 'BANGLADESH', 'ALLBD', 'HO'], true)
        );

        $mappable = static fn(?array $d): bool =>
            $d !== null && $d['status'] === 'ACTIVE'
            && !$isNational($d) && (int)$d['is_geographic'];

        /* Where each district belongs when no territory says otherwise.
           A1 Polymer: its official eight. Any other unit: its own region
           names read against the country's geography. */
        $aopl  = self::isAopl();
        $homes = [];

        if ($aopl) {
            foreach (self::data()['districts'] as $name => $info) {
                $homes[$name] = $info['aopl'];
            }
        } else {
            $byKey = CementSheetMetricsService::mapDistricts();

            foreach (self::districtNames() as $name) {
                $homes[$name] = $byKey[compare_key($name)] ?? null;
            }
        }

        /* Activity figures per territory, same filters as the register. */
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = $pdo->prepare(
            "SELECT a.territory_id,
                    COUNT(*)                                                AS total,
                    SUM(a.status IN ('COMPLETED','INSTALLED','PUBLISHED'))  AS completed,
                    SUM(a.is_late = 1)                                      AS late,
                    COALESCE(SUM(a.planned_cost), 0)                        AS planned_cost,
                    COALESCE(SUM(a.actual_cost), 0)                         AS actual_cost
             FROM activities a
             WHERE $where
             GROUP BY a.territory_id"
        );
        $stmt->execute($params);

        $figures = [];
        $noTerritory = 0;

        foreach ($stmt->fetchAll() as $r) {
            if ($r['territory_id'] === null) {
                $noTerritory = (int)$r['total'];
                continue;
            }
            $figures[(int)$r['territory_id']] = $r;
        }

        /* Territories, placed. */
        $stmt = $pdo->prepare(
            "SELECT t.id, t.code, t.name, t.division_id, t.status, t.district
             FROM territories t
             WHERE t.sbu_id = ?
             ORDER BY t.name"
        );
        $stmt->execute([Sbu::id()]);

        $known       = array_flip(self::districtNames());
        $defaults    = self::data()['districts'];
        $territories = [];
        $review      = [];
        $votes       = [];   // district => division code => weight

        foreach ($stmt->fetchAll() as $t) {
            $id  = (int)$t['id'];
            $fig = $figures[$id] ?? null;
            $div = $t['division_id'] !== null ? ($divById[(int)$t['division_id']] ?? null) : null;

            /* Retired territories matter only while they still hold work. */
            if ($t['status'] !== 'ACTIVE' && !$fig) {
                continue;
            }

            $pinned   = $t['district'] !== null && isset($known[$t['district']]);
            $district = $pinned
                ? (string)$t['district']
                : self::resolveDistrict((string)$t['name'], $div['code'] ?? null, $aopl ? null : $homes);

            $row = [
                'id'            => $id,
                'code'          => $t['code'],
                'name'          => $t['name'],
                'division_id'   => $div ? (int)$div['id'] : null,
                'division_code' => $div['code'] ?? null,
                'division_name' => $div['name'] ?? null,
                'district'      => $district,
                'pinned'        => $pinned,
                'total'         => (int)($fig['total'] ?? 0),
                'completed'     => (int)($fig['completed'] ?? 0),
                'late'          => (int)($fig['late'] ?? 0),
                'planned_cost'  => (float)($fig['planned_cost'] ?? 0),
                'actual_cost'   => (float)($fig['actual_cost'] ?? 0),
                'issue'         => null,
            ];

            $nameKey = compare_key((string)$t['name']);

            if ($isNational($div) || in_array($nameKey, ['national', 'bangladesh', 'banglades', 'allbangladesh', 'alloverbangladesh', 'headoffice'], true)) {
                /* "All over Bangladesh" is a bucket, not a place. */
                $row['issue'] = 'national';
            } elseif ($district === null) {
                $row['issue'] = 'unplaced';
            } elseif ($div === null) {
                $row['issue'] = 'no_division';
            } elseif (!$mappable($div)) {
                $row['issue'] = 'inactive_division';
            }

            if ($row['issue'] === null) {
                /* Every territory votes for its district's division; the
                   work done there adds weight, so one stray territory
                   does not repaint a district full of another's work. */
                $votes[$district][$div['code']] =
                    ($votes[$district][$div['code']] ?? 0) + 1 + min(5, $row['total'] / 10);
            }

            $territories[] = $row;
        }

        /* District -> division. */
        $districts = [];

        foreach ($defaults as $name => $info) {
            $home    = $homes[$name] ?? null;
            $default = $home !== null && isset($divByCode[$home]) && $mappable($divByCode[$home])
                ? $home : null;

            $v = $votes[$name] ?? [];
            arsort($v);

            $code   = $v ? (string)array_key_first($v) : $default;
            $shared = count($v) > 1 ? array_keys($v) : [];

            $districts[$name] = [
                'admin_division' => $info['admin'],
                'division_code'  => $code,
                'default_code'   => $default,
                'source'         => $v ? 'territories' : 'official',
                'shared_with'    => $shared,
                'territories'    => 0,
            ];
        }

        /* Territories outside the area their division covers. */
        foreach ($territories as &$row) {
            if ($row['issue'] !== null) {
                continue;
            }

            $districts[$row['district']]['territories']++;

            if ($districts[$row['district']]['division_code'] !== $row['division_code']) {
                $row['issue'] = 'outside_division';
            }
        }
        unset($row);

        /* A territory with no division still sits somewhere: colour it by
           the region its district belongs to, and say that is inferred. */
        foreach ($territories as &$row) {
            $row['region_code'] = $row['division_code'];
            $row['region_inferred'] = false;

            if ($row['issue'] === 'no_division' && $row['district'] !== null) {
                $row['region_code']     = $districts[$row['district']]['division_code'] ?? null;
                $row['region_inferred'] = $row['region_code'] !== null;
            }
        }
        unset($row);

        foreach ($territories as $row) {
            if ($row['issue'] !== null && $row['issue'] !== 'national') {
                $review[] = $row;
            }
        }

        usort($review, static fn($a, $b) => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);

        /* Division totals, straight from the register. The "No division"
           bucket byDivision() returns is for the dashboard's strip, where
           the parts must add up; a map has nowhere to draw it. */
        $divisionRows = array_values(array_filter(
            CementSheetMetricsService::byDivision($f),
            static fn(array $r): bool => empty($r['unassigned']) && !$isNational($r)
        ));

        /* Colour order for the page: busiest region first. */
        $divisionRows = array_map(static function (array $r) use ($divByCode): array {
            $r['sort_order'] = (int)($divByCode[$r['code']]['sort_order'] ?? 0);
            return $r;
        }, $divisionRows);

        return [
            'districts'            => $districts,
            'divisions'            => $divisionRows,
            'territories'          => $territories,
            'review'               => $review,
            'no_territory_records' => $noTerritory,
            'district_names'       => self::districtNames(),
            'unit'                 => ['name' => Sbu::name(), 'aopl' => $aopl],
        ];
    }

    /** Pin (or clear) the district a territory is drawn in. */
    public static function setDistrict(int $territoryId, ?string $district): void
    {
        self::requireAvailable();

        if ($district !== null && $district !== '' && !in_array($district, self::districtNames(), true)) {
            throw new InvalidArgumentException('Unknown district: ' . $district);
        }

        $stmt = Database::pdo()->prepare('UPDATE territories SET district = ? WHERE id = ? AND sbu_id = ?');
        $stmt->execute([($district === '' ? null : $district), $territoryId, Sbu::id()]);

        if ($stmt->rowCount() === 0) {
            $check = Database::pdo()->prepare('SELECT 1 FROM territories WHERE id = ? AND sbu_id = ?');
            $check->execute([$territoryId, Sbu::id()]);

            if (!$check->fetchColumn()) {
                throw new RuntimeException('Territory not found.');
            }
        }

        Audit::log('TERRITORY_DISTRICT', 'territory', $territoryId, ['district' => $district]);
    }
}