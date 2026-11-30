<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of ReportMail.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Reporting\ReportMail.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetReportMail by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to ReportMail, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The weekly report, as an email.
 *
 * Rendering only: ReportData gathers, this turns it into markup,
 * ReportRunner sends it. It reads no database and holds no judgement
 * -- every mark and every sentence of reasoning is decided in
 * ReportData, so there is one place to argue with and not two.
 *
 * WHY IT LOOKS LIKE 2003
 *
 * Tables for layout, styles written on every element, widths in
 * pixels. Not habit. Outlook renders mail with Word, which has no
 * flexbox, no grid, and discards a <style> block in the head; Gmail
 * strips <head> entirely before it shows anything. A stylesheet and a
 * few divs look right in every browser and collapse into one column
 * of unstyled text for the people who will actually read this at
 * eight on a Sunday morning on a phone.
 *
 * The hidden line after <body> is the preheader: the grey text a
 * client prints beside the subject. Left out, it shows the first
 * words it finds instead, which is whatever the header happens to
 * contain.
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
final class CementSheetReportMail
{
    /* The marks, and the three colours they are drawn in. */
    private const PAINT = [
        CementSheetReportData::GOOD    => ['ink' => '#1e7d45', 'wash' => '#e6f4ec', 'word' => 'Good'],
        CementSheetReportData::AVERAGE => ['ink' => '#9a6700', 'wash' => '#fff4d6', 'word' => 'Average'],
        CementSheetReportData::POOR    => ['ink' => '#b42318', 'wash' => '#fde8e7', 'word' => 'Poor'],
        CementSheetReportData::NONE    => ['ink' => '#5f6b7a', 'wash' => '#eef1f4', 'word' => 'No data'],
        /* Figures, deliberately not scored. Not the same as no data. */
        CementSheetReportData::INFO    => ['ink' => '#44546a', 'wash' => '#eef2f7', 'word' => 'For information'],
    ];

    private const NAVY  = '#0b2e59';
    private const RULE  = '#e1e6ec';
    private const HAIR  = '#e7ebf0';
    private const QUIET = '#5f6b7a';
    private const INK   = '#1d2733';

    private const CELL  = 'padding:7px 9px;border-bottom:1px solid ' . self::HAIR
                        . ';font-size:13px;vertical-align:top';

    /**
     * The subject line: whose report, the week, and the worst of it.
     *
     * The company's name goes first in its own edition. Four
     * companies get this mail and the people in them will be filing
     * it; "Weekly marketing report" four times over is a folder
     * nobody can search.
     */
    public static function subject(array $report): string
    {
        $marks = array_map(static fn(array $u): string => $u['overall'], $report['units']);
        $worst = CementSheetReportData::worst($marks);
        $t     = $report['totals'];

        $who = ($report['edition'] ?? 'management') === 'unit' && $report['units']
            ? ((string)(reset($report['units'])['unit']['short_name']
                        ?? reset($report['units'])['unit']['name']) . ' - ')
            : '';

        return sprintf('%sWeekly marketing report - %s - %d of %d done%s',
            $who, $report['week']['label'],
            $t['done'], $t['due'],
            $worst === CementSheetReportData::POOR ? ' - needs attention' : '');
    }

    /** The whole message. */
    public static function render(array $report): string
    {
        $t = $report['totals'];

        $pre = sprintf('Week %s: %d due, %d done, %d not done - %d overdue in all.',
            $report['week']['label'], $t['due'], $t['done'], $t['not_done'], $t['overdue']);

        $unitOnly = ($report['edition'] ?? 'management') === 'unit';

        /*
         * The company's own edition drops the two sections that exist
         * only to compare it with the others: the table of four, and
         * the grid of marks across them. What is left is its own
         * card, which is what its people can act on -- and none of
         * the other three appear in it at any point.
         */
        $body = self::header($report)
              . self::greeting($report)
              . self::tiles($report)
              . ($unitOnly ? '' : self::weekAndMonth($report) . self::matrix($report))
              . self::cards($report)
              . self::skipped($report)
              . self::legend($report)
              . self::footer();

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
             . '<meta name="viewport" content="width=device-width,initial-scale=1">'
             . '<title>' . self::e(self::subject($report)) . '</title></head>'
             . '<body style="margin:0;padding:0;background:#f2f4f7;font-family:Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:'
             . self::INK . '">'
             /* Shown beside the subject, not in the message. */
             . '<div style="display:none;max-height:0;overflow:hidden">' . self::e($pre) . '</div>'
             . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f2f4f7">'
             . '<tr><td align="center" style="padding:18px 8px">'
             . '<table role="presentation" width="680" cellpadding="0" cellspacing="0" '
             . 'style="max-width:680px;width:100%;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid '
             . self::RULE . '">'
             . $body
             . '</table></td></tr></table></body></html>';
    }

    /* ============================================================
       THE PIECES
    ============================================================ */

    private static function header(array $report): string
    {
        $unit = ($report['edition'] ?? '') === 'unit' && $report['units']
            ? (string)(reset($report['units'])['unit']['name'] ?? '')
            : '';

        return '<tr><td style="background:' . self::NAVY . ';padding:18px 22px;color:#ffffff">'
             . '<div style="font-size:12px;letter-spacing:.06em;text-transform:uppercase;opacity:.8">'
             . ($unit !== '' ? self::e($unit) : 'Anwar Group Marketing') . '</div>'
             . '<div style="font-size:21px;font-weight:700;margin-top:2px">Weekly marketing report</div>'
             . '<div style="font-size:13px;opacity:.85;margin-top:3px">' . self::e($report['week']['label'])
             . ' &middot; built ' . self::e(date('j M', strtotime($report['run_date']))) . '</div></td></tr>';
    }

    private static function greeting(array $report): string
    {
        $unitOnly = ($report['edition'] ?? '') === 'unit';

        $words = $unitOnly
            ? 'What your team got done last week, how the month is going, and what is worth '
              . 'picking up this week. Every colour has its reason written underneath it, so you '
              . 'can see exactly how we worked it out.'
            : 'What our marketing teams got done last week, how the month is going, and how each '
              . 'company is doing. Every colour has its reason written underneath it, so you can '
              . 'see exactly how we worked it out.';

        return '<tr><td style="padding:18px 22px 4px"><div style="font-size:14px;line-height:1.5">'
             . $words . '</div></td></tr>';
    }

    /** The four figures at the top. */
    private static function tiles(array $report): string
    {
        $t    = $report['totals'];
        $bad  = $t['not_done'] > 0;

        $tiles = [
            ['Planned for the week', (string)$t['due'],      'jobs on the calendar', false],
            ['Finished',             (string)$t['done'],     $t['due'] > 0
                ? CementSheetReportData::num($t['rate']) . ' in every 100' : 'nothing was planned', $bad],
            ['Not finished',         (string)$t['not_done'], 'their day has gone', $bad],
            ['Late from before',     (string)$t['overdue'],  'still waiting, from any week', $t['overdue'] > 0],
        ];

        $cells = '';

        foreach ($tiles as $i => [$label, $value, $note, $red]) {
            $cells .= '<td width="25%" style="padding:0' . ($i ? ' 0 0 5px' : '') . ';vertical-align:top">'
                . '<div style="border:1px solid ' . self::RULE . ';border-radius:8px;padding:8px">'
                . '<div style="font-size:12px;color:' . self::QUIET . '">' . self::e($label) . '</div>'
                . '<div style="font-size:22px;font-weight:700;margin-top:2px'
                . ($red ? ';color:' . self::PAINT[CementSheetReportData::POOR]['ink'] : '') . '">' . self::e($value) . '</div>'
                . '<div style="font-size:11px;color:' . self::QUIET . '">' . self::e($note) . '</div>'
                . '</div></td>';
        }

        $heading = ($report['edition'] ?? '') === 'unit'
            ? 'Last week ('
            : 'Last week, all four companies (';

        return '<tr><td style="padding:14px 22px 4px">'
             . '<div style="font-size:15px;font-weight:700;margin-bottom:8px">' . $heading
             . self::e($report['week']['label']) . ')</div>'
             . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' . $cells . '</tr></table>'
             . '<div style="font-size:12px;margin-top:8px;color:' . self::QUIET . '">Next week ('
             . self::e($report['next_week']['label']) . '): <b>' . (int)$t['coming'] . '</b> jobs planned</div>'
             . '</td></tr>';
    }

    /**
     * One row per unit: the week, the month, and a note.
     *
     * This replaced a grid of a row per week of the month, where
     * every week but the reported one held a dot -- the figures for
     * those weeks are not gathered, so four fifths of the table was
     * punctuation. A reader learns nothing from a dot and stops
     * trusting the table it is in.
     */
    private static function weekAndMonth(array $report): string
    {
        $units = $report['units'];

        if (!$units) {
            return '';
        }

        $rows = '';
        $tot  = ['w_done' => 0, 'w_due' => 0, 'm_done' => 0, 'm_due' => 0, 'late' => 0];

        foreach ($units as $u) {
            $a = $u['sections']['activities'] ?? [];
            $w = ($a['week'] ?? []) + ['due' => 0, 'done' => 0, 'overdue' => 0, 'planned' => 0];
            $m = ($a['month'] ?? []) + ['due' => 0, 'done' => 0, 'overdue' => 0, 'planned' => 0];

            $tot['w_done'] += $w['done']; $tot['w_due'] += $w['due'];
            $tot['m_done'] += $m['done']; $tot['m_due'] += $m['due'];
            $tot['late']   += $w['overdue'];

            /* The note is the reason, not a repeat of the numbers. */
            $note = match (true) {
                $w['due'] === 0 && $m['due'] === 0 => 'nothing planned this month',
                $w['due'] === 0                    => 'nothing planned last week',
                $w['overdue'] > 0                  => $w['overdue'] . ' are late',
                $w['planned'] > 0                  => $w['planned'] . ' not due yet',
                default                            => 'all done',
            };

            $rows .= '<tr>'
                . '<td style="' . self::CELL . ';font-size:12px;border-left:3px solid '
                . self::e($u['unit']['accent'] ?? self::NAVY) . '"><b>'
                . self::e($u['unit']['short_name'] ?? $u['unit']['name']) . '</b></td>'
                . '<td style="' . self::CELL . ';text-align:center">' . self::doneOfDue($w['done'], $w['due']) . '</td>'
                . '<td style="' . self::CELL . ';text-align:center">' . self::doneOfDue($m['done'], $m['due']) . '</td>'
                . '<td style="' . self::CELL . ';font-size:11.5px;color:' . self::QUIET . '">'
                . self::e($note) . '</td></tr>';
        }

        $rows .= '<tr style="background:#f6f8fa">'
            . '<td style="' . self::CELL . ';font-size:12px;font-weight:700;border-bottom:0">All units</td>'
            . '<td style="' . self::CELL . ';text-align:center;border-bottom:0">'
            . self::doneOfDue($tot['w_done'], $tot['w_due']) . '</td>'
            . '<td style="' . self::CELL . ';text-align:center;border-bottom:0">'
            . self::doneOfDue($tot['m_done'], $tot['m_due']) . '</td>'
            . '<td style="' . self::CELL . ';font-size:11.5px;color:' . self::QUIET . ';border-bottom:0">'
            . ($tot['late'] > 0 ? $tot['late'] . ' late last week' : 'nothing late last week')
            . '</td></tr>';

        return '<tr><td style="padding:16px 22px 4px">'
            . '<div style="font-size:15px;font-weight:700;margin-bottom:2px">Work finished, company by company</div>'
            . '<div style="font-size:12px;margin-bottom:8px;color:' . self::QUIET . '">'
            . 'Finished out of planned. Jobs whose day has not come yet are not counted as '
            . 'missed &mdash; it is simply too early.</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid '
            . self::RULE . ';border-radius:8px;border-collapse:separate">'
            . '<tr style="background:#f6f8fa">'
            . '<td style="' . self::CELL . ';font-size:12px;font-weight:600">Company</td>'
            . '<td style="' . self::CELL . ';font-size:12px;font-weight:600;text-align:center">This week<br>'
            . '<span style="font-weight:400;color:' . self::QUIET . '">' . self::e($report['week']['label']) . '</span></td>'
            . '<td style="' . self::CELL . ';font-size:12px;font-weight:600;text-align:center">This month<br>'
            . '<span style="font-weight:400;color:' . self::QUIET . '">' . self::e($report['month']) . '</span></td>'
            . '<td style="' . self::CELL . ';font-size:12px;font-weight:600">Note</td>'
            . '</tr>' . $rows . '</table>'
            . self::groupRead($report)
            . '</td></tr>';
    }

    /**
     * What the table above means, read across the companies.
     *
     * Sits directly under it, because that is where the question is
     * asked. Comparing four rows of two fractions each is work, and
     * a reader who has to do it will do it once and then stop doing
     * it -- so it is done for them, with the names in it.
     */
    private static function groupRead(array $report): string
    {
        $lines = $report['group']['lines'] ?? [];

        if (!$lines) {
            return '';
        }

        $ink = ['bad' => self::PAINT[CementSheetReportData::POOR]['ink'],
                'good' => self::PAINT[CementSheetReportData::GOOD]['ink'],
                'calm' => self::QUIET];

        $out = '';

        foreach ($lines as $l) {
            $out .= '<div style="margin:0 0 5px;line-height:1.5;font-size:12.5px">'
                 . '<span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:'
                 . ($ink[$l['tone']] ?? self::QUIET) . ';vertical-align:middle;margin-right:8px"></span>'
                 . self::e((string)$l['text']) . '</div>';
        }

        return '<div style="margin-top:10px;border:1px solid ' . self::RULE . ';border-radius:8px;'
             . 'padding:11px 13px;background:#fafbfc">'
             . '<div style="font-size:12.5px;font-weight:700;margin-bottom:6px">'
             . 'Reading the table above</div>' . $out . '</div>';
    }

    /** "2 / 52" with the share under it, coloured. */
    private static function doneOfDue(int $done, int $due): string
    {
        if ($due === 0) {
            return '<span style="color:' . self::QUIET . '">none planned</span>';
        }

        $pct  = round($done / $due * 100, 1);
        $ink  = self::PAINT[CementSheetReportData::grade('activities', $pct)]['ink'];

        return '<b>' . $done . '</b><span style="color:' . self::QUIET . '"> / ' . $due . '</span>'
             . '<br><span style="font-size:11px;font-weight:600;color:' . $ink . '">'
             . CementSheetReportData::num($pct) . '%</span>';
    }

    /** Every section against every unit, and the verdict under it. */
    private static function matrix(array $report): string
    {
        $units = $report['units'];

        if (!$units) {
            return '';
        }

        $head = '<td style="' . self::CELL . ';font-size:12px;font-weight:600"></td>';

        foreach ($units as $u) {
            $head .= '<td style="' . self::CELL . ';font-size:12px;font-weight:600;text-align:center;padding:6px 2px;border-top:3px solid '
                   . self::e($u['unit']['accent'] ?? self::NAVY) . '">'
                   . self::e($u['unit']['short_name'] ?? $u['unit']['name']) . '</td>';
        }

        $rows = '';

        foreach (CementSheetReportData::SECTIONS as $key => $name) {
            $cells = '';

            foreach ($units as $u) {
                $cells .= '<td style="' . self::CELL . ';text-align:center;padding:6px 2px">'
                        . self::badge($u['marks'][$key] ?? CementSheetReportData::NONE) . '</td>';
            }

            $rows .= '<tr><td style="' . self::CELL . ';font-size:12px;font-weight:600;padding:6px 4px 6px 8px">'
                   . self::e($name) . '</td>' . $cells . '</tr>';
        }

        $overall = '';

        foreach ($units as $u) {
            $overall .= '<td style="' . self::CELL . ';text-align:center;padding:6px 2px;border-bottom:0">'
                      . self::badge($u['overall']) . '</td>';
        }

        $rows .= '<tr style="background:#f6f8fa"><td style="' . self::CELL
               . ';font-size:12px;font-weight:700;padding:6px 4px 6px 8px;border-bottom:0">Overall</td>'
               . $overall . '</tr>';

        $lines = '';

        foreach ($units as $u) {
            $lines .= '<tr><td style="padding:4px 0 4px 9px;font-size:12px;line-height:1.5;border-left:3px solid '
                    . self::e($u['unit']['accent'] ?? self::NAVY) . '"><b>'
                    . self::e($u['unit']['short_name'] ?? $u['unit']['name']) . '</b> '
                    . self::badge($u['overall']) . ' <span style="color:' . self::QUIET . '">'
                    . self::e($u['verdict']) . '</span></td></tr>'
                    . '<tr><td style="height:4px;font-size:0;line-height:0">&nbsp;</td></tr>';
        }

        return '<tr><td style="padding:18px 22px 4px">'
             . '<div style="font-size:15px;font-weight:700;margin-bottom:8px">How each company is doing</div>'
             . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid '
             . self::RULE . ';border-radius:8px;border-collapse:separate">'
             . '<tr style="background:#f6f8fa">' . $head . '</tr>' . $rows . '</table>'
             . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:8px">'
             . $lines . '</table></td></tr>';
    }

    /** One card per unit, a block per section. */
    private static function cards(array $report): string
    {
        $out = '';

        foreach ($report['units'] as $u) {
            $accent = self::e($u['unit']['accent'] ?? self::NAVY);
            $blocks = '';

            $blocks .= self::actionBlock($u) . self::insightBlock($u);

            foreach (CementSheetReportData::SECTIONS as $key => $name) {
                $blocks .= self::block($name, $u['sections'][$key] ?? [], $key);

                /* The year's shape goes under Activities, where it
                   explains the week above it. */
                if ($key === 'activities') {
                    $blocks .= self::monthlyOverview($u['sections'][$key] ?? []);
                }
            }

            $out .= '<tr><td style="padding:18px 22px 4px">'
                  . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid '
                  . self::RULE . ';border-radius:8px;border-collapse:separate">'
                  . '<tr><td style="padding:11px 12px;border-bottom:1px solid ' . self::RULE
                  . ';border-top:4px solid ' . $accent . ';border-radius:8px 8px 0 0">'
                  . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
                  . '<td style="font-size:16px;font-weight:700">' . self::e($u['unit']['name']) . '</td>'
                  . '<td align="right">' . self::badge($u['overall'], true) . '</td></tr></table>'
                  . '<div style="font-size:12px;margin-top:4px;color:' . self::QUIET . '">'
                  . self::e($u['verdict']) . '</div></td></tr>'
                  . $blocks . '</table></td></tr>';
        }

        return $out;
    }

    /** One section inside a unit's card. */
    private static function block(string $name, array $section, string $key): string
    {
        $mark = $section['mark'] ?? CementSheetReportData::NONE;
        $ink  = self::PAINT[$mark]['ink'];

        $detail = match ($key) {
            'activities' => self::activityDetail($section),
            'budget'     => self::budgetDetail($section),
            'roi'        => self::roiDetail($section),
            'assets'     => self::assetDetail($section),
            'market'     => self::marketDetail($section),
            default      => '',
        };

        return '<tr><td style="' . self::CELL . ';padding:9px 12px">'
             . '<div style="margin-bottom:3px">'
             . '<span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:' . $ink
             . ';margin-right:6px;vertical-align:middle"></span>'
             . '<b style="font-size:14px">' . self::e($name) . '</b> ' . self::badge($mark) . '</div>'
             . '<div style="line-height:1.5">' . self::e($section['headline'] ?? 'Nothing recorded.') . '</div>'
             . self::metrics($section)
             . $detail . '</td></tr>';
    }

    private static function activityDetail(array $s): string
    {
        $out = '';

        if (!empty($s['worst'])) {
            $bits = array_map(static fn(array $h): string
                => self::e($h['name']) . ' ' . $h['undone'] . ' of ' . $h['due'] . ' not done', $s['worst']);

            $out .= self::lead('Pulling it down:', $bits, self::PAINT[CementSheetReportData::POOR]['ink']);
        }

        $empty = ['due' => 0, 'done' => 0, 'overdue' => 0, 'planned' => 0, 'running' => 0];
        $week  = ($s['week']  ?? []) + $empty;
        $month = ($s['month'] ?? []) + $empty;
        $year  = ($s['year']  ?? []) + $empty;

        /*
         * Done / running / planned / late, rather than done and
         * not-done. Work still ahead of its date is planned, not
         * failed, and saying "not done" about something dated for the
         * 29th on the 20th is how a report loses the room.
         */
        $tally = static function (array $t): string {
            $bits = [$t['done'] . ' finished'];

            if ($t['running'] > 0) {
                $bits[] = $t['running'] . ' being done now';
            }

            if ($t['planned'] > 0) {
                $bits[] = $t['planned'] . ' not due yet';
            }

            if ($t['overdue'] > 0) {
                $bits[] = '<span style="color:' . self::PAINT[CementSheetReportData::POOR]['ink'] . '">'
                        . $t['overdue'] . ' late</span>';
            }

            return $t['due'] . ' planned &mdash; ' . implode(', ', $bits);
        };

        return $out . self::quiet([
            '<b>Last week:</b> ' . ($week['due'] === 0 ? 'nothing planned' : $tally($week)),
            '<b>This month so far:</b> ' . ($month['due'] === 0 ? 'nothing planned' : $tally($month)),
            '<b>This year so far:</b> ' . ($year['due'] === 0 ? 'nothing planned' : $tally($year)),
            '<b>Late altogether:</b> ' . (int)($s['overdue'] ?? 0) . ' jobs still waiting past their day',
            '<b>Next week:</b> ' . (int)(($s['coming']['due'] ?? 0)) . ' planned',
        ]);
    }

    private static function salesDetail(array $s): string
    {
        $out = '';

        if (!empty($s['movers'])) {
            $up   = ($s['change'] ?? 0) >= 0;
            $bits = array_map(static function (array $d): string {
                $delta = (float)($d['cur'] ?? 0) - (float)($d['ly'] ?? 0);

                return self::e((string)($d['name'] ?? $d['label'] ?? '?')) . ' '
                     . ($delta >= 0 ? '+' : '-') . self::money(abs($delta))
                     . ' (' . ($d['growth_ly'] >= 0 ? '+' : '') . CementSheetReportData::num((float)$d['growth_ly']) . '%)';
            }, $s['movers']);

            $out .= self::lead($up ? 'Driving it:' : 'Pulling it down:', $bits,
                self::PAINT[$up ? CementSheetReportData::GOOD : CementSheetReportData::POOR]['ink']);
        }

        if (($s['value'] ?? null) === null) {
            return $out;
        }

        /* The figures are in the metrics table directly above; repeating
           them here as "Latest: X against Y a year before" said the same
           thing twice, in fewer words and less clearly. */
        $lines = [];

        /*
         * Which months are not in yet.
         *
         * Reading "Jan-Sep" in late October invites the question of
         * whether September really was the whole year. It was not;
         * October has not been uploaded. One line, and the question
         * does not get asked.
         */
        if (!empty($s['behind'])) {
            $missing = $s['behind']['missing'];

            $lines[] = '<b>Still to come:</b> nobody has uploaded '
                     . self::e(implode(' or ', $missing)) . ' sales yet. The newest day in the '
                     . 'system is ' . self::e((string)$s['behind']['last'])
                     . ', so none of the figures above include ' . self::e($missing[0]) . '.';
        }

        /* The raw change, shown but not graded, with the reason it is
           not graded next to it -- so the figure is not hidden and not
           presented as a verdict either. */
        if (!empty($s['not_like'])) {
            $nl = $s['not_like'];

            $lines[] = '<b>If you compare them anyway:</b> '
                     . CementSheetReportData::num((float)$s['change']) . ' in every 100 '
                     . ((float)$s['change'] < 0 ? 'less' : 'more')
                     . ' than last year. We show it because it is what the numbers say, but we do '
                     . 'not colour it, because the two years are not holding the same information.';

            $lines[] = 'The daily files did arrive &mdash; what is missing is most of what should '
                     . 'have been inside them. Worth asking whoever uploads the sales files to check '
                     . 'this year against last.';
        }

        return $out . self::quiet($lines) . self::teamSplit($s);
    }

    private static function budgetDetail(array $s): string
    {
        $out = '';

        if (!empty($s['behind'])) {
            $bits = array_map(static fn(array $h): string
                => self::e($h['name']) . ' ' . self::money((float)$h['left']) . ' left ('
                   . CementSheetReportData::num((float)$h['used']) . ' in every 100 used)', $s['behind']);

            /* Stated in grey. These are facts about where the money
               is, not a list of failures. */
            $out .= self::lead('Most left unspent:', $bits, self::QUIET);
        }

        if (!empty($s['over'])) {
            $bits = array_map(static fn(array $h): string
                => self::e($h['name']) . ' ' . self::money(abs((float)$h['left'])) . ' over ('
                   . CementSheetReportData::num((float)$h['used']) . ' in every 100 used)', $s['over']);

            $out .= self::lead('Spent more than set aside:', $bits, self::QUIET);
        }

        if (($s['budget'] ?? null) === null) {
            return $out;
        }

        return $out . self::quiet([
            '<b>Still left for the rest of the year:</b> ' . self::money((float)$s['left']),
        ]);
    }

    /**
     * Where we stand against the brands we compete with.
     *
     * A share on its own says how big we are, not whether anybody is
     * catching us -- which is the part worth acting on. So the brands
     * are listed in order with their move since last month, and ours
     * is marked.
     */
    private static function brandTable(array $s): string
    {
        $brands = $s['brands'] ?? [];

        if (count($brands) < 2) {
            return '';
        }

        $rows = '';

        foreach ($brands as $i => $b) {
            $move = $b['move'] ?? null;
            $ink  = $move === null ? self::QUIET
                  : ($move > 0 ? self::PAINT[CementSheetReportData::GOOD]['ink']
                  : ($move < 0 ? self::PAINT[CementSheetReportData::POOR]['ink'] : self::QUIET));

            $rows .= '<tr' . ($b['ours'] ? ' style="background:#f3f7fc"' : '') . '>'
                . '<td style="padding:3px 8px 3px 0;font-size:11.5px;color:' . self::QUIET
                . ';white-space:nowrap">' . CementSheetReportData::place($i + 1) . '</td>'
                . '<td style="padding:3px 10px 3px 0;font-size:11.5px' . ($b['ours'] ? ';font-weight:700' : '') . '">'
                . self::e((string)$b['name']) . ($b['ours'] ? ' &mdash; us' : '') . '</td>'
                . '<td style="padding:3px 10px 3px 0;font-size:11.5px;white-space:nowrap">'
                . CementSheetReportData::num((float)$b['share']) . ' in every 100</td>'
                . '<td style="padding:3px 0;font-size:11.5px;color:' . $ink . ';white-space:nowrap">'
                . ($move === null ? 'no earlier month'
                    : ($move > 0 ? '+' : '') . CementSheetReportData::num((float)$move) . ' since last month')
                . '</td></tr>';
        }

        return '<div style="margin-top:6px;font-size:11.5px;font-weight:600">Who holds the market</div>'
             . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin-top:2px">' . $rows . '</table>';
    }

    private static function roiDetail(array $s): string
    {
        $out = '';

        $line = static function (array $items): array {
            return array_map(static function (array $i): string {
                $u = (float)($i['selected']['uplift'] ?? 0) * 100;

                return self::e((string)($i['title'] ?: $i['activity_code'] ?? '?'))
                     . (!empty($i['territory_name']) ? ', ' . self::e((string)$i['territory_name']) : '')
                     . ' ' . ($u >= 0 ? '+' : '') . CementSheetReportData::num($u) . '%';
            }, $items);
        };

        if (!empty($s['best'])) {
            $out .= self::lead('Best:', $line($s['best']), self::PAINT[CementSheetReportData::GOOD]['ink']);
        }

        if (!empty($s['worst'])) {
            $out .= self::lead('Weakest:', $line($s['worst']), self::PAINT[CementSheetReportData::POOR]['ink']);
        }

        if (($s['measured'] ?? 0) === 0) {
            return $out;
        }

        return $out . self::quiet([
            '<b>Measured in full:</b> ' . (int)$s['measured'] . ' &mdash; sales rose after ' . (int)$s['rose'],
            '<b>Still being watched:</b> ' . (int)($s['observing'] ?? 0) . ' inside their three months',
        ]);
    }

    private static function assetDetail(array $s): string
    {
        $reg   = $s['register'] ?? [];
        $lines = [];

        if (!empty($reg['live']) || !empty($reg['total'])) {
            $lines[] = '<b>Register:</b> ' . (int)($reg['live'] ?? 0) . ' live of '
                     . (int)($reg['total'] ?? 0) . ' recorded';
        }

        if (!empty($reg['fabrication']) || !empty($reg['rental'])) {
            $lines[] = '<b>Value:</b> ' . self::money((float)($reg['fabrication'] ?? 0)) . ' fabrication'
                     . (!empty($reg['rental']) ? ' &middot; ' . self::money((float)$reg['rental']) . ' rent' : '');
        }

        if (($s['with_expiry'] ?? 0) === 0) {
            if (!empty($reg['live'])) {
                $lines[] = 'None carries an expiry date, so nothing can warn you when one lapses.';
            }

            return $lines ? self::quiet($lines) : '';
        }

        $lines[] = '<b>With an expiry date:</b> ' . (int)$s['with_expiry']
                 . ' &middot; <b>lapsed:</b> ' . (int)$s['lapsed']
                 . ' &middot; <b>within 30 days:</b> ' . (int)$s['due_30'];

        return self::quiet($lines);
    }

    private static function marketDetail(array $s): string
    {
        $out = '';

        if (!empty($s['categories'])) {
            $bits = array_map(static fn(array $c): string
                => self::e($c['name']) . ' ' . CementSheetReportData::num((float)$c['share']) . '%', $s['categories']);

            $out .= self::lead('By category:', $bits, self::QUIET);
        }

        if (($s['share'] ?? null) === null) {
            return $out;
        }

        return $out . self::brandTable($s);
    }

    /* ============================================================
       SMALL PARTS
    ============================================================ */

    /**
     * A small column chart, drawn in table cells.
     *
     * No JavaScript runs in mail, Gmail strips SVG, and Outlook draws
     * with Word -- which leaves a generated image on a server
     * somewhere, or this. Each column is a cell with a coloured block
     * inside it whose height is a number of pixels, sitting on a
     * baseline because the row is bottom-aligned. It is crude and it
     * renders identically everywhere, including the places that
     * refuse to load images at all.
     *
     * Two series overlaid: what was planned, and what was done. The
     * shape of the year is the point, not the exact values -- those
     * are in the table beside it.
     *
     * @param list<array{label:string,planned:int|float,done:int|float}> $series
     */
    public static function chart(array $series, int $height = 46): string
    {
        if (count($series) < 2) {
            return '';
        }

        $peak = 0.0;

        foreach ($series as $p) {
            $peak = max($peak, (float)$p['planned'], (float)$p['done']);
        }

        if ($peak <= 0) {
            return '';
        }

        $cells  = '';
        $labels = '';

        foreach ($series as $p) {
            $planned = (int)round((float)$p['planned'] / $peak * $height);
            $done    = (int)round((float)$p['done'] / $peak * $height);

            /* A month with something in it never draws as nothing. */
            $planned = $planned === 0 && (float)$p['planned'] > 0 ? 1 : $planned;
            $done    = $done === 0 && (float)$p['done'] > 0 ? 1 : $done;

            $cells .= '<td valign="bottom" style="padding:0 1px;vertical-align:bottom">'
                . '<div style="width:100%;height:' . max(1, $planned) . 'px;background:#d7e3f2;'
                . 'border-radius:2px 2px 0 0;font-size:0;line-height:0">'
                . '<div style="width:100%;height:' . $done . 'px;background:' . self::NAVY
                . ';border-radius:2px 2px 0 0;font-size:0;line-height:0">&nbsp;</div></div></td>';

            $labels .= '<td style="padding:2px 0 0;text-align:center;font-size:9px;color:' . self::QUIET
                     . ';font-family:Segoe UI,Arial,sans-serif">' . self::e(substr((string)$p['label'], 0, 1)) . '</td>';
        }

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
             . 'style="border-collapse:collapse;table-layout:fixed">'
             . '<tr style="height:' . $height . 'px">' . $cells . '</tr>'
             . '<tr>' . $labels . '</tr></table>'
             . '<div style="font-size:10px;color:' . self::QUIET . ';margin-top:3px">'
             . '<span style="display:inline-block;width:8px;height:8px;background:' . self::NAVY
             . ';border-radius:2px;vertical-align:middle"></span> finished '
             . '<span style="display:inline-block;width:8px;height:8px;background:#d7e3f2;'
             . 'border-radius:2px;vertical-align:middle;margin-left:8px"></span> planned</div>';
    }

    /**
     * The year by month: the chart, and the figures under it.
     *
     * A single week says very little on its own -- a quiet week in a
     * unit that runs seminars quarterly is not a bad week -- and the
     * shape of the year is what makes one week readable.
     */
    private static function monthlyOverview(array $section): string
    {
        $series = $section['series'] ?? [];

        if (count($series) < 2) {
            return '';
        }

        $rows = '';
        $tot  = ['planned' => 0, 'done' => 0, 'late' => 0];

        foreach ($series as $m) {
            $tot['planned'] += (int)$m['planned'];
            $tot['done']    += (int)$m['done'];
            $tot['late']    += (int)$m['late'];
        }

        $cells = '';
        $heads = '';

        foreach ($series as $m) {
            $heads .= '<td style="padding:2px 1px;text-align:center;font-size:10px;font-weight:600;color:'
                    . self::QUIET . '">' . self::e($m['label']) . '</td>';

            $done = (int)$m['done'];
            $plan = (int)$m['planned'];
            $ink  = $plan === 0 ? self::QUIET
                  : self::PAINT[CementSheetReportData::grade('activities',
                        $done + (int)$m['late'] > 0 ? round($done / max(1, $done + (int)$m['late']) * 100, 1) : null
                    )]['ink'];

            $cells .= '<td style="padding:2px 1px;text-align:center;font-size:11px;color:' . $ink . '">'
                    . ($plan === 0 ? '&middot;' : '<b>' . $done . '</b>/' . $plan) . '</td>';
        }

        return '<tr><td style="' . self::CELL . ';padding:9px 12px">'
             . '<div style="font-size:12px;font-weight:600;margin-bottom:5px">Every month this year</div>'
             . self::chart($series)
             . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
             . 'style="border-collapse:collapse;table-layout:fixed;margin-top:6px">'
             . '<tr>' . $heads . '</tr><tr>' . $cells . '</tr></table>'
             . '<div style="font-size:11px;color:' . self::QUIET . ';margin-top:5px">'
             . 'Finished out of planned, for each month. <b>' . $tot['done'] . '</b> jobs finished '
             . 'out of <b>' . $tot['planned'] . '</b> planned so far this year'
             . ($tot['late'] > 0 ? ', and ' . $tot['late'] . ' are late' : '')
             . '.</div></td></tr>';
    }

    /**
     * The arithmetic behind the mark.
     *
     * "Poor" on its own invites one question and answers none of it,
     * and the person reading has no way to check whether the mark is
     * fair or the data behind it is wrong. These are the figures that
     * produced it and the thresholds it was held to, so the reader
     * can disagree with the verdict on the evidence rather than on
     * instinct.
     *
     * Every section carries them, including the ones marked grey --
     * those are the ones most likely to be a data problem, and the
     * numbers are what show it.
     */
    private static function metrics(array $section): string
    {
        $rows = $section['metrics'] ?? [];

        if (!$rows) {
            return '';
        }

        $out = '';

        foreach ($rows as [$label, $value]) {
            $out .= '<tr>'
                . '<td style="padding:2px 10px 2px 0;font-size:11.5px;color:' . self::QUIET
                . ';white-space:nowrap;vertical-align:top">' . self::e((string)$label) . '</td>'
                . '<td style="padding:2px 0;font-size:11.5px;vertical-align:top">'
                . self::e((string)$value) . '</td></tr>';
        }

        return '<table role="presentation" cellpadding="0" cellspacing="0" '
             . 'style="margin-top:6px;border-left:2px solid ' . self::RULE . ';padding-left:9px">'
             . $out . '</table>';
    }

    /**
     * Sales split by team, where a unit has more than one.
     *
     * A1 Polymer runs Lion and Tiger. Everything was Lion last year;
     * this year Lion has all but stopped and Tiger carries the
     * business. Team against team that reads as one collapsing and
     * one appearing from nowhere, so the unit total stays the
     * comparison and this explains its shape.
     */
    private static function teamSplit(array $s): string
    {
        $teams = $s['teams'] ?? [];

        if (!$teams) {
            return '';
        }

        $rows = '';

        foreach ($teams as $t) {
            $note = match ($t['status']) {
                'new'     => 'new this year, nothing to compare',
                'stopped' => 'nothing this year',
                default   => $t['change'] !== null
                             ? (($t['change'] >= 0 ? '+' : '') . CementSheetReportData::num((float)$t['change']) . '%')
                             : 'no comparison',
            };

            $rows .= '<tr>'
                . '<td style="padding:2px 10px 2px 0;font-size:11.5px;font-weight:600;white-space:nowrap">'
                . self::e((string)$t['team']) . '</td>'
                . '<td style="padding:2px 10px 2px 0;font-size:11.5px;white-space:nowrap">'
                . self::money((float)$t['cur']) . '</td>'
                . '<td style="padding:2px 10px 2px 0;font-size:11.5px;color:' . self::QUIET . ';white-space:nowrap">'
                . ($t['ly'] > 0 ? 'was ' . self::money((float)$t['ly']) : 'nothing last year') . '</td>'
                . '<td style="padding:2px 0;font-size:11.5px;color:' . self::QUIET . '">'
                . self::e($note) . '</td></tr>';
        }

        return '<div style="margin-top:6px;font-size:11.5px;font-weight:600">By team</div>'
             . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin-top:2px">' . $rows . '</table>'
             . '<div style="font-size:11px;color:' . self::QUIET . ';margin-top:3px">'
             . 'A team is only compared where both years have figures. When teams are split up or '
             . 'renamed, the company total above is the only fair comparison.</div>';
    }

    /**
     * What this unit should do about it.
     *
     * Sits above everything else in the card, because the rest of the
     * card is evidence and this is the point. A unit with nothing
     * wrong gets no block at all rather than an empty heading --
     * which is also the only praise this report gives, and it is
     * worth something precisely because it is silent.
     */
    private static function actionBlock(array $unit): string
    {
        $items = $unit['actions'] ?? [];

        if (!$items) {
            return '';
        }

        $lines = '';

        foreach ($items as $i => $act) {
            $lines .= '<tr>'
                . '<td style="padding:3px 8px 3px 0;vertical-align:top;font-size:12px;font-weight:700;color:'
                . self::PAINT[CementSheetReportData::POOR]['ink'] . '">' . ($i + 1) . '.</td>'
                . '<td style="padding:3px 0;vertical-align:top">'
                . '<div style="font-size:12.5px;font-weight:600;line-height:1.45">'
                . self::e((string)$act['do']) . '</div>'
                . '<div style="font-size:11.5px;line-height:1.45;color:' . self::QUIET . ';margin-top:1px">'
                . self::e((string)$act['why']) . '</div></td></tr>';
        }

        return '<tr><td style="' . self::CELL . ';padding:10px 12px;background:#fff8f7;'
             . 'border-left:3px solid ' . self::PAINT[CementSheetReportData::POOR]['ink'] . '">'
             . '<div style="font-size:12.5px;font-weight:700;margin-bottom:5px">'
             . 'What this team should do this week</div>'
             . '<table role="presentation" cellpadding="0" cellspacing="0">' . $lines . '</table></td></tr>';
    }

    /** The few things worth saying that no single section says. */
    private static function insightBlock(array $unit): string
    {
        $items = $unit['insights'] ?? [];

        if (!$items) {
            return '';
        }

        $ink = ['bad' => self::PAINT[CementSheetReportData::POOR]['ink'],
                'good' => self::PAINT[CementSheetReportData::GOOD]['ink'],
                'calm' => self::QUIET];

        $lines = '';

        foreach ($items as $i) {
            $lines .= '<div style="margin:0 0 4px;line-height:1.5;font-size:12.5px">'
                    . '<span style="display:inline-block;width:6px;height:6px;border-radius:50%;background:'
                    . ($ink[$i['tone']] ?? self::QUIET) . ';vertical-align:middle;margin-right:7px"></span>'
                    . self::e($i['text']) . '</div>';
        }

        return '<tr><td style="' . self::CELL . ';padding:9px 12px;background:#fafbfc">'
             . '<div style="font-size:12px;font-weight:700;margin-bottom:5px">The short version</div>'
             . $lines . '</td></tr>';
    }

    private static function badge(string $mark, bool $big = false): string
    {
        $p = self::PAINT[$mark] ?? self::PAINT[CementSheetReportData::NONE];

        return '<span style="display:inline-block;border-radius:10px;font-weight:600;padding:'
             . ($big ? '3px 9px;font-size:12px' : '2px 6px;font-size:11px')
             . ';color:' . $p['ink'] . ';background:' . $p['wash'] . ';white-space:nowrap">'
             . $p['word'] . '</span>';
    }

    /** "Pulling it down: a - b - c", already escaped by the caller. */
    private static function lead(string $label, array $bits, string $ink): string
    {
        return '<div style="margin-top:4px;line-height:1.45"><b style="color:' . $ink . '">'
             . self::e($label) . '</b> ' . implode(' &middot; ', $bits) . '</div>';
    }

    /** The grey block of supporting figures. */
    private static function quiet(array $lines): string
    {
        return '<div style="margin-top:5px;font-size:12px;line-height:1.55;color:' . self::QUIET . '">'
             . implode('<br>', $lines) . '</div>';
    }

    /**
     * A unit whose figures could not be read is named.
     *
     * Silence would read as a unit with nothing to report, which is a
     * different thing and a worse one.
     */
    private static function skipped(array $report): string
    {
        if (empty($report['failed'])) {
            return '';
        }

        $names = array_map(static fn(array $f): string
            => self::e((string)($f['unit']['name'] ?? '?')), $report['failed']);

        return '<tr><td style="padding:6px 22px"><div style="border:1px solid #f0d8a8;background:#fff8e8;'
             . 'border-radius:8px;padding:9px 12px;font-size:12px;line-height:1.5;color:#7a5600">'
             . '<b>Missing from this report:</b> ' . implode(', ', $names)
             . '. We could not read their figures this week, so everything above covers the '
             . 'other companies only.'
             . '</div></td></tr>';
    }

    private static function legend(array $report): string
    {
        $lines = '';

        foreach ($report['legend'] as $key => $rule) {
            $lines .= '<b>' . self::e(CementSheetReportData::SECTIONS[$key] ?? $key) . ':</b> ' . self::e($rule) . '<br>';
        }

        return '<tr><td style="padding:18px 22px 6px;font-size:12px;line-height:1.6;color:' . self::QUIET . '">'
             . '<b>What the colours mean.</b> Green is good, amber is so-so, red needs attention. '
             . 'Grey means we do not have the information to say, or that we are showing figures '
             . 'without scoring them &mdash; neither is a bad mark. '
             . 'Here is the rule behind each one:<br>'
             . $lines . '</td></tr>';
    }

    private static function footer(): string
    {
        return '<tr><td style="padding:12px 22px 20px">'
             . '<a href="https://mkt.a1polymer.net" style="display:inline-block;background:' . self::NAVY
             . ';color:#ffffff;text-decoration:none;padding:9px 16px;border-radius:6px;font-size:13px;font-weight:600">'
             . 'Open the Marketing Control Center</a>'
             . '<div style="font-size:11px;margin-top:14px;color:' . self::QUIET . '">'
             . 'Sent every Sunday morning by the Digital Transformation Team.'
             . '</div></td></tr>';
    }

    /**
     * Taka, as people write it: lakh to a crore, crore above.
     *
     * "Tk 44.91 cr" is read at a glance; "Tk 449,100,000" is counted
     * digit by digit, and this is a mail somebody skims on a phone.
     */
    public static function money(float $amount): string
    {
        $abs = abs($amount);

        if ($abs >= 10000000) {
            return 'Tk ' . CementSheetReportData::num(round($amount / 10000000, 2)) . ' cr';
        }

        if ($abs >= 100000) {
            return 'Tk ' . CementSheetReportData::num(round($amount / 100000, 2)) . ' lakh';
        }

        return 'Tk ' . number_format($amount);
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
