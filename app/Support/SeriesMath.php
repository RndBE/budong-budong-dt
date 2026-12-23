<?php

namespace App\Support;

/**
 * Arithmetic over a series of readings.
 *
 * A series is a list of `[unix seconds, value]` pairs in time order. Everything
 * here is a pure function, so the analysis behind an answer can be checked
 * without a database and cannot quietly depend on one.
 */
final class SeriesMath
{
    /** Fewer overlapping hours than this is not a relation, it is a coincidence. */
    private const MIN_PAIRS = 24;

    /**
     * @param  list<array{0: int, 1: float}>  $points
     * @return array<string, float|int|null>|null
     */
    public static function summary(array $points): ?array
    {
        if ($points === []) {
            return null;
        }

        $values = array_column($points, 1);
        $low = array_search(min($values), $values, true);
        $high = array_search(max($values), $values, true);
        $end = count($points) - 1;

        /*
        | Older history is hourly and the last days are every 15 minutes, so a
        | plain mean would count the recent days four times over.
        */
        $hourly = self::hourly($points);
        $mean = array_sum($hourly) / count($hourly);

        return [
            'count' => count($points),
            'min' => $values[$low],
            'min_at' => $points[$low][0],
            'max' => $values[$high],
            'max_at' => $points[$high][0],
            'mean' => $mean,
            'spread' => sqrt(array_sum(array_map(fn (float $v) => ($v - $mean) ** 2, $hourly)) / count($hourly)),
            'first' => $values[0],
            'first_at' => $points[0][0],
            'last' => $values[$end],
            'last_at' => $points[$end][0],
            'change' => $values[$end] - $values[0],
            'per_day' => self::perDay($points),
        ];
    }

    /**
     * Mean per clock hour, keyed by hours since the epoch.
     *
     * @param  list<array{0: int, 1: float}>  $points
     * @return array<int, float>
     */
    public static function hourly(array $points): array
    {
        $sum = [];
        $count = [];

        foreach ($points as [$at, $value]) {
            $hour = intdiv($at, 3600);
            $sum[$hour] = ($sum[$hour] ?? 0.0) + $value;
            $count[$hour] = ($count[$hour] ?? 0) + 1;
        }

        $mean = [];
        foreach ($sum as $hour => $total) {
            $mean[$hour] = $total / $count[$hour];
        }

        return $mean;
    }

    /**
     * Least-squares trend in units per day; null on fewer than three hours.
     *
     * @param  list<array{0: int, 1: float}>  $points
     */
    public static function perDay(array $points): ?float
    {
        $pairs = [];
        foreach (self::hourly($points) as $hour => $value) {
            $pairs[] = [(float) $hour, $value];
        }

        $fit = self::fit($pairs, 3);

        return $fit === null ? null : $fit['slope'] * 24;
    }

    /**
     * How closely one series follows another, and how many hours behind.
     *
     * @param  list<array{0: int, 1: float}>  $target
     * @param  list<array{0: int, 1: float}>  $driver
     * @return array{r: float, slope: float, intercept: float, n: int, lag: int}|null
     */
    public static function correlate(array $target, array $driver, int $maxLag = 24): ?array
    {
        $follows = self::hourly($target);
        $leads = self::hourly($driver);
        $best = null;

        for ($lag = 0; $lag <= $maxLag; $lag++) {
            $pairs = [];

            foreach ($follows as $hour => $value) {
                if (isset($leads[$hour - $lag])) {
                    $pairs[] = [$leads[$hour - $lag], $value];
                }
            }

            $fit = self::fit($pairs, self::MIN_PAIRS);

            // A longer delay has to earn its place: neighbouring lags differ
            // by noise, and quoting 7 hours for a relation that is just as
            // good at 0 would be inventing a delay.
            if ($fit !== null && ($best === null || abs($fit['r']) > abs($best['r']) + 0.02)) {
                $best = $fit + ['lag' => $lag];
            }
        }

        return $best;
    }

    /**
     * Straight-line fit of `[x, y]` pairs; null when there is nothing to fit.
     *
     * @param  list<array{0: float, 1: float}>  $pairs
     * @return array{r: float, slope: float, intercept: float, n: int}|null
     */
    public static function fit(array $pairs, int $minimum = 3): ?array
    {
        $n = count($pairs);

        if ($n < $minimum) {
            return null;
        }

        $meanX = array_sum(array_column($pairs, 0)) / $n;
        $meanY = array_sum(array_column($pairs, 1)) / $n;
        $xx = $yy = $xy = 0.0;

        foreach ($pairs as [$x, $y]) {
            $xx += ($x - $meanX) ** 2;
            $yy += ($y - $meanY) ** 2;
            $xy += ($x - $meanX) * ($y - $meanY);
        }

        if ($xx < 1e-12) {
            return null;
        }

        $slope = $xy / $xx;

        return [
            'r' => $yy < 1e-12 ? 0.0 : $xy / sqrt($xx * $yy),
            'slope' => $slope,
            'intercept' => $meanY - $slope * $meanX,
            'n' => $n,
        ];
    }

    /**
     * Area under the series in value-hours, so mm/hour comes out as mm.
     *
     * A gap longer than `$maxGap` hours is missing data, not a reading that
     * lasted all night.
     *
     * @param  list<array{0: int, 1: float}>  $points
     */
    public static function integral(array $points, float $maxGap = 1.5): float
    {
        $total = 0.0;
        $end = count($points) - 1;

        foreach ($points as $index => [$at, $value]) {
            $span = match (true) {
                $index < $end => ($points[$index + 1][0] - $at) / 3600,
                $index > 0 => ($at - $points[$index - 1][0]) / 3600,
                default => 0.0,
            };

            $total += $value * min($maxGap, $span);
        }

        return $total;
    }

    /**
     * A series for drawing: at most `$limit` points, evenly spread in time.
     *
     * One point per slice of time rather than every nth, because the last days
     * are stored four times as densely and came out as a solid block at the end
     * of every bar chart. Of each slice the reading furthest from the average
     * is the one kept, so a peak quoted in the answer is on the picture too.
     *
     * @param  list<array{0: int, 1: float}>  $points
     * @return list<array{0: int, 1: float}>
     */
    public static function thin(array $points, int $limit): array
    {
        if (count($points) < 3) {
            return $points;
        }

        $start = $points[0][0];
        $slice = max(1, (int) ceil((end($points)[0] - $start) / $limit));
        $mean = array_sum(array_column($points, 1)) / count($points);
        $kept = [];

        foreach ($points as $point) {
            $at = intdiv($point[0] - $start, $slice);

            if (! isset($kept[$at]) || abs($point[1] - $mean) > abs($kept[$at][1] - $mean)) {
                $kept[$at] = $point;
            }
        }

        return array_values($kept);
    }
}
