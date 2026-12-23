<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\SensorReading;
use App\Models\SensorStation;
use App\Services\Telemetry\ReadingSimulator;
use Carbon\CarbonImmutable;
use Database\Seeders\DamSeeder;
use Database\Seeders\StationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The simulated dam has to behave like one: somebody who knows dams will ask
 * the assistant about it, and the assistant will look.
 */
class ReadingSimulatorTest extends TestCase
{
    use RefreshDatabase;

    private ReadingSimulator $simulator;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-12-23 11:30', 'Asia/Makassar');
        $this->travelTo($this->now);
        $this->simulator = app(ReadingSimulator::class);
    }

    /** @return list<float> one value an hour, oldest first */
    private function month(string $code, string $key): array
    {
        $station = SensorStation::query()->where('code', $code)->with('metrics', 'dam')->firstOrFail();
        $metric = $station->metrics->firstWhere('key', $key);

        return array_map(
            fn (int $back) => $this->simulator->value($station, $metric, $this->now->subHours($back)->utc()),
            range(720, 0),
        );
    }

    public function test_the_sun_stands_over_the_dam_and_not_over_greenwich(): void
    {
        $this->seed([DamSeeder::class, StationSeeder::class]);
        $light = $this->month('awr-01', 'solar_radiation');

        // The last hour of the month is 11.30 here; twelve hours before it, night.
        $this->assertGreaterThan(300, $light[720]);
        $this->assertLessThan(15, $light[708]);
    }

    public function test_a_reservoir_does_not_empty_in_an_hour(): void
    {
        $this->seed([DamSeeder::class, StationSeeder::class]);
        $steps = fn (array $values) => max(array_map(fn (float $a, float $b) => abs($b - $a), array_slice($values, 0, -1), array_slice($values, 1)));

        // 281 ha a tenth of a metre deep is eighty cubic metres a second.
        $this->assertLessThan(0.10, $steps($this->month('awlr-hulu', 'water_level')));
        $this->assertLessThan(2.0, $steps($this->month('avwr-01', 'pore_pressure')));
        // The river is allowed to.
        $this->assertGreaterThan(5.0, $steps($this->month('awlr-hulu', 'inflow')));
    }

    public function test_one_quantity_measured_twice_agrees_with_itself(): void
    {
        $this->seed([DamSeeder::class, StationSeeder::class]);

        $this->assertSame($this->month('awlr-hulu', 'water_level'), $this->month('awgc-01', 'pool_level'));

        // A metre of water more is 9.81 kPa more, whichever way it is reported.
        $pressure = $this->month('avwr-01', 'pore_pressure');
        $column = $this->month('avwr-01', 'water_column');
        $this->assertEqualsWithDelta(9.81 * ($column[720] - $column[300]), $pressure[720] - $pressure[300], 0.01);

        // The hoists say open while the leaves are open.
        $this->assertSame([2.0], array_values(array_unique($this->month('awgc-01', 'gate_status'))));
        $this->assertGreaterThan(0.5, min($this->month('awgc-01', 'gate_opening')));
    }

    public function test_every_seeded_warning_can_be_found_in_the_readings(): void
    {
        $this->seed();

        $alerts = Alert::query()->get();
        $this->assertGreaterThan(3, $alerts->count());

        foreach ($alerts as $alert) {
            $this->assertTrue($alert->triggered_at->lessThanOrEqualTo(now()), $alert->title);
            $this->assertTrue(SensorReading::query()
                ->where('sensor_station_id', $alert->sensor_station_id)
                ->where('metric_key', $alert->metric_key)
                ->where('value', '>=', $alert->threshold)
                ->whereBetween('recorded_at', [$alert->triggered_at, $alert->resolved_at ?? now()])
                ->exists(), $alert->title);
        }
    }
}
