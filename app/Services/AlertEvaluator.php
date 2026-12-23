<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\SensorMetric;
use App\Models\SensorStation;
use App\Services\Telemetry\TelemetryProvider;
use Illuminate\Support\Arr;

/**
 * Turns threshold breaches into `alerts` rows, and clears the ones whose
 * value has come back inside its normal band.
 */
class AlertEvaluator
{
    public function __construct(
        private readonly TelemetryProvider $telemetry,
    ) {}

    /** @return list<string> titles of the alerts raised by this pass */
    public function evaluateStation(SensorStation $station): array
    {
        $readings = $this->telemetry->latest($station);
        $raised = [];

        foreach ($station->metrics as $metric) {
            $value = $readings[$metric->key]['value'] ?? null;
            if ($value === null) {
                continue;
            }

            $alert = $this->describe($station, $metric, (float) $value);
            $open = Alert::query()
                ->where('sensor_station_id', $station->id)
                ->where('metric_key', $metric->key)
                ->active()
                ->first();

            if ($alert === null) {
                $open?->update(['resolved_at' => now()]);

                continue;
            }

            if ($open) {
                $open->update(Arr::only($alert, ['level', 'value', 'threshold', 'title']));

                continue;
            }

            Alert::query()->create($alert + ['triggered_at' => now()]);
            $raised[] = $alert['title'];
        }

        return $raised;
    }

    /**
     * What a reading would be warned about as, or null while it is normal.
     *
     * @return array<string, mixed>|null
     */
    public function describe(SensorStation $station, SensorMetric $metric, float $value): ?array
    {
        $status = $metric->statusFor($value);

        if ($status === 'normal') {
            return null;
        }

        $threshold = match ($status) {
            'bahaya' => $metric->critical_threshold,
            'siaga' => $metric->alert_threshold,
            default => $metric->warning_threshold ?? $metric->normal_max,
        };

        return [
            'dam_id' => $station->dam_id,
            'sensor_station_id' => $station->id,
            'level' => $status,
            'category' => $station->type,
            'title' => sprintf('%s %s di %s', ucfirst($status), $metric->label, $station->short_name ?? $station->name),
            'message' => sprintf(
                '%s terbaca %s %s, melewati ambang %s %s.',
                $metric->label,
                number_format($value, $metric->decimals, ',', '.'),
                (string) $metric->unit,
                $threshold === null ? '-' : number_format((float) $threshold, $metric->decimals, ',', '.'),
                (string) $metric->unit,
            ),
            'metric_key' => $metric->key,
            'value' => $value,
            'threshold' => $threshold,
        ];
    }

    /** @return list<string> */
    public function evaluateAll(int $damId): array
    {
        $raised = [];

        SensorStation::query()
            ->where('dam_id', $damId)
            ->with('metrics')
            ->get()
            ->each(function (SensorStation $station) use (&$raised) {
                $raised = array_merge($raised, $this->evaluateStation($station));
            });

        return $raised;
    }
}
