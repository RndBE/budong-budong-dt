<?php

namespace Database\Seeders;

use App\Models\Alert;
use App\Models\Dam;
use App\Models\MaintenanceMessage;
use App\Models\MaintenanceTask;
use App\Models\SensorReading;
use App\Models\SensorStation;
use App\Models\Setting;
use App\Models\User;
use App\Services\AlertEvaluator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * Operational context around the readings: the warnings they would have
 * raised, a maintenance backlog, and display preferences.
 */
class OperationSeeder extends Seeder
{
    public function __construct(
        private readonly AlertEvaluator $evaluator,
    ) {}

    public function run(): void
    {
        $dam = Dam::query()->where('code', 'budong-budong')->firstOrFail();
        $stations = SensorStation::query()->where('dam_id', $dam->id)->with('metrics')->get()->keyBy('code');
        $now = CarbonImmutable::now($dam->timezone);

        /*
        | Clock times are written the way the control room says them, then
        | stored in UTC like every other moment. Saved as they stood they came
        | back eight hours late, so a fresh install opened on warnings that had
        | not happened yet. One that is still ahead of us belongs to yesterday.
        */
        $at = fn (CarbonImmutable $moment) => ($moment > $now ? $moment->subDay() : $moment)->utc();

        Alert::query()->where('dam_id', $dam->id)->delete();

        $this->seedAlertHistory($stations);

        MaintenanceTask::query()->where('dam_id', $dam->id)->delete();

        $tasks = [
            ['station' => 'avwr-01', 'title' => 'Kalibrasi ulang piezometer VW zona inti', 'type' => 'kalibrasi', 'status' => 'terjadwal', 'priority' => 'tinggi', 'assignee' => 'Tim Instrumentasi', 'days' => 4],
            ['station' => 'awr-01', 'title' => 'Bersihkan penakar hujan dan panel surya', 'type' => 'preventif', 'status' => 'terjadwal', 'priority' => 'normal', 'assignee' => 'Petugas OP Pagi', 'days' => 2],
            ['station' => 'adr-01', 'title' => 'Verifikasi prisma hilang pada blok tengah', 'type' => 'korektif', 'status' => 'berjalan', 'priority' => 'tinggi', 'assignee' => 'Surveyor Geodesi', 'days' => 0],
            ['station' => 'v-notch', 'title' => 'Pengukuran manual debit rembesan pembanding', 'type' => 'inspeksi', 'status' => 'selesai', 'priority' => 'normal', 'assignee' => 'Tim Geoteknik', 'days' => -1],
            ['station' => 'radio-ap', 'title' => 'Audit link budget backhaul 5 GHz', 'type' => 'preventif', 'status' => 'terjadwal', 'priority' => 'rendah', 'assignee' => 'Tim Jaringan', 'days' => 9],
            ['station' => 'ews-01', 'title' => 'Uji fungsi sirene mingguan', 'type' => 'preventif', 'status' => 'selesai', 'priority' => 'normal', 'assignee' => 'Petugas OP Siang', 'days' => -2],
            ['station' => 'gnss-tilt', 'title' => 'Perbaikan grounding pilar GNSS', 'type' => 'korektif', 'status' => 'terjadwal', 'priority' => 'tinggi', 'assignee' => 'Tim Instrumentasi', 'days' => 6],
        ];

        $created = [];

        foreach ($tasks as $task) {
            $scheduled = $now->addDays($task['days']);

            $created[$task['station']] = MaintenanceTask::query()->create([
                'dam_id' => $dam->id,
                'sensor_station_id' => $stations[$task['station']]->id,
                'title' => $task['title'],
                'type' => $task['type'],
                'status' => $task['status'],
                'priority' => $task['priority'],
                'assignee' => $task['assignee'],
                'scheduled_for' => $scheduled->toDateString(),
                'started_at' => in_array($task['status'], ['berjalan', 'selesai'], true) ? $at($scheduled->setTime(8, 0)) : null,
                'completed_at' => $task['status'] === 'selesai' ? $at($scheduled->setTime(11, 30)) : null,
                'notes' => $task['status'] === 'tertunda' ? 'Menunggu suku cadang housing dari gudang pusat.' : null,
            ]);
        }

        $this->seedMaintenanceThreads($created, $now);

        Setting::put('map_skin', 'auto', 'tampilan');
        Setting::put('panorama_auto_rotate', true, 'tampilan');
        Setting::put('marker_labels', true, 'tampilan');

        // Raise any alert the seeded readings actually justify.
        $this->evaluator->evaluateAll($dam->id);
    }

    /**
     * The warnings of the seeded month, read off its own readings.
     *
     * Written by hand they contradicted the charts beside them: 56 mm of rain
     * this morning, over a gauge that had been dry for two days. A spell above
     * the threshold is one warning until it has stayed below for half a day,
     * because a value resting on its limit crosses it a dozen times.
     *
     * @param  Collection<string, SensorStation>  $stations
     */
    private function seedAlertHistory(Collection $stations): void
    {
        $newest = SensorReading::query()->max('recorded_at');

        foreach ($stations as $station) {
            foreach ($station->metrics as $metric) {
                // One damp night fogs every logger box at once, which is
                // sixteen warnings about the weather.
                if ($metric->warning_threshold === null || $metric->states || str_starts_with($metric->key, 'logger_')) {
                    continue;
                }

                $spells = SensorReading::query()
                    ->where('sensor_station_id', $station->id)
                    ->where('metric_key', $metric->key)
                    ->where('value', '>=', $metric->warning_threshold)
                    ->orderBy('recorded_at')
                    ->get()
                    ->chunkWhile(fn (SensorReading $reading, int $key, Collection $spell) => $spell->last()->recorded_at->diffInHours($reading->recorded_at) <= 12);

                foreach ($spells as $spell) {
                    $last = $spell->last()->recorded_at;

                    Alert::query()->create($this->evaluator->describe($station, $metric, $spell->max('value')) + [
                        'triggered_at' => $spell->first()->recorded_at,
                        // Still standing when the readings end: left open.
                        'resolved_at' => $last->equalTo($newest) ? null : $last->addHour(),
                    ]);
                }
            }
        }
    }

    /**
     * Two jobs already carry a conversation, so a fresh install shows the desk
     * working rather than an empty box.
     *
     * @param  array<string, MaintenanceTask>  $tasks
     */
    private function seedMaintenanceThreads(array $tasks, CarbonImmutable $now): void
    {
        $operator = User::query()->where('role', 'operator')->first();
        $desk = User::query()->where('role', '!=', 'operator')->first();

        if (! $operator || ! $desk) {
            return;
        }

        $threads = [
            'adr-01' => [
                ['operator', 'Prisma blok tengah tidak terbaca sejak pagi, hasil pengukuran melompat 2 mm.', 10],
                ['cs', 'Surveyor sedang menuju lokasi. Kemungkinan prisma bergeser terkena ranting; laporannya menyusul hari ini.', 4],
            ],
        ];

        foreach ($threads as $code => $lines) {
            $task = $tasks[$code] ?? null;

            if (! $task) {
                continue;
            }

            $last = null;

            foreach ($lines as [$role, $body, $hoursAgo]) {
                $author = $role === 'operator' ? $operator : $desk;
                $at = $now->subHours($hoursAgo)->utc();
                $last = $at;

                MaintenanceMessage::query()->create([
                    'maintenance_task_id' => $task->id,
                    'user_id' => $author->id,
                    'author_name' => $author->name,
                    'author_role' => $role,
                    'body' => $body,
                    // The desk's latest word is left unread on purpose.
                    'read_at' => $role === 'cs' && $hoursAgo < 12 ? null : $at->addMinutes(20),
                    'created_at' => $at,
                    'updated_at' => $at,
                ]);
            }

            $task->forceFill(['last_message_at' => $last])->save();
        }
    }
}
