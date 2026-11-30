<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of MarketForecast.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Market\MarketForecast.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetMarketForecast by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to MarketForecast, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Forecasting for the market share panel.
 *
 * Several small, well-understood models are fitted to one monthly
 * series, each is scored by forecasting the last few months it had
 * not seen (rolling-origin back-test), and the most accurate one
 * makes the forecast. Nothing is a black box: the result names the
 * model, its back-test error (MAPE) and the band around it.
 *
 *   linear   least-squares trend line
 *   holt     Holt's damped trend exponential smoothing
 *   ses      simple exponential smoothing (level only)
 *   ma3      three-month moving average -- the steady choice for a
 *            series that jumps about, like MS rod deliveries
 *   seasonal last year's same month x this year's growth rate
 *            (needs 13+ months)
 *   hw       Holt-Winters additive seasonality (needs 24+ months)
 *
 * The series must be contiguous months, oldest first.
 */
final class CementSheetMarketForecast
{
    /**
     * @param list<float> $y  contiguous monthly values, oldest first
     * @param int $h          months to forecast
     * @return array{model:string,label:string,mape:?float,forecast:list<float>,lo:list<float>,hi:list<float>,
     *               fitted:list<?float>,candidates:array<string,?float>,points:int}
     */
    public static function forecast(array $y, int $h): array
    {
        $y = array_values(array_map('floatval', $y));
        $n = count($y);

        if ($n === 0 || $h < 1) {
            return self::empty($n);
        }

        /* Too short to test anything: carry the average forward. */
        if ($n < 4) {
            $avg = array_sum($y) / $n;
            $sd  = self::sd($y);
            return self::pack('mean', array_fill(0, $h, $avg), $sd, null, [], $n, array_fill(0, $n, $avg));
        }

        $models = ['linear', 'holt', 'ses', 'ma3'];
        if ($n >= 15) $models[] = 'seasonal';
        if ($n >= 24) $models[] = 'hw';

        /* Back-test: forecast each of the last $b months from the months before it. */
        $b = max(1, min(4, $n - 4));
        $scores = [];
        $errors = [];
        foreach ($models as $m) {
            $ape = [];
            $err = [];
            for ($k = $n - $b; $k < $n; $k++) {
                $f = self::run($m, array_slice($y, 0, $k), 1);
                if ($f === null) { $ape = null; break; }
                $err[] = $y[$k] - $f[0];
                if (abs($y[$k]) > 1e-9) $ape[] = abs(($y[$k] - $f[0]) / $y[$k]);
            }
            $scores[$m] = $ape ? array_sum($ape) / count($ape) : null;
            $errors[$m] = $err;
        }

        /* A blend of the two best often beats either: tested the same way. */
        $ranked = array_keys(array_filter($scores, static fn($v) => $v !== null));
        usort($ranked, static fn($p, $q) => $scores[$p] <=> $scores[$q]);
        if (count($ranked) >= 2) {
            [$m1, $m2] = [$ranked[0], $ranked[1]];
            $ape = []; $err = [];
            for ($k = $n - $b; $k < $n; $k++) {
                $f1 = self::run($m1, array_slice($y, 0, $k), 1);
                $f2 = self::run($m2, array_slice($y, 0, $k), 1);
                $f = ($f1[0] + $f2[0]) / 2;
                $err[] = $y[$k] - $f;
                if (abs($y[$k]) > 1e-9) $ape[] = abs(($y[$k] - $f) / $y[$k]);
            }
            $scores['blend'] = $ape ? array_sum($ape) / count($ape) : null;
            $errors['blend'] = $err;
            self::$blend = [$m1, $m2];
        }

        /* Lowest error wins; a simpler model wins a near tie (within 1 point). */
        $order = ['ma3', 'ses', 'linear', 'holt', 'seasonal', 'hw', 'blend'];
        $best = null;
        foreach ($order as $m) {
            if (!array_key_exists($m, $scores) || $scores[$m] === null) continue;
            if ($best === null || $scores[$m] < $scores[$best] - 0.01) $best = $m;
        }
        $best = $best ?? 'linear';

        $fc = self::run($best, $y, $h) ?? array_fill(0, $h, end($y));

        /* The band: the model's own back-test misses, widening with the horizon. */
        $sd = self::rms($errors[$best] ?? []) ?: self::sd($y) * 0.5;

        $label = $best === 'blend'
            ? 'Blend: ' . (self::LABELS[self::$blend[0]] ?? '') . ' + ' . (self::LABELS[self::$blend[1]] ?? '')
            : null;
        $out = self::pack($best, $fc, $sd, $scores[$best], $scores, $n, self::fitted($best, $y));
        if ($label) $out['label'] = $label;
        return $out;
    }

    /** Least-squares line through a series: slope per month, intercept, R². */
    public static function trend(array $y): array
    {
        $y = array_values(array_map('floatval', $y));
        $n = count($y);
        if ($n < 2) {
            return ['slope' => 0.0, 'intercept' => $n ? $y[0] : 0.0, 'r2' => null, 'line' => $y];
        }
        [$a, $b] = self::ols($y);
        $mean = array_sum($y) / $n;
        $ssTot = 0.0; $ssRes = 0.0; $line = [];
        foreach ($y as $t => $v) {
            $fit = $a + $b * $t;
            $line[] = $fit;
            $ssTot += ($v - $mean) ** 2;
            $ssRes += ($v - $fit) ** 2;
        }
        return ['slope' => $b, 'intercept' => $a, 'r2' => $ssTot > 0 ? 1 - $ssRes / $ssTot : null, 'line' => $line];
    }

    /** Centred-on-the-past moving average; null until the window is full. */
    public static function movingAverage(array $y, int $w = 3): array
    {
        $out = [];
        $y = array_values($y);
        foreach ($y as $i => $v) {
            $out[] = $i + 1 >= $w ? array_sum(array_slice($y, $i - $w + 1, $w)) / $w : null;
        }
        return $out;
    }

    /** Coefficient of variation: how jumpy a series is, as a share of its mean. */
    public static function volatility(array $y): ?float
    {
        $y = array_values(array_filter($y, static fn($v) => $v !== null));
        if (count($y) < 3) return null;
        $mean = array_sum($y) / count($y);
        return $mean > 0 ? self::sd($y) / $mean : null;
    }

    /* ============================================================
       MODELS
    ============================================================ */

    /** @return list<float>|null */
    /** The two models the blend averages, set by forecast(). */
    private static array $blend = ['linear', 'ma3'];

    private static function run(string $model, array $y, int $h): ?array
    {
        $n = count($y);
        if ($model === 'blend') {
            $a = self::run(self::$blend[0], $y, $h);
            $b = self::run(self::$blend[1], $y, $h);
            if ($a === null || $b === null) return $a ?? $b;
            return array_map(static fn($p, $q) => ($p + $q) / 2, $a, $b);
        }
        if ($n < 2) return $n ? array_fill(0, $h, $y[0]) : null;

        switch ($model) {
            case 'linear':
                [$a, $b] = self::ols($y);
                $out = [];
                for ($i = 1; $i <= $h; $i++) $out[] = max(0.0, $a + $b * ($n - 1 + $i));
                return $out;

            case 'ses':
                [$level] = self::bestSes($y);
                return array_fill(0, $h, max(0.0, $level));

            case 'holt':
                [$level, $trend, $phi] = self::bestHolt($y);
                $out = [];
                $damp = 0.0;
                for ($i = 1; $i <= $h; $i++) {
                    $damp += $phi ** $i;
                    $out[] = max(0.0, $level + $damp * $trend);
                }
                return $out;

            case 'ma3':
                $w = min(3, $n);
                $avg = array_sum(array_slice($y, -$w)) / $w;
                return array_fill(0, $h, max(0.0, $avg));

            case 'seasonal':
                if ($n < 15) return null;
                /* Growth of the last three months over the same months a year before. */
                $now = array_sum(array_slice($y, -3));
                $then = 0.0;
                for ($i = 1; $i <= 3; $i++) $then += $y[$n - $i - 12];
                $g = $then > 0 ? $now / $then : 1.0;
                $g = max(0.5, min(2.0, $g));
                $out = [];
                $ext = $y;
                for ($i = 1; $i <= $h; $i++) {
                    $base = $ext[count($ext) - 12];
                    $v = max(0.0, $base * $g);
                    $out[] = $v;
                    $ext[] = $v;
                }
                return $out;

            case 'hw':
                return $n >= 24 ? self::holtWinters($y, $h) : null;
        }

        return null;
    }

    /** One-step in-sample fit, for the chart's "model fit" line. */
    private static function fitted(string $model, array $y): array
    {
        $out = [];
        $n = count($y);
        for ($k = 0; $k < $n; $k++) {
            if ($k < 3) { $out[] = null; continue; }
            $f = self::run($model, array_slice($y, 0, $k), 1);
            $out[] = $f ? $f[0] : null;
        }
        return $out;
    }

    private static function ols(array $y): array
    {
        $n = count($y);
        $sx = $sy = $sxy = $sxx = 0.0;
        foreach ($y as $t => $v) {
            $sx += $t; $sy += $v; $sxy += $t * $v; $sxx += $t * $t;
        }
        $den = $n * $sxx - $sx * $sx;
        $b = $den != 0 ? ($n * $sxy - $sx * $sy) / $den : 0.0;
        $a = ($sy - $b * $sx) / $n;
        return [$a, $b];
    }

    /** @return array{0:float,1:float} level, alpha */
    private static function bestSes(array $y): array
    {
        $best = [$y[count($y) - 1], 0.5, INF];
        foreach ([0.1, 0.2, 0.3, 0.4, 0.5, 0.6, 0.7, 0.8, 0.9] as $a) {
            $l = $y[0]; $sse = 0.0;
            for ($t = 1, $n = count($y); $t < $n; $t++) {
                $sse += ($y[$t] - $l) ** 2;
                $l = $a * $y[$t] + (1 - $a) * $l;
            }
            if ($sse < $best[2]) $best = [$l, $a, $sse];
        }
        return [$best[0], $best[1]];
    }

    /** @return array{0:float,1:float,2:float} level, trend, phi */
    private static function bestHolt(array $y): array
    {
        $n = count($y);
        $phi = 0.9;
        $best = [$y[$n - 1], 0.0, $phi, INF];
        foreach ([0.2, 0.4, 0.6, 0.8] as $a) {
            foreach ([0.05, 0.1, 0.2, 0.3] as $b) {
                $l = $y[0];
                $tr = $y[1] - $y[0];
                $sse = 0.0;
                for ($t = 1; $t < $n; $t++) {
                    $pred = $l + $phi * $tr;
                    $sse += ($y[$t] - $pred) ** 2;
                    $lPrev = $l;
                    $l = $a * $y[$t] + (1 - $a) * ($lPrev + $phi * $tr);
                    $tr = $b * ($l - $lPrev) + (1 - $b) * $phi * $tr;
                }
                if ($sse < $best[3]) $best = [$l, $tr, $phi, $sse];
            }
        }
        return [$best[0], $best[1], $best[2]];
    }

    private static function holtWinters(array $y, int $h, int $p = 12): array
    {
        $n = count($y);
        $bestSse = INF;
        $bestOut = null;
        foreach ([0.2, 0.4, 0.6] as $a) {
            foreach ([0.05, 0.15] as $b) {
                foreach ([0.1, 0.3] as $g) {
                    $l = array_sum(array_slice($y, 0, $p)) / $p;
                    $tr = (array_sum(array_slice($y, $p, $p)) - array_sum(array_slice($y, 0, $p))) / ($p * $p);
                    $s = [];
                    for ($i = 0; $i < $p; $i++) $s[$i] = $y[$i] - $l;
                    $sse = 0.0;
                    for ($t = $p; $t < $n; $t++) {
                        $pred = $l + $tr + $s[$t % $p];
                        $sse += ($y[$t] - $pred) ** 2;
                        $lPrev = $l;
                        $l = $a * ($y[$t] - $s[$t % $p]) + (1 - $a) * ($l + $tr);
                        $tr = $b * ($l - $lPrev) + (1 - $b) * $tr;
                        $s[$t % $p] = $g * ($y[$t] - $l) + (1 - $g) * $s[$t % $p];
                    }
                    if ($sse < $bestSse) {
                        $bestSse = $sse;
                        $out = [];
                        for ($i = 1; $i <= $h; $i++) $out[] = max(0.0, $l + $i * $tr + $s[($n - 1 + $i) % $p]);
                        $bestOut = $out;
                    }
                }
            }
        }
        return $bestOut ?? array_fill(0, $h, end($y));
    }

    /* ============================================================
       HELPERS
    ============================================================ */

    private const LABELS = [
        'linear'   => 'Trend line (least squares)',
        'holt'     => 'Holt damped trend',
        'ses'      => 'Exponential smoothing',
        'ma3'      => '3-month moving average',
        'seasonal' => 'Last year\'s pattern x current growth',
        'hw'       => 'Holt-Winters seasonal',
        'mean'     => 'Average (too few months to test)',
        'blend'    => 'Blend of the two best models',
    ];

    private static function pack(string $model, array $fc, float $sd, ?float $mape, array $scores, int $n, array $fitted): array
    {
        $lo = $hi = [];
        foreach ($fc as $i => $v) {
            $w = 1.28 * $sd * sqrt($i + 1);
            $lo[] = max(0.0, $v - $w);
            $hi[] = $v + $w;
        }
        return [
            'model' => $model, 'label' => self::LABELS[$model] ?? $model, 'mape' => $mape,
            'forecast' => array_values($fc), 'lo' => $lo, 'hi' => $hi, 'fitted' => $fitted,
            'candidates' => $scores, 'points' => $n,
        ];
    }

    private static function empty(int $n): array
    {
        return ['model' => 'none', 'label' => 'No data', 'mape' => null, 'forecast' => [], 'lo' => [], 'hi' => [],
                'fitted' => [], 'candidates' => [], 'points' => $n];
    }

    private static function sd(array $y): float
    {
        $n = count($y);
        if ($n < 2) return 0.0;
        $m = array_sum($y) / $n;
        $s = 0.0;
        foreach ($y as $v) $s += ($v - $m) ** 2;
        return sqrt($s / ($n - 1));
    }

    private static function rms(array $e): float
    {
        if (!$e) return 0.0;
        $s = 0.0;
        foreach ($e as $v) $s += $v * $v;
        return sqrt($s / count($e));
    }
}
