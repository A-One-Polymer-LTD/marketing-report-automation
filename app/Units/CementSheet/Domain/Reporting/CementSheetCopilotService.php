<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of CopilotService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Reporting\CopilotService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetCopilotService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to CopilotService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Data Copilot.
 *
 * A deliberate design choice: this answers from the register, not from a
 * language model. Every figure below is a query you could run yourself,
 * and the answer carries the numbers it was computed from plus a link to
 * the records behind it.
 *
 * A model that invents a plausible-sounding number is worse than no
 * answer at all, because nobody can tell the difference until the money
 * has already been spent on it. So the copilot recognises questions it
 * can answer exactly, and says plainly when a question is not one of them.
 */
final class CementSheetCopilotService
{
    /**
     * The questions it knows, each with the words that reach it.
     * Order matters only for display; matching is by score.
     */
    private const INTENTS = [
        'late' => [
            'What ran late, and which workstream is worst?',
            ['late', 'lateness', 'delay', 'delayed', 'slip', 'slipped', 'behind', 'timeliness'],
        ],
        'overdue' => [
            'What is overdue right now?',
            ['overdue', 'past due', 'not done', 'pending', 'unexecuted', 'still open', 'nothing recorded'],
        ],
        'spend' => [
            'Where is the money going?',
            ['spend', 'spent', 'cost', 'money', 'budget', 'expense', 'expenditure', 'burn'],
        ],
        'division' => [
            'Which divisions are busiest, and which are quiet?',
            ['division', 'region', 'regional', 'area', 'zone', 'where', 'geography'],
        ],
        'proof' => [
            'What has been paid for with no evidence?',
            ['proof', 'evidence', 'audit', 'documentation', 'photo', 'link'],
        ],
        'assets' => [
            'Which assets need renewing?',
            ['asset', 'assets', 'renewal', 'renew', 'expire', 'expiry', 'billboard', 'sign'],
        ],
        'sqft' => [
            'What are we paying per square foot?',
            ['sqft', 'sft', 'square foot', 'per foot', 'size', 'rate'],
        ],
        'plan' => [
            'How are we tracking against the annual plan?',
            ['plan', 'target', 'annual', 'calendar', 'achievement', 'against plan', 'forecast'],
        ],
        'posm' => [
            'How much POSM was ordered but never installed?',
            ['posm', 'ordered', 'installed', 'undelivered', 'stock in transit', 'initiated'],
        ],
        'gifts' => [
            'What gift stock is left, and where did it go?',
            ['gift', 'gifts', 'giveaway', 'merchandise', 'umbrella', 'stock'],
        ],
        'sales' => [
            'Where does marketing spend line up with sales?',
            /* The phrases matter: a question naming both spend and sales
               is asking about the comparison, not about spend. A longer
               phrase is scored higher precisely for that reason. */
            ['sales', 'revenue', 'market share', 'turnover', 'return on', 'roi',
             'with sales', 'against sales', 'versus sales', 'vs sales',
             'spend and sales', 'sales and spend'],
        ],
        'boost' => [
            'What are we paying to boost digital content?',
            ['boost', 'digital', 'facebook', 'social', 'reach', 'promotion'],
        ],
        'quality' => [
            'What is wrong with the data itself?',
            ['quality', 'missing', 'blank', 'incomplete', 'unresolved', 'exception', 'problem',
             'wrong', 'data', 'gaps', 'issues', 'dirty', 'clean up'],
        ],
    ];

    /** The question list a fresh page offers. */
    public static function suggestions(): array
    {
        $out = [];

        foreach (self::INTENTS as $key => [$question, $words]) {
            $out[] = ['intent' => $key, 'question' => $question];
        }

        return $out;
    }

    /* ============================================================
       ASKING
    ============================================================ */

    /**
     * The exact calculation behind each answer, in words.
     *
     * Showing the method matters more here than anywhere else in the
     * system: an answer you cannot check is only worth as much as your
     * trust in whoever wrote it.
     */
    private const METHOD = [
        'late'     => 'Completed records where the execution date is after the date they were '
                    . 'measured against, grouped by head. Work orders with no agreed due date '
                    . 'are excluded — there was no deadline to miss.',
        'overdue'  => 'Records with a date in the past, a status still open, and no execution '
                    . 'date recorded.',
        'spend'    => 'Sum of actual cost, grouped by the budget head on each activity type.',
        'division' => 'Count of records and sum of actual cost per division, over the selected period.',
        'proof'    => 'Completed records where the proof link is empty, against all completed records.',
        'assets'   => 'Assets grouped by renewal bucket, worked out from expiry date against today.',
        'sqft'     => 'Fabrication plus rental, divided by size — counting only assets that '
                    . 'have a size recorded.',
        'plan'     => 'Achieved against the annual plan_targets figure for the current plan year.',
        'posm'     => 'Initiated quantity minus installed quantity, summed across every record '
                    . 'that has both.',
        'gifts'    => 'Stock on hand is the sum of every movement in and out — never a stored balance.',
        'sales'    => 'Sales value and marketing spend per division, over the selected period.',
        'boost'    => 'Boost amount and reach on activities whose head begins DIG.',
        'quality'  => 'Counts of records missing a field the register needs.',
    ];

    public static function ask(string $question, array $filters = []): array
    {
        $intent = self::match($question);

        if ($intent === null) {
            return [
                'intent'   => null,
                'headline' => 'That is not a question this can answer exactly.',
                'detail'   => 'The copilot answers from the register rather than guessing, '
                            . 'so it only takes questions it can compute an exact answer to. '
                            . 'Try one of the suggestions, or rephrase using words like '
                            . 'late, spend, division, proof, renewal or plan.',
                'rows'     => [],
                'stat'     => null,
                'link'     => null,
            ];
        }

        return array_merge(
            [
                'intent'   => $intent,
                'question' => self::INTENTS[$intent][0],
                'method'   => self::METHOD[$intent] ?? null,
            ],
            self::answer($intent, $filters)
        );
    }

    private static function match(string $question): ?string
    {
        $q = ' ' . strtolower(trim($question)) . ' ';

        if (trim($q) === '') {
            return null;
        }

        /*
         * Weight each word by how few intents use it.
         *
         * "spend" appears under several headings, so matching it says
         * little. "sales" appears under one, so matching it is close to
         * decisive. Counting every hit equally made "where does spend
         * line up with sales" answer about spend, which is not the
         * question that was asked.
         */
        $frequency = [];

        foreach (self::INTENTS as [$label, $words]) {
            foreach ($words as $word) {
                $frequency[$word] = ($frequency[$word] ?? 0) + 1;
            }
        }

        $best = null;
        $bestScore = 0.0;

        foreach (self::INTENTS as $key => [$label, $words]) {
            $score = 0.0;

            foreach ($words as $word) {
                if (!str_contains($q, ' ' . $word) && !str_contains($q, $word . ' ')) {
                    continue;
                }

                /* A multi-word phrase is stronger evidence than one word,
                   and a word unique to this intent stronger than a shared one. */
                $weight  = 1 + substr_count($word, ' ');
                $weight *= 1 / max(1, $frequency[$word]);
                $weight *= min(2.0, 1 + strlen($word) / 12);

                $score += $weight;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $key;
            }
        }

        return $bestScore > 0 ? $best : null;
    }

    /* ============================================================
       ANSWERS
    ============================================================ */

    private static function answer(string $intent, array $f): array
    {
        return match ($intent) {
            'late'     => self::late($f),
            'overdue'  => self::overdue($f),
            'spend'    => self::spend($f),
            'division' => self::divisions($f),
            'proof'    => self::proof(),
            'assets'   => self::assets(),
            'sqft'     => self::sqft(),
            'plan'     => self::plan($f),
            'posm'     => self::posm(),
            'gifts'    => self::gifts(),
            'sales'    => self::sales($f),
            'boost'    => self::boost($f),
            'quality'  => self::quality(),
        };
    }

    private static function late(array $f): array
    {
        $rows = CementSheetMetricsService::latenessByType($f);
        $o    = CementSheetMetricsService::overview($f);

        if (!$rows) {
            return [
                'headline' => 'Nothing has run late.',
                'detail'   => 'Every completed record was finished on or before the date it '
                            . 'was measured against. Work orders with no agreed due date are '
                            . 'not counted, because there was no deadline to miss.',
                'stat'     => ['label' => 'Late records', 'value' => '0'],
                'rows'     => [],
                'link'     => null,
            ];
        }

        $worst = $rows[0];

        return [
            'headline' => sprintf('%s is the worst offender: %s of %s ran late (%s%%).',
                $worst['name'], number_format((float)$worst['late']),
                number_format((float)$worst['completed']), $worst['late_rate']),
            'detail'   => sprintf(
                '%s of %s completed records finished after their agreed date. A plan missed '
                . 'this often is a forecast rather than a commitment — the question for the '
                . 'division is whether the dates were ever achievable.',
                number_format((float)$o['late']), number_format((float)$o['completed'])),
            'stat'     => ['label' => 'Cost carried by late records',
                           'value' => 'BDT ' . number_format((float)$worst['value_late'])],
            'rows'     => array_map(fn(array $r): array => [
                'label' => $r['name'],
                'value' => "{$r['late']} of {$r['completed']}",
                'note'  => $r['late_rate'] . '% late',
            ], array_slice($rows, 0, 8)),
            'link'     => '/activities.php?late=1',
        ];
    }

    private static function overdue(array $f): array
    {
        $o = CementSheetMetricsService::overview($f);
        $n = (int)$o['overdue'];

        return [
            'headline' => $n
                ? sprintf('%s activities are past their date with nothing recorded.', number_format($n))
                : 'Nothing is overdue.',
            'detail'   => $n
                ? 'Each of these has a date that has passed and no execution date against it. '
                . 'That is either work not done or work not logged, and the register cannot '
                . 'tell you which — that is a question for the division.'
                : 'Every record with a date in the past has an execution date against it.',
            'stat'     => ['label' => 'Still open', 'value' => number_format((float)$o['open'])],
            'rows'     => [],
            'link'     => '/activities.php?overdue=1',
        ];
    }

    private static function spend(array $f): array
    {
        $heads = CementSheetMetricsService::budgetByHead($f);
        $o     = CementSheetMetricsService::overview($f);

        $total = array_sum(array_map(fn($h) => (float)$h['actual_cost'], $heads));
        $top   = $heads[0] ?? null;

        return [
            'headline' => $top
                ? sprintf('%s is the largest head at BDT %s, %s%% of all spend.',
                    $top['budget_head'], number_format((float)$top['actual_cost']),
                    $total > 0 ? round((float)$top['actual_cost'] / $total * 100) : 0)
                : 'No costed activity in this period.',
            'detail'   => sprintf(
                'BDT %s spent against BDT %s budgeted (%s%% used). Variance is BDT %s.',
                number_format((float)$o['actual_cost']),
                number_format((float)$o['planned_cost']),
                $o['budget_utilisation'],
                number_format((float)$o['cost_variance'])),
            'stat'     => ['label' => 'Total spend',
                           'value' => 'BDT ' . number_format($total)],
            'rows'     => array_map(fn(array $h): array => [
                'label' => $h['budget_head'],
                'value' => 'BDT ' . number_format((float)$h['actual_cost']),
                'note'  => $h['records'] . ' records',
            ], array_slice($heads, 0, 8)),
            'link'     => '/budget.php',
        ];
    }

    private static function divisions(array $f): array
    {
        /* "Which division is busiest" is a question about divisions, so the
           unassigned bucket is not a candidate answer -- on Cement Sheet it
           would otherwise win with 605 digital records and name itself. */
        $all = array_values(array_filter(
            CementSheetMetricsService::byDivision($f), fn($d) => empty($d['unassigned'])
        ));

        $rows = array_values(array_filter($all, fn($d) => (int)$d['total'] > 0));

        usort($rows, fn($a, $b) => (int)$b['total'] <=> (int)$a['total']);

        $quiet = array_values(array_filter($all, fn($d) => (int)$d['total'] === 0));

        return [
            'headline' => $rows
                ? sprintf('%s is busiest with %s records; %s division(s) have none at all.',
                    $rows[0]['name'], number_format((float)$rows[0]['total']), count($quiet))
                : 'No activity recorded in any division.',
            'detail'   => $quiet
                ? 'A division with no records is not necessarily idle — it may simply not be '
                . 'logging. Worth asking before reading it as inactivity: ' 
                . implode(', ', array_map(fn($d) => $d['name'], array_slice($quiet, 0, 6))) . '.'
                : 'Every division has activity recorded against it.',
            'stat'     => ['label' => 'Divisions reporting', 'value' => (string)count($rows)],
            'rows'     => array_map(fn(array $d): array => [
                'label' => $d['name'],
                'value' => number_format((float)$d['total']) . ' records',
                'note'  => 'BDT ' . number_format((float)$d['actual_cost']),
            ], array_slice($rows, 0, 10)),
            'link'     => '/map.php',
        ];
    }

    private static function proof(): array
    {
        $q = CementSheetMetricsService::dataQuality();
        $n = (int)$q['completed_without_proof'];
        $t = (int)$q['completed_total'];

        return [
            'headline' => $n
                ? sprintf('%s of %s completed records carry no proof (%s%%).',
                    number_format($n), number_format($t), $t ? round($n / $t * 100) : 0)
                : 'Every completed record has a proof link.',
            'detail'   => $n
                ? 'The cost is recorded and nothing evidences the work. An audit would have '
                . 'to go back to the field for every one of these.'
                : 'Nothing to chase.',
            'stat'     => ['label' => 'Spend with no evidence',
                           'value' => 'BDT ' . number_format((float)$q['value_no_proof'])],
            'rows'     => [],
            'link'     => '/activities.php?status=COMPLETED',
        ];
    }

    private static function assets(): array
    {
        $a    = CementSheetMetricsService::assetSummary();
        $pipe = [];

        foreach ($a['pipeline'] as $p) {
            $pipe[$p['renewal_bucket']] = (int)$p['asset_count'];
        }

        $urgent = ($pipe['EXPIRED'] ?? 0) + ($pipe['DUE_30'] ?? 0);

        return [
            'headline' => $urgent
                ? sprintf('%s assets need attention now — %s already expired.',
                    number_format($urgent), number_format($pipe['EXPIRED'] ?? 0))
                : 'No asset needs renewing in the next 30 days.',
            'detail'   => sprintf(
                '%s of %s assets carry a calculated expiry rather than a contract date, and '
                . '%s have no expiry at all. Those figures are the honest limit of what the '
                . 'renewal pipeline can tell you.',
                number_format((float)$a['summary']['expiry_guessed']),
                number_format((float)$a['summary']['total']),
                number_format((float)$a['summary']['expiry_unknown'])),
            'stat'     => ['label' => 'Live assets',
                           'value' => number_format((float)$a['summary']['live'])],
            'rows'     => array_map(fn(array $p): array => [
                'label' => ucfirst(strtolower(str_replace('_', ' ', $p['renewal_bucket']))),
                'value' => number_format((float)$p['asset_count']) . ' assets',
                'note'  => $p['soonest'] ? 'from ' . $p['soonest'] : '',
            ], $a['pipeline']),
            'link'     => '/assets.php',
        ];
    }

    private static function sqft(): array
    {
        $rows = CementSheetMetricsService::oohSplit();

        $cost  = array_sum(array_map(fn($r) => (float)$r['total_cost'], $rows));
        $sqft  = array_sum(array_map(fn($r) => (float)$r['total_sqft'], $rows));
        $sized = array_sum(array_map(fn($r) => (int)$r['sized_assets'], $rows));
        $all   = array_sum(array_map(fn($r) => (int)$r['assets'], $rows));

        /* Only the assets that actually have a size go into the rate.
           Using total cost over partial square footage would report a
           number several times too large and look authoritative doing it. */
        $sizedCost = array_sum(array_map(fn($r) => (float)$r['sized_cost'], $rows));

        return [
            'headline' => $sized > 0
                ? sprintf('BDT %s per square foot, across the %s of %s assets that have a size.',
                    number_format($sizedCost / $sqft, 2), number_format($sized), number_format($all))
                : 'No asset has a size recorded, so there is no rate to report.',
            'detail'   => $sized > 0
                ? sprintf('Fabrication plus rental over %s sqft. The other %s asset(s) are '
                . 'excluded rather than counted as zero — a rate computed over part of the '
                . 'estate would read as precise while being wrong by whatever is missing.',
                    number_format($sqft), number_format($all - $sized))
                : 'Add a Size (sft) column to the POSM & OOH sheet and re-import, and this '
                . 'fills in.',
            'stat'     => ['label' => 'Total OOH cost',
                           'value' => 'BDT ' . number_format($cost)],
            'rows'     => array_map(fn(array $r): array => [
                'label' => ucfirst(strtolower(str_replace('_', ' ', $r['ooh_group'])))
                           . ' · ' . strtolower($r['audience']),
                'value' => $r['avg_cost_per_sqft']
                           ? 'BDT ' . number_format((float)$r['avg_cost_per_sqft'], 2) . '/sqft'
                           : 'no size recorded',
                'note'  => number_format((float)$r['assets']) . ' assets',
            ], $rows),
            'link'     => '/ooh.php',
        ];
    }

    private static function plan(array $f): array
    {
        $year = CementSheetMetricsService::yearOf(date('Y-m-d'));
        $rows = CementSheetMetricsService::planVsExecuted($year, $f);

        $behind = array_values(array_filter(
            $rows, fn($r) => $r['achievement'] !== null && (float)$r['achievement'] < 50
        ));

        return [
            'headline' => $rows
                ? ($behind
                    ? sprintf('%s workstream(s) are below half their annual target.', count($behind))
                    : 'Every workstream is at or above half its annual target.')
                : 'No plan targets loaded for this year.',
            'detail'   => $rows
                ? 'Measured against the annual figures in the plan, not against a count of '
                . 'planned rows. Those are different numbers and only one of them is useful.'
                : 'Load the Annual Calendar under Budget & Cost and this fills in.',
            'stat'     => ['label' => 'Workstreams tracked', 'value' => (string)count($rows)],
            'rows'     => array_map(fn(array $r): array => [
                'label' => $r['workstream_name'],
                'value' => number_format((float)$r['achieved']) . ' of '
                           . number_format((float)$r['target_value']),
                'note'  => $r['achievement'] === null ? '' : $r['achievement'] . '%',
            ], array_slice($rows, 0, 10)),
            'link'     => '/budget.php',
        ];
    }

    private static function posm(): array
    {
        $row = Database::pdo()->query(
            "SELECT COALESCE(SUM(initiated_quantity),0) ordered,
                    COALESCE(SUM(actual_quantity),0)    installed,
                    COALESCE(SUM(outstanding_quantity),0) outstanding,
                    COUNT(*) records
             FROM activities
             WHERE deleted_at IS NULL AND " . Sbu::sql() . ' AND ' . CementSheetProductLine::sql() . "
               AND initiated_quantity IS NOT NULL"
        )->fetch();

        return [
            'headline' => (float)$row['outstanding'] > 0
                ? sprintf('%s units ordered but not installed.',
                    number_format((float)$row['outstanding']))
                : 'Everything ordered has been installed.',
            'detail'   => 'Your sheet keeps Planned, Initiated and Installed as three separate '
                        . 'columns with no formula between them, so this number was never '
                        . 'visible. It is the gap between what was ordered and what arrived.',
            'stat'     => ['label' => 'Ordered / installed',
                           'value' => number_format((float)$row['ordered']) . ' / '
                                    . number_format((float)$row['installed'])],
            'rows'     => [],
            'link'     => '/activities.php',
        ];
    }

    private static function gifts(): array
    {
        $items = CementSheetGiftService::items();
        $low   = CementSheetGiftService::lowStock();

        $onHand = array_sum(array_map(fn($i) => (float)$i['qty_on_hand'], $items));

        return [
            'headline' => $items
                ? sprintf('%s units on hand across %s items; %s below reorder level.',
                    number_format($onHand), count($items), count($low))
                : 'No gift items on file yet.',
            'detail'   => 'Stock on hand is never stored — it is the sum of every movement, '
                        . 'so it cannot drift away from its own history.',
            'stat'     => ['label' => 'Items below reorder', 'value' => (string)count($low)],
            'rows'     => array_map(fn(array $i): array => [
                'label' => $i['name'],
                'value' => number_format((float)$i['qty_on_hand']) . ' ' . $i['unit'],
                'note'  => number_format((float)$i['qty_out']) . ' issued',
            ], array_slice($items, 0, 8)),
            'link'     => '/gifts.php',
        ];
    }

    private static function sales(array $f): array
    {
        $rows = CementSheetSalesService::versusSpend($f);

        $withSales = array_values(array_filter($rows, fn($r) => (float)$r['sales_value'] > 0));
        $noSales   = array_values(array_filter(
            $rows, fn($r) => (float)$r['marketing_spend'] > 0 && !(float)$r['sales_value']
        ));

        return [
            'headline' => $withSales
                ? sprintf('%s division(s) have both a spend and a sales figure.', count($withSales))
                : 'No sales figures loaded, so spend cannot be compared to anything.',
            'detail'   => $noSales
                ? sprintf('%s division(s) carry marketing spend and appear in no sales file: %s. '
                . 'They must be treated as unknown rather than zero — a zero would drag down '
                . 'every ratio that includes them.',
                    count($noSales),
                    implode(', ', array_map(fn($r) => $r['name'], array_slice($noSales, 0, 6))))
                : 'Every division with spend also has a sales figure.',
            'stat'     => ['label' => 'Divisions with sales data',
                           'value' => (string)count($withSales)],
            'rows'     => array_map(fn(array $r): array => [
                'label' => $r['name'],
                'value' => 'BDT ' . number_format((float)$r['sales_value']),
                'note'  => 'spend BDT ' . number_format((float)$r['marketing_spend']),
            ], array_slice($withSales, 0, 8)),
            'link'     => '/sales.php',
        ];
    }

    private static function boost(array $f): array
    {
        [$where, $params] = CementSheetActivityService::filters($f);

        $stmt = Database::pdo()->prepare(
            "SELECT COALESCE(SUM(a.boost_amount),0) boost,
                    COALESCE(SUM(a.boost_reach),0)  reach,
                    COALESCE(SUM(a.actual_cost),0)  production,
                    COUNT(*) posts
             FROM activities a
             JOIN activity_types t ON t.id = a.activity_type_id
             WHERE $where AND t.code LIKE 'DIG%'"
        );
        $stmt->execute($params);

        $r = $stmt->fetch();

        return [
            'headline' => (float)$r['boost'] > 0
                ? sprintf('BDT %s spent boosting %s posts.',
                    number_format((float)$r['boost']), number_format((float)$r['posts']))
                : 'No boost spend recorded against digital content.',
            'detail'   => (float)$r['reach'] > 0
                ? sprintf('BDT %s per thousand reached, against BDT %s of production cost.',
                    number_format((float)$r['boost'] / (float)$r['reach'] * 1000, 2),
                    number_format((float)$r['production']))
                : 'Reach has not been recorded, so cost per thousand cannot be worked out.',
            'stat'     => ['label' => 'Boost spend',
                           'value' => 'BDT ' . number_format((float)$r['boost'])],
            'rows'     => [],
            'link'     => '/media.php',
        ];
    }

    private static function quality(): array
    {
        $q = CementSheetMetricsService::dataQuality();

        $rows = [];

        foreach ([
            'unresolved_import_rows'     => 'Rows held at import, awaiting a decision',
            'completed_without_cost'     => 'Completed with no actual cost',
            'completed_without_proof'    => 'Completed with no proof link',
            'activities_without_division' => 'No division set',
            'activities_without_owner'   => 'No owner set',
            'assets_expiry_derived'      => 'Assets on a calculated expiry',
            'unconfirmed_aliases'        => 'Spellings nobody has confirmed',
        ] as $key => $label) {
            if (!empty($q[$key])) {
                $rows[] = ['label' => $label, 'value' => number_format((float)$q[$key]), 'note' => ''];
            }
        }

        return [
            'headline' => $rows
                ? sprintf('%s data-quality gaps worth closing.', count($rows))
                : 'No data-quality gaps found.',
            'detail'   => 'None of these are errors exactly — they are things the register '
                        . 'cannot tell you until somebody fills them in.',
            'stat'     => ['label' => 'Spend with no evidence',
                           'value' => 'BDT ' . number_format((float)($q['value_no_proof'] ?? 0))],
            'rows'     => $rows,
            'link'     => '/exceptions.php',
        ];
    }

    /* ============================================================
       SAVED INSIGHTS
    ============================================================ */

    public static function pin(array $answer): int
    {
        $pdo = Database::pdo();

        $pdo->prepare(
            'INSERT INTO insights
             (code, category, severity, headline, detail, value_at_risk, record_count, evidence)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([
            'COPILOT_' . strtoupper((string)($answer['intent'] ?? 'ASK')),
            'COPILOT',
            'INFO',
            /* mbstring is not guaranteed on a shared host, and helpers.php
               already guards its one other use the same way. */
            function_exists('mb_substr')
                ? mb_substr((string)($answer['headline'] ?? ''), 0, 255)
                : substr((string)($answer['headline'] ?? ''), 0, 255),
            (string)($answer['detail'] ?? ''),
            0,
            count((array)($answer['rows'] ?? [])),
            json_encode($answer['rows'] ?? []),
        ]);

        return (int)$pdo->lastInsertId();
    }

    public static function pinned(int $limit = 20): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT * FROM insights WHERE category = 'COPILOT' AND sbu_id = ?
             ORDER BY computed_at DESC LIMIT $limit"
        );
        $stmt->execute([Sbu::id()]);

        return $stmt->fetchAll();
    }

    public static function unpin(int $id): void
    {
        Database::pdo()
            ->prepare("DELETE FROM insights
                       WHERE id = ? AND sbu_id = ? AND category = 'COPILOT'")
            ->execute([$id, Sbu::id()]);
    }
}