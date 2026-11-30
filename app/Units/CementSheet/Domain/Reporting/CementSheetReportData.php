<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of ReportData.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain/Reporting/ReportData.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetReportData by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to ReportData, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The figures behind the weekly report.
 *
 * Gathering only. It renders nothing and sends nothing -- ReportMail
 * and ReportRunner do those -- so what it returns can be printed,
 * compared against the pages, and argued with.
 *
 * EVERY FIGURE COMES FROM THE SERVICE THE PAGE USES
 *
 * Not from SQL written here. A report whose numbers disagree with the
 * screen is worse than no report: the first time somebody checks one
 * against the other and they differ, neither is believed again. So
 * the activity counts come through CementSheetMetricsService::overview(), which
 * goes through CementSheetActivityService::filters() -- the same WHERE clause
 * the register itself is built on -- and the rest likewise.
 *
 * IT WALKS EVERY UNIT IN ONE PROCESS
 *
 * Sbu::apply() per unit, which is what binds reads and MySQL's
 * @app_sbu_id alike. That is only safe because the two sales caches
 * that held one unit's answer in an unkeyed slot were keyed by unit
 * first; before that, the second unit would have been handed the
 * first one's figures, and every number would still have looked
 * entirely plausible.
 *
 * NO SESSION, AND THAT IS THE POINT
 *
 * Run from cron there is no signed-in user, so Auth::divisionScope()
 * returns null and no division filter is applied: the report sees the
 * whole unit, which is what a Head Office report should see. The
 * product line is likewise unset, so Cement Sheet and Dura Roof are
 * counted together.
 *
 * Budget is in; Sales is not. Sales figures land at the end of the
 * month, so for three Sundays in four the report led on a number that
 * had not moved since the last one. Money is spent continuously, the
 * people reading this are the people spending it, and an underspend
 * is still fixable in a way that last month's sales are not. The
 * sales methods are kept rather than deleted -- the reason they went
 * is timing, not uselessness, and month-end is a different report.
 *
 * Designs are absent.
 */
final class CementSheetReportData
{
    /**
     * What a section can be.
     *
     * GREY is "nothing to judge" -- no figures -- and is never a bad
     * mark. INFO is different: there ARE figures, and we are
     * deliberately not scoring them.
     *
     * Budget is INFO. Spending less than planned is not a failure.
     * A unit that ran a cheaper campaign and sold more has done
     * better, not worse, and a report that paints its underspend red
     * is telling it to waste money to go green. The figures are worth
     * seeing every week; the verdict was never ours to give.
     */
    public const GOOD = 'GOOD';
    public const AVERAGE = 'AVERAGE';
    public const POOR = 'POOR';
    public const NONE = 'NONE';
    public const INFO = 'INFO';

    /**
     * The sections, in the order they are shown.
     *
     * Shop signs, billboards and the rest are assets -- they live in
     * the asset register, not the activity one -- so the section is
     * called Assets and covers the register rather than expiry alone.
     */
    public const SECTIONS = ['activities' => 'Activities', 'assets' => 'Assets',
                             'budget' => 'Budget', 'roi' => 'ROI', 'market' => 'Market share'];

    /** How many days back the activity mark is taken over. */
    private const ACTIVITY_WINDOW_DAYS = 90;

    /* ============================================================
       DATES  --  pure, so the week cannot drift
    ============================================================ */

    /**
     * The week a run on $runDate reports on.
     *
     * It runs Sunday morning and reports the week that has just
     * finished: the Sunday to Saturday before it. Which is the one
     * thing here most likely to be quietly wrong by seven days, and
     * the one nobody would notice for a month -- so it is a function
     * that takes its date rather than reading the clock, and the
     * cases are in tests/report-dates.php.
     *
     * A run on any other day reports the last completed week just the
     * same, so a missed Sunday caught up on the Monday still says what
     * it meant to say.
     *
     * @return array{start:string,end:string}  Sunday and Saturday, inclusive
     */
    public static function weekFor(string $runDate): array
    {
        $day = new DateTimeImmutable($runDate);

        /* 0 = Sunday. On a Sunday, step back a full week; on any other
           day, back to the Sunday just gone and then a week before. */
        $sundayJustGone = $day->modify('-' . (int)$day->format('w') . ' days');
        $start          = $sundayJustGone->modify('-7 days');

        return [
            'start' => $start->format('Y-m-d'),
            'end'   => $start->modify('+6 days')->format('Y-m-d'),
        ];
    }

    /**
     * The weeks of the month the reported week sits in, for the grid.
     *
     * The first and last are clipped to the month, so a month starting
     * on a Thursday opens with a short week rather than one that
     * reaches into the month before.
     *
     * @return list<array{start:string,end:string,label:string,current:bool,future:bool}>
     */
    public static function weeksOfMonth(string $weekStart, string $today): array
    {
        $month      = new DateTimeImmutable((new DateTimeImmutable($weekStart))->format('Y-m-01'));
        $monthEnd   = $month->modify('last day of this month');
        $now        = new DateTimeImmutable($today);

        $out    = [];
        $cursor = $month->modify('-' . (int)$month->format('w') . ' days');

        while ($cursor <= $monthEnd) {
            $end   = $cursor->modify('+6 days');
            $from  = $cursor < $month ? $month : $cursor;
            $to    = $end > $monthEnd ? $monthEnd : $end;

            $out[] = [
                'start'   => $from->format('Y-m-d'),
                'end'     => $to->format('Y-m-d'),
                'label'   => self::span($from->format('Y-m-d'), $to->format('Y-m-d')),
                'current' => $from->format('Y-m-d') === $weekStart,
                'future'  => $from > $now,
            ];

            $cursor = $cursor->modify('+7 days');
        }

        return $out;
    }

    /** "18-24 Oct", or "28 Sep - 4 Oct" when it crosses a month. */
    public static function span(string $from, string $to): string
    {
        $a = new DateTimeImmutable($from);
        $b = new DateTimeImmutable($to);

        return $a->format('M') === $b->format('M')
            ? $a->format('j') . '-' . $b->format('j M')
            : $a->format('j M') . ' - ' . $b->format('j M');
    }

    /* ============================================================
       MARKS  --  pure, so the thresholds are in one readable place
    ============================================================ */

    /**
     * The mark for a section.
     *
     * The thresholds are the ones printed at the foot of the mail, and
     * these are the only copy of them: the legend is rendered from
     * self::legend() so the explanation cannot drift from the rule it
     * explains, which is the usual way a report starts lying.
     *
     * $value is null when there is nothing to judge -- no sales
     * loaded, no sign carries an expiry date. That is NONE, and NONE
     * is grey. It is not Poor. A unit is not failing at something it
     * has not recorded, and colouring it red teaches people to ignore
     * the colours.
     */
    public static function grade(string $section, ?float $value): string
    {
        if ($value === null) {
            return self::NONE;
        }

        return match ($section) {
            /*
             * Of the work whose date has PASSED, how much is done.
             *
             * It used to be of everything dated inside the window,
             * which counted work planned for later in the month as
             * though it had already been missed -- a unit that plans
             * its month on the 1st was marked Poor on the 2nd for
             * having done none of it. Work not yet due is reported,
             * and is not held against anybody.
             */
            'activities' => $value >= 91 ? self::GOOD : ($value >= 61 ? self::AVERAGE : self::POOR),

            /* Change against the same period last year, as a percentage. */
            /* Budget is never scored -- see the note on INFO. */
            'budget'     => self::INFO,

            /* Share of measured programs after which sales rose. */
            'roi'        => $value >= 60 ? self::GOOD : ($value >= 40 ? self::AVERAGE : self::POOR),

            /* Share of assets lapsed or lapsing within 30 days. Less is
               better here, which is why it cannot share the others. */
            'assets'     => $value <= 2 ? self::GOOD : ($value <= 5 ? self::AVERAGE : self::POOR),

            /* Our brands' share of the category, against the month before. */
            'market'     => $value >= 0 ? self::GOOD : ($value >= -2 ? self::AVERAGE : self::POOR),

            default      => self::NONE,
        };
    }

    /** The worst of several marks, ignoring the ones that are grey. */
    public static function worst(array $marks): string
    {
        $known = array_filter($marks, static fn(string $m): bool
            => $m !== self::NONE && $m !== self::INFO);

        if (!$known) {
            return self::NONE;
        }

        foreach ([self::POOR, self::AVERAGE] as $bad) {
            if (in_array($bad, $known, true)) {
                return $bad;
            }
        }

        return self::GOOD;
    }

    /**
     * The sentence under each section of the legend.
     *
     * Rendered into the mail, so the thresholds people read are
     * generated from the same place grade() reads them.
     *
     * @return array<string,string>
     */
    public static function legend(): array
    {
        return [
            'activities' => 'of the work whose date has passed in the last ' . self::ACTIVITY_WINDOW_DAYS
                            . ' days, how much is done - 91%+ / 61%+ / less. '
                            . 'Work still ahead of its date is listed as planned and counts against nobody',
            'assets'     => 'assets lapsed or lapsing within 30 days - up to 2% / 5% / more',
            'budget'     => 'shown for information only, never scored. Spending less than '
                            . 'planned can mean a cheaper campaign that worked, so the figures '
                            . 'are here and the judgement is yours',
            'roi'        => 'share of the programs of the last 12 months, measured 3 months after, '
                            . 'after which territory sales rose - 60%+ / 40%+ / less',
            'market'     => 'our brands\' share of the category against the month before '
                            . '- level or up / down up to 2 points / down more',
        ];
    }

    /**
     * One unit's verdict in a sentence: what holds it back, what does not.
     *
     * @param array<string,string> $marks section key => mark
     */
    public static function verdict(array $marks): string
    {
        $named = static function (array $keys): string {
            $names = array_map(static fn(string $k): string => self::SECTIONS[$k] ?? $k, $keys);

            if (count($names) <= 1) {
                return $names[0] ?? '';
            }

            $last = array_pop($names);

            return implode(', ', $names) . ' and ' . $last;
        };

        $by = static fn(string $mark): array => array_keys(
            array_filter($marks, static fn(string $m): bool => $m === $mark)
        );

        /* A section we do not score cannot hold a unit back or lift
           it, so it is not named in the verdict either way. */

        $poor = $by(self::POOR);
        $avg  = $by(self::AVERAGE);
        $good = $by(self::GOOD);
        $none = $by(self::NONE);

        $parts = [];

        if ($poor && $avg) {
            $parts[] = 'Held back by ' . $named($poor) . ' (Poor) and ' . $named($avg) . ' (Average).';
        } elseif ($poor) {
            $parts[] = 'Held back by ' . $named($poor) . ' (Poor).';
        } elseif ($avg) {
            $parts[] = 'Held back by ' . $named($avg) . ' (Average).';
        }

        if ($good) {
            $parts[] = (count($good) === 1 ? 'Good: ' : 'Good: ') . $named($good) . '.';
        }

        if ($none) {
            $parts[] = 'No data: ' . $named($none) . '.';
        }

        return $parts ? implode(' ', $parts) : 'Nothing recorded yet.';
    }

    /* ============================================================
       GATHERING
    ============================================================ */

    /**
     * Everything the mail needs.
     *
     * Two editions come out of this, and the difference is made HERE
     * rather than in the rendering. The edition for one company is
     * built from that company alone: its figures are gathered, no
     * others are, and there is nothing in the array for a template to
     * leak by accident. Somebody in Polymer cannot be shown Cement's
     * sales by a mistake in a loop, because Cement's sales were never
     * fetched.
     *
     * @param ?string $runDate the day it is being built for; defaults to today
     * @param ?int    $only    one unit's id, for that unit's own edition
     */
    public static function build(?string $runDate = null, ?int $only = null): array
    {
        $runDate = $runDate ?? date('Y-m-d');
        $week    = self::weekFor($runDate);
        $next    = [
            'start' => (new DateTimeImmutable($week['end']))->modify('+1 day')->format('Y-m-d'),
            'end'   => (new DateTimeImmutable($week['end']))->modify('+7 days')->format('Y-m-d'),
        ];

        $units = array_values(array_filter(
            Sbu::all(),
            static fn(array $u): bool => (int)$u['id'] !== Sbu::HEAD_OFFICE
                                         && ($u['status'] ?? 'ACTIVE') === 'ACTIVE'
                                         && ($only === null || (int)$u['id'] === $only)
        ));

        if ($only !== null && !$units) {
            throw new InvalidArgumentException('No such business unit: ' . $only);
        }

        $report = [
            'edition'    => $only === null ? 'management' : 'unit',
            'only'       => $only,
            'run_date'   => $runDate,
            'week'       => $week + ['label' => self::span($week['start'], $week['end'])],
            'next_week'  => $next + ['label' => self::span($next['start'], $next['end'])],
            'weeks'      => self::weeksOfMonth($week['start'], $runDate),
            'month'      => (new DateTimeImmutable($week['start']))->format('F Y'),
            'year'       => (int)(new DateTimeImmutable($week['start']))->format('Y'),
            'legend'     => self::legend(),
            'units'      => [],
            'failed'     => [],
        ];

        foreach ($units as $unit) {
            $id = (int)$unit['id'];

            /*
             * One unit failing is not the report failing. A unit whose
             * figures cannot be read is said so by name and the other
             * three still go out -- a mail that arrives short of one
             * section beats a Sunday with no mail and nobody told.
             */
            try {
                Sbu::apply($id);

                /*
                 * Each unit's figures are read by that unit's own copy
                 * of this class.
                 *
                 * self:: would be wrong here, and wrong in the way this
                 * file's own header warns about. The autoloader aliases
                 * the bare name ReportData to one unit's copy the first
                 * time it is used, and an alias cannot be rebound -- so
                 * a loop that walks four units in one process would
                 * compute all four with whichever copy loaded first,
                 * and every number would still look plausible. Exactly
                 * the fault that keying the sales caches per unit was
                 * meant to end.
                 *
                 * So the class is resolved per unit, by name. Falls back
                 * to this class for a unit with no profile, which is
                 * also what a unit that has not been given its own copy
                 * gets.
                 */
                $prefix = Unit::forSbu($id)?->classPrefix();
                $impl   = ($prefix !== null && class_exists($prefix . 'ReportData'))
                    ? $prefix . 'ReportData'
                    : self::class;

                $report['units'][$id] = $impl::forUnit($unit, $report) + ['unit' => $unit];
            } catch (Throwable $e) {
                $report['failed'][$id] = ['unit' => $unit, 'why' => $e->getMessage()];
                error_log('Weekly report: ' . ($unit['name'] ?? $id) . ' skipped - ' . $e->getMessage());
            }
        }

        $report['totals'] = self::totals($report);
        $report['group']  = self::groupRead($report);

        return $report;
    }

    /**
     * The four companies read against each other.
     *
     * The table above gives every unit's figures; this says what they
     * mean side by side. A reader can work out for themselves that
     * 100% beats 22%, but they have to do it four times and then hold
     * the answer in their head while they scroll -- so it is said
     * once, by name, under the table it comes from.
     *
     * Ranked on the month rather than the week. One week is a handful
     * of jobs in a small unit, and a company that happened to have
     * nothing dated last week is not thereby the best performer.
     *
     * @return array{ahead:?array,behind:?array,latest:?array,lines:list<array{tone:string,text:string}>}
     */
    private static function groupRead(array $report): array
    {
        /* Nothing to read across when there is one company. */
        if (count($report['units']) < 2) {
            return ['ahead' => null, 'behind' => null, 'latest' => null, 'lines' => []];
        }

        $rows = [];

        foreach ($report['units'] as $u) {
            $a = $u['sections']['activities'] ?? [];
            $m = ($a['month'] ?? []) + ['due' => 0, 'done' => 0, 'overdue' => 0, 'planned' => 0];
            $w = ($a['week'] ?? [])  + ['due' => 0, 'done' => 0, 'overdue' => 0, 'planned' => 0];

            /* Of the work whose day has passed this month. */
            $settled = $m['done'] + $m['overdue'];

            $rows[] = [
                'name'    => (string)($u['unit']['short_name'] ?? $u['unit']['name']),
                'rate'    => $settled > 0 ? round($m['done'] / $settled * 100, 1) : null,
                'late'    => (int)$m['overdue'],
                'week'    => $w,
                'month'   => $m,
                'settled' => $settled,
            ];
        }

        $scored = array_values(array_filter($rows, static fn(array $r): bool => $r['rate'] !== null));

        usort($scored, static fn(array $a, array $b): int => $b['rate'] <=> $a['rate']);

        $ahead  = $scored[0] ?? null;
        $behind = count($scored) > 1 ? end($scored) : null;

        $byLate = $rows;
        usort($byLate, static fn(array $a, array $b): int => $b['late'] <=> $a['late']);
        $latest = ($byLate[0]['late'] ?? 0) > 0 ? $byLate[0] : null;

        $lines = [];

        if ($ahead && $behind && $ahead['name'] !== $behind['name']) {
            $lines[] = ['tone' => 'good', 'text' => sprintf(
                '%s is furthest ahead this month - %d of the %d jobs whose day has passed are done (%s in every 100).',
                $ahead['name'], $ahead['month']['done'], $ahead['settled'], self::num($ahead['rate']))];

            $lines[] = ['tone' => 'bad', 'text' => sprintf(
                '%s needs the most attention - %d of %d done (%s in every 100)%s.',
                $behind['name'], $behind['month']['done'], $behind['settled'], self::num($behind['rate']),
                $behind['late'] > 0 ? ', with ' . $behind['late'] . ' past their day' : '')];
        }

        if ($latest !== null && (!$behind || $latest['name'] !== $behind['name'])) {
            $lines[] = ['tone' => 'bad', 'text' => sprintf(
                '%s is carrying the most late work: %d jobs past their day this month.',
                $latest['name'], $latest['late'])];
        }

        /* A company with nothing dated is not a company doing badly,
           and the table cannot say the difference on its own. */
        foreach ($rows as $r) {
            if ($r['week']['due'] === 0 && $r['month']['due'] > 0) {
                $lines[] = ['tone' => 'calm', 'text' => sprintf(
                    '%s had nothing dated last week, so its blank row is a quiet week and not a missed one. '
                    . 'Its month holds %d jobs.', $r['name'], $r['month']['due'])];
            }
        }

        $t = $report['totals'];

        if ($t['due'] > 0 && $t['done'] === 0) {
            $lines[] = ['tone' => 'bad', 'text' => sprintf(
                'Nothing at all was finished last week across the four companies, out of %d jobs dated.',
                $t['due'])];
        }

        return ['ahead' => $ahead, 'behind' => $behind, 'latest' => $latest,
                'lines' => array_slice($lines, 0, 4)];
    }

    /** One unit, every section. */
    public static function forUnit(array $unit, array $report): array
    {
        $sections = [
            'activities' => self::activities($report),
            'assets'     => self::assets(),
            'budget'     => self::budget($report),
            'roi'        => self::roi(),
            'market'     => self::market(),
        ];

        $marks = array_map(static fn(array $s): string => $s['mark'], $sections);

        return [
            'sections' => $sections,
            'marks'    => $marks,
            'overall'  => self::worst($marks),
            'verdict'  => self::verdict($marks),
            'insights' => self::insights($sections, $report),
            'actions'  => self::actions($sections),
        ];
    }

    /**
     * Activities: what was due, what is done, what is late.
     *
     * The mark is taken over 90 days rather than the reported week,
     * because one week of a small unit is a handful of rows and a
     * single postponement would swing it from Good to Poor and back
     * again the following Sunday.
     */
    private static function activities(array $report): array
    {
        $week  = $report['week'];
        $next  = $report['next_week'];
        $start = (new DateTimeImmutable($report['run_date']))
            ->modify('-' . self::ACTIVITY_WINDOW_DAYS . ' days')->format('Y-m-d');

        $window = CementSheetMetricsService::overview(['from' => $start, 'to' => $report['run_date']]);
        $thisWk = CementSheetMetricsService::overview(['from' => $week['start'], 'to' => $week['end']]);
        $coming = CementSheetMetricsService::overview(['from' => $next['start'], 'to' => $next['end']]);
        $month  = CementSheetMetricsService::overview([
            'from' => (new DateTimeImmutable($week['start']))->format('Y-m-01'),
            'to'   => $report['run_date'],
        ]);
        $year   = CementSheetMetricsService::overview([
            'from' => $report['year'] . '-01-01',
            'to'   => $report['run_date'],
        ]);
        $overdue = CementSheetMetricsService::overview(['overdue' => 1]);

        /*
         * Judged on what should have happened, not on what exists.
         *
         * The old sum was done over everything dated inside the
         * window, so a unit that plans its whole month on the 1st was
         * marked on the 2nd as having done none of it. Work whose
         * date has not arrived is PLANNED. It is reported, and it is
         * held against nobody; only what is genuinely late counts.
         */
        $split = static fn(array $o): array => [
            'due'      => (int)$o['total'],
            'done'     => (int)$o['completed'],
            'overdue'  => (int)$o['overdue'],
            'running'  => (int)$o['in_progress'],
            'cancelled'=> (int)$o['cancelled'],
            /* Everything else is still ahead of its date. */
            'planned'  => max(0, (int)$o['total'] - (int)$o['completed']
                                 - (int)$o['overdue'] - (int)$o['cancelled']),
        ];

        $w    = $split($window);
        $settled = $w['done'] + $w['overdue'];
        $rate = $settled > 0 ? round($w['done'] / $settled * 100, 1) : null;

        return [
            'mark'      => self::grade('activities', $rate),
            'rate'      => $rate,
            'headline'  => $settled === 0
                ? ($w['planned'] > 0
                    ? sprintf('No job has reached its day yet. %d are planned.', $w['planned'])
                    : 'No work was planned for the last three months.')
                : sprintf('%d of the %d jobs whose day has passed are finished. %s',
                    $w['done'], $settled,
                    $w['overdue'] > 0 ? $w['overdue'] . ' are late.' : 'None is late.'),
            'window'    => $w,
            'week'      => $split($thisWk),
            'month'     => $split($month),
            'year'      => $split($year),
            'coming'    => ['due' => (int)$coming['total']],
            'overdue'   => (int)$overdue['total'],
            'worst'     => self::worstHeads($start, $report['run_date']),
            'series'    => self::monthlySeries($report['year']),
            'metrics'   => [
                ['Work planned for the last three months', $w['due'] . ' jobs'],
                ['Their day has already passed',
                 $settled . ' jobs - ' . $w['done'] . ' finished, ' . $w['overdue'] . ' not finished'],
                ['Their day has not come yet',
                 $w['planned'] . ' jobs - too early to judge, so these are left out of the score'],
                ['So the score is', $settled > 0
                    ? $w['done'] . ' finished out of ' . $settled . ', which is '
                      . self::num($rate) . ' in every 100'
                    : 'no day has passed yet, so there is nothing to score'],
                ['Green needs', '91 finished in every 100. Amber 61. Red below that.'],
            ],
        ];
    }

    /**
     * The year month by month: planned, done, late.
     *
     * Feeds the monthly overview and the small chart beside it. One
     * week on its own says very little -- a quiet week in a unit that
     * runs seminars quarterly is not a bad week -- and the shape of
     * the year is what makes a single week readable.
     *
     * @return list<array{month:string,label:string,planned:int,done:int,late:int}>
     */
    private static function monthlySeries(int $year): array
    {
        try {
            $trend = CementSheetMetricsService::trend(['from' => $year . '-01-01', 'to' => $year . '-12-31']);
        } catch (Throwable $e) {
            return [];
        }

        $out = [];

        foreach ($trend as $row) {
            $month = (string)($row['month'] ?? '');

            if ($month === '') {
                continue;
            }

            $out[] = [
                'month'   => $month,
                'label'   => date('M', strtotime($month . '-01')),
                'planned' => (int)($row['planned_count'] ?? 0),
                'done'    => (int)($row['executed_count'] ?? 0),
                'late'    => (int)($row['late_count'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * The heads with the most work due and not done, for the
     * "pulling it down" line. Three is enough to act on.
     *
     * @return list<array{name:string,due:int,undone:int}>
     */
    private static function worstHeads(string $from, string $to): array
    {
        [$where, $params] = CementSheetActivityService::filters(['from' => $from, 'to' => $to]);

        $done    = CementSheetActivityService::doneSql('a');
        $overdue = CementSheetActivityService::overdueSql('a');

        $stmt = Database::pdo()->prepare(
            "SELECT t.name,
                    /*
                     * Counted on the same basis as the section this line
                     * sits inside: due is what has reached its day --
                     * finished plus late -- and undone is what is
                     * genuinely late.
                     *
                     * COUNT(*) against 'anything not finished' counted
                     * work whose day had not come yet, on both halves of
                     * the fraction. One head was reported as 149 of 190
                     * not done under a headline of 131 late out of 255
                     * due, and the same 149 was named as the worst of
                     * the 131 in the week's first action.
                     */
                    SUM($done OR $overdue) AS due,
                    SUM($overdue)          AS undone
               FROM activities a
               JOIN activity_types t ON t.id = a.activity_type_id
              WHERE $where
              GROUP BY t.id, t.name
             HAVING undone > 0
              ORDER BY undone DESC, due DESC
              LIMIT 3"
        );
        $stmt->execute($params);

        return array_map(static fn(array $r): array => [
            'name'   => (string)$r['name'],
            'due'    => (int)$r['due'],
            'undone' => (int)$r['undone'],
        ], $stmt->fetchAll());
    }

    /**
     * Sales: the latest month against the same month a year before.
     *
     * growth_ly comes off the KPI row that decorate() builds, already
     * a percentage, and null when there is no last year to compare
     * with -- a unit in its first year is not failing, it is new.
     */
    /**
     * Budget against what has actually been spent.
     *
     * This replaced the sales section. Sales arrive at the end of the
     * month, so for three Sundays out of four the report was leading
     * on a figure that had not moved since the last one -- and on the
     * fourth it led with a number nobody could act on anyway.
     *
     * Money is different: it is spent continuously, the people
     * reading this are the people spending it, and an underspend in
     * October is still fixable in a way that September's sales are
     * not.
     *
     * Judged against the calendar rather than against zero. Nine
     * months into the year a unit should have spent about three
     * quarters of its budget; both halves of being wrong matter.
     * Overspending is obvious. Underspending means campaigns that
     * were planned and never ran, and it shows up in next year's
     * budget as a cut.
     */
    private static function budget(array $report): array
    {
        $none = ['mark' => self::NONE, 'used' => null, 'pace' => null, 'heads' => [],
                 'headline' => 'No budget has been set for this unit this year.'];

        $year = (int)$report['year'];

        try {
            $summary = CementSheetBudgetService::summary($year);
            $grid    = CementSheetBudgetService::grid($year);
        } catch (Throwable $e) {
            return array_merge($none, ['why' => $e->getMessage()]);
        }

        $budget = (float)($summary['budget'] ?? 0);
        $actual = (float)($summary['actual'] ?? 0);

        if ($budget <= 0) {
            return $actual > 0
                ? array_merge($none, [
                    'actual'   => $actual,
                    'headline' => 'We have spent ' . CementSheetReportMail::money($actual)
                                  . ', but no budget was set for this year to compare it with.'])
                : $none;
        }

        $used = round($actual / $budget * 100, 1);

        /* How much of the year has gone, so spending can be judged
           against the calendar instead of against the whole year. */
        $dayOfYear = (int)(new DateTimeImmutable($report['run_date']))->format('z') + 1;
        $daysInYear = (int)(new DateTimeImmutable($year . '-12-31'))->format('z') + 1;
        $elapsed   = round($dayOfYear / $daysInYear * 100, 1);
        $pace      = round($used - $elapsed, 1);

        /* The heads furthest from where they should be, both ways. */
        $heads = [];

        foreach (($grid['rows'] ?? []) as $row) {
            $b = (float)($row['budget_total'] ?? 0);
            $a = (float)($row['actual_total'] ?? 0);

            if ($b <= 0 && $a <= 0) {
                continue;
            }

            $heads[] = [
                'name'   => (string)($row['budget_head'] ?? '?'),
                'budget' => $b,
                'actual' => $a,
                'left'   => $b - $a,
                'used'   => $b > 0 ? round($a / $b * 100, 1) : null,
            ];
        }

        $behind = array_values(array_filter($heads, static fn(array $h): bool
            => $h['used'] !== null && $h['used'] < 50 && $h['left'] > 0));
        usort($behind, static fn(array $x, array $y): int => $y['left'] <=> $x['left']);

        $over = array_values(array_filter($heads, static fn(array $h): bool
            => $h['used'] !== null && $h['used'] > 100));
        usort($over, static fn(array $x, array $y): int => $x['left'] <=> $y['left']);

        return [
            'mark'     => self::INFO,
            'used'     => $used,
            'pace'     => $pace,
            'elapsed'  => $elapsed,
            'budget'   => $budget,
            'actual'   => $actual,
            'left'     => $budget - $actual,
            'behind'   => array_slice($behind, 0, 3),
            'over'     => array_slice($over, 0, 3),
            'headline' => sprintf('We have spent %s of the %s set aside for this year, leaving %s.',
                CementSheetReportMail::money($actual), CementSheetReportMail::money($budget),
                CementSheetReportMail::money($budget - $actual)),
            'metrics'  => [
                ['Budget for the year',   CementSheetReportMail::money($budget)],
                ['Spent so far',          CementSheetReportMail::money($actual) . ' - '
                                          . self::num($used) . ' in every 100'],
                ['Still left',            CementSheetReportMail::money($budget - $actual)],
                ['How much of the year has gone',
                 self::num($elapsed) . ' in every 100 - for context only'],
                ['No colour on this one',
                 'Spending less than planned is not automatically bad - a cheaper campaign that '
                 . 'worked is a better result, not a worse one. The figures are here; whether '
                 . 'they are good is your call.'],
            ],
        ];
    }

    private static function sales(): array
    {
        $none = ['mark' => self::NONE, 'change' => null, 'movers' => [],
                 'headline' => 'No sales have been loaded for this unit yet.'];

        $overview = self::salesOverview();

        if ($overview === null) {
            return $none;
        }

        $kpi    = $overview['kpi'] ?? [];
        $change = isset($kpi['growth_ly']) && $kpi['growth_ly'] !== null ? (float)$kpi['growth_ly'] : null;

        if ($change === null) {
            return array_merge($none, [
                'value'    => (float)($kpi['cur'] ?? 0),
                'headline' => 'We have this year\'s sales, but nothing from the same months last year to compare with.',
            ]);
        }

        /*
         * Are the two periods actually comparable?
         *
         * kpi() asks only WHETHER last year has figures, not how many
         * days of it. Compare 60 loaded days against 300 and the
         * growth reads as a collapse -- A1 Polymer came out at -89.4%
         * on its first real run, against +1.5% on the register, purely
         * because 2026 is part-loaded.
         *
         * A page can show the day counts beside the figure and leave
         * the reader to weigh it. A mail cannot: it is read once, on a
         * phone, and "sales down 89%" is what is remembered. So when
         * the two windows are not loaded alike, the figure is given
         * with its reason and no mark at all -- grey, which this
         * report means as "nothing to judge" and never as bad news.
         */
        $loaded  = $overview['loaded'] ?? [];
        $curDays = (int)($loaded['cur'] ?? 0);
        $lyDays  = (int)($loaded['ly'] ?? 0);
        $cover   = self::salesCoverage($overview['window'] ?? []);

        /*
         * Days alone were not enough.
         *
         * A1 Polymer came out at -89.4% with 234 days loaded against
         * 226 -- the days were all there. What was missing was inside
         * them: a third of the usual lines, from three quarters of the
         * usual depots. The files were landing and arriving short.
         *
         * So coverage is checked as well as days: how many outlets
         * reported, and how many lines they sent. A report that calls
         * that a sales collapse is worse than one that says nothing,
         * because somebody will act on it.
         */
        $thin = null;

        if ($lyDays > 0 && $curDays > 0 && $curDays < $lyDays * 0.9) {
            $thin = sprintf('%d days are loaded for this period against %d last year', $curDays, $lyDays);
        } elseif ($cover !== null && $cover['ly_bases'] > 0 && $cover['cur_bases'] < $cover['ly_bases'] * 0.8) {
            $thin = sprintf('only %d outlets reported in this period against %d last year',
                $cover['cur_bases'], $cover['ly_bases']);
        } elseif ($cover !== null && $cover['ly_lines'] > 0 && $cover['cur_lines'] < $cover['ly_lines'] * 0.6) {
            $thin = sprintf('%s sales lines are loaded for this period against %s last year',
                number_format($cover['cur_lines']), number_format($cover['ly_lines']));
        }

        if ($thin !== null) {
            return array_merge($none, [
                'change'   => $change,
                'value'    => (float)($kpi['cur'] ?? 0),
                'value_ly' => (float)($kpi['ly'] ?? 0),
                'not_like' => ['cur' => $curDays, 'ly' => $lyDays] + ($cover ?? []),
                'why_thin' => $thin,
                'teams'    => self::salesTeams($overview['window'] ?? []),
                'metrics'  => [
                    ['We sold this year',
                     CementSheetReportMail::money((float)($kpi['cur'] ?? 0)) . ' so far'],
                    ['We sold last year, same months',
                     CementSheetReportMail::money((float)($kpi['ly'] ?? 0))],
                    ['Sales entries typed into the system',
                     number_format((int)($cover['cur_lines'] ?? 0)) . ' this year, '
                     . number_format((int)($cover['ly_lines'] ?? 0)) . ' last year'],
                    ['Shops that bought from us',
                     (int)($cover['cur_bases'] ?? 0) . ' this year, '
                     . (int)($cover['ly_bases'] ?? 0) . ' last year'],
                    ['Why there is no colour',
                     'Last year has far more sales entries than this year, so the two are not the '
                     . 'same size. Comparing them would be unfair, so we show the numbers and '
                     . 'leave the colour off.'],
                ],
                'headline' => 'We cannot compare this year with last year yet, because the system does not '
                            . 'hold the same amount of sales information for both. The numbers are below.',
            ]);
        }

        /* Divisions carry the same decorated columns, so the ones that
           moved most are the biggest change in money -- not the biggest
           percentage, which on a small base is noise. */
        $divisions = array_values(array_filter(self::rowsOf($overview['divisions'] ?? []),
            static fn(array $d): bool => ($d['growth_ly'] ?? null) !== null && (float)($d['cur'] ?? 0) > 0));

        usort($divisions, static fn(array $a, array $b): int
            => abs((float)$b['cur'] - (float)$b['ly']) <=> abs((float)$a['cur'] - (float)$a['ly']));

        $w     = $overview['window'] ?? [];
        $label = self::periodLabel($w);

        return [
            'mark'     => self::grade('sales', $change),
            'change'   => $change,
            'month'    => $label,
            'value'    => (float)($kpi['cur'] ?? 0),
            'value_ly' => (float)($kpi['ly'] ?? 0),
            'source'   => $overview['source'],
            'behind'   => self::salesBehind($w),
            'months'   => self::salesMonths($overview),
            'teams'    => self::salesTeams($w),
            'metrics'  => [
                ['We sold (' . $label . ')', CementSheetReportMail::money((float)($kpi['cur'] ?? 0))],
                ['Same months last year',    CementSheetReportMail::money((float)($kpi['ly'] ?? 0))],
                [$change >= 0 ? 'So we sold more' : 'So we sold less',
                 CementSheetReportMail::money(abs((float)($kpi['cur'] ?? 0) - (float)($kpi['ly'] ?? 0)))
                 . ' ' . ($change >= 0 ? 'more' : 'less') . ', which is '
                 . self::num(abs($change)) . ' in every 100'],
                ['Green needs', 'the same as last year or better. Amber down to 10 in every 100 '
                                . 'less. Red below that.'],
            ],
            'headline' => sprintf('We sold %s in %s, which is %s in every 100 %s than the same months last year.',
                CementSheetReportMail::money((float)($kpi['cur'] ?? 0)), $label,
                self::num(abs($change)), $change >= 0 ? 'more' : 'less'),
            'movers'   => array_slice($divisions, 0, 3),
        ];
    }

    /**
     * The sales figures, from whichever table this installation fills.
     *
     * There are two. SalesAnalyticsService reads sales_month_base,
     * which only SalesFeedService ever writes -- the external feed.
     * DailySalesService reads sales_daily_lines, which is what the
     * uploads fill and what the Sales page itself shows.
     *
     * On this installation the feed has never run, so the monthly
     * table is empty for all four units while the daily one holds
     * years of figures. Asking the monthly one first produced a report
     * that said "no sales figures are loaded" beside a working ROI
     * section computed from those very sales.
     *
     * So the page's own source is asked first, and the feed's is the
     * fallback for an installation that works the other way round.
     *
     * @return ?array{kpi:array,divisions:array,window:array,source:string}
     */
    private static function salesOverview(): ?array
    {
        try {
            if (CementSheetDailySalesService::available()) {
                $o = CementSheetDailySalesService::overview([]);

                if (!empty($o['available'])) {
                    return $o + ['source' => 'daily'];
                }
            }
        } catch (Throwable $e) {
            error_log('Weekly report: daily sales unreadable - ' . $e->getMessage());
        }

        try {
            if (CementSheetSalesAnalyticsService::available()) {
                return CementSheetSalesAnalyticsService::overview([]) + ['source' => 'monthly'];
            }
        } catch (Throwable $e) {
            error_log('Weekly report: monthly sales unreadable - ' . $e->getMessage());
        }

        return null;
    }

    /**
     * A list of rows, whichever way the service wrapped them.
     *
     * The two sales services disagree. SalesAnalyticsService hands
     * back a plain list of divisions; DailySalesService hands back
     * ['rows' => [...], 'spend_comparable' => true]. Iterating the
     * second as though it were the first reaches that boolean and
     * fails on it -- which it did, for all four units at once, after
     * the switch between them.
     *
     * Anything that is not an array of arrays is dropped rather than
     * passed on, so a third shape costs a missing line and not a
     * skipped unit.
     *
     * @return list<array>
     */
    public static function rowsOf(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        if (isset($value['rows']) && is_array($value['rows'])) {
            $value = $value['rows'];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    /**
     * Sales by team, this period against the same one last year.
     *
     * A1 Polymer runs Lion and Tiger. In 2025 everything was Lion; in
     * 2026 Lion has all but stopped -- 38 lines in nine months -- and
     * Tiger carries the business. Compared team against team that
     * reads as Lion collapsing by 99.9% and Tiger appearing from
     * nowhere, when what happened is that the teams were
     * reorganised.
     *
     * So the unit total stays the comparison, and this sits beside it
     * so the reorganisation is visible rather than mysterious. A team
     * with nothing to compare against is said to be new, not failing.
     *
     * @return list<array{team:string,cur:float,ly:float,cur_lines:int,ly_lines:int,status:string}>
     */
    private static function salesTeams(array $window): array
    {
        $from   = (string)($window['from'] ?? '');
        $to     = (string)($window['to'] ?? '');
        $lyFrom = (string)($window['ly_from'] ?? '');
        $lyTo   = (string)($window['ly_to'] ?? '');

        if ($from === '' || $lyFrom === '') {
            return [];
        }

        try {
            $stmt = Database::pdo()->prepare(
                "SELECT COALESCE(NULLIF(TRIM(team), ''), '(no team)') AS team,
                        SUM(CASE WHEN sale_date BETWEEN ? AND ? THEN net_sales ELSE 0 END) AS cur,
                        SUM(CASE WHEN sale_date BETWEEN ? AND ? THEN net_sales ELSE 0 END) AS ly,
                        SUM(sale_date BETWEEN ? AND ?)                                     AS cur_lines,
                        SUM(sale_date BETWEEN ? AND ?)                                     AS ly_lines
                   FROM sales_daily_lines
                  WHERE sbu_id = ? AND (sale_date BETWEEN ? AND ? OR sale_date BETWEEN ? AND ?)
                  GROUP BY team
                  ORDER BY cur DESC, ly DESC"
            );
            $stmt->execute([$from, $to, $lyFrom, $lyTo, $from, $to, $lyFrom, $lyTo,
                            Sbu::id(), $from, $to, $lyFrom, $lyTo]);

            $rows = $stmt->fetchAll();
        } catch (Throwable $e) {
            return [];
        }

        /* One team is not a breakdown, it is the unit again. */
        if (count($rows) < 2) {
            return [];
        }

        $out = [];

        foreach ($rows as $r) {
            $cur = (float)$r['cur'];
            $ly  = (float)$r['ly'];

            $out[] = [
                'team'      => (string)$r['team'],
                'cur'       => $cur,
                'ly'        => $ly,
                'cur_lines' => (int)$r['cur_lines'],
                'ly_lines'  => (int)$r['ly_lines'],
                'change'    => $ly > 0 ? round(($cur - $ly) / $ly * 100, 1) : null,
                'status'    => $ly <= 0 && $cur > 0 ? 'new'
                               : ($cur <= 0 && $ly > 0 ? 'stopped' : 'running'),
            ];
        }

        return $out;
    }

    /**
     * How much of the sales ledger actually arrived, this period and
     * the same one last year: outlets reporting, and lines sent.
     *
     * The day count says a file turned up. This says whether it was
     * the whole file.
     *
     * @return ?array{cur_bases:int,ly_bases:int,cur_lines:int,ly_lines:int}
     */
    private static function salesCoverage(array $window): ?array
    {
        $from   = (string)($window['from'] ?? '');
        $to     = (string)($window['to'] ?? '');
        $lyFrom = (string)($window['ly_from'] ?? '');
        $lyTo   = (string)($window['ly_to'] ?? '');

        if ($from === '' || $to === '' || $lyFrom === '' || $lyTo === '') {
            return null;
        }

        try {
            $stmt = Database::pdo()->prepare(
                'SELECT COUNT(DISTINCT CASE WHEN sale_date BETWEEN ? AND ? THEN base END)      AS cur_bases,
                        COUNT(DISTINCT CASE WHEN sale_date BETWEEN ? AND ? THEN base END)      AS ly_bases,
                        SUM(sale_date BETWEEN ? AND ?)                                         AS cur_lines,
                        SUM(sale_date BETWEEN ? AND ?)                                         AS ly_lines
                   FROM sales_daily_lines
                  WHERE sbu_id = ? AND (sale_date BETWEEN ? AND ? OR sale_date BETWEEN ? AND ?)'
            );
            $stmt->execute([$from, $to, $lyFrom, $lyTo, $from, $to, $lyFrom, $lyTo,
                            Sbu::id(), $from, $to, $lyFrom, $lyTo]);

            $r = $stmt->fetch();
        } catch (Throwable $e) {
            return null;
        }

        return $r ? [
            'cur_bases' => (int)$r['cur_bases'],
            'ly_bases'  => (int)$r['ly_bases'],
            'cur_lines' => (int)$r['cur_lines'],
            'ly_lines'  => (int)$r['ly_lines'],
        ] : null;
    }

    /**
     * The months between the last sales figure and today.
     *
     * The commonest confusion this report can cause: a unit reads
     * "Jan-Sep" in October and wonders whether September really was
     * the whole year, or whether the system has lost something.
     * Neither. October has not been uploaded. Saying so is one line
     * and saves the question.
     *
     * @return ?array{last:string,missing:list<string>}
     */
    private static function salesBehind(array $window): ?array
    {
        $to = (string)($window['to'] ?? '');

        if ($to === '') {
            return null;
        }

        $last    = new DateTimeImmutable($to);
        $thisMo  = new DateTimeImmutable(date('Y-m-01'));
        $cursor  = new DateTimeImmutable($last->format('Y-m-01'));
        $missing = [];

        while ($cursor < $thisMo && count($missing) < 24) {
            $cursor = $cursor->modify('+1 month');

            if ($cursor <= $thisMo) {
                $missing[] = $cursor->format('F Y');
            }
        }

        return $missing ? ['last' => $last->format('j M Y'), 'missing' => $missing] : null;
    }

    /**
     * The last twelve months of sales, for the overview and the chart.
     *
     * @return list<array{label:string,value:float,ly:?float}>
     */
    private static function salesMonths(array $overview): array
    {
        $out = [];

        foreach (self::rowsOf($overview['trend'] ?? []) as $row) {
            $when = (string)($row['month'] ?? $row['month_start'] ?? $row['label'] ?? '');

            if ($when === '') {
                continue;
            }

            $stamp = strtotime(strlen($when) === 7 ? $when . '-01' : $when);

            $out[] = [
                'label' => $stamp ? date('M', $stamp) : $when,
                'value' => (float)($row['value'] ?? $row['cur'] ?? 0),
                'ly'    => isset($row['value_ly']) ? (float)$row['value_ly']
                           : (isset($row['ly']) ? (float)$row['ly'] : null),
            ];
        }

        return array_slice($out, -12);
    }

    /** "Jan-Sep 2026", from whichever window shape the service returned. */
    public static function periodLabel(array $window): string
    {
        $from = (string)($window['from'] ?? '');
        $to   = (string)($window['to'] ?? '');

        if ($from === '' || $to === '') {
            return 'Latest';
        }

        $a = new DateTimeImmutable($from);
        $b = new DateTimeImmutable($to);

        if ($a->format('Y-m') === $b->format('Y-m')) {
            return $b->format('M Y');
        }

        return $a->format('M') . '-' . $b->format('M Y');
    }

    /** ROI: how often sales rose after a program. */
    private static function roi(): array
    {
        $none = ['mark' => self::NONE, 'share' => null,
                 'headline' => 'No event has been checked for this unit yet.', 'best' => [], 'worst' => []];

        try {
            $listing = CementSheetTerritoryRoiService::listing([]);
        } catch (Throwable $e) {
            return array_merge($none, ['why' => $e->getMessage()]);
        }

        $items = $listing['items'] ?? [];

        /*
         * "Measured in full" is status Ready: its three months after
         * are complete. Observing is still inside them and Low has too
         * little sales behind it to say anything -- counting either
         * would mark a unit on programs that have not finished
         * happening yet.
         */
        $measured = array_values(array_filter($items, static fn(array $i): bool
            => ($i['status'] ?? '') === 'Ready' && ($i['selected']['uplift'] ?? null) !== null));

        if (!$measured) {
            $waiting = count(array_filter($items, static fn(array $i): bool
                => ($i['status'] ?? '') === 'Observing'));

            return array_merge($none, ['observing' => $waiting, 'headline' => $waiting > 0
                ? sprintf('No event is old enough to check yet. We wait three months after each one, and %d are still waiting.', $waiting)
                : 'No event has been checked for this unit yet.']);
        }

        $rose  = array_values(array_filter($measured, static fn(array $i): bool
            => (float)$i['selected']['uplift'] > 0));
        $share = round(count($rose) / count($measured) * 100, 1);

        usort($measured, static fn(array $a, array $b): int
            => (float)$b['selected']['uplift'] <=> (float)$a['selected']['uplift']);

        return [
            'mark'      => self::grade('roi', $share),
            'share'     => $share,
            'measured'  => count($measured),
            'rose'      => count($rose),
            'observing' => count(array_filter($items, static fn(array $i): bool
                => ($i['status'] ?? '') === 'Observing')),
            'headline'  => sprintf('After %d of the %d events we have finished checking, sales in that area went up.',
                count($rose), count($measured)),
            'best'      => array_slice($measured, 0, 2),
            'worst'     => array_slice(array_reverse($measured), 0, 2),
            'metrics'   => [
                ['Events we have finished checking', count($measured) . ' events'],
                ['Sales went up afterwards in',      count($rose) . ' of them'],
                ['So the score is',                  count($rose) . ' out of ' . count($measured)
                                                     . ', which is ' . self::num($share) . ' in every 100'],
                ['Still too new to check',           count(array_filter($items, static fn(array $i): bool
                                                     => ($i['status'] ?? '') === 'Observing'))
                                                     . ' events - we wait three months after each one'],
                ['Green needs',                      '60 in every 100. Amber 40. Red below that.'],
            ],
        ];
    }

    /**
     * Assets: the register, and what is lapsing out of it.
     *
     * Shop signs, shop paint, billboards and gantries are assets --
     * they live in the asset register, carry a fabrication cost and a
     * rent, and outlive the activity that put them up. Reporting them
     * as "Signs" beside the activity sections read as though they
     * were a kind of activity, which is how they come to be looked
     * for on the wrong page.
     */
    private static function assets(): array
    {
        $none = ['mark' => self::NONE, 'share' => null,
                 'headline' => 'None of the signs has an end date written down, so we cannot tell which are running out.', 'soon' => []];

        /* The register itself, whether or not expiry is recorded. */
        $register = [];

        try {
            $summary = CementSheetMetricsService::assetSummary([]);
            $s       = $summary['summary'] ?? $summary;

            $register = [
                'total'       => (int)($s['total'] ?? 0),
                'live'        => (int)($s['live'] ?? 0),
                'no_expiry'   => (int)($s['expiry_unknown'] ?? 0),
                'fabrication' => (float)($s['fabrication_cost'] ?? 0),
                'rental'      => (float)($s['rental_amount'] ?? 0),
            ];
        } catch (Throwable $e) {
            error_log('Weekly report: asset summary unreadable - ' . $e->getMessage());
        }

        $none['register'] = $register;

        try {
            $pipeline = CementSheetAssetService::expiryPipeline([]);
        } catch (Throwable $e) {
            return array_merge($none, ['why' => $e->getMessage()]);
        }

        /*
         * expiryPipeline() hands back one row per renewal bucket --
         * EXPIRED, DUE_30, DUE_90, DUE_180, HEALTHY, UNKNOWN -- with a
         * count on each, not a summary. UNKNOWN is the signs with no
         * expiry date recorded: they cannot have lapsed, and counting
         * them in the total would make a unit that records nothing
         * look the healthiest of the four.
         */
        $count = [];

        foreach ($pipeline as $row) {
            $count[(string)($row['renewal_bucket'] ?? 'UNKNOWN')] = (int)($row['asset_count'] ?? 0);
        }

        $live     = array_sum($count);
        $withDate = $live - ($count['UNKNOWN'] ?? 0);

        if ($withDate <= 0) {
            return array_merge($none, ['live' => $live]);
        }

        $lapsed = $count['EXPIRED'] ?? 0;
        $soon   = $count['DUE_30'] ?? 0;
        $share  = round(($lapsed + $soon) / $withDate * 100, 1);

        return [
            'mark'        => self::grade('assets', $share),
            'share'       => $share,
            'live'        => $live,
            'register'    => $register,
            'with_expiry' => $withDate,
            'lapsed'      => $lapsed,
            'due_30'      => $soon,
            'headline'    => sprintf('%d of the %d signs with an end date have run out, or run out within a month.',
                $lapsed + $soon, $withDate),
            'metrics'     => [
                ['Signs and boards standing now', $live . ' of them'],
                ['Have an end date written down',
                 $withDate . ($live - $withDate > 0
                     ? ' - the other ' . ($live - $withDate) . ' have no end date, so nobody can be warned '
                       . 'when they run out' : '')],
                ['Finished, or finishing within a month',
                 $lapsed . ' already finished and ' . $soon . ' finishing soon = ' . ($lapsed + $soon)],
                ['So the score is',
                 ($lapsed + $soon) . ' out of ' . $withDate . ', which is ' . self::num($share) . ' in every 100'],
                ['Green needs', 'no more than 2 in every 100. Amber 5. Red above that.'],
            ],
        ];
    }

    /**
     * Market share: what our brands hold of the category, and the way
     * it is moving.
     *
     * Market Intelligence records a figure per brand per month, with
     * is_ours marking ours. The share is ours over everybody's in the
     * same category, which is the only figure of the three that says
     * anything about the competition rather than about us alone.
     *
     * Marked on the change in share, in points, against the month
     * before -- a share that is low but climbing is not a failure,
     * and a high one sliding is not a success.
     */
    private static function market(): array
    {
        $none = ['mark' => self::NONE, 'share' => null, 'change' => null, 'categories' => [],
                 'headline' => 'Nobody has written down what competitors are selling for this unit yet.'];

        try {
            $stmt = Database::pdo()->prepare(
                "SELECT v.yr, v.mo, c.name AS category,
                        SUM(CASE WHEN b.is_ours = 1 THEN v.value ELSE 0 END) AS ours,
                        SUM(v.value)                                         AS everyone
                   FROM mi_values v
                   JOIN mi_brands b     ON b.id = v.brand_id
                   JOIN mi_categories c ON c.id = v.category_id
                  WHERE v.sbu_id = ?
                  GROUP BY v.yr, v.mo, c.id, c.name
                 HAVING everyone > 0
                  ORDER BY v.yr DESC, v.mo DESC"
            );
            $stmt->execute([Sbu::id()]);
            $rows = $stmt->fetchAll();

            /* Brand by brand, for who is ahead of us and who is not. */
            $byBrand = Database::pdo()->prepare(
                "SELECT b.name, b.is_ours, v.yr, v.mo, SUM(v.value) AS value
                   FROM mi_values v
                   JOIN mi_brands b ON b.id = v.brand_id
                  WHERE v.sbu_id = ?
                  GROUP BY b.id, b.name, b.is_ours, v.yr, v.mo"
            );
            $byBrand->execute([Sbu::id()]);
            $brandRows = $byBrand->fetchAll();
        } catch (Throwable $e) {
            /* The module may not be installed on every unit. */
            return $none;
        }

        if (!$rows) {
            return $none;
        }

        /* The newest month that has figures, and the one before it. */
        $months = [];

        foreach ($rows as $r) {
            $months[sprintf('%04d-%02d', (int)$r['yr'], (int)$r['mo'])][] = $r;
        }

        krsort($months);
        $keys    = array_keys($months);
        $latest  = $keys[0];
        $before  = $keys[1] ?? null;

        $shareOf = static function (array $set): ?float {
            $ours = array_sum(array_map(static fn(array $r): float => (float)$r['ours'], $set));
            $all  = array_sum(array_map(static fn(array $r): float => (float)$r['everyone'], $set));

            return $all > 0 ? round($ours / $all * 100, 1) : null;
        };

        $share = $shareOf($months[$latest]);

        if ($share === null) {
            return $none;
        }

        $was    = $before !== null ? $shareOf($months[$before]) : null;
        $change = $was !== null ? round($share - $was, 1) : null;

        /* Per category, so a unit can see which one moved. */
        $categories = [];

        foreach ($months[$latest] as $r) {
            $all = (float)$r['everyone'];

            if ($all <= 0) {
                continue;
            }

            $categories[] = [
                'name'  => (string)$r['category'],
                'share' => round((float)$r['ours'] / $all * 100, 1),
                'ours'  => (float)$r['ours'],
                'all'   => $all,
            ];
        }

        usort($categories, static fn(array $a, array $b): int => $b['all'] <=> $a['all']);

        /*
         * Where we stand against the brands we compete with.
         *
         * A share on its own says how big we are. It does not say
         * whether anybody is overtaking us, which is the thing worth
         * acting on -- so the brands are ranked for the latest month,
         * our place in that order is found, and each one's move since
         * the month before is worked out. A rival growing twice as
         * fast as us matters while we are still comfortably ahead,
         * and the share alone would not show it for another year.
         */
        $pick = static function (string $key) use ($brandRows): array {
            $out = [];

            foreach ($brandRows as $r) {
                if (sprintf('%04d-%02d', (int)$r['yr'], (int)$r['mo']) !== $key) {
                    continue;
                }

                $name = (string)$r['name'];
                $out[$name] = ['name' => $name, 'ours' => (bool)$r['is_ours'],
                               'value' => (float)$r['value'] + ($out[$name]['value'] ?? 0)];
            }

            return $out;
        };

        $now  = $pick($latest);
        $then = $before !== null ? $pick($before) : [];
        $all  = array_sum(array_column($now, 'value'));

        $brands = [];

        foreach ($now as $name => $b) {
            if ($b['value'] <= 0) {
                continue;
            }

            $wasValue = (float)($then[$name]['value'] ?? 0);
            $wasShare = $then && array_sum(array_column($then, 'value')) > 0
                ? $wasValue / array_sum(array_column($then, 'value')) * 100 : null;
            $nowShare = $all > 0 ? $b['value'] / $all * 100 : 0.0;

            $brands[] = [
                'name'   => $name,
                'ours'   => $b['ours'],
                'share'  => round($nowShare, 1),
                'move'   => $wasShare !== null ? round($nowShare - $wasShare, 1) : null,
                'growth' => $wasValue > 0 ? round(($b['value'] - $wasValue) / $wasValue * 100, 1) : null,
            ];
        }

        usort($brands, static fn(array $a, array $b): int => $b['share'] <=> $a['share']);

        $place = 0;

        foreach ($brands as $i => $b) {
            if ($b['ours']) {
                $place = $i + 1;
                break;
            }
        }

        /* The rival gaining fastest on us, which is the warning the
           share figure does not give. */
        $rivals  = array_values(array_filter($brands, static fn(array $b): bool => !$b['ours']));
        $gaining = array_values(array_filter($rivals, static fn(array $b): bool => ($b['move'] ?? 0) > 0));
        usort($gaining, static fn(array $a, array $b): int => ($b['move'] ?? 0) <=> ($a['move'] ?? 0));

        $losing = array_values(array_filter($rivals, static fn(array $b): bool => ($b['move'] ?? 0) < 0));
        usort($losing, static fn(array $a, array $b): int => ($a['move'] ?? 0) <=> ($b['move'] ?? 0));

        return [
            'mark'       => self::grade('market', $change),
            'brands'     => array_slice($brands, 0, 6),
            'place'      => $place,
            'of'         => count($brands),
            'leader'     => $brands[0] ?? null,
            'gaining'    => $gaining[0] ?? null,
            'slipping'   => $losing[0] ?? null,
            'share'      => $share,
            'change'     => $change,
            'month'      => date('M Y', strtotime($latest . '-01')),
            'categories' => array_slice($categories, 0, 3),
            'headline'   => $change === null
                ? sprintf('Out of every 100 products sold in our market in %s, %s were ours. There is no earlier month to compare with.',
                    date('M Y', strtotime($latest . '-01')), self::num($share))
                : sprintf('%s of every 100 products sold in our market in %s were ours%s. That is %s %s than the month before.',
                    self::num($share), date('M Y', strtotime($latest . '-01')),
                    $place > 0 ? sprintf(', putting us %s of %d brands', self::place($place), count($brands)) : '',
                    self::num(abs($change)), $change >= 0 ? 'better' : 'worse'),
            'metrics'    => [
                ['Out of every 100 sold in our market, ours were',
                 self::num($share) . ' this month'],
                ['The month before that',
                 $was !== null ? self::num($was) . ' in every 100' : 'nothing written down'],
                [$change !== null && $change < 0 ? 'So we slipped' : 'So we moved',
                 $change !== null
                     ? self::num(abs($change)) . ' ' . ($change >= 0 ? 'up' : 'down')
                     : 'there is no earlier month to compare with'],
                ['Where that puts us',
                 $place > 0 ? self::place($place) . ' out of ' . count($brands) . ' brands'
                            : 'our own brand is not in the figures'],
                ['The biggest brand is',
                 isset($brands[0])
                     ? $brands[0]['name'] . ' with ' . self::num((float)$brands[0]['share']) . ' in every 100'
                     : 'not known'],
                ['Gaining on us fastest',
                 $gaining
                     ? $gaining[0]['name'] . ', up ' . self::num((float)$gaining[0]['move'])
                       . ' this month'
                     : 'nobody gained this month'],
                ['Green needs', 'the same as last month or better. Amber down to 2. Red below that.'],
            ],
        ];
    }

    /** The four tiles at the top: every unit added together. */
    private static function totals(array $report): array
    {
        $sum = static function (string ...$path) use ($report): int {
            $total = 0;

            foreach ($report['units'] as $u) {
                $at = $u['sections']['activities'] ?? [];

                foreach ($path as $step) {
                    $at = is_array($at) ? ($at[$step] ?? 0) : 0;
                }

                $total += (int)$at;
            }

            return $total;
        };

        $due  = $sum('week', 'due');
        $done = $sum('week', 'done');

        return [
            'due'      => $due,
            'done'     => $done,
            'not_done' => max(0, $due - $done),
            'rate'     => $due > 0 ? round($done / $due * 100, 1) : null,
            'overdue'  => $sum('overdue'),
            'coming'   => $sum('coming', 'due'),
        ];
    }

    /**
     * The handful of things worth saying out loud about a unit.
     *
     * Not a summary of the sections -- those are right there. These
     * are the statements that need two figures put together, which is
     * the work a reader would otherwise do themselves and usually
     * will not: whether the week was quiet or late, whether spending
     * is buying anything, whether a gap in the data is the reason a
     * section looks bad.
     *
     * Ordered worst first, and capped. A list of fifteen observations
     * is read as decoration; four are read.
     *
     * @return list<array{tone:string,text:string}>
     */
    private static function insights(array $sections, array $report): array
    {
        $out = [];
        $a   = $sections['activities'] ?? [];
        $b   = $sections['budget'] ?? [];
        $s   = $sections['sales'] ?? [];
        $r   = $sections['roi'] ?? [];
        $m   = $sections['market'] ?? [];
        $as  = $sections['assets'] ?? [];

        $week  = $a['week'] ?? [];
        $month = $a['month'] ?? [];

        /* A week with nothing in it is not a bad week. */
        if ((int)($week['due'] ?? 0) === 0) {
            $out[] = ['tone' => 'calm', 'text' => 'Nothing was dated this week. '
                . (($month['due'] ?? 0) > 0
                    ? sprintf('The month holds %d, of which %d are done.', $month['due'], $month['done'] ?? 0)
                    : 'The month is empty too, which usually means the plan has not been entered.')];
        } elseif ((int)($week['done'] ?? 0) === 0 && (int)($week['overdue'] ?? 0) === 0) {
            $out[] = ['tone' => 'calm', 'text' => sprintf(
                'None of this week\'s %d activities is finished, but none is late either - they are still planned.',
                $week['due'])];
        } elseif ((int)($week['overdue'] ?? 0) > 0) {
            $out[] = ['tone' => 'bad', 'text' => sprintf(
                '%d of this week\'s %d activities are past their date and not done.',
                $week['overdue'], $week['due'])];
        }

        /*
         * Money is stated, not judged. Underspending is only a
         * problem if the work did not happen -- and the activities
         * section already says whether it did, which is the honest
         * place for that to be said.
         */
        if (($b['used'] ?? null) !== null) {
            $out[] = ['tone' => 'calm', 'text' => sprintf(
                '%s of the %s budget is spent, leaving %s. %s of the year has gone.',
                CementSheetReportMail::money((float)$b['actual']), CementSheetReportMail::money((float)$b['budget']),
                CementSheetReportMail::money((float)$b['left']),
                self::num((float)$b['elapsed']) . ' in every 100')];
        }

        /* The commonest reason a section looks wrong. */
        if (!empty($s['not_like'])) {
            /* Say the reason that actually fired, not a guess at it:
               the days can be complete while the content is not. */
            $out[] = ['tone' => 'bad', 'text' => 'The sales comparison is not usable yet - '
                . ($s['why_thin'] ?? 'the two periods do not hold the same amount of data')
                . '. The figure shown is raw and is not marked.'];
        } elseif (($s['mark'] ?? '') === self::NONE) {
            $out[] = ['tone' => 'calm', 'text' => 'No sales are loaded for this unit, so nothing is judged on them.'];
        }

        /* Money spent against anything it bought. */
        if (($r['measured'] ?? 0) > 0 && ($r['share'] ?? null) !== null) {
            $share = (float)$r['share'];

            $out[] = [
                'tone' => $share >= 60 ? 'good' : ($share >= 40 ? 'calm' : 'bad'),
                'text' => sprintf('Sales rose after %s%% of the %d programs measured in full%s.',
                    self::num($share), (int)$r['measured'],
                    ($r['observing'] ?? 0) > 0
                        ? sprintf(', with %d still inside their three months', (int)$r['observing']) : ''),
            ];
        }

        /* Share is the only figure here about anybody but us. */
        if (($m['change'] ?? null) !== null) {
            $change = (float)$m['change'];

            $out[] = [
                'tone' => $change > 0 ? 'good' : ($change < -2 ? 'bad' : 'calm'),
                'text' => sprintf('Market share %s %s point%s to %s%% in %s.',
                    $change >= 0 ? 'rose' : 'fell', self::num(abs($change)),
                    abs($change) === 1.0 ? '' : 's', self::num((float)$m['share']), (string)$m['month']),
            ];
        }

        /* Somebody overtaking us is the thing the share figure hides. */
        if (!empty($m['gaining']) && ($m['gaining']['move'] ?? 0) >= 1) {
            $out[] = ['tone' => 'bad', 'text' => sprintf(
                '%s gained %s in every 100 of the market this month while we %s. We are %s of %d brands.',
                (string)$m['gaining']['name'], self::num((float)$m['gaining']['move']),
                ($m['change'] ?? 0) >= 0 ? 'held' : 'slipped',
                self::place((int)($m['place'] ?? 0)), (int)($m['of'] ?? 0))];
        }

        /* Assets quietly expiring is the thing nobody is watching. */
        if (($as['lapsed'] ?? 0) + ($as['due_30'] ?? 0) > 0) {
            $out[] = ['tone' => ($as['mark'] ?? '') === self::POOR ? 'bad' : 'calm',
                'text' => sprintf('%d asset%s lapsed or lapsing within 30 days - each one is a site going dark.',
                    $as['lapsed'] + $as['due_30'], $as['lapsed'] + $as['due_30'] === 1 ? ' is' : 's are')];
        }

        /* A register with no expiry dates cannot warn anybody. */
        if (($as['with_expiry'] ?? 0) === 0 && (int)($as['register']['live'] ?? 0) > 0) {
            $out[] = ['tone' => 'calm', 'text' => sprintf(
                '%d live assets carry no expiry date, so nothing can tell you when they lapse.',
                (int)$as['register']['live'])];
        }

        $order = ['bad' => 0, 'calm' => 1, 'good' => 2];

        usort($out, static fn(array $x, array $y): int => $order[$x['tone']] <=> $order[$y['tone']]);

        return array_slice($out, 0, 4);
    }

    /**
     * What this unit should actually do this week.
     *
     * The rest of the report says what happened. This says what to do
     * about it, to whom, with the number attached -- because a report
     * that only describes gets read once and then skimmed, and
     * "Activities: Poor" tells nobody which jobs or whose.
     *
     * At most three, hardest first, and none at all for a unit with
     * nothing wrong. Three things somebody might do beats ten they
     * will not.
     *
     * @return list<array{do:string,why:string}>
     */
    private static function actions(array $sections): array
    {
        $out = [];
        $a   = $sections['activities'] ?? [];
        $b   = $sections['budget'] ?? [];
        $as  = $sections['assets'] ?? [];
        $m   = $sections['market'] ?? [];

        /* Late work, named by the head it sits under, so the person
           reading knows which team is being talked about. */
        $late = (int)($a['window']['overdue'] ?? 0);

        if ($late > 0 && !empty($a['worst'])) {
            $who = array_slice(array_map(
                static fn(array $h): string => $h['name'] . ' (' . $h['undone'] . ')',
                $a['worst']), 0, 3);

            $out[] = [
                'do'  => 'Close out the ' . $late . ' late job' . ($late === 1 ? '' : 's')
                         . ', worst first: ' . implode(', ', $who),
                'why' => 'These are past their day and still open. They are what is holding the '
                         . 'score down, and they do not improve on their own.',
            ];
        } elseif ($late > 0) {
            $out[] = [
                'do'  => 'Close out the ' . $late . ' late job' . ($late === 1 ? '' : 's'),
                'why' => 'They are past their day and still open.',
            ];
        }

        /* Work planned but not started, where the month is running out. */
        $planned = (int)($a['month']['planned'] ?? 0);

        if ($planned > 0 && (int)($a['month']['done'] ?? 0) === 0) {
            $out[] = [
                'do'  => 'Start on this month\'s ' . $planned . ' planned job'
                         . ($planned === 1 ? '' : 's'),
                'why' => 'Nothing has been finished this month yet. They are not late, but they '
                         . 'all come due together if they are left.',
            ];
        }

        /*
         * No action is raised about the budget.
         *
         * "Spend the rest of it" is advice to waste money, and a unit
         * that delivered its work for less has done well. Where the
         * work did NOT happen, the late-jobs action above already
         * says so -- which is the same problem described honestly.
         */

        /* Signs going dark. */
        $lapsing = (int)($as['lapsed'] ?? 0) + (int)($as['due_30'] ?? 0);

        if ($lapsing > 0) {
            $out[] = [
                'do'  => 'Renew or take down the ' . $lapsing . ' sign' . ($lapsing === 1 ? '' : 's')
                         . ' that have run out or run out within a month',
                'why' => 'Each one is a site we are paying for, or losing, without anybody deciding to.',
            ];
        }

        /* A register that cannot warn anybody. */
        if ((int)($as['with_expiry'] ?? 0) === 0 && (int)($as['register']['live'] ?? 0) > 0) {
            $out[] = [
                'do'  => 'Put end dates on the ' . (int)$as['register']['live'] . ' signs in the register',
                'why' => 'Without them nothing can warn you when a site is about to lapse.',
            ];
        }

        /* Somebody overtaking us. */
        if (!empty($m['gaining']) && ($m['gaining']['move'] ?? 0) >= 1) {
            $out[] = [
                'do'  => 'Look at what ' . (string)$m['gaining']['name'] . ' is doing in our market',
                'why' => 'They took ' . self::num((float)$m['gaining']['move'])
                         . ' in every 100 of the market this month. We are '
                         . self::place((int)($m['place'] ?? 0)) . ' of ' . (int)($m['of'] ?? 0) . '.',
            ];
        }

        return array_slice($out, 0, 3);
    }

    /** 1 -> "1st", so a position reads as a position. */
    public static function place(int $n): string
    {
        if ($n % 100 >= 11 && $n % 100 <= 13) {
            return $n . 'th';
        }

        return $n . match ($n % 10) { 1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th' };
    }

    /** 76.0 reads as 76; 76.4 keeps the decimal that matters. */
    public static function num(?float $n): string
    {
        if ($n === null) {
            return '-';
        }

        return rtrim(rtrim(number_format($n, 1), '0'), '.');
    }
}
