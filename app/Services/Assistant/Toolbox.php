<?php

namespace App\Services\Assistant;

use App\Models\Alert;
use App\Models\GateCommand;
use App\Models\SensorMetric;
use App\Models\SensorStation;
use App\Models\User;
use App\Services\MonitoringService;
use App\Support\SeriesMath;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Everything the assistant can do, for whichever brain is answering.
 *
 * All of it reads. The two tools that lead to a write — a maintenance request
 * and a report — only prepare a card; a person has to press the button, and
 * the ordinary endpoint behind it checks their permission again. Nothing here
 * can move a spillway gate, and nothing here ever should.
 *
 * Arguments arrive from a language model and are treated as such: stations and
 * parameters have to resolve against the catalogue, dates have to parse, and
 * numbers are clamped.
 */
class Toolbox
{
    private const MAX_SERIES = 6;

    private const MAX_CHART_SERIES = 4;

    private const MAX_ROWS = 48;

    private const CHART_POINTS = 200;

    /** The longest stretch read at once: a year of quarter hours, six parameters wide, does not fit in memory. */
    private const MAX_DAYS = 92;

    /** What a logger posting every quarter of an hour sends in a day. */
    private const SAMPLES_PER_DAY = 96;

    /** Falling out of the bottom of the band is good news for these. */
    private const EASES_DOWN = ['pore_pressure', 'piezo_level', 'water_column', 'frequency_raw'];

    private const STATUS_RANK = ['normal' => 0, 'offline' => 1, 'waspada' => 2, 'siaga' => 3, 'bahaya' => 4];

    /**
     * What physically drives what on an embankment dam.
     *
     * Correlating everything with everything finds nonsense that happens to
     * line up; this is the short list an engineer would check first. Keyed by
     * parameter, with `station.parameter` for the exceptions.
     */
    private const DRIVERS = [
        'awlr-hilir.water_level' => ['awgc-01.discharge', 'awr-01.rainfall_24h'],
        'water_level' => ['awlr-hulu.inflow', 'awgc-01.discharge', 'awr-01.rainfall_24h'],
        'pool_level' => ['awlr-hulu.inflow', 'awr-01.rainfall_24h'],
        'storage_volume' => ['awlr-hulu.inflow', 'awr-01.rainfall_24h'],
        'inflow' => ['awr-01.rainfall_24h'],
        'discharge' => ['awgc-01.gate_opening', 'awlr-hulu.water_level', 'awr-01.rainfall_24h'],
        'gate_opening' => ['awlr-hulu.inflow', 'awr-01.rainfall_24h'],
        'seepage_flow' => ['awlr-hulu.water_level', 'awr-01.rainfall_24h'],
        'seepage_turbidity' => ['v-notch.seepage_flow', 'awr-01.rainfall_24h'],
        'notch_head' => ['awlr-hulu.water_level', 'awr-01.rainfall_24h'],
        'pore_pressure' => ['awlr-hulu.water_level', 'awr-01.rainfall_24h'],
        'piezo_level' => ['awlr-hulu.water_level', 'awr-01.rainfall_24h'],
        'water_column' => ['awlr-hulu.water_level', 'awr-01.rainfall_24h'],
        'well_level' => ['awlr-hulu.water_level', 'awr-01.rainfall_24h'],
        'turbidity' => ['awlr-hulu.inflow', 'awr-01.rainfall_24h'],
        'sediment_load' => ['awlr-hulu.inflow', 'awr-01.rainfall_24h'],
        'displacement_h' => ['awlr-hulu.water_level', 'awr-01.temperature', 'awr-01.rainfall_24h'],
        'displacement_v' => ['awlr-hulu.water_level', 'awr-01.temperature', 'awr-01.rainfall_24h'],
        'tilt' => ['awlr-hulu.water_level', 'awr-01.rainfall_24h'],
        'logger_battery' => ['awr-01.solar_radiation', 'awr-01.rainfall_24h'],
        'battery_voltage' => ['awr-01.solar_radiation', 'awr-01.rainfall_24h'],
        'logger_humidity' => ['awr-01.humidity', 'awr-01.rainfall_24h'],
        'logger_temperature' => ['awr-01.temperature', 'awr-01.solar_radiation'],
        'signal_strength' => ['awr-01.rainfall_24h'],
    ];

    private ?User $user = null;

    public function __construct(
        private readonly MonitoringService $monitoring,
        private readonly Instruments $instruments,
    ) {}

    /** The account asking; it decides which tools exist at all. */
    public function actingAs(User $user): self
    {
        $this->user = $user;

        return $this;
    }

    /* ------------------------------------------------------------------ *
     |  The offer
     * ------------------------------------------------------------------ */

    /**
     * Tool definitions in the chat-completions shape.
     *
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $refs = 'Tulis sebagai "kode_stasiun.kunci_parameter", mis. "awlr-hulu.water_level". Kode dan kuncinya ada di KATALOG.';
        $from = ['type' => 'string', 'description' => 'Awal rentang, waktu lokal bendungan: YYYY-MM-DD atau YYYY-MM-DD HH:MM. Paling panjang '.self::MAX_DAYS.' hari sebelum akhir.'];
        $to = ['type' => 'string', 'description' => 'Akhir rentang, format sama. YYYY-MM-DD berarti sampai akhir hari itu.'];
        $series = fn (int $max) => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => "Maksimal {$max} parameter. {$refs}"];
        $station = fn (string $extra = '') => ['type' => 'string', 'description' => trim('Kode atau nama stasiun. '.$extra)];
        $number = fn (string $text) => ['type' => 'number', 'description' => $text];

        $tools = [
            ['kondisi_bendungan', 'Gambaran menyeluruh saat ini: parameter vital beserta perubahannya, semua parameter yang di luar normal, peringatan aktif, cuaca, dan stasiun terputus. Pakai untuk "bagaimana kondisi bendungan", "apakah aman", "apa yang perlu diperhatikan", "ringkasan serah terima shift".', []],

            ['cari_stasiun', 'Cari stasiun dan lihat rincian, perangkat, serta seluruh bacaan terkininya. Pakai untuk pertanyaan tentang satu stasiun, satu jenis alat, atau stasiun mana yang berstatus tertentu.', [
                'cari' => ['type' => 'string', 'description' => 'Bagian nama, kode, zona, atau jenis alat'],
                'status' => ['type' => 'string', 'enum' => ['normal', 'waspada', 'siaga', 'bahaya', 'offline'], 'description' => 'Hanya stasiun berstatus ini'],
            ]],

            ['data_sensor', 'Data historis satu atau beberapa parameter. Setiap parameter membawa ringkasan yang dihitung dari seluruh bacaan mentah (terendah/tertinggi beserta waktunya, rata-rata, perubahan, laju per hari); hujan mendapat total, hari hujan, dan hari terbasah; debit mendapat volume total. Pakai untuk tren, kapan tertinggi/terendah, dan membandingkan parameter atau periode.', [
                'seri' => $series(self::MAX_SERIES), 'awal' => $from, 'akhir' => $to,
                'agregasi' => ['type' => 'string', 'enum' => ['auto', 'jam', 'hari'], 'description' => 'Kerapatan baris. Bawaan auto: per jam sampai 2 hari, selebihnya per hari.'],
            ], ['seri', 'awal', 'akhir']],

            ['analisa_penyebab', 'Cari apa yang menggerakkan sebuah parameter: korelasi dan jeda waktunya terhadap faktor yang secara fisik berpengaruh (hujan, muka air waduk, inflow, bukaan pintu), serta kenaikan dan penurunan terbesarnya. Pakai untuk "kenapa X naik", "apa hubungan X dan Y", "apa pengaruh hujan ke rembesan".', [
                'parameter' => ['type' => 'string', 'description' => $refs],
                'pembanding' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Opsional: parameter lain untuk dibandingkan. Kosongkan agar sistem memilih faktor yang relevan secara fisik.'],
                'awal' => $from, 'akhir' => $to,
            ], ['parameter']],

            ['proyeksi_ambang', 'Jarak parameter ke ambang berikutnya dan perkiraan kapan tercapai bila tren berlanjut. Tanpa parameter: daftar parameter yang paling dekat ke ambangnya di seluruh bendungan. Pakai untuk "masih aman berapa lama", "kapan mencapai siaga", "mana yang paling kritis".', [
                'parameter' => ['type' => 'string', 'description' => 'Opsional. '.$refs],
                'jam' => $number('Horizon proyeksi dalam jam, 1–168. Bawaan 72.'),
            ]],

            ['simulasi_waduk', 'Simulasi bagaimana-jika untuk muka air waduk: hujan, inflow, outflow, atau bukaan pintu tertentu selama beberapa jam. Hanya perhitungan; tidak menggerakkan apa pun.', [
                'hujan_mm' => $number('Hujan 24 jam dalam mm; inflow ditaksir dari hubungan hujan–inflow 30 hari terakhir'),
                'inflow' => $number('Inflow skenario, m³/s'), 'outflow' => $number('Outflow skenario, m³/s'),
                'bukaan_pintu_cm' => $number('Bukaan rata-rata ketiga pintu spillway, cm (0–100)'),
                'jam' => $number('Lama skenario dalam jam, 1–168. Bawaan 24.'),
            ]],

            ['daftar_peringatan', 'Peringatan aktif atau riwayatnya, dengan nilai sekarang dan catatan kejanggalan bila ada.', [
                'status' => ['type' => 'string', 'enum' => ['aktif', 'selesai', 'semua'], 'description' => 'Bawaan aktif'],
                'stasiun' => $station(), 'hari' => $number('Berapa hari ke belakang untuk riwayat. Bawaan 30.'),
            ]],

            ['pintu_spillway', 'Keadaan tiga pintu spillway: bukaan, target, arus motor per fasa, tinggi limpasan, dan perintah bukaan terakhir beserta siapa yang memberi.', []],

            ['deformasi_patok', 'Pergeseran 30 patok geser berprisma di lereng hulu dan hilir (ADR-02): ringkasan per garis, yang terbesar, dan yang melewati ambang.', []],

            ['potongan_piezometer', 'Potongan melintang as bendungan: 11 piezometer pondasi dan timbunan, tinggi tekan, serta jarak garis freatik ke garis desain (freeboard).', []],

            ['kesehatan_perangkat', 'Kondisi logger di lapangan: baterai, suhu dan kelembapan boks, umur data terakhir, dan kelengkapan data 24 jam. Pakai untuk "alat mana yang bermasalah", "baterai", "data bolong".', [
                'stasiun' => $station('Kosongkan untuk semua.'),
            ]],

            ['tampilkan_grafik', 'Tampilkan grafik interaktif di layar pengguna. Maksimal dua satuan berbeda dalam satu grafik. Panggil bila grafik membantu atau diminta.', [
                'seri' => $series(self::MAX_CHART_SERIES), 'awal' => $from, 'akhir' => $to,
                'judul' => ['type' => 'string', 'description' => 'Judul singkat, opsional'],
            ], ['seri', 'awal', 'akhir']],

            ['tunjukkan_stasiun', 'Tampilkan kartu stasiun yang membuka panorama 360° di Digital Twin. Bila pengguna sedang di Digital Twin, kamera langsung diarahkan ke sana.', [
                'stasiun' => $station(),
            ], ['stasiun']],

            ['siapkan_unduhan', 'Siapkan tombol unduh: CSV data sensor, atau laporan PDF resmi untuk satu rentang.', [
                'jenis' => ['type' => 'string', 'enum' => ['csv', 'laporan'], 'description' => 'csv = data mentah parameter pada seri; laporan = PDF monitoring seluruh bendungan'],
                'seri' => $series(self::MAX_SERIES), 'awal' => $from, 'akhir' => $to,
            ], ['jenis', 'awal', 'akhir']],
        ];

        if ($this->can('maintenance.view')) {
            $tools[] = ['daftar_perawatan', 'Pekerjaan perawatan instrumen: yang terjadwal, berjalan, tertunda, atau riwayat yang sudah selesai, dengan prioritas, pelaksana, dan pesan terakhirnya.', [
                'cakupan' => ['type' => 'string', 'enum' => ['aktif', 'riwayat', 'semua'], 'description' => 'Bawaan aktif'],
                'stasiun' => $station(),
            ]];
        }

        if ($this->can('maintenance.request')) {
            $tools[] = ['siapkan_tiket', 'Siapkan DRAF permintaan perawatan untuk ditinjau pengguna. Belum terkirim sampai pengguna menekan tombol kirim di kartunya.', [
                'stasiun' => $station(),
                'judul' => ['type' => 'string', 'description' => 'Pekerjaan yang diminta, maksimal 120 karakter'],
                'jenis' => ['type' => 'string', 'enum' => ['preventif', 'korektif', 'kalibrasi', 'inspeksi']],
                'prioritas' => ['type' => 'string', 'enum' => ['rendah', 'normal', 'tinggi']],
                'uraian' => ['type' => 'string', 'description' => 'Gejala dan data pendukung untuk teknisi, 1–3 kalimat'],
            ], ['stasiun', 'judul', 'uraian']];
        }

        return array_map(fn (array $tool) => [
            'type' => 'function',
            'function' => [
                'name' => $tool[0],
                'description' => $tool[1],
                'parameters' => [
                    'type' => 'object',
                    // An empty PHP array would encode as a list.
                    'properties' => $tool[2] === [] ? new \stdClass : $tool[2],
                    'required' => $tool[3] ?? [],
                ],
            ],
        ], $tools);
    }

    /**
     * What is happening, in the reader's words, while a tool runs.
     *
     * @param  array<string, mixed>  $args
     */
    public function step(string $name, array $args): string
    {
        $labels = $this->labels($args['seri'] ?? $args['parameter'] ?? []);
        $what = $labels === [] ? '' : ' '.implode(', ', array_slice($labels, 0, 3)).(count($labels) > 3 ? ' dan lainnya' : '');
        $where = is_string($args['stasiun'] ?? null) ? ($this->instruments->station($args['stasiun'])?->short_name ?? '') : '';
        $when = '';

        if (is_string($args['awal'] ?? null) && ($window = $this->window($args)) !== null) {
            $when = ', '.$this->span(...$window);
        }

        return match ($name) {
            'kondisi_bendungan' => 'Memeriksa seluruh instrumen bendungan',
            'cari_stasiun' => trim('Membuka data stasiun '.(is_string($args['cari'] ?? null) ? $args['cari'] : '')),
            'data_sensor' => 'Membaca'.($what ?: ' data sensor').$when,
            'analisa_penyebab' => 'Mencari penyebab perubahan'.($what ?: ' parameter').$when,
            'proyeksi_ambang' => $what === '' ? 'Menghitung jarak semua parameter ke ambangnya' : 'Menghitung jarak'.$what.' ke ambang',
            'simulasi_waduk' => 'Menjalankan simulasi muka air waduk',
            'daftar_peringatan' => 'Membuka daftar peringatan',
            'daftar_perawatan' => 'Membuka daftar pekerjaan perawatan',
            'pintu_spillway' => 'Memeriksa pintu spillway',
            'deformasi_patok' => 'Memeriksa pergeseran 30 patok',
            'potongan_piezometer' => 'Memeriksa garis freatik dan piezometer',
            'kesehatan_perangkat' => $where === '' ? 'Memeriksa kondisi logger di lapangan' : "Memeriksa logger {$where}",
            'tampilkan_grafik' => 'Menggambar grafik'.$what.$when,
            'tunjukkan_stasiun' => trim("Mengarahkan ke {$where}"),
            'siapkan_unduhan' => ($args['jenis'] ?? '') === 'laporan' ? 'Menyiapkan laporan PDF'.$when : 'Menyiapkan berkas CSV'.$when,
            'siapkan_tiket' => 'Menyusun draf permintaan perawatan',
            default => 'Mengambil data',
        };
    }

    /**
     * Run a tool and narrate it: the step before, its cards and sources after.
     *
     * @param  array<string, mixed>  $args
     * @return Generator<int, array<string, mixed>, mixed, ToolResult>
     */
    public function perform(string $name, array $args = []): Generator
    {
        yield ['step' => $this->step($name, $args), 'tool' => $name, 'args' => $args];

        $result = $this->run($name, $args);

        foreach ($result->cards as $card) {
            yield ['card' => $card];
        }

        if ($result->sources !== []) {
            yield ['sources' => $result->sources];
        }

        return $result;
    }

    /** @param  array<string, mixed>  $args */
    public function run(string $name, array $args): ToolResult
    {
        // What was not offered to this account cannot be called by guessing
        // its name.
        $offered = array_column(array_column($this->definitions(), 'function'), 'name');

        if (! in_array($name, $offered, true)) {
            return ToolResult::error("Tool tidak tersedia: {$name}.");
        }

        try {
            return match ($name) {
                'kondisi_bendungan' => $this->condition(),
                'cari_stasiun' => $this->findStations($args),
                'data_sensor' => $this->readings($args),
                'analisa_penyebab' => $this->causes($args),
                'proyeksi_ambang' => $this->outlook($args),
                'simulasi_waduk' => $this->simulate($args),
                'daftar_peringatan' => $this->alerts($args),
                'daftar_perawatan' => $this->maintenance($args),
                'pintu_spillway' => $this->gates(),
                'deformasi_patok' => $this->prisms(),
                'potongan_piezometer' => $this->section(),
                'kesehatan_perangkat' => $this->devices($args),
                'tampilkan_grafik' => $this->chart($args),
                'tunjukkan_stasiun' => $this->showStation($args),
                'siapkan_unduhan' => $this->download($args),
                'siapkan_tiket' => $this->ticket($args),
            };
        } catch (Throwable $exception) {
            Log::error('Assistant tool failed.', ['tool' => $name, 'error' => $exception->getMessage()]);

            return ToolResult::error('Data tidak dapat dibaca saat ini.');
        }
    }

    /* ------------------------------------------------------------------ *
     |  Now
     * ------------------------------------------------------------------ */

    /** The figures a shift is judged by, as the dashboard is configured. */
    public function vitals(): array
    {
        return array_values(array_filter(array_map(
            fn (array $item) => $this->instruments->resolve("{$item['station']}.{$item['metric']}"),
            (array) config('dam.recent_readings'),
        )));
    }

    private function condition(): ToolResult
    {
        $now = $this->instruments->now();
        $vitals = [];
        $attention = [];
        $rows = [];
        $sources = [];
        $total = 0;

        foreach ($this->vitals() as [$station, $metric]) {
            $row = $this->current($station, $metric);
            $summary = SeriesMath::summary($this->instruments->points($station, $metric, $now->subDay(), $now));
            $row['perubahan_24_jam'] = $summary === null ? null : round($summary['change'], $metric->decimals);
            $vitals[] = $row;
            $sources[] = $this->source($station, $metric);
            $rows["{$station->code}.{$metric->key}"] = $this->readingRow($station, $metric);
        }

        foreach ($this->instruments->stations() as $station) {
            // Nothing is known about it, which is one fact and not ten.
            if (! $this->instruments->online($station)) {
                continue;
            }

            foreach ($station->metrics as $metric) {
                $total++;
                $reading = $this->instruments->reading($station, $metric);

                if ($reading['status'] === 'normal') {
                    continue;
                }

                $attention[] = $this->current($station, $metric) + array_filter([
                    'kejanggalan' => $this->instruments->suspicion($station, $metric)
                        ?? ($this->instruments->doubtful($station)
                            ? 'Parameter lain di stasiun yang sama terbaca mustahil, jadi angka ini ikut diragukan.' : null),
                ]);
                $sources[] = $this->source($station, $metric);
                // A vital one that is out of line is still one row.
                $rows["{$station->code}.{$metric->key}"] = $this->readingRow($station, $metric);
            }
        }

        usort($attention, fn (array $a, array $b) => self::STATUS_RANK[$b['status']] <=> self::STATUS_RANK[$a['status']]);

        /*
        | A station is judged by its parameters, and those can all be green
        | while one prism or one piezometer inside it is not. Whoever asks
        | whether the dam is safe has to hear about that one.
        */
        $prisms = $this->prisms()->data;
        $section = $this->section()->data;
        $worse = fn (array $rows, string $key) => array_values(array_filter($rows, fn (array $row) => in_array($row[$key], ['siaga', 'bahaya'], true)));

        $environment = $this->monitoring->environment();
        $weather = $this->instruments->station('awr-01');
        $silent = $this->instruments->stations()
            ->reject(fn (SensorStation $station) => $this->instruments->online($station))
            ->map(fn (SensorStation $station) => [
                'stasiun' => $station->name,
                'data_terakhir' => ($last = $this->instruments->heard($station)) === null ? null : $this->stamp($last),
            ])->values()->all();
        // One word for the whole dam, so nobody opens with "aman" and gets to
        // the prism past its danger limit in the third paragraph.
        $found = [
            ...array_column($attention, 'status'),
            ...array_column($worse($prisms['terbesar'] ?? [], 'status'), 'status'),
            ...array_column($worse($section['freeboard_terkecil'] ?? [], 'keadaan'), 'keadaan'),
            ...$silent === [] ? [] : ['offline'],
            'normal',
        ];
        usort($found, fn (string $a, string $b) => self::STATUS_RANK[$b] <=> self::STATUS_RANK[$a]);

        return new ToolResult(
            [
                'waktu' => $this->stamp($this->instruments->asOf() ?? $now),
                'status_terburuk' => $found[0],
                'parameter_dipantau' => $total,
                'parameter_di_luar_normal' => count($attention),
                'parameter_vital' => $vitals,
                'perlu_perhatian' => $attention,
                'temuan_per_titik' => [
                    'patok_geser' => isset($prisms['error']) ? null : [
                        'jumlah_per_status' => $prisms['jumlah_per_status'],
                        'siaga_dan_bahaya' => $worse($prisms['terbesar'], 'status'),
                    ],
                    'piezometer' => isset($section['error']) ? null : [
                        'status_terburuk' => $section['status_terburuk'],
                        'siaga_dan_bahaya' => $worse($section['freeboard_terkecil'], 'keadaan'),
                    ],
                ],
                'peringatan_aktif' => $this->alertRows('aktif'),
                'cuaca' => [
                    'kondisi' => $environment['weather']['condition_label'],
                    'suhu_c' => $environment['weather']['temperature_c'],
                    'langit' => $environment['sky']['label'],
                    'dasar_penilaian_langit' => $environment['sky']['reason'],
                ],
                'hujan' => $weather === null ? null : $this->rain($weather, $now->subDays(7), $now),
                'stasiun_terputus' => $silent,
                'acuan_elevasi' => $this->levels(),
            ],
            [['type' => 'readings', 'title' => 'Bacaan terkini', 'items' => array_values($rows)]],
            $sources,
        );
    }

    /** @param  array<string, mixed>  $args */
    private function findStations(array $args): ToolResult
    {
        $wanted = mb_strtolower(trim((string) ($args['cari'] ?? '')));
        $status = $args['status'] ?? null;
        $exact = $wanted === '' ? null : $this->instruments->station($wanted);
        $found = [];

        foreach ($this->instruments->stations() as $station) {
            $worst = $this->worst($station);
            $text = mb_strtolower(implode(' ', [
                $station->code, $station->name, $station->short_name, $station->zone, $station->type,
                $this->monitoring->typeLabel($station->type),
            ]));

            if (($wanted !== '' && ! str_contains($text, $wanted) && ! $exact?->is($station)) || ($status && $worst !== $status)) {
                continue;
            }

            $found[] = [$station, $worst];
        }

        if ($found === []) {
            return ToolResult::error('Stasiun tidak ditemukan. Stasiun yang ada: '.$this->instruments->stations()->pluck('code')->implode(', ').'.');
        }

        // Every parameter of every station is a wall of numbers; the detail is
        // for a search that has narrowed down to something.
        $detailed = count($found) <= 4;
        $sources = [];
        $sky = $this->monitoring->environment()['sky'];

        $rows = array_map(function (array $pair) use ($detailed, $sky, &$sources) {
            [$station, $worst] = $pair;
            $row = [
                'kode' => $station->code,
                'nama' => $station->name,
                'jenis' => $this->monitoring->typeLabel($station->type),
                'zona' => $station->zone,
                'status' => $worst,
                'online' => $this->instruments->online($station),
            ];

            if (! $detailed) {
                $primary = $this->instruments->resolve($station->code);

                return $row + ['utama' => $primary === null ? null : $primary[1]->label.' '.$this->instruments->reading(...$primary)['display']];
            }

            foreach ($station->metrics as $metric) {
                if ($metric->is_primary) {
                    $sources[] = $this->source($station, $metric);
                }
            }

            return $row + [
                'keterangan' => $station->description,
                'perangkat' => trim("{$station->vendor} {$station->model}"),
                'elevasi_mdpl' => $station->elevation,
                'dipasang' => $station->installed_on?->format('Y-m-d'),
                'kalibrasi_terakhir' => $station->calibrated_on?->format('Y-m-d'),
                'langit' => $station->type === 'weather' ? "{$sky['label']}. {$sky['reason']}" : null,
                'parameter' => $station->metrics->map(fn (SensorMetric $metric) => $this->current($station, $metric) + array_filter([
                    'kejanggalan' => $this->instruments->suspicion($station, $metric),
                ]))->all(),
            ];
        }, $found);

        // One station is a set of instruments to look at; several are a list.
        $cards = count($found) !== 1 || $found[0][0]->metrics->isEmpty() ? [] : [[
            'type' => 'readings',
            'title' => $found[0][0]->name,
            'items' => $found[0][0]->metrics
                ->reject(fn (SensorMetric $metric) => in_array($metric->key, Instruments::LOGGER, true) || preg_match('/^gate_(current|target)|^(raw_reading|angle_|coord_)/', $metric->key))
                ->map(fn (SensorMetric $metric) => $this->readingRow($found[0][0], $metric))->values()->all(),
        ]];

        return new ToolResult(['jumlah' => count($rows), 'stasiun' => $rows], $cards, $sources);
    }

    /* ------------------------------------------------------------------ *
     |  History
     * ------------------------------------------------------------------ */

    /** @param  array<string, mixed>  $args */
    private function readings(array $args): ToolResult
    {
        $window = $this->window($args);
        $series = $this->resolveMany($args['seri'] ?? [], self::MAX_SERIES);

        if ($window === null || is_string($series)) {
            return ToolResult::error($window === null ? $this->badWindow() : $series);
        }

        [$from, $to] = $window;
        $hours = max(1, $from->diffInHours($to));
        $hourly = match ($args['agregasi'] ?? 'auto') {
            'jam' => $hours <= self::MAX_ROWS,
            'hari' => false,
            default => $hours <= self::MAX_ROWS,
        };

        $data = [];
        $sources = [];

        foreach ($series as [$station, $metric]) {
            $points = $this->instruments->points($station, $metric, $from, $to);
            $summary = SeriesMath::summary($points);
            $row = ['seri' => "{$station->code}.{$metric->key}", 'nama' => $this->label($station, $metric), 'satuan' => $metric->unit];

            if ($summary === null) {
                $data[] = $row + ['catatan' => 'Tidak ada bacaan pada rentang ini. '.$this->oldest($station, $metric)];

                continue;
            }

            $row['ringkasan'] = $this->describe($summary, $metric);

            if ($metric->unit === 'm³/s') {
                $row['ringkasan']['volume_total_juta_m3'] = round(SeriesMath::integral($points) * 3600 / 1e6, 3);
            }

            $row += in_array($metric->key, ['rainfall_24h', 'rainfall_intensity'], true)
                ? ['hujan' => $this->rain($station, $from, $to)]
                : ['baris' => $this->rows($points, $metric, $hourly)];

            $row['terhadap_ambang'] = $this->crossings($points, $metric);
            $data[] = $row;
            $sources[] = $this->source($station, $metric);
        }

        return new ToolResult(array_filter([
            'awal' => $this->stamp($from),
            'akhir' => $this->stamp($to),
            'kerapatan' => $hourly ? 'per jam' : 'per hari',
            'catatan' => ($args['agregasi'] ?? '') === 'jam' && ! $hourly
                ? 'Rentang terlalu panjang untuk baris per jam, jadi diringkas per hari. Ringkasannya tetap dari bacaan mentah.' : null,
            'data' => $data,
        ]), [], $sources);
    }

    /** @param  array<string, mixed>  $args */
    private function causes(array $args): ToolResult
    {
        $target = is_string($args['parameter'] ?? null) ? $this->instruments->resolve($args['parameter']) : null;

        if ($target === null) {
            return ToolResult::error($this->unknown((string) ($args['parameter'] ?? '')));
        }

        [$station, $metric] = $target;
        $now = $this->instruments->now();
        // A relation needs dry days as well as wet ones, so the default is
        // the whole month rather than the week the question is about.
        [$from, $to] = $this->window($args) ?? [$now->subDays(30), $now];

        if ($from->diffInHours($to) < 72) {
            $from = $to->subDays(30);
        }

        $asked = array_filter((array) ($args['pembanding'] ?? []), is_string(...));
        $refs = $asked !== [] ? array_slice($asked, 0, 5)
            : (self::DRIVERS["{$station->code}.{$metric->key}"] ?? self::DRIVERS[$metric->key] ?? ['awr-01.rainfall_24h', 'awlr-hulu.water_level']);

        $points = $this->instruments->points($station, $metric, $from, $to);

        if (count($points) < 24) {
            return ToolResult::error('Bacaan parameter ini terlalu sedikit untuk dianalisis pada rentang itu.');
        }

        $swing = $this->swing($points);
        $drivers = [];
        $sources = [$this->source($station, $metric)];

        foreach ($refs as $ref) {
            $driver = $this->instruments->resolve($ref);

            if ($driver === null || ($driver[0]->is($station) && $driver[1]->is($metric))) {
                continue;
            }

            $other = $this->instruments->points($driver[0], $driver[1], $from, $to);
            $fit = SeriesMath::correlate($points, $other);

            if ($fit === null) {
                continue;
            }

            $unit = $this->nudge($driver[1]);
            $drivers[] = [
                'faktor' => $this->label(...$driver),
                'seri' => "{$driver[0]->code}.{$driver[1]->key}",
                'korelasi' => round($fit['r'], 2),
                'kekuatan' => match (true) {
                    abs($fit['r']) >= 0.7 => 'kuat',
                    abs($fit['r']) >= 0.4 => 'sedang',
                    abs($fit['r']) >= 0.2 => 'lemah',
                    default => 'tidak berarti',
                },
                'arah' => $fit['r'] >= 0 ? 'searah' : 'berlawanan',
                'jeda_jam' => $fit['lag'],
                'efek' => sprintf(
                    'tiap naik %s, %s %s %s',
                    $this->amount($unit, $driver[1], true), $metric->label,
                    $fit['slope'] >= 0 ? 'naik sekitar' : 'turun sekitar',
                    $this->amount(abs($fit['slope'] * $unit), $metric, true),
                ),
                'saat_kenaikan_terbesar' => $swing['naik'] === null ? null : $this->during($other, $driver[1], $swing['naik']),
            ];
            $sources[] = $this->source(...$driver);
        }

        usort($drivers, fn (array $a, array $b) => abs($b['korelasi']) <=> abs($a['korelasi']));

        return new ToolResult([
            'parameter' => $this->label($station, $metric),
            'satuan' => $metric->unit,
            'rentang' => $this->span($from, $to),
            'ringkasan' => $this->describe(SeriesMath::summary($points), $metric),
            'kenaikan_terbesar_24_jam' => $this->swingRow($swing['naik'], $metric),
            'penurunan_terbesar_24_jam' => $this->swingRow($swing['turun'], $metric),
            'faktor' => $drivers,
            'cara_hitung' => 'Korelasi Pearson atas rata-rata per jam, dicoba dengan jeda 0–24 jam. Korelasi menunjukkan dua hal bergerak bersama, bukan bukti sebab-akibat; faktor dipilih karena masuk akal secara fisik.',
        ], [], $sources);
    }

    /* ------------------------------------------------------------------ *
     |  Ahead
     * ------------------------------------------------------------------ */

    /** @param  array<string, mixed>  $args */
    private function outlook(array $args): ToolResult
    {
        $hours = $this->between($args['jam'] ?? 72, 1, 168);
        $now = $this->instruments->now();

        if (is_string($args['parameter'] ?? null) && trim($args['parameter']) !== '') {
            $found = $this->instruments->resolve($args['parameter']);

            if ($found === null) {
                return ToolResult::error($this->unknown($args['parameter']));
            }

            if ($found[1]->states) {
                return ToolResult::error("{$found[1]->label} adalah status, bukan ukuran, jadi tidak punya jarak ke ambang. Sekarang: {$this->instruments->reading(...$found)['display']}.");
            }

            $row = $this->project($found[0], $found[1], $hours);

            if ($row === null) {
                return ToolResult::error('Belum ada bacaan untuk parameter ini.');
            }

            return new ToolResult(
                ['waktu' => $this->stamp($now), 'horizon_jam' => $hours] + $row + ['catatan' => $this->caveat()],
                array_filter([$this->gauge($found[0], $found[1], $row['proyeksi'] ?? null, "Bila tren berlanjut {$hours} jam")]),
                [$this->source(...$found)],
            );
        }

        $rows = [];
        $odd = [];
        $sources = [];

        foreach ($this->instruments->stations() as $station) {
            foreach ($station->metrics as $metric) {
                // Survey geometry and raw counts have a band but no meaning
                // as an alarm; what carries a warning threshold does.
                if (($metric->warning_threshold === null && $metric->key !== 'logger_battery') || $metric->states
                    || ! $this->instruments->online($station)) {
                    continue;
                }

                if ($this->instruments->doubtful($station)) {
                    if (($why = $this->instruments->suspicion($station, $metric)) !== null) {
                        $odd[] = ['parameter' => $this->label($station, $metric), 'kejanggalan' => $why];
                    }

                    continue;
                }

                ['value' => $value, 'status' => $status] = $this->instruments->reading($station, $metric);
                $margin = $value === null ? null : $this->instruments->margin($metric, $value);

                // Past its last limit there is no next one to be close to, and
                // that is the most critical a parameter can be.
                if ($margin !== null || ($value !== null && $status !== 'normal')) {
                    $rows[] = [-self::STATUS_RANK[$status], $margin['share'] ?? 0.0, $station, $metric];
                }
            }
        }

        usort($rows, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $closest = array_map(function (array $row) use ($hours, &$sources) {
            $sources[] = $this->source($row[2], $row[3]);

            return $this->project($row[2], $row[3], $hours);
        }, array_slice($rows, 0, 6));

        return new ToolResult([
            'waktu' => $this->stamp($now),
            'horizon_jam' => $hours,
            'paling_dekat_ke_ambang' => $closest,
            'janggal' => $odd,
            'catatan' => 'Yang sudah melewati batas lebih dulu, lalu menurut sisa jarak sebagai persentase rentang normalnya. '.$this->caveat(),
        ], [], $sources);
    }

    /** @param  array<string, mixed>  $args */
    private function simulate(array $args): ToolResult
    {
        $level = $this->instruments->resolve('awlr-hulu.water_level');
        $in = $this->instruments->resolve('awlr-hulu.inflow');
        $out = $this->instruments->resolve('awgc-01.discharge');
        // "281 ha" in the dam's own record; the figure is all that is known
        // about the shape of the reservoir.
        $area = (float) str_replace(',', '.', (string) preg_replace('/[^\d,]/', '', (string) ($this->instruments->dam()->meta['luas_genangan'] ?? ''))) * 1e4;

        if ($level === null || $in === null || $out === null || $area <= 0) {
            return ToolResult::error('Data untuk simulasi belum lengkap: butuh muka air, inflow, outflow, dan luas genangan.');
        }

        $start = $this->instruments->reading(...$level)['value'];
        $qIn = $this->instruments->reading(...$in)['value'];
        $qOut = $this->instruments->reading(...$out)['value'];

        if ($start === null || $qIn === null || $qOut === null) {
            return ToolResult::error('Muka air, inflow, atau outflow belum terbaca, jadi simulasi tidak bisa dimulai.');
        }

        $hours = $this->between($args['jam'] ?? 24, 1, 168);
        $now = $this->instruments->now();
        $scenarioIn = $qIn;
        $scenarioOut = $qOut;
        $assumptions = [];
        $asked = [];

        if (is_numeric($args['hujan_mm'] ?? null)) {
            $rain = $this->between($args['hujan_mm'], 0, 500);
            $gauge = $this->instruments->resolve('awr-01.rainfall_24h');
            $fit = $gauge === null ? null : SeriesMath::correlate(
                $this->instruments->points($in[0], $in[1], $now->subDays(30), $now),
                $this->instruments->points($gauge[0], $gauge[1], $now->subDays(30), $now),
                0,
            );

            if ($fit === null || $fit['slope'] <= 0) {
                return ToolResult::error('Hubungan hujan dan inflow 30 hari terakhir belum cukup jelas untuk dipakai menaksir.');
            }

            $wettest = max(array_column($this->instruments->points($gauge[0], $gauge[1], $now->subDays(30), $now), 1) ?: [0]);
            $scenarioIn = max($qIn, $fit['intercept'] + $fit['slope'] * $rain);
            $asked[] = "hujan {$this->number($rain, 0)} mm dalam 24 jam";
            $assumptions[] = sprintf(
                'Inflow ditaksir dari hubungan hujan–inflow 30 hari terakhir (korelasi %s): sekitar %s m³/s untuk %s mm.',
                $this->number($fit['r'], 2), $this->number($scenarioIn, 1), $this->number($rain, 0),
            );

            if ($rain > $wettest) {
                $assumptions[] = "Hujan terbesar yang pernah terekam hanya {$this->number($wettest, 0)} mm, jadi angka ini perpanjangan garis di luar data. Pada hujan ekstrem inflow sebenarnya bisa lebih tinggi.";
            }
        }

        if (is_numeric($args['inflow'] ?? null)) {
            $scenarioIn = $this->between($args['inflow'], 0, 5000);
            $asked[] = "inflow {$this->number($scenarioIn, 1)} m³/s";
        }

        if (is_numeric($args['bukaan_pintu_cm'] ?? null)) {
            $opening = $this->between($args['bukaan_pintu_cm'], 0, 100);
            $gate = $this->instruments->resolve('awgc-01.gate_opening');
            $fit = $gate === null ? null : SeriesMath::correlate(
                $this->instruments->points($out[0], $out[1], $now->subDays(30), $now),
                $this->instruments->points($gate[0], $gate[1], $now->subDays(30), $now),
                0,
            );

            if ($fit === null || $fit['slope'] <= 0) {
                return ToolResult::error('Hubungan bukaan pintu dan outflow 30 hari terakhir belum cukup jelas untuk dipakai menaksir.');
            }

            $scenarioOut = max(0.0, $fit['intercept'] + $fit['slope'] * $opening);
            $asked[] = "bukaan pintu rata-rata {$this->number($opening, 0)} cm";
            $assumptions[] = sprintf(
                'Outflow ditaksir dari hubungan bukaan–debit 30 hari terakhir (korelasi %s): sekitar %s m³/s. Ini bukan kurva debit pintu yang resmi.',
                $this->number($fit['r'], 2), $this->number($scenarioOut, 1),
            );
        }

        if (is_numeric($args['outflow'] ?? null)) {
            $scenarioOut = $this->between($args['outflow'], 0, 5000);
            $asked[] = "outflow {$this->number($scenarioOut, 1)} m³/s";
        }

        /*
        | Only the *difference* from today's flows is routed through the
        | reservoir, on top of where the level is already drifting. Routing the
        | absolute balance would demand that two flow meters agree with a level
        | gauge to a few per cent, which they never do, and the error would
        | swamp the scenario being asked about.
        */
        $drift = (SeriesMath::perDay($this->instruments->points($level[0], $level[1], $now->subDay(), $now)) ?? 0.0) / 24;
        $extra = (($scenarioIn - $qIn) - ($scenarioOut - $qOut)) * 3600 / $area;
        $at = fn (float $hour, bool $scenario) => $start + ($drift + ($scenario ? $extra : 0.0)) * $hour;
        $end = $at($hours, true);
        $reached = [];

        $dam = $this->instruments->dam();
        $rate = $drift + $extra;
        $limits = [
            ...array_map(fn (array $limit) => [$limit['label'], $limit['value'], $limit['side']], $this->instruments->limits($level[1])),
            // The reservoir's own ends, whatever the thresholds are set to.
            ['muka air minimum', $dam->minimum_water_level, 'bawah'],
            ['puncak bendungan', $dam->crest_elevation, 'atas'],
        ];

        foreach ($limits as [$label, $value, $side]) {
            $ahead = $value !== null && ($side === 'atas' ? $rate > 0 && $value > $start : $rate < 0 && $value < $start);
            $away = $ahead ? ($value - $start) / $rate : INF;

            if ($away <= $hours) {
                $reached[] = ['batas' => $label, 'nilai_batas' => $value, 'sisi' => $side, 'tercapai_dalam_jam' => round($away, 1)];
            }
        }

        usort($reached, fn (array $a, array $b) => $a['tercapai_dalam_jam'] <=> $b['tercapai_dalam_jam']);

        $assumptions[] = sprintf('Luas genangan dianggap tetap %s ha dan debit skenario berlangsung terus selama %s jam.', $this->number($area / 1e4, 0), $this->number($hours, 0));
        $assumptions[] = 'Tren muka air 24 jam terakhir dianggap berlanjut; hanya selisih debit terhadap kondisi sekarang yang menambah atau menguranginya.';

        if ($end < $dam->minimum_water_level || $end > $dam->crest_elevation) {
            $assumptions[] = 'Hasilnya sudah di luar tampungan waduk, tempat hitungan lurus ini tidak berlaku lagi. Baca sebagai "batasnya terlewati", bukan sebagai elevasi.';
        }

        $projected = [
            'nilai' => round($end, 2),
            'status' => $level[1]->statusFor($end),
        ];

        return new ToolResult(
            [
                'waktu' => $this->stamp($now),
                'skenario' => $asked === [] ? 'tanpa perubahan debit' : implode(', ', $asked),
                'lama_jam' => $hours,
                'sekarang' => ['muka_air_mdpl' => round($start, 2), 'inflow_m3s' => round($qIn, 1), 'outflow_m3s' => round($qOut, 1)],
                'debit_skenario' => ['inflow_m3s' => round($scenarioIn, 1), 'outflow_m3s' => round($scenarioOut, 1)],
                'muka_air_tanpa_skenario_mdpl' => round($at($hours, false), 2),
                'muka_air_dengan_skenario_mdpl' => round($end, 2),
                'selisih_akibat_skenario_cm' => round($extra * $hours * 100, 1),
                'status_akhir' => $projected['status'],
                'batas_yang_tercapai' => $reached,
                'jarak_ke_batas_berikutnya' => $this->marginRow($level[1], $end),
                'acuan_elevasi' => $this->levels(),
                'asumsi' => $assumptions,
                'catatan' => 'Perkiraan kasar untuk membantu berpikir, bukan dasar operasi pintu. Keputusan tetap mengikuti pedoman operasi waduk.',
            ],
            array_filter([$this->gauge($level[0], $level[1], $projected, 'Skenario '.$this->number($hours, 0).' jam')]),
            [$this->source(...$level), $this->source(...$in), $this->source(...$out)],
        );
    }

    /* ------------------------------------------------------------------ *
     |  Operations
     * ------------------------------------------------------------------ */

    /** @param  array<string, mixed>  $args */
    private function alerts(array $args): ToolResult
    {
        $status = in_array($args['status'] ?? null, ['aktif', 'selesai', 'semua'], true) ? $args['status'] : 'aktif';
        $station = is_string($args['stasiun'] ?? null) ? $this->instruments->station($args['stasiun']) : null;
        $days = (int) $this->between($args['hari'] ?? 30, 1, 365);
        $rows = $this->alertRows($status, $station, $days);

        return new ToolResult(
            ['status' => $status, 'jumlah' => $this->alertQuery($status, $station, $days)->count(), 'jumlah_aktif' => $this->alertQuery('aktif', $station)->count(), 'ditampilkan' => count($rows), 'peringatan' => $rows, 'arti_level' => [
                'waspada' => 'di luar rentang normal, pantau lebih rapat',
                'siaga' => 'melewati ambang siaga, verifikasi dan siapkan tindakan',
                'bahaya' => 'melewati ambang bahaya, tindakan segera',
            ]],
            [],
            array_values(array_filter(array_map(function (array $row) {
                $found = $row['seri'] === null ? null : $this->instruments->resolve($row['seri']);

                return $found === null ? null : $this->source(...$found);
            }, $rows))),
        );
    }

    /** @param  array<string, mixed>  $args */
    private function maintenance(array $args): ToolResult
    {
        $scope = in_array($args['cakupan'] ?? null, ['aktif', 'riwayat', 'semua'], true) ? $args['cakupan'] : 'aktif';
        $station = is_string($args['stasiun'] ?? null) ? $this->instruments->station($args['stasiun']) : null;
        $today = $this->instruments->now()->startOfDay();

        $rows = collect($this->monitoring->maintenanceTickets($scope, $this->user->deskSide()))
            ->when($station, fn ($rows) => $rows->where('station_code', $station->code))
            ->map(function (array $ticket) use ($today) {
                $due = $ticket['scheduled_for'] ? CarbonImmutable::parse($ticket['scheduled_for'], $today->timezone) : null;
                $last = end($ticket['messages']) ?: null;

                return array_filter([
                    'judul' => $ticket['title'],
                    'stasiun' => $ticket['station'],
                    'kode_stasiun' => $ticket['station_code'],
                    'jenis' => $ticket['type_label'],
                    'status' => $ticket['status'],
                    'prioritas' => $ticket['priority'],
                    'pelaksana' => $ticket['assignee'],
                    'jadwal' => $due?->toDateString(),
                    'terlambat_hari' => $due && $ticket['status'] !== 'selesai' && $due < $today ? (int) $due->diffInDays($today) : null,
                    'selesai' => $ticket['completed_at'],
                    'pesan_terakhir' => $last ? Str::limit("{$last['author']} ({$last['relative']}): {$last['body']}", 220) : null,
                ], fn ($value) => $value !== null);
            })
            ->sortBy([
                fn (array $a, array $b) => ['tinggi' => 0, 'normal' => 1, 'rendah' => 2][$a['prioritas']] <=> ['tinggi' => 0, 'normal' => 1, 'rendah' => 2][$b['prioritas']],
                fn (array $a, array $b) => ($a['jadwal'] ?? '9') <=> ($b['jadwal'] ?? '9'),
            ])
            ->take(20)->values()->all();

        return new ToolResult(['cakupan' => $scope, 'jumlah' => count($rows), 'pekerjaan' => $rows]);
    }

    private function gates(): ToolResult
    {
        $station = $this->instruments->stations()->firstWhere('type', 'gate');

        if ($station === null) {
            return ToolResult::error('Stasiun kontrol pintu tidak ditemukan.');
        }

        $value = function (string $key) use ($station) {
            $metric = $station->metrics->firstWhere('key', $key);

            return $metric === null ? null : $this->instruments->reading($station, $metric);
        };

        $leaves = $station->hotspots()->where('type', 'gate')->get()->map(function ($leaf) use ($value) {
            $number = (int) ($leaf->meta['gate'] ?? 0);
            $stroke = (float) ($leaf->meta['height_cm'] ?? 0) ?: 100.0;
            $opening = $value("gate_opening_{$number}")['value'] ?? null;
            $amps = array_map(fn (string $phase) => $value("gate_current_{$phase}_{$number}")['value'] ?? 0.0, ['r', 's', 't']);
            $mean = array_sum($amps) / 3;

            return [
                'pintu' => $leaf->label,
                'bukaan_cm' => $opening === null ? null : round($opening, 1),
                'target_cm' => round($value("gate_target_{$number}")['value'] ?? 0, 1),
                'persen_langkah' => $opening === null ? null : round($opening / $stroke * 100),
                'arus_rst_ampere' => array_map(fn (float $amp) => round($amp, 2), $amps),
                // At rest the hoist draws a third of an amp and the phases
                // differ by noise; an imbalance only means something under
                // load.
                'ketidakseimbangan_arus_persen' => $mean < 2 ? null : round(max(array_map(fn (float $amp) => abs($amp - $mean), $amps)) / $mean * 100, 1),
            ];
        })->all();

        $orders = GateCommand::query()
            ->where('sensor_station_id', $station->id)
            ->with('user:id,name')
            ->latest('issued_at')
            ->limit(6)
            ->get()
            ->map(fn (GateCommand $order) => [
                'waktu' => $this->stamp($order->issued_at),
                'pintu' => "Pintu {$order->gate}",
                'perintah_cm' => $order->opening,
                // Shown on the gate panel, to the accounts that work it.
                ...$this->can('gates.control') ? ['oleh' => $order->user?->name ?? 'tidak tercatat'] : [],
            ])->all();

        $rows = array_values(array_filter(array_map(function (string $key) use ($station) {
            $metric = $station->metrics->firstWhere('key', $key);

            return $metric === null ? null : $this->readingRow($station, $metric);
        }, ['discharge', 'pool_level', 'head_over_crest', 'gate_opening_1', 'gate_opening_2', 'gate_opening_3'])));

        return new ToolResult(
            [
                'waktu' => $this->stamp($this->instruments->now()),
                'pintu' => $leaves,
                'kondisi_pintu' => $value('gate_status')['display'] ?? null,
                'kondisi_motor' => $value('motor_status')['display'] ?? null,
                'outflow_m3s' => round($value('discharge')['value'] ?? 0, 2),
                'tinggi_limpasan_m' => round($value('head_over_crest')['value'] ?? 0, 3),
                'perintah_terakhir' => $orders,
                'catatan' => $orders === [] ? 'Belum ada perintah manual; pintu mengikuti jadwal otomatis.' : 'Perintah terakhir pada tiap pintu tetap berlaku sampai ada perintah baru.',
                'batasan' => 'Asisten tidak bisa menggerakkan pintu. Perintah diberikan petugas lewat Kontrol Pintu di Digital Twin.',
            ],
            [['type' => 'readings', 'title' => 'Spillway', 'items' => $rows]],
            [$this->source($station, $station->metrics->firstWhere('key', 'gate_opening') ?? $station->metrics->first())],
        );
    }

    private function prisms(): ToolResult
    {
        $lines = [];
        $all = [];

        foreach ($this->instruments->stations()->where('type', 'deformation') as $station) {
            foreach ($this->monitoring->station($station->code)['hotspots'] as $hotspot) {
                if ($hotspot['stakes'] === []) {
                    continue;
                }

                $read = array_values(array_filter($hotspot['stakes'], fn (array $stake) => $stake['linear'] !== null));

                if ($read === []) {
                    continue;
                }

                $lines[] = [
                    'garis' => $hotspot['label'],
                    'sisi' => $hotspot['meta']['side'] ?? null,
                    'rata_rata_mm' => round(array_sum(array_column($read, 'linear')) / count($read), 2),
                    'terbesar_mm' => max(array_column($read, 'linear')),
                    'di_luar_normal' => count(array_filter($read, fn (array $stake) => $stake['status'] !== 'normal')),
                ];

                foreach ($read as $stake) {
                    $all[] = [
                        'patok' => $stake['code'], 'garis' => $hotspot['label'], 'total_mm' => $stake['linear'],
                        'horizontal_mm' => $stake['horizontal'], 'vertikal_mm' => $stake['vertical'], 'status' => $stake['status'],
                    ];
                }
            }
        }

        if ($all === []) {
            return ToolResult::error('Belum ada patok yang terbaca.');
        }

        usort($all, fn (array $a, array $b) => $b['total_mm'] <=> $a['total_mm']);
        $metric = $this->instruments->resolve('adr-02.displacement_h');

        return new ToolResult([
            'jumlah_patok' => count($all),
            'jumlah_per_status' => array_count_values(array_column($all, 'status')),
            'per_garis' => $lines,
            'terbesar' => array_slice($all, 0, 8),
            'ambang_mm' => $metric === null ? null : $this->thresholds($metric[1]),
            'catatan' => 'Angka tiap patok adalah pergeseran kumulatif sejak patok dipasang, sebaran dari pergeseran tubuh bendungan yang diukur ADR-02; bukan bacaan alat terpisah per patok. Riwayat per patok tidak tersimpan: laju hanya bisa dilihat dari adr-02.displacement_h dan adr-02.displacement_v.',
        ], [], $metric === null ? [] : [$this->source(...$metric)]);
    }

    private function section(): ToolResult
    {
        foreach ($this->instruments->stations()->where('type', 'piezometer') as $station) {
            foreach ($this->monitoring->station($station->code)['hotspots'] as $hotspot) {
                $section = $hotspot['section'] ?? null;

                if (! $section) {
                    continue;
                }

                $points = array_map(fn (array $point) => [
                    'kode' => $point['code'], 'letak' => $point['kind'], 'elevasi_mdpl' => $point['elevation'],
                    'jarak_dari_as_m' => $point['offset'], 'tinggi_tekan_m' => $point['head'], 'tekanan_kpa' => $point['pressure'],
                    'freeboard_m' => $point['freeboard'], 'keadaan' => $point['dry'] ? 'kering' : $point['status'],
                ], $section['points']);

                $wet = array_filter($points, fn (array $point) => $point['freeboard_m'] !== null);
                usort($wet, fn (array $a, array $b) => $a['freeboard_m'] <=> $b['freeboard_m']);
                $level = $this->instruments->resolve("{$station->code}.piezo_level");

                return new ToolResult([
                    'garis_freatik_di_as_mdpl' => $section['level'],
                    'garis_freatik_desain_mdpl' => $section['design_phreatic'],
                    'status_terburuk' => $section['status'],
                    'basah' => $section['wet'],
                    'kering' => $section['dry'],
                    'freeboard_terkecil' => array_slice($wet, 0, 3),
                    'titik' => $points,
                    'arti' => 'Freeboard = jarak garis freatik di bawah garis desain. Di bawah 2 m waspada, di bawah 1 m siaga, negatif bahaya. Titik kering di dekat puncak memang diharapkan.',
                    'catatan' => 'Tekanan tiap titik diturunkan dari tinggi piezometrik AVWR dan geometri potongan, yang masih perkiraan sampai gambar desain dimasukkan.',
                ], [], $level === null ? [] : [$this->source(...$level)]);
            }
        }

        return ToolResult::error('Potongan piezometer belum tersedia.');
    }

    /** @param  array<string, mixed>  $args */
    private function devices(array $args): ToolResult
    {
        $only = is_string($args['stasiun'] ?? null) && trim($args['stasiun']) !== '' ? $this->instruments->station($args['stasiun']) : null;
        $now = $this->instruments->now();
        $rows = [];

        foreach ($this->instruments->stations() as $station) {
            $battery = $station->metrics->firstWhere('key', 'logger_battery');

            if ($battery === null || ($only && ! $only->is($station))) {
                continue;
            }

            $read = fn (string $key) => ($metric = $station->metrics->firstWhere('key', $key)) === null
                ? null : $this->instruments->reading($station, $metric);
            $power = $read('logger_battery');
            $points = $this->instruments->points($station, $battery, $now->subDay(), $now);
            $status = array_map(fn (string $key) => $read($key)['status'] ?? 'normal', Instruments::LOGGER);
            usort($status, fn (string $a, string $b) => self::STATUS_RANK[$b] <=> self::STATUS_RANK[$a]);

            $rows[] = [
                'stasiun' => $station->short_name ?? $station->name,
                'kode' => $station->code,
                'online' => $this->instruments->online($station),
                'umur_data_menit' => $power['at'] === null ? null : (int) $power['at']->diffInMinutes($now),
                'baterai_v' => $power['value'] === null ? null : round($power['value'], 2),
                'baterai_terendah_24_jam_v' => $points === [] ? null : round(min(array_column($points, 1)), 2),
                'suhu_boks_c' => round($read('logger_temperature')['value'] ?? 0, 1),
                'kelembapan_boks_persen' => round($read('logger_humidity')['value'] ?? 0, 1),
                'kelengkapan_24_jam_persen' => min(100, round(count($points) / self::SAMPLES_PER_DAY * 100)),
                'status_logger' => $status[0],
                'kalibrasi_terakhir' => $station->calibrated_on?->format('Y-m-d'),
            ];
        }

        usort($rows, fn (array $a, array $b) => [$a['online'], $a['baterai_terendah_24_jam_v'] ?? 0] <=> [$b['online'], $b['baterai_terendah_24_jam_v'] ?? 0]);

        return new ToolResult([
            'waktu' => $this->stamp($now),
            'jumlah' => count($rows),
            'perangkat' => $rows,
            'acuan' => 'Diurutkan dari baterai terlemah. Baterai normal 11,8–14,6 V; kelembapan boks di atas 75% berisiko merusak logger. Data normalnya masuk tiap 15 menit.',
        ]);
    }

    /* ------------------------------------------------------------------ *
     |  Things to look at and press
     * ------------------------------------------------------------------ */

    /** @param  array<string, mixed>  $args */
    private function chart(array $args): ToolResult
    {
        $window = $this->window($args);
        $series = $this->resolveMany($args['seri'] ?? [], self::MAX_CHART_SERIES);

        if ($window === null || is_string($series)) {
            return ToolResult::error($window === null ? $this->badWindow() : $series);
        }

        $units = array_values(array_unique(array_map(fn (array $item) => (string) $item[1]->unit, $series)));

        if (count($units) > 2) {
            return ToolResult::error('Satu grafik hanya memuat dua satuan. Pisahkan menjadi beberapa grafik.');
        }

        [$from, $to] = $window;
        $lines = [];
        $sources = [];
        $drawn = [];

        foreach ($series as [$station, $metric]) {
            $points = SeriesMath::thin($this->instruments->points($station, $metric, $from, $to), self::CHART_POINTS);

            if ($points === []) {
                continue;
            }

            $lines[] = [
                'name' => count($series) > 1 ? $this->label($station, $metric) : $metric->label,
                'unit' => $metric->unit,
                'type' => $metric->chart_type,
                'axis' => array_search((string) $metric->unit, $units, true),
                'points' => array_map(fn (array $point) => ['t' => gmdate('Y-m-d\TH:i:s\Z', $point[0]), 'v' => round($point[1], 4)], $points),
            ];
            $sources[] = $this->source($station, $metric);
            $drawn[] = $this->label($station, $metric);
        }

        if ($lines === []) {
            return ToolResult::error('Tidak ada bacaan untuk digambar pada rentang itu. '.$this->oldest(...$series[0]));
        }

        $title = is_string($args['judul'] ?? null) && trim($args['judul']) !== ''
            ? Str::limit(trim($args['judul']), 90) : implode(' dan ', array_unique($drawn));

        return new ToolResult(
            ['status' => 'Grafik sudah tampil di atas jawaban: '.implode(', ', $drawn).', '.$this->span($from, $to).'.'],
            [[
                'type' => 'chart',
                'title' => $title,
                'range' => $this->span($from, $to),
                'units' => $units,
                'series' => $lines,
                // Thresholds belong to one parameter; every set at once turns
                // the picture into a ladder.
                'thresholds' => count($series) === 1 ? $this->chartThresholds($series[0][1]) : [],
            ]],
            $sources,
        );
    }

    /** @param  array<string, mixed>  $args */
    private function showStation(array $args): ToolResult
    {
        $station = is_string($args['stasiun'] ?? null) ? $this->instruments->station($args['stasiun']) : null;

        if ($station === null) {
            return ToolResult::error($this->unknown((string) ($args['stasiun'] ?? '')));
        }

        $worst = $this->worst($station);

        return new ToolResult(
            ['status' => "Kartu {$station->name} sudah tampil; pengguna bisa membukanya di Digital Twin."],
            [[
                'type' => 'station',
                'code' => $station->code,
                'name' => $station->name,
                'zone' => $station->zone,
                'kind' => $this->monitoring->typeLabel($station->type),
                'status' => $worst,
                'status_label' => config("dam.statuses.{$worst}.label"),
                'thumb' => $station->panoramaThumbUrl(),
                'href' => route('twin.station', $station->code, false),
            ]],
        );
    }

    /** @param  array<string, mixed>  $args */
    private function download(array $args): ToolResult
    {
        $window = $this->window($args);

        if ($window === null) {
            return ToolResult::error($this->badWindow());
        }

        [$from, $to] = $window;

        if (($args['jenis'] ?? '') === 'laporan') {
            if (! $this->can('reports.create')) {
                return ToolResult::error('Akun ini tidak punya hak membuat laporan. Minta administrator atau buka menu Laporan untuk mengunduh laporan yang sudah ada.');
            }

            return new ToolResult(
                ['status' => 'Tombol pembuatan laporan PDF sudah tampil untuk '.$this->span($from, $to).'. Laporan dibuat setelah pengguna menekannya.'],
                [[
                    'type' => 'download',
                    'kind' => 'report',
                    'label' => 'Buat laporan PDF',
                    'detail' => $this->span($from, $to),
                    'payload' => [
                        'period' => 'kustom',
                        'period_start' => $from->toDateString(),
                        'period_end' => $to->toDateString(),
                        'format' => 'pdf',
                        'sections' => ['ringkasan', 'parameter', 'peringatan'],
                    ],
                ]],
            );
        }

        $series = $this->resolveMany($args['seri'] ?? [], self::MAX_SERIES);

        if (is_string($series)) {
            return ToolResult::error($series);
        }

        $labels = array_map(fn (array $item) => $this->label(...$item), $series);

        return new ToolResult(
            ['status' => 'Tombol unduh CSV sudah tampil: '.implode(', ', $labels).', '.$this->span($from, $to).'.'],
            [[
                'type' => 'download',
                'kind' => 'csv',
                'label' => 'Unduh CSV',
                'detail' => implode(', ', $labels).', '.$this->span($from, $to),
                'href' => route('api.assistant.csv', [
                    'seri' => implode(',', array_map(fn (array $item) => "{$item[0]->code}.{$item[1]->key}", $series)),
                    'awal' => $from->format('Y-m-d H:i'),
                    'akhir' => $to->format('Y-m-d H:i'),
                ], false),
            ]],
        );
    }

    /** @param  array<string, mixed>  $args */
    private function ticket(array $args): ToolResult
    {
        $station = is_string($args['stasiun'] ?? null) ? $this->instruments->station($args['stasiun']) : null;
        $title = trim((string) ($args['judul'] ?? ''));

        if ($station === null || $title === '') {
            return ToolResult::error($station === null ? $this->unknown((string) ($args['stasiun'] ?? '')) : 'Judul pekerjaan wajib diisi.');
        }

        return new ToolResult(
            ['status' => 'Draf sudah tampil untuk ditinjau. BELUM terkirim: pengguna harus menekan tombol kirim di kartunya.'],
            [[
                'type' => 'ticket',
                'station' => $station->code,
                'station_name' => $station->name,
                'title' => Str::limit($title, 120, ''),
                'kind' => in_array($args['jenis'] ?? null, ['preventif', 'korektif', 'kalibrasi', 'inspeksi'], true) ? $args['jenis'] : 'korektif',
                'priority' => in_array($args['prioritas'] ?? null, ['rendah', 'normal', 'tinggi'], true) ? $args['prioritas'] : 'normal',
                'body' => Str::limit(trim((string) ($args['uraian'] ?? '')), 1500, ''),
            ]],
        );
    }

    /**
     * The readings behind a CSV button, one row per moment.
     *
     * @param  list<string>  $refs
     * @return array{0: list<string>, 1: list<list<string|float|null>>}|null
     */
    public function table(array $refs, string $from, string $to): ?array
    {
        $window = $this->window(['awal' => $from, 'akhir' => $to]);
        $series = $this->resolveMany($refs, self::MAX_SERIES);

        if ($window === null || is_string($series)) {
            return null;
        }

        $rows = [];

        foreach ($series as $column => [$station, $metric]) {
            foreach ($this->instruments->points($station, $metric, ...$window) as [$at, $value]) {
                $rows[$at] ??= array_fill(0, count($series), null);
                $rows[$at][$column] = round($value, 4);
            }
        }

        ksort($rows);

        return [
            ['Waktu ('.$this->monitoring->zoneLabel($this->instruments->now()).')', ...array_map(
                fn (array $item) => trim($this->label(...$item).' ('.$item[1]->unit.')', ' ()').($item[1]->unit ? ')' : ''),
                $series,
            )],
            array_map(
                fn (int $at, array $values) => [$this->instruments->local($at)->format('Y-m-d H:i'), ...$values],
                array_keys($rows), $rows,
            ),
        ];
    }

    /* ------------------------------------------------------------------ *
     |  Building blocks
     * ------------------------------------------------------------------ */

    private function can(string $ability): bool
    {
        return (bool) $this->user?->can($ability);
    }

    /**
     * Resolve several references, or say which one could not be.
     *
     * @return list<array{0: SensorStation, 1: SensorMetric}>|string
     */
    private function resolveMany(mixed $refs, int $limit): array|string
    {
        $found = [];

        foreach (array_slice(array_filter((array) $refs, is_string(...)), 0, $limit) as $ref) {
            $item = $this->instruments->resolve($ref);

            if ($item === null) {
                return $this->unknown($ref);
            }

            $found["{$item[0]->code}.{$item[1]->key}"] = $item;
        }

        return $found === [] ? 'Sebutkan minimal satu parameter, mis. "awlr-hulu.water_level".' : array_values($found);
    }

    /** An unknown name is answered with the names that would have worked. */
    private function unknown(string $ref): string
    {
        $station = $this->instruments->station((string) strtok($ref, '.:/'));

        return $station === null
            ? "\"{$ref}\" tidak ada di katalog. Stasiun yang ada: ".$this->instruments->stations()->pluck('code')->implode(', ').'.'
            : "\"{$ref}\" tidak ada. Parameter {$station->code}: ".$station->metrics->pluck('key')->implode(', ').'.';
    }

    private function badWindow(): string
    {
        return 'Tanggal awal/akhir harus YYYY-MM-DD atau YYYY-MM-DD HH:MM dan benar-benar ada.';
    }

    /**
     * A window in the dam's own time, or null when it does not parse.
     *
     * @param  array<string, mixed>  $args
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private function window(array $args): ?array
    {
        $from = $this->moment($args['awal'] ?? null, false);
        $to = $this->moment($args['akhir'] ?? null, true);

        if ($from === null || $to === null) {
            return null;
        }

        if ($from > $to) {
            [$from, $to] = [$to->startOfDay(), $from->endOfDay()];
        }

        $to = min($to, $this->instruments->now());

        return [max($from, $to->subDays(self::MAX_DAYS)), $to];
    }

    private function moment(mixed $text, bool $end): ?CarbonImmutable
    {
        if (! is_string($text) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/', trim($text), $part)
            || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', "{$part[1]}-{$part[2]}-{$part[3]}", $this->instruments->dam()->timezone);

        return isset($part[4])
            ? $day->setTime(min(23, (int) $part[4]), min(59, (int) $part[5]))
            : ($end ? $day->endOfDay() : $day);
    }

    private function between(mixed $value, float $low, float $high): float
    {
        return max($low, min($high, is_numeric($value) ? (float) $value : $low));
    }

    /** @return list<string> */
    private function labels(mixed $refs): array
    {
        return array_values(array_filter(array_map(
            fn ($ref) => is_string($ref) && ($found = $this->instruments->resolve($ref)) !== null ? $found[1]->label : null,
            (array) $refs,
        )));
    }

    public function label(SensorStation $station, SensorMetric $metric): string
    {
        return $metric->label.' ('.($station->short_name ?? $station->name).')';
    }

    /** One parameter as the reasoner reads it. */
    private function current(SensorStation $station, SensorMetric $metric): array
    {
        $reading = $this->instruments->reading($station, $metric);
        $value = $reading['value'];

        return [
            'seri' => "{$station->code}.{$metric->key}",
            'nama' => $this->label($station, $metric),
            'nilai' => $metric->stateLabel($value) ?? ($value === null ? null : round($value, max(2, $metric->decimals))),
            'satuan' => $metric->states ? null : $metric->unit,
            'status' => $reading['status'],
            'waktu' => $reading['at']?->format('Y-m-d H:i'),
            'ke_batas_berikutnya' => $value === null ? null : $this->marginRow($metric, $value),
            ...($past = $value === null ? null : $this->instruments->crossed($metric, $value)) === null ? [] : [
                'batas_terlewati' => ['batas' => $past['label'], 'nilai_batas' => $past['value'], 'sisi' => $past['side']],
            ],
        ];
    }

    private function marginRow(SensorMetric $metric, float $value): ?array
    {
        $margin = $this->instruments->margin($metric, $value);

        return $margin === null ? null : [
            'batas' => $margin['label'],
            'nilai_batas' => $margin['value'],
            'sisi' => $margin['side'],
            'jarak' => round($margin['gap'], max(2, $metric->decimals)),
        ];
    }

    /** One line of a readings card. */
    private function readingRow(SensorStation $station, SensorMetric $metric): array
    {
        $reading = $this->instruments->reading($station, $metric);

        return [
            'station' => $station->code,
            'station_name' => $station->short_name ?? $station->name,
            'metric' => $metric->key,
            'label' => $metric->label,
            'value' => $reading['value'] === null ? '—' : $this->instruments->format($reading['value'], $metric, false),
            'unit' => $metric->states ? null : $metric->unit,
            'status' => $reading['status'],
            'status_label' => config("dam.statuses.{$reading['status']}.label"),
        ];
    }

    private function source(SensorStation $station, SensorMetric $metric): array
    {
        return [
            'station' => $station->code,
            'name' => $station->short_name ?? $station->name,
            'metric' => $metric->key,
            'label' => $metric->label,
            'at' => $this->instruments->reading($station, $metric)['at']?->format('H.i'),
        ];
    }

    private function worst(SensorStation $station): string
    {
        if (! $this->instruments->online($station)) {
            return 'offline';
        }

        $readings = [];

        foreach ($station->metrics as $metric) {
            $readings[$metric->key] = ['value' => $this->instruments->reading($station, $metric)['value']];
        }

        return $this->monitoring->stationStatus($station, $readings);
    }

    /** @param  array<string, float|int|null>  $summary */
    private function describe(array $summary, SensorMetric $metric): array
    {
        $digits = max(2, $metric->decimals);

        return [
            'terendah' => round($summary['min'], $digits),
            'waktu_terendah' => $this->stamp($summary['min_at']),
            'tertinggi' => round($summary['max'], $digits),
            'waktu_tertinggi' => $this->stamp($summary['max_at']),
            'rata_rata' => round($summary['mean'], $digits),
            'awal' => round($summary['first'], $digits),
            'terakhir' => round($summary['last'], $digits),
            'perubahan' => round($summary['change'], $digits),
            'laju_per_hari' => $summary['per_day'] === null ? null : round($summary['per_day'], $digits + 1),
            'jumlah_bacaan' => $summary['count'],
        ];
    }

    /**
     * Rows of a series per hour or per day.
     *
     * @param  list<array{0: int, 1: float}>  $points
     */
    private function rows(array $points, SensorMetric $metric, bool $hourly): array
    {
        $groups = [];

        foreach ($points as [$at, $value]) {
            $groups[$this->instruments->local($at)->format($hourly ? 'Y-m-d H:00' : 'Y-m-d')][] = $value;
        }

        $digits = max(2, $metric->decimals);

        return array_map(
            fn (string $when, array $values) => ['waktu' => $when, 'rata_rata' => round(array_sum($values) / count($values), $digits)]
                + ($hourly ? [] : ['terendah' => round(min($values), $digits), 'tertinggi' => round(max($values), $digits)]),
            array_keys($groups), $groups,
        );
    }

    /** What rain fell, by day. */
    private function rain(SensorStation $station, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = $this->instruments->rainDays($station, $from, $to);
        $wet = array_filter($days, fn (float $mm) => $mm >= 1.0);
        $rolling = $station->metrics->firstWhere('key', 'rainfall_24h');
        $intensity = $station->metrics->firstWhere('key', 'rainfall_intensity');
        $last = null;

        if ($intensity !== null) {
            foreach ($this->instruments->points($station, $intensity, $from, $to) as [$at, $value]) {
                $last = $value > 0 ? $at : $last;
            }
        }

        arsort($wet);

        return [
            'total_mm' => round(array_sum($days), 1),
            'hari_hujan' => count($wet),
            'hari_tercatat' => count($days),
            'hari_terbasah' => $wet === [] ? null : ['tanggal' => array_key_first($wet), 'mm' => reset($wet)],
            'hujan_terakhir' => $last === null ? null : $this->stamp($last),
            '24_jam_terakhir_mm' => $rolling === null ? null : round($this->instruments->reading($station, $rolling)['value'] ?? 0, 1),
            'per_hari_mm' => $days,
            'keterangan' => 'Total per hari kalender 00.00–24.00 waktu setempat. Hari hujan = 1 mm atau lebih.',
        ];
    }

    /**
     * Whether, when, and for how long a limit was crossed.
     *
     * @param  list<array{0: int, 1: float}>  $points
     */
    private function crossings(array $points, SensorMetric $metric): array|string
    {
        $crossed = [];
        // By the hour: the last days are stored four times as densely, and
        // counted reading by reading they weighed four times as much.
        $hours = SeriesMath::hourly($points);

        foreach ($this->instruments->limits($metric) as $limit) {
            $past = fn (float $value) => $limit['side'] === 'atas' ? $value >= $limit['value'] : $value < $limit['value'];
            $over = array_filter($points, fn (array $point) => $past($point[1]));

            if ($over !== []) {
                $crossed[] = [
                    'batas' => $limit['label'], 'nilai_batas' => $limit['value'],
                    'pertama' => $this->stamp(reset($over)[0]), 'terakhir' => $this->stamp(end($over)[0]),
                    'persen_waktu' => round(count(array_filter($hours, $past)) / count($hours) * 100, 1),
                ];
            }
        }

        return $crossed === [] ? 'Selalu di dalam batas normal pada rentang ini.' : $crossed;
    }

    /**
     * The steepest rise and fall over any 24 hours.
     *
     * @param  list<array{0: int, 1: float}>  $points
     * @return array{naik: ?array, turun: ?array}
     */
    private function swing(array $points): array
    {
        $hourly = SeriesMath::hourly($points);
        $up = $down = null;

        foreach ($hourly as $hour => $value) {
            if (! isset($hourly[$hour + 24])) {
                continue;
            }

            $change = $hourly[$hour + 24] - $value;
            $row = ['from' => $hour * 3600, 'to' => ($hour + 24) * 3600, 'start' => $value, 'end' => $hourly[$hour + 24], 'change' => $change];
            $up = $change > ($up['change'] ?? 0) ? $row : $up;
            $down = $change < ($down['change'] ?? 0) ? $row : $down;
        }

        return ['naik' => $up, 'turun' => $down];
    }

    private function swingRow(?array $swing, SensorMetric $metric): ?array
    {
        $digits = max(2, $metric->decimals);

        return $swing === null ? null : [
            'mulai' => $this->stamp($swing['from']), 'sampai' => $this->stamp($swing['to']),
            'dari' => round($swing['start'], $digits), 'ke' => round($swing['end'], $digits),
            'perubahan' => round($swing['change'], $digits),
        ];
    }

    /** What a driver did across the same 24 hours. */
    private function during(array $points, SensorMetric $metric, array $swing): ?string
    {
        $inside = array_values(array_filter($points, fn (array $point) => $point[0] >= $swing['from'] - 6 * 3600 && $point[0] <= $swing['to']));

        if ($inside === []) {
            return null;
        }

        $values = array_column($inside, 1);

        return sprintf('dari %s, puncak %s', $this->amount($values[0], $metric), $this->amount(max($values), $metric));
    }

    /** A round step of a driver, for "tiap naik sekian". */
    private function nudge(SensorMetric $metric): float
    {
        return match ($metric->unit) {
            'mm', 'm³/s', 'cm', '%' => 10.0,
            'W/m²' => 100.0,
            'mdpl', 'm' => 0.5,
            default => 1.0,
        };
    }

    /** Where a parameter is heading if nothing changes. */
    private function project(SensorStation $station, SensorMetric $metric, float $hours): ?array
    {
        $value = $this->instruments->reading($station, $metric)['value'];

        if ($value === null) {
            return null;
        }

        $now = $this->instruments->now();
        $points = $this->instruments->points($station, $metric, $now->subHours(72), $now);
        $perDay = SeriesMath::perDay($points);
        $lately = SeriesMath::perDay(array_values(array_filter($points, fn (array $point) => $point[0] >= $now->subDay()->getTimestamp())));

        /*
        | A straight line is only drawn through something that is still going
        | straight. Three days that hold a storm and the drying after it
        | average out to a steep slope the last day no longer follows, and
        | extending that one had turbidity at minus fifteen by the weekend.
        */
        $steady = $perDay !== null && $lately !== null && $perDay * $lately > 0
            && abs($lately) >= abs($perDay) / 2 && abs($lately) <= abs($perDay) * 2;
        $end = $steady ? $value + $perDay * $hours / 24 : $value;

        if ($metric->normal_min !== null && $metric->normal_min >= 0) {
            $end = max(0.0, $end);
        }

        $reached = [];

        foreach ($this->instruments->limits($metric) as $limit) {
            $away = $steady ? ($limit['value'] - $value) / $perDay * 24 : 0.0;
            $ahead = $limit['side'] === 'atas' ? $limit['value'] > $value : $limit['value'] < $value;

            if ($limit['side'] === 'bawah' && in_array($metric->key, self::EASES_DOWN, true)) {
                continue;
            }

            if ($ahead && $away > 0 && $away <= 24 * 30) {
                $reached[] = ['batas' => $limit['label'], 'nilai_batas' => $limit['value'], 'dalam_jam' => round($away)];
            }
        }

        $digits = max(2, $metric->decimals);

        return $this->current($station, $metric) + [
            'laju_72_jam_per_hari' => $perDay === null ? null : round($perDay, $digits + 1),
            'laju_24_jam_per_hari' => $lately === null ? null : round($lately, $digits + 1),
            'tren_tetap' => $steady,
            'proyeksi' => $steady ? ['nilai' => round($end, $digits), 'status' => $metric->statusFor($end)] : null,
            'batas_tercapai_bila_tren_berlanjut' => match (true) {
                ! $steady => 'tidak diproyeksikan: arah atau lajunya berubah dalam 72 jam terakhir',
                $reached === [] => 'tidak ada dalam 30 hari ke depan',
                default => $reached,
            },
        ];
    }

    private function caveat(): string
    {
        return 'Proyeksi menarik garis lurus dari tren 72 jam terakhir, dan hanya dibuat bila 24 jam terakhir masih mengikutinya. Hujan baru atau perubahan operasi pintu langsung membatalkannya.';
    }

    /**
     * A staff gauge: where the reading stands against its own limits.
     *
     * @param  array{nilai: float, status: string}|null  $projected
     */
    private function gauge(SensorStation $station, SensorMetric $metric, ?array $projected, string $caption): ?array
    {
        $reading = $this->instruments->reading($station, $metric);
        $limits = $this->instruments->limits($metric);

        if ($reading['value'] === null || count($limits) < 2) {
            return null;
        }

        // A staff is read to the centimetre; "95,500" only takes up room.
        $short = fn (float $value) => rtrim(rtrim($this->number($value, min(3, $metric->decimals)), '0'), ',');

        $marks = array_map(fn (array $limit) => [
            'value' => $limit['value'],
            'label' => ucfirst(str_replace('ambang ', '', $limit['label'])),
            'status' => $limit['status'],
            'side' => $limit['side'],
            'formatted' => $short($limit['value']),
        ], $limits);

        return [
            'type' => 'gauge',
            'title' => $metric->label,
            'station' => $station->short_name ?? $station->name,
            'unit' => $metric->unit,
            'value' => $reading['value'],
            'formatted' => $this->instruments->format($reading['value'], $metric, false),
            'status' => $reading['status'],
            'marks' => $marks,
            'projected' => $projected === null ? null : [
                'value' => $projected['nilai'],
                'formatted' => $short($projected['nilai']),
                'status' => $projected['status'],
                'caption' => $caption,
            ],
        ];
    }

    /** The elevations a reservoir reading is judged against. */
    private function levels(): array
    {
        $dam = $this->instruments->dam();

        return [
            'muka_air_minimum' => $dam->minimum_water_level,
            'muka_air_normal' => $dam->normal_water_level,
            'muka_air_banjir' => $dam->flood_water_level,
            'puncak_bendungan' => $dam->crest_elevation,
            'satuan' => 'mdpl',
        ];
    }

    private function thresholds(SensorMetric $metric): array
    {
        return array_map(fn (array $limit) => ['batas' => $limit['label'], 'nilai' => $limit['value']], $this->instruments->limits($metric));
    }

    private function chartThresholds(SensorMetric $metric): array
    {
        return array_values(array_map(
            fn (array $limit) => [
                'value' => $limit['value'],
                'label' => ucfirst(str_replace('ambang ', '', $limit['label'])),
                // The end of the normal band is drawn green, as on Analisa.
                'color' => config('dam.statuses.'.($limit['label'] === 'batas normal' ? 'normal' : $limit['status']).'.color'),
            ],
            array_filter($this->instruments->limits($metric), fn (array $limit) => $limit['side'] === 'atas'),
        ));
    }

    /** @return Builder<Alert> */
    private function alertQuery(string $status, ?SensorStation $station = null, int $days = 30): Builder
    {
        return Alert::query()
            ->where('dam_id', $this->instruments->dam()->id)
            ->when($status === 'aktif', fn ($query) => $query->active())
            ->when($status === 'selesai', fn ($query) => $query->whereNotNull('resolved_at'))
            // Standing at any time in the window, not only raised in it: one
            // that ended this morning belongs in this morning's handover.
            ->when($status !== 'aktif', fn ($query) => $query->where(fn ($query) => $query
                ->where('triggered_at', '>=', now()->subDays($days))
                ->orWhere('resolved_at', '>=', now()->subDays($days))
                ->orWhereNull('resolved_at')))
            ->when($station, fn ($query) => $query->where('sensor_station_id', $station->id));
    }

    /** @return list<array<string, mixed>> the ones still standing first, then by severity */
    private function alertRows(string $status, ?SensorStation $station = null, int $days = 30): array
    {
        return $this->alertQuery($status, $station, $days)
            ->with('station:id,code,name,short_name')
            ->orderByRaw('CASE WHEN resolved_at IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw("CASE level WHEN 'bahaya' THEN 0 WHEN 'siaga' THEN 1 ELSE 2 END")
            ->orderByDesc('triggered_at')
            ->limit(20)
            ->get()
            ->map(function (Alert $alert) {
                $found = $alert->station && $alert->metric_key
                    ? $this->instruments->resolve("{$alert->station->code}.{$alert->metric_key}") : null;

                return array_filter([
                    'level' => $alert->level,
                    'judul' => $alert->title,
                    'pesan' => $alert->message,
                    'stasiun' => $alert->station?->name,
                    'seri' => $found === null ? null : "{$found[0]->code}.{$found[1]->key}",
                    'nilai_tercatat' => $found === null || $alert->value === null ? $alert->value : $this->instruments->format($alert->value, $found[1]),
                    'ambang' => $found === null || $alert->threshold === null ? $alert->threshold : $this->instruments->format($alert->threshold, $found[1]),
                    'nilai_sekarang' => $found === null ? null : $this->instruments->reading(...$found)['display'],
                    'mulai' => $this->stamp($alert->triggered_at),
                    'selesai' => $alert->resolved_at ? $this->stamp($alert->resolved_at) : null,
                    'diakui_oleh' => $alert->acknowledged_by,
                    'kejanggalan' => $found === null || $alert->resolved_at ? null : ($this->instruments->suspicion(...$found)
                        ?? ($this->instruments->doubtful($found[0]) ? 'Parameter lain di stasiun yang sama terbaca mustahil, jadi angka ini ikut diragukan.' : null)),
                ], fn ($value, $key) => $value !== null || $key === 'seri', ARRAY_FILTER_USE_BOTH);
            })
            ->all();
    }

    private function oldest(SensorStation $station, SensorMetric $metric): string
    {
        $now = $this->instruments->now();
        $points = $this->instruments->points($station, $metric, $now->subDays(self::MAX_DAYS), $now);

        return $points === [] ? 'Parameter ini tidak punya bacaan dalam '.self::MAX_DAYS.' hari terakhir.' : 'Data tertua dalam '.self::MAX_DAYS.' hari terakhir: '.$this->stamp($points[0][0]).'.';
    }

    private function amount(float $value, SensorMetric $metric, bool $difference = false): string
    {
        $unit = $difference && $metric->unit === 'mdpl' ? 'm' : $metric->unit;

        return $this->number($value, abs($value) >= 100 ? 0 : max(1, min(2, $metric->decimals))).($unit ? " {$unit}" : '');
    }

    private function number(float $value, int $digits): string
    {
        return number_format($value, $digits, ',', '.');
    }

    private function stamp(int|\DateTimeInterface $moment): string
    {
        return $this->instruments->local(is_int($moment) ? $moment : CarbonImmutable::instance($moment))->format('Y-m-d H:i');
    }

    /** "16–23 Des 2026", the way a person writes a range. */
    public function span(CarbonImmutable $from, CarbonImmutable $to): string
    {
        $month = fn (CarbonImmutable $day) => ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'][$day->month - 1];

        if ($from->isSameDay($to)) {
            $whole = $from->format('H:i') === '00:00' && $to->format('H:i') === '23:59';

            return "{$from->day} {$month($from)} {$from->year}".($whole ? '' : ' '.$from->format('H.i').'–'.$to->format('H.i'));
        }

        return match (true) {
            $from->isSameMonth($to) => "{$from->day}–{$to->day} {$month($to)} {$to->year}",
            $from->year === $to->year => "{$from->day} {$month($from)} – {$to->day} {$month($to)} {$to->year}",
            default => "{$from->day} {$month($from)} {$from->year} – {$to->day} {$month($to)} {$to->year}",
        };
    }
}
