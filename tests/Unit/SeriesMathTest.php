<?php

namespace Tests\Unit;

use App\Support\SeriesMath;
use PHPUnit\Framework\TestCase;

/** The arithmetic behind the assistant's answers, on series worked out by hand. */
class SeriesMathTest extends TestCase
{
    /**
     * One reading an hour from the top of an hour.
     *
     * @param  callable(int): float  $value
     * @return list<array{0: int, 1: float}>
     */
    private function hourly(int $hours, callable $value): array
    {
        return array_map(fn (int $hour) => [1_800_000_000 + $hour * 3600, (float) $value($hour)], range(0, $hours - 1));
    }

    public function test_a_steady_climb_is_measured_per_day(): void
    {
        $summary = SeriesMath::summary($this->hourly(49, fn (int $hour) => 90 + $hour * 0.05));

        $this->assertEqualsWithDelta(1.2, $summary['per_day'], 1e-6);
        $this->assertEqualsWithDelta(2.4, $summary['change'], 1e-6);
        $this->assertSame(90.0, $summary['min']);
        $this->assertSame(1_800_000_000, $summary['min_at']);
        $this->assertEqualsWithDelta(92.4, $summary['max'], 1e-6);
        $this->assertNull(SeriesMath::summary([]));
    }

    public function test_dense_days_do_not_outweigh_sparse_ones(): void
    {
        // A day of zeros once an hour, then a day of tens every fifteen minutes.
        $points = $this->hourly(24, fn () => 0);
        for ($i = 0; $i < 96; $i++) {
            $points[] = [1_800_000_000 + 24 * 3600 + $i * 900, 10.0];
        }

        $this->assertEqualsWithDelta(5.0, SeriesMath::summary($points)['mean'], 1e-6);
    }

    public function test_a_delay_is_found_and_not_invented(): void
    {
        $storm = fn (int $hour) => sin($hour / 5) + sin($hour / 13);
        $driver = $this->hourly(240, $storm);

        $late = SeriesMath::correlate($this->hourly(240, fn (int $hour) => 3 + 2 * $storm($hour - 6)), $driver);
        // The shortest delay that fits as well, so it may stop an hour early.
        $this->assertEqualsWithDelta(6, $late['lag'], 1);
        $this->assertGreaterThan(0.97, $late['r']);
        $this->assertEqualsWithDelta(2.0, $late['slope'], 0.1);

        // A slow driver is almost as good at every short lag; none is claimed.
        $slow = fn (int $hour) => sin($hour / 90);
        $this->assertSame(0, SeriesMath::correlate($this->hourly(240, $slow), $this->hourly(240, $slow))['lag']);

        $this->assertNull(SeriesMath::correlate($this->hourly(10, $storm), $driver), 'ten hours are not a relation');
        $this->assertNull(SeriesMath::correlate($driver, $this->hourly(240, fn () => 5)), 'nothing follows a constant');
    }

    public function test_rain_adds_up_without_counting_a_gap(): void
    {
        $this->assertEqualsWithDelta(12.0, SeriesMath::integral($this->hourly(6, fn () => 2)), 1e-6);

        // The logger was away for a day: the last reading did not rain on.
        $points = [[1_800_000_000, 2.0], [1_800_000_000 + 86_400, 0.0]];
        $this->assertEqualsWithDelta(3.0, SeriesMath::integral($points), 1e-6);
    }

    public function test_a_drawing_keeps_the_peak_and_an_even_spacing(): void
    {
        $points = $this->hourly(24 * 27, fn (int $hour) => $hour === 401 ? 99 : 10);
        for ($i = 0; $i < 288; $i++) {
            $points[] = [1_800_000_000 + 27 * 86_400 + $i * 900, 10.0];
        }

        $thin = SeriesMath::thin($points, 200);

        $this->assertLessThanOrEqual(201, count($thin));
        $this->assertSame(99.0, max(array_column($thin, 1)));

        // The dense days at the end are not drawn four times as thick.
        $recent = array_filter($thin, fn (array $point) => $point[0] >= 1_800_000_000 + 27 * 86_400);
        $this->assertLessThan(25, count($recent));
    }
}
