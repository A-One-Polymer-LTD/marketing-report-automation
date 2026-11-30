<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of RoiMath.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Roi\RoiMath.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetRoiMath by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to RoiMath, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */
/**
 * Pure calculation rules, shared by the customer-cohort ROI, the territory
 * ROI and the Sales Data page. All date ranges are half-open [from, to).
 *
 * Nothing here touches the database, so every figure on screen can be
 * reproduced from the numbers in its evidence table.
 */
final class CementSheetRoiMath
{
    /** ±5% change in the 3-month average is reported as "Same". */
    public const SAME_BAND = 0.05;
    /** A fitted monthly slope within ±2% of the average month is "Flat". */
    public const TREND_BAND = 0.02;

    /**
     * Smallest baseline a percentage may be divided by: Tk 1 lakh a month.
     *
     * A percentage is only information when its denominator is. Muktagacha's
     * three baseline months held Tk 53,445 between them, so a normal quarter
     * afterwards read as +2463.6% -- arithmetically right, and it told nobody
     * anything except that the baseline was empty. Worse, it then dominated
     * the uplift chart, the ranking and the portfolio average.
     *
     * Below this floor the change is reported in Taka and the percentage is
     * withheld, rather than printed as though it meant something.
     */
    public const MIN_BASE_MONTH = 100000.0;

    /** Floor for a window of n full months. */
    public static function floor(int $months): float
    {
        return self::MIN_BASE_MONTH * max(1, $months);
    }

    /** Is this baseline big enough to divide by? */
    public static function material(?float $base, int $months = 3): bool
    {
        return $base !== null && $base >= self::floor($months);
    }

    /**
     * A percentage with the honesty of its denominator attached.
     *
     * pct is null either because a side is missing or because the baseline is
     * under the floor; the two cases are told apart by 'material', and
     * 'change' always carries the Taka difference when both sides are loaded.
     */
    public static function change(?float $after, ?float $before, int $months = 3): array
    {
        $material = self::material($before, $months);
        return [
            'change' => $after === null || $before === null ? null : $after - $before,
            'pct' => $material ? self::uplift($after, $before) : null,
            'material' => $material,
            'floor' => self::floor($months),
        ];
    }

    public static function date(string $s): DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        if (!$d || $d->format('Y-m-d') !== $s) throw new InvalidArgumentException('Invalid date: '.$s);
        return $d;
    }

    /**
     * Measurement windows around an executed date.
     * The event month is excluded from the full-month averages unless the
     * program ran on day one, in which case the event month is post month 1.
     */
    public static function windows(string $date): array
    {
        $d = self::date($date); $month = $d->modify('first day of this month');
        $post = $d->format('d') === '01' ? $month : $month->modify('+1 month');
        $pre = $month->modify('-3 months');
        $fmt = static fn($a,$b) => [$a->format('Y-m-d'),$b->format('Y-m-d')];
        return [
            'pre30'=>$fmt($d->modify('-30 days'),$d),
            'post30'=>$fmt($d,$d->modify('+30 days')),
            'pre3'=>$fmt($pre,$month),
            'post3'=>$fmt($post,$post->modify('+3 months')),
            /* The same post months a year earlier: the seasonality check. */
            'prior_year'=>$fmt($post->modify('-1 year'),$post->modify('+3 months')->modify('-1 year')),
            /*
             * The same BASELINE months a year earlier.
             *
             * Without this side, last year is only a level comparison, and
             * every taka of growth gets credited to the program. With it,
             * last year's own before -> after change over the same calendar
             * months is known, and can be subtracted: what is left is the
             * part the program can actually claim.
             */
            'prior_year_pre'=>$fmt($pre->modify('-1 year'),$month->modify('-1 year')),
        ];
    }

    /** 'Y-m' keys for every month that starts inside [from, to). */
    public static function months(string $from, string $to): array
    {
        $out = [];
        for ($m = self::date($from)->modify('first day of this month'); $m->format('Y-m-d') < $to; $m = $m->modify('+1 month')) {
            if ($m->format('Y-m-d') >= $from) $out[] = $m->format('Y-m');
        }
        return $out;
    }

    /** Month key shifted by n months. */
    public static function shift(string $ym, int $n): string
    {
        return self::date($ym.'-01')->modify(($n >= 0 ? '+' : '').$n.' months')->format('Y-m');
    }

    public static function uplift(?float $after, ?float $before): ?float
    { return $after === null || $before === null || $before <= 0 ? null : ($after-$before)/$before; }

    public static function returns(?float $after, ?float $before, ?float $margin, ?float $cost): array
    {
        $inc = $after === null || $before === null ? null : $after-$before;
        return self::economics($inc, $margin, $cost);
    }

    /** Incremental sales -> GP, ROI and ROAS. Missing inputs stay null, never zero. */
    public static function economics(?float $inc, ?float $margin, ?float $cost): array
    {
        $gp = $inc === null || $margin === null ? null : $inc*$margin;
        return ['incremental_sales'=>$inc,'incremental_gp'=>$gp,
            'roi'=>$gp === null || $cost === null || $cost <= 0 ? null : ($gp-$cost)/$cost,
            'roas'=>$inc === null || $cost === null || $cost <= 0 ? null : $inc/$cost];
    }

    /**
     * Difference-in-differences on ratios: the territory's baseline is grown
     * by the control group's own change, and only the sales above that
     * expectation are counted as incremental.
     */
    public static function controlAdjusted(?float $pre, ?float $post, ?float $ctrlPre, ?float $ctrlPost): array
    {
        $ctrlUplift = self::uplift($ctrlPost, $ctrlPre);
        if ($pre === null || $post === null || $ctrlUplift === null) {
            return ['control_uplift'=>$ctrlUplift,'expected_post'=>null,'incremental_sales'=>null,'adjusted_uplift'=>null];
        }
        $expected = $pre * (1 + $ctrlUplift);
        return ['control_uplift'=>$ctrlUplift,'expected_post'=>$expected,'incremental_sales'=>$post-$expected,
            'adjusted_uplift'=>$pre > 0 ? ($post-$expected)/$pre : null];
    }

    /**
     * Year-on-year like-for-like: the growth the program can claim.
     *
     * The plain pre/post figure credits every extra taka to the program, even
     * though the same months a year earlier may have risen on their own. So
     * last year's own before -> after change over the SAME calendar months is
     * measured and subtracted:
     *
     *   expected post   = pre x (1 + last year's own change)
     *   incremental     = post - expected post
     *   adjusted uplift = this year's growth - last year's growth
     *
     * The two forms agree: (post - pre(1+l))/pre = post/pre - 1 - l.
     *
     * At 22% margin and the design's example this is the difference between
     * claiming +18.5% and claiming the part that was not simply last July.
     */
    public static function seasonal(?float $pre, ?float $post, ?float $lyPre, ?float $lyPost, int $months = 3): array
    {
        $own = self::material($lyPre, $months) ? self::uplift($lyPost, $lyPre) : null;
        $here = self::material($pre, $months) ? self::uplift($post, $pre) : null;
        $reliable = $own !== null && $pre !== null && $post !== null;
        return [
            'ly_pre' => $lyPre, 'ly_post' => $lyPost,
            'ly_uplift' => $own,
            'uplift' => $reliable && $here !== null ? $here - $own : null,
            'expected_post' => $reliable ? $pre * (1 + $own) : null,
            'incremental_sales' => $reliable ? $post - $pre * (1 + $own) : null,
            'reliable' => $reliable,
        ];
    }

    /** Plain-language direction of a change, for people who do not read signs. */
    public static function movement(?float $pct): string
    {
        if ($pct === null) return 'Not measurable';
        return $pct > self::SAME_BAND ? 'Growth' : ($pct < -self::SAME_BAND ? 'De-growth' : 'Flat');
    }

    /**
     * Least-squares line through a series. Keys are positions (so a gap keeps
     * its place on the time axis); null values are skipped.
     * pct = slope as a share of the average value: +0.03 = rising 3% a month.
     */
    public static function slope(array $values): array
    {
        $pts = [];
        $i = 0;
        foreach ($values as $v) { if ($v !== null) $pts[] = [$i, (float)$v]; $i++; }
        $n = count($pts);
        if ($n < 3) return ['slope'=>null,'pct'=>null,'mean'=>null,'r2'=>null,'points'=>$n,'direction'=>'Not enough data'];
        $sx = $sy = $sxx = $sxy = $syy = 0.0;
        foreach ($pts as [$x,$y]) { $sx += $x; $sy += $y; $sxx += $x*$x; $sxy += $x*$y; $syy += $y*$y; }
        $den = $n*$sxx - $sx*$sx;
        if ($den == 0.0) return ['slope'=>null,'pct'=>null,'mean'=>null,'r2'=>null,'points'=>$n,'direction'=>'Not enough data'];
        $b = ($n*$sxy - $sx*$sy) / $den;
        $mean = $sy / $n;
        $ssTot = $syy - $n*$mean*$mean;
        $a = $mean - $b*($sx/$n);
        $ssRes = 0.0;
        foreach ($pts as [$x,$y]) { $e = $y - ($a + $b*$x); $ssRes += $e*$e; }
        $pct = $mean > 0 ? $b/$mean : null;
        return ['slope'=>$b,'pct'=>$pct,'mean'=>$mean,'r2'=>$ssTot > 0 ? max(0.0, 1 - $ssRes/$ssTot) : null,
            'points'=>$n,'direction'=>self::direction($pct)];
    }

    public static function direction(?float $pct): string
    {
        if ($pct === null) return 'Not enough data';
        return $pct > self::TREND_BAND ? 'Rising' : ($pct < -self::TREND_BAND ? 'Falling' : 'Flat');
    }

    public static function verdict(?float $uplift): string
    {
        if ($uplift === null) return 'Not measurable';
        return $uplift > self::SAME_BAND ? 'Increasing' : ($uplift < -self::SAME_BAND ? 'Decreasing' : 'Same');
    }

    /** Period-on-period change for each point; null where either side is missing or the base is not positive. */
    public static function changes(array $values): array
    {
        $out = []; $prev = null; $first = true;
        foreach ($values as $v) {
            $out[] = $first ? null : self::uplift($v === null ? null : (float)$v, $prev === null ? null : (float)$prev);
            $prev = $v; $first = false;
        }
        return $out;
    }

    /** Trailing moving average; null until `window` consecutive loaded points exist. */
    public static function moving(array $values, int $window = 3): array
    {
        $out = []; $buf = [];
        foreach ($values as $v) {
            $buf[] = $v;
            if (count($buf) > $window) array_shift($buf);
            $out[] = count($buf) === $window && !in_array(null, $buf, true) ? array_sum($buf)/$window : null;
        }
        return $out;
    }
}