<?php

namespace App\Services\Assistant;

use App\Models\Dam;
use App\Models\SensorMetric;
use App\Models\SensorStation;
use App\Services\MonitoringService;
use App\Services\Telemetry\TelemetryProvider;
use App\Support\SeriesMath;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The dam's instruments as the assistant looks them up: by code, by name, or by
 * whatever somebody typed.
 *
 * Reads go through `TelemetryProvider` like everything else on screen, so an
 * answer and the dashboard cannot disagree, and pointing the app at a real
 * logger API moves the assistant with it. One instance serves one question;
 * what it has read is kept, because an answer asks for the same series several
 * times over.
 */
class Instruments
{
    /** The logger's own channels, which every station carries. */
    public const LOGGER = ['logger_battery', 'logger_temperature', 'logger_humidity'];

    private ?Collection $stations = null;

    private ?array $latest = null;

    /** @var array<int, ?CarbonImmutable>|null when each station was last heard, by id */
    private ?array $heard = null;

    /** @var array<string, list<array{0: int, 1: float}>> */
    private array $series = [];

    /** Hours of silence after which a logger that posts every quarter is not late but gone. */
    private const GONE = 2;

    public function __construct(
        private readonly MonitoringService $monitoring,
        private readonly TelemetryProvider $telemetry,
    ) {}

    public function dam(): Dam
    {
        return $this->monitoring->dam();
    }

    /** Now, on the dam's own clock. */
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->dam()->timezone);
    }

    public function local(int|CarbonInterface $moment): CarbonImmutable
    {
        return ($moment instanceof CarbonInterface
            ? CarbonImmutable::instance($moment)
            : CarbonImmutable::createFromTimestamp($moment)
        )->setTimezone($this->dam()->timezone);
    }

    /** @return Collection<int, SensorStation> */
    public function stations(): Collection
    {
        return $this->stations ??= $this->monitoring->stationsWithMetrics();
    }

    /**
     * Exact code or name first, then part of a name that only one station has:
     * "awlr" is three gauges, and guessing one answers about the wrong water.
     */
    public function station(string $reference): ?SensorStation
    {
        $wanted = $this->plain($reference);

        if ($wanted === '') {
            return null;
        }

        $names = fn (SensorStation $station) => array_map(
            $this->plain(...),
            [$station->code, $station->name, (string) $station->short_name],
        );

        $partly = $this->stations()->filter(fn (SensorStation $station) => array_filter(
            $names($station),
            fn (string $name) => $name !== '' && str_contains($name, $wanted),
        ) !== []);

        return $this->stations()->first(fn (SensorStation $station) => in_array($wanted, $names($station), true))
            ?? ($partly->count() === 1 ? $partly->first() : null);
    }

    public function metric(SensorStation $station, string $reference): ?SensorMetric
    {
        $wanted = $this->plain($reference);

        return $station->metrics->first(fn (SensorMetric $metric) => $this->plain($metric->key) === $wanted
                || $this->plain($metric->label) === $wanted)
            ?? ($wanted === '' ? null : $station->metrics->first(
                fn (SensorMetric $metric) => str_contains($this->plain($metric->key.' '.$metric->label), $wanted),
            ));
    }

    /**
     * `awlr-hulu.water_level`, or a station on its own for its main parameter.
     *
     * @return array{0: SensorStation, 1: SensorMetric}|null
     */
    public function resolve(string $reference): ?array
    {
        [$code, $key] = array_pad(preg_split('/[.:\/]/', trim($reference), 2) ?: [], 2, null);
        $station = $this->station((string) $code);

        if ($station === null) {
            return null;
        }

        $metric = $key === null || trim($key) === ''
            ? ($station->metrics->firstWhere('is_primary', true) ?? $station->metrics->first())
            : $this->metric($station, $key);

        return $metric === null ? null : [$station, $metric];
    }

    /**
     * The newest reading of one parameter.
     *
     * @return array{value: ?float, at: ?CarbonImmutable, status: string, display: string}
     */
    public function reading(SensorStation $station, SensorMetric $metric): array
    {
        $found = $this->latest()[$station->id][$metric->key] ?? null;
        $value = $found === null ? null : (float) $found['value'];

        return [
            'value' => $value,
            'at' => $found === null ? null : $this->local($found['recorded_at']),
            'status' => $this->online($station) ? $metric->statusFor($value) : 'offline',
            'display' => $value === null ? '—' : $this->format($value, $metric),
        ];
    }

    private function latest(): array
    {
        return $this->latest ??= $this->telemetry->latestForStations($this->stations());
    }

    /** When this station last said anything. */
    public function heard(SensorStation $station): ?CarbonImmutable
    {
        $this->heard ??= array_map(
            fn (array $readings) => ($last = max([null, ...array_column($readings, 'recorded_at')])) === null ? null : $this->local($last),
            $this->latest(),
        );

        return $this->heard[$station->id] ?? null;
    }

    /**
     * The moment every "sekarang" is about: the middle one of the stations'
     * last readings.
     *
     * Not the newest. One gate that was just moved, or one logger with its
     * clock set wrong, would make every other station look late.
     */
    public function asOf(): ?CarbonImmutable
    {
        $heard = $this->stations()->map($this->heard(...))->filter()->sort()->values();

        return $heard->get(intdiv($heard->count(), 2));
    }

    /**
     * Is this station still talking?
     *
     * Nothing else in the app takes a station offline when its logger goes
     * quiet, so its last figure stood there as "normal" for as long as nobody
     * looked at the date. It is held against the other stations rather than the
     * clock: when most of them stopped together it is the feed that failed, and
     * `silence()` says that instead.
     */
    public function online(SensorStation $station): bool
    {
        $asOf = $this->asOf();

        if (! $station->is_online || $asOf === null || $station->metrics->isEmpty()) {
            return $station->is_online;
        }

        $last = $this->heard($station);

        return $last !== null && $last->diffInHours($asOf) < self::GONE;
    }

    /**
     * Every stored reading in a window — not the thinned series the charts use,
     * because a peak that was dropped for the drawing is still the peak.
     *
     * @return list<array{0: int, 1: float}>
     */
    public function points(SensorStation $station, SensorMetric $metric, CarbonInterface $from, CarbonInterface $to): array
    {
        $key = "{$station->id}:{$metric->key}:{$from->getTimestamp()}:{$to->getTimestamp()}";

        return $this->series[$key] ??= array_map(
            fn (array $point) => [CarbonImmutable::parse($point['t'])->getTimestamp(), (float) $point['v']],
            // Readings are stored and compared in UTC.
            $this->telemetry->series($station, $metric->key, $from->utc(), $to->utc(), PHP_INT_MAX),
        );
    }

    public function format(float $value, SensorMetric $metric, bool $withUnit = true): string
    {
        return $metric->stateLabel($value) ?? $this->monitoring->formatValue($value, $metric, $withUnit);
    }

    /**
     * A parameter's name inside a sentence: "Inflow (Qin)" is said "inflow",
     * while pH, kPa and RSSI keep their capitals.
     */
    public static function spoken(string $label): string
    {
        return implode(' ', array_map(
            fn (string $word) => preg_match('/^\p{Lu}[\p{Ll}-]+$/u', $word) ? mb_strtolower($word) : $word,
            explode(' ', trim((string) preg_replace('/\s*\((?:Q\w+)\)/u', '', $label))),
        ));
    }

    /**
     * A gap between two readings. Levels are heights above the sea; the
     * distance between two of them is plain metres.
     */
    public function difference(float $value, SensorMetric $metric): string
    {
        $unit = $metric->unit === 'mdpl' ? 'm' : $metric->unit;

        return trim($this->monitoring->formatValue($value, $metric, false).' '.$unit);
    }

    /**
     * Where a parameter stops being normal, worst last.
     *
     * Mirrors `SensorMetric::statusFor()`, in the words the trend card already
     * uses. A normal band that ends past the warning threshold adds nothing —
     * the reading is `waspada` by then — and one that starts at zero starts
     * where the quantity itself does, so there is no crossing it.
     *
     * @return list<array{label: string, status: string, value: float, side: string}>
     */
    public function limits(SensorMetric $metric): array
    {
        if ($metric->states) {
            return [];
        }

        $limits = [];
        $warning = $metric->warning_threshold;

        if ($metric->normal_min !== null && $metric->normal_min !== 0.0) {
            $limits[] = ['label' => 'batas bawah normal', 'status' => 'waspada', 'value' => $metric->normal_min, 'side' => 'bawah'];
        }

        // A full battery and a strong signal are the top of the scale, not
        // the edge of trouble.
        $ceiling = $metric->unit === 'dBm' || ($metric->unit === '%' && $metric->normal_max >= 99);

        if ($metric->normal_max !== null && ! $ceiling && ($warning === null || $metric->normal_max < $warning)) {
            $limits[] = ['label' => 'batas normal', 'status' => 'waspada', 'value' => $metric->normal_max, 'side' => 'atas'];
        }

        foreach (['waspada' => $warning, 'siaga' => $metric->alert_threshold, 'bahaya' => $metric->critical_threshold] as $status => $value) {
            if ($value !== null) {
                $limits[] = ['label' => "ambang {$status}", 'status' => $status, 'value' => $value, 'side' => 'atas'];
            }
        }

        return $limits;
    }

    /**
     * The nearest limit a reading has not crossed yet.
     *
     * Once it is past one, only the next on that same side is left to matter:
     * a level already over its alert is not "seventy metres from the bottom of
     * its normal band".
     *
     * @return array{label: string, status: string, value: float, side: string, gap: float, share: float}|null
     */
    public function margin(SensorMetric $metric, float $value): ?array
    {
        $limits = $this->limits($metric);
        $past = fn (array $limit) => $limit['side'] === 'atas' ? $value >= $limit['value'] : $value < $limit['value'];
        $crossed = array_values(array_filter($limits, $past));
        $side = $crossed[0]['side'] ?? null;

        $open = array_values(array_filter(
            $limits,
            fn (array $limit) => ! $past($limit) && ($side === null || $limit['side'] === $side),
        ));

        if ($open === []) {
            return null;
        }

        usort($open, fn (array $a, array $b) => abs($a['value'] - $value) <=> abs($b['value'] - $value));

        // The gap as a share of the normal band, which is the only way to
        // rank a millimetre against a cubic metre per second.
        $values = array_column($limits, 'value');
        $band = (max($values) - min($values)) ?: abs($open[0]['value']) ?: 1.0;

        return $open[0] + [
            'gap' => abs($open[0]['value'] - $value),
            'share' => abs($open[0]['value'] - $value) / $band,
        ];
    }

    /**
     * The worst limit a reading is already past, or null while it is inside.
     *
     * @return array{label: string, status: string, value: float, side: string}|null
     */
    public function crossed(SensorMetric $metric, float $value): ?array
    {
        $past = array_filter(
            $this->limits($metric),
            fn (array $limit) => $limit['side'] === 'atas' ? $value >= $limit['value'] : $value < $limit['value'],
        );

        return $past === [] ? null : end($past);
    }

    /**
     * Why a reading looks like a wrong setting rather than a real event.
     *
     * Deliberately narrow, because calling a real flood a false alarm is the
     * worst thing this could do: the reading has to stand ten threshold steps
     * past the highest one *and* never have come back under it in a week. No
     * water does that; a datum or a threshold typed for another station does.
     * Null means "take it at face value".
     */
    public function suspicion(SensorStation $station, SensorMetric $metric): ?string
    {
        $value = $this->reading($station, $metric)['value'];
        $upper = array_values(array_filter($this->limits($metric), fn (array $limit) => $limit['side'] === 'atas'));

        if ($value === null || count($upper) < 2) {
            return null;
        }

        $top = end($upper)['value'];
        $step = ($top - $upper[0]['value']) / (count($upper) - 1);

        if ($step <= 0 || $value - $top < 10 * $step) {
            return null;
        }

        $now = $this->now();
        $points = $this->points($station, $metric, $now->subDays(7)->startOfDay(), $now->endOfDay());

        if ($points === [] || min(array_column($points, 1)) < $top) {
            return null;
        }

        return sprintf(
            'Terbaca %s, yaitu %s di atas ambang tertingginya (%s), dan tidak pernah turun di bawah ambang itu selama 7 hari. '
            .'Pola ini khas salah setel datum atau ambang, bukan kejadian hidrologi. Tetap perlu dicek ke lapangan.',
            $this->format($value, $metric),
            $this->difference($value - $top, $metric),
            $this->format($top, $metric),
        );
    }

    /**
     * Since when the dam has gone quiet, or null while readings come in.
     *
     * The newest figure is history by then, and an answer that calls it
     * "sekarang" is wrong.
     */
    public function silence(): ?string
    {
        $asOf = $this->asOf();
        $hours = $asOf?->diffInHours($this->now()) ?? 0;

        return $hours < self::GONE ? null : sprintf(
            'Bacaan terakhir masuk %s pukul %s, sekitar %s yang lalu.',
            $asOf->format('d/m/Y'), $asOf->format('H.i'), $hours < 48 ? round($hours).' jam' : round($hours / 24).' hari',
        );
    }

    /** A station with one impossible channel casts doubt on the rest of it. */
    public function doubtful(SensorStation $station): bool
    {
        return $station->metrics->contains(fn (SensorMetric $metric) => $this->suspicion($station, $metric) !== null);
    }

    /**
     * Rain per calendar day in mm, oldest first, and only what fell inside the
     * window.
     *
     * The gauge's rolling 24-hour total read at the end of a day *is* that
     * day's rain, so that is the figure used: it agrees with what the
     * dashboard printed that evening. A day the window cuts through gets the
     * share of it that fell on this side of the cut, by the intensity; without
     * that, two weeks laid end to end both counted the day they met on.
     *
     * @return array<string, float>
     */
    public function rainDays(SensorStation $station, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $now = $this->now();
        $byDay = function (string $key) use ($station, $from, $to, $now): array {
            $metric = $station->metrics->firstWhere('key', $key);
            $days = [];

            foreach ($metric === null ? [] : $this->points($station, $metric, $from->startOfDay(), min($to->endOfDay(), $now)) as $point) {
                $days[$this->local($point[0])->toDateString()][] = $point;
            }

            return $days;
        };

        $rolling = $byDay('rainfall_24h');
        $intensity = $byDay('rainfall_intensity');
        $days = [];

        foreach (array_keys($rolling + $intensity) as $date) {
            $fell = $intensity[$date] ?? [];
            $all = SeriesMath::integral($fell);
            // Today has no end yet to read a total at.
            $total = $date === $now->toDateString() || ! isset($rolling[$date]) ? $all : end($rolling[$date])[1];
            $inside = array_values(array_filter($fell, fn (array $point) => $point[0] >= $from->getTimestamp() && $point[0] <= $to->getTimestamp()));

            if ($fell !== [] && $inside === []) {
                continue;
            }

            $share = count($inside) === count($fell) ? 1.0 : ($all > 0 ? min(1.0, SeriesMath::integral($inside) / $all) : 0.0);
            $days[$date] = round($total * $share, 1);
        }

        ksort($days);

        return $days;
    }

    /** Lower case, words only, so "AWLR-Hulu" and "awlr hulu" are one name. */
    private function plain(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }
}
