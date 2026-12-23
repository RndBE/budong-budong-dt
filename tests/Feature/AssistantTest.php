<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\AssistantMessage;
use App\Models\GateCommand;
use App\Models\MaintenanceTask;
use App\Models\SensorReading;
use App\Models\SensorStation;
use App\Models\User;
use App\Services\Assistant\Toolbox;
use App\Services\Telemetry\ReadingSimulator;
use Carbon\CarbonImmutable;
use Database\Seeders\DamSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\StationSeeder;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The assistant: what it answers with and without a language model, what it may
 * see, and what it must never do.
 *
 * No test here reaches a real model. `phpunit.xml` pins the driver to the
 * built-in analyst, and the tests that want a model fake one.
 */
class AssistantTest extends TestCase
{
    use RefreshDatabase;

    /** Where questions go into history; the other stations only need a present. */
    private const TEN_DAYS = ['awr-01', 'awlr-hulu', 'awgc-01', 'v-notch', 'avwr-01', 'adr-02'];

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        // The simulator is a pure function of the clock, so a fixed moment is
        // the same ten days of readings on every machine.
        $this->travelTo(CarbonImmutable::parse('2026-12-23 11:30', 'Asia/Makassar'));
        $this->seed([RoleSeeder::class, DamSeeder::class, StationSeeder::class]);

        $simulator = app(ReadingSimulator::class);
        $now = CarbonImmutable::now();

        SensorStation::query()->with('metrics', 'dam')->get()->each(fn (SensorStation $station) => $simulator->fill(
            $station, $now->subDays(in_array($station->code, self::TEN_DAYS, true) ? 10 : 1), $now, 60,
        ));

        $this->operator = User::factory()->create(['role' => 'operator', 'name' => 'Operator Uji']);
        Http::preventStrayRequests();
    }

    /**
     * Ask over the wire and take the event stream apart.
     *
     * @param  array<string, mixed>  $more
     * @return array{raw: string, events: list<array<string, mixed>>, text: string, steps: list<string>, cards: list<string>, done: array<string, mixed>, conversation: ?string}
     */
    private function ask(string $question, array $more = [], ?User $as = null): array
    {
        $raw = $this->actingAs($as ?? $this->operator)
            ->postJson('/api/assistant/chat', ['message' => $question] + $more)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8')
            ->streamedContent();

        $events = array_values(array_filter(array_map(
            fn (string $chunk) => str_starts_with($chunk, 'data: {') ? json_decode(substr($chunk, 6), true) : null,
            explode("\n\n", $raw),
        )));

        return [
            'raw' => $raw,
            'events' => $events,
            'text' => implode('', array_column($events, 'token')),
            'steps' => array_column($events, 'step'),
            'cards' => array_column(array_column($events, 'card'), 'type'),
            'done' => array_column($events, 'done')[0] ?? [],
            'conversation' => $events[0]['start']['conversation'] ?? null,
        ];
    }

    private function configure(): void
    {
        config(['assistant.driver' => 'auto', 'assistant.model' => [
            'base_url' => 'https://model.test/v1', 'api_key' => 'kunci-uji', 'name' => 'uji',
            'max_tokens' => 500, 'reasoning' => 'high', 'timeout' => 20,
        ]]);
    }

    /** What one tool answers, past the wire and the wording. */
    private function tool(string $name, array $args = [], ?User $as = null): array
    {
        return app(Toolbox::class)->actingAs($as ?? $this->operator)->run($name, $args)->data;
    }

    /** @return Builder<SensorReading> */
    private function readings(string $station, ?string $metric = null): Builder
    {
        return SensorReading::query()
            ->where('sensor_station_id', SensorStation::query()->where('code', $station)->value('id'))
            ->when($metric, fn ($query) => $query->where('metric_key', $metric));
    }

    /** Point the assistant at a pretend model that replies with these streams, in turn. */
    private function model(string ...$streams): void
    {
        $this->configure();
        $sequence = Http::fakeSequence('model.test/*');

        foreach ($streams as $stream) {
            $sequence->push($stream, 200, ['Content-Type' => 'text/event-stream']);
        }
    }

    /**
     * A stream that never says it is over.
     *
     * @param  array<string, mixed>  ...$deltas
     */
    private function starts(array ...$deltas): string
    {
        return implode('', array_map(
            fn (array $delta) => 'data: '.json_encode(['choices' => [['delta' => $delta]]])."\n\n", $deltas,
        ));
    }

    /** @param  array<string, mixed>  ...$deltas */
    private function says(array ...$deltas): string
    {
        return $this->starts(...$deltas)."data: [DONE]\n\n";
    }

    /* ------------------------------------------------------------ on its own */

    public function test_a_question_is_answered_as_a_stream_and_kept(): void
    {
        $answer = $this->ask('Bagaimana kondisi bendungan sekarang?');

        $this->assertSame('local', $answer['events'][0]['start']['mode']);
        $this->assertSame(['Memeriksa seluruh instrumen bendungan'], $answer['steps']);
        $this->assertSame(['readings'], $answer['cards']);
        $this->assertStringContainsString('Muka air waduk', $answer['text']);
        $this->assertStringEndsWith("data: [DONE]\n\n", $answer['raw']);
        $this->assertNotEmpty($answer['done']['suggestions']);

        // Which tool ran and with what is the server's business.
        $this->assertStringNotContainsString('kondisi_bendungan', $answer['raw']);

        $this->assertSame(['user', 'assistant'], AssistantMessage::query()->orderBy('id')->pluck('role')->all());

        $this->getJson("/api/assistant/conversations/{$answer['conversation']}")
            ->assertOk()
            ->assertJsonPath('data.0.text', 'Bagaimana kondisi bendungan sekarang?')
            ->assertJsonPath('data.1.text', $answer['text'])
            ->assertJsonPath('data.1.cards.0.type', 'readings');
    }

    public function test_a_figure_in_an_answer_is_the_one_on_the_dashboard(): void
    {
        $shown = $this->actingAs($this->operator)->getJson('/api/dashboard')->json('primary');
        $level = collect($shown)->firstWhere('metric', 'water_level')['value'];

        $this->assertStringContainsString(number_format($level, 3, ',', '.'), $this->ask('Berapa muka air waduk sekarang?')['text']);
    }

    public function test_a_follow_up_knows_what_was_talked_about(): void
    {
        $first = $this->ask('Tren debit rembesan 7 hari terakhir');
        $second = $this->ask('Kenapa begitu?', ['conversation' => $first['conversation']]);

        $this->assertSame($first['conversation'], $second['conversation']);
        $this->assertStringContainsString('Debit Rembesan', $second['steps'][0]);
    }

    public function test_the_open_page_gives_ini_a_meaning(): void
    {
        $answer = $this->ask('Kenapa ini berubah?', ['page' => ['title' => 'Digital Twin', 'station' => 'avwr-01', 'metric' => 'pore_pressure']]);

        $this->assertStringContainsString('Tekanan Air Pori', $answer['steps'][0]);
        $this->assertStringContainsString('muka air waduk', $answer['text']);
    }

    /** Every question the panel offers, and every one those answers offer in turn. */
    public function test_no_question_is_offered_that_cannot_be_answered(): void
    {
        config(['assistant.limit.questions' => 1000]);

        preg_match_all("/text: '([^']+)'/", file_get_contents(resource_path('js/components/assistant.js')), $openers);
        $queue = array_map(fn (string $text) => [$text, null], $openers[1]);
        $asked = [];

        $this->assertGreaterThan(8, count($queue));

        while ([$question, $conversation] = array_shift($queue)) {
            if (isset($asked[$question])) {
                continue;
            }

            $answer = $this->ask($question, ['conversation' => $conversation]);
            $asked[$question] = true;

            $this->assertNotSame('', trim($answer['text']), $question);
            $this->assertStringNotContainsString('Saya belum bisa menjawab', $answer['text'], $question);
            $this->assertSame([], array_column($answer['events'], 'error'), $question);

            foreach ($answer['done']['suggestions'] as $next) {
                $queue[] = [$next, $answer['conversation']];
            }
        }

        $this->assertGreaterThan(20, count($asked));
    }

    public function test_it_says_plainly_that_the_readings_are_simulated(): void
    {
        $this->assertStringContainsString('simulator', $this->ask('Apakah data ini asli?')['text']);

        config(['assistant.simulated' => false]);
        $this->assertStringNotContainsString('simulator', $this->ask('Apakah data ini asli?')['text']);
    }

    public function test_a_feed_that_stopped_is_not_called_now(): void
    {
        $this->assertStringNotContainsString('Bacaan terakhir masuk', $this->ask('Bagaimana kondisi bendungan sekarang?')['text']);

        $this->travel(2)->days();
        // Said before the figure, which is read as it stands.
        $this->assertStringStartsWith(
            "**Ini bukan keadaan sekarang.** Bacaan terakhir masuk 23/12/2026 pukul 11.30, sekitar 2 hari yang lalu.\n\n**Muka Air Waduk",
            $this->ask('Berapa muka air waduk sekarang?')['text'],
        );
        $this->assertStringNotContainsString('Bacaan terakhir masuk', $this->ask('Apa saja yang bisa kamu lakukan?')['text']);

        $this->model($this->says(['content' => 'Baik.']));
        $this->ask('Halo');
        Http::assertSent(fn (Request $request) => str_contains($request->body(), 'sekitar 2 hari yang lalu'));
    }

    public function test_one_silent_logger_is_reported_and_not_read_as_normal(): void
    {
        $this->readings('v-notch')->where('recorded_at', '>=', now()->subHours(30))->delete();

        $overview = $this->ask('Bagaimana kondisi bendungan sekarang?')['text'];
        $this->assertStringContainsString('V-Notch — Ukur Rembesan Hilir** tidak mengirim data sejak kemarin', $overview);

        $this->assertStringContainsString('V-Notch Rembesan', $this->ask('Logger mana yang bermasalah?')['text']);
        $this->assertStringContainsString('status offline', $this->ask('Berapa debit rembesan sekarang?')['text']);

        // A clock set a day ahead must not make everybody else look late.
        $this->readings('awr-01')->where('recorded_at', '>=', now()->subHour())->update(['recorded_at' => now()->addDay()]);
        $this->assertCount(1, $this->tool('kondisi_bendungan')['stasiun_terputus']);
    }

    /* --------------------------------------------- never safer than it is */

    public function test_the_worst_thing_known_decides_the_verdict(): void
    {
        // Every parameter is fine; one prism on the face is past its limit.
        $data = $this->tool('kondisi_bendungan');
        $this->assertContains('bahaya', array_column($data['temuan_per_titik']['patok_geser']['siaga_dan_bahaya'], 'status'));
        $this->assertSame('bahaya', $data['status_terburuk']);

        $this->readings('awlr-hilir', 'water_level')->update(['value' => 30.2]);
        $text = $this->ask('Apakah bendungan aman?')['text'];

        $this->assertStringContainsString('level bahaya', explode('**', $text)[1]);
        $this->assertStringNotContainsString('Umumnya aman', $text);
    }

    public function test_a_reservoir_running_empty_is_not_safe(): void
    {
        $text = $this->ask('Kalau pintu dibuka 100 cm selama 7 hari, apakah aman?')['text'];

        $this->assertStringStartsWith('**Perlu diantisipasi.**', $text);
        $this->assertStringContainsString('di luar tampungan waduk', $text);
        $this->assertSame(['batas bawah normal', 'muka air minimum'], array_column(
            $this->tool('simulasi_waduk', ['bukaan_pintu_cm' => 100, 'jam' => 168])['batas_yang_tercapai'], 'batas',
        ));
    }

    public function test_what_is_past_its_last_limit_is_the_most_critical(): void
    {
        $this->readings('v-notch', 'seepage_flow')->update(['value' => 50]);
        $this->readings('awr-01', 'logger_battery')->update(['value' => 10.9]);

        $first = array_column($this->tool('proyeksi_ambang')['paling_dekat_ke_ambang'], 'seri');
        $this->assertSame('v-notch.seepage_flow', $first[0]);

        $this->assertStringContainsString('batasnya sudah terlewati', $this->ask('Parameter mana yang paling kritis?')['text']);
        $this->assertSame('bawah', $this->tool('proyeksi_ambang', ['parameter' => 'awr-01.logger_battery'])['batas_terlewati']['sisi']);
        $this->assertArrayHasKey('error', $this->tool('proyeksi_ambang', ['parameter' => 'awgc-01.gate_status']));
    }

    public function test_a_warning_still_standing_is_never_cut_from_the_list(): void
    {
        $station = SensorStation::query()->where('code', 'v-notch')->firstOrFail();
        $alert = fn (string $level, ?string $resolved, int $days) => Alert::query()->create([
            'dam_id' => $station->dam_id, 'sensor_station_id' => $station->id, 'level' => $level, 'category' => 'uji', 'title' => ucfirst($level).' uji', 'message' => '',
            'metric_key' => 'seepage_flow', 'value' => 40, 'threshold' => 32, 'triggered_at' => now()->subDays($days), 'resolved_at' => $resolved,
        ]);

        foreach (range(1, 25) as $day) {
            $alert('siaga', now()->subDays($day)->addHour(), $day);
        }
        $alert('waspada', null, 2);

        $this->assertStringStartsWith('Ada **1 peringatan aktif**', $this->ask('Jelaskan peringatan 30 hari terakhir')['text']);
        $this->assertSame(26, $this->tool('daftar_peringatan', ['status' => 'semua'])['jumlah']);
    }

    /* -------------------------------------------------------- the figures */

    public function test_a_day_cut_in_two_does_not_rain_twice(): void
    {
        $rain = fn (string $from, string $to) => $this->tool('data_sensor', ['seri' => ['awr-01.rainfall_24h'], 'awal' => $from, 'akhir' => $to])['data'][0]['hujan']['total_mm'];

        // The storm of the twentieth fell in the afternoon.
        $day = $rain('2026-12-20', '2026-12-20');
        $this->assertGreaterThan(20, $day);
        $this->assertSame(0.0, (float) $rain('2026-12-20 00:00', '2026-12-20 10:00'));
        $this->assertEqualsWithDelta($day, $rain('2026-12-20 00:00', '2026-12-20 15:45') + $rain('2026-12-20 15:46', '2026-12-20 23:59'), 0.3);

        $this->assertSame([], array_column($this->ask('Berapa hujan tadi malam?')['events'], 'error'));
    }

    public function test_a_scenario_is_read_the_way_it_was_said(): void
    {
        $now = $this->tool('simulasi_waduk')['sekarang']['inflow_m3s'];

        $this->assertStringContainsString('inflow '.number_format($now * 2, 1, ',', '.'), $this->ask('Kalau inflow naik 2 kali lipat, muka air jadi berapa?')['text']);
        $this->assertStringContainsString('inflow '.number_format($now * 1.5, 1, ',', '.'), $this->ask('Kalau inflow naik 50% muka air jadi berapa?')['text']);
        $this->assertStringContainsString('inflow 60,0', $this->ask('Kalau inflow 60 selama 2 hari, muka air jadi berapa?')['text']);
        $this->assertStringContainsString('Akhir periode', $this->ask('Bandingkan inflow dan rembesan minggu lalu')['text']);
    }

    public function test_an_hourly_logger_is_not_a_complete_one(): void
    {
        $this->assertEqualsWithDelta(26, $this->tool('kesehatan_perangkat', ['stasiun' => 'v-notch'])['perangkat'][0]['kelengkapan_24_jam_persen'], 1);
    }

    public function test_a_name_shared_by_several_stations_is_asked_back(): void
    {
        $this->assertStringContainsString('awlr-hulu', $this->tool('data_sensor', ['seri' => ['awlr.water_level'], 'awal' => '2026-12-20', 'akhir' => '2026-12-23'])['error']);
    }

    /* ------------------------------------------------------ what it must not */

    public function test_who_moved_a_gate_is_for_those_who_work_them(): void
    {
        GateCommand::query()->create([
            'sensor_station_id' => SensorStation::query()->where('code', 'awgc-01')->value('id'),
            'user_id' => $this->operator->id, 'gate' => 2, 'opening' => 40, 'issued_at' => now()->subHour(),
        ]);

        $this->assertSame('Operator Uji', $this->tool('pintu_spillway')['perintah_terakhir'][0]['oleh']);
        $this->assertStringNotContainsString('Operator Uji', json_encode($this->tool('pintu_spillway', as: User::factory()->create(['role' => 'teknisi']))));
    }

    public function test_it_moves_no_gate_and_sends_no_ticket(): void
    {
        $this->assertStringContainsString('tidak bisa menggerakkan pintu', $this->ask('Buka pintu 2 jadi 80 cm')['text']);
        $this->assertSame(0, GateCommand::query()->count());

        $answer = $this->ask('Buatkan tiket pemeriksaan untuk V-Notch, airnya keruh');
        $this->assertSame(['ticket'], $answer['cards']);
        $this->assertSame(0, MaintenanceTask::query()->count());
    }

    public function test_the_tools_follow_what_the_account_may_do(): void
    {
        $tools = fn (string $role) => array_column(array_column(
            app(Toolbox::class)->actingAs(User::factory()->create(['role' => $role]))->definitions(), 'function',
        ), 'name');

        $this->assertContains('siapkan_tiket', $tools('operator'));
        $this->assertNotContains('siapkan_tiket', $tools('teknisi'));

        // Nor by guessing the name.
        $toolbox = app(Toolbox::class)->actingAs(User::factory()->create(['role' => 'teknisi']));
        $this->assertTrue($toolbox->run('siapkan_tiket', ['stasiun' => 'v-notch', 'judul' => 'x', 'uraian' => 'y'])->failed());
        $this->assertTrue($toolbox->run('siapkan_unduhan', ['jenis' => 'laporan', 'awal' => '2026-12-20', 'akhir' => '2026-12-23'])->failed());
        $this->assertTrue($toolbox->run('__construct', [])->failed());
    }

    public function test_arguments_from_a_model_are_checked_like_any_input(): void
    {
        $toolbox = app(Toolbox::class)->actingAs($this->operator);

        foreach ([
            ['data_sensor', []],
            ['data_sensor', ['seri' => 'v-notch.seepage_flow', 'awal' => '2026-13-45', 'akhir' => 'besok']],
            ['data_sensor', ['seri' => [['x']], 'awal' => '2026-12-20', 'akhir' => '2026-12-23']],
            ['analisa_penyebab', ['parameter' => 'tidak.ada']],
            ['tampilkan_grafik', ['seri' => ['v-notch.seepage_flow', 'awr-01.temperature', 'awlr-hulu.water_level'], 'awal' => '2026-12-20', 'akhir' => '2026-12-23']],
            ['tunjukkan_stasiun', ['stasiun' => ['v-notch']]],
        ] as [$name, $args]) {
            $this->assertTrue($toolbox->run($name, $args)->failed(), $name.' '.json_encode($args));
        }

        // Numbers are held to what they can mean.
        $wild = $toolbox->run('simulasi_waduk', ['hujan_mm' => 1e9, 'jam' => 1e9])->data;
        $this->assertSame(168.0, $wild['lama_jam']);
        $this->assertStringContainsString('hujan 500 mm', $wild['skenario']);

        // An unknown name is answered with the ones that exist.
        $this->assertStringContainsString('seepage_flow', $toolbox->run('data_sensor', ['seri' => ['v-notch.entah'], 'awal' => '2026-12-20', 'akhir' => '2026-12-23'])->data['error']);
    }

    public function test_a_vital_reading_out_of_line_is_listed_once(): void
    {
        SensorReading::query()->where('metric_key', 'seepage_flow')->update(['value' => 16]);

        $card = app(Toolbox::class)->actingAs($this->operator)->run('kondisi_bendungan', [])->cards[0]['items'];

        $this->assertCount(1, array_filter($card, fn (array $row) => $row['metric'] === 'seepage_flow'));
        $this->assertTrue(array_is_list($card));
    }

    public function test_an_impossible_reading_is_called_a_wrong_setting(): void
    {
        SensorReading::query()->where('metric_key', 'water_level')
            ->where('sensor_station_id', SensorStation::query()->where('code', 'awlr-bendungan')->value('id'))
            ->update(['value' => 93.9]);

        $odd = collect(app(Toolbox::class)->actingAs($this->operator)->run('kondisi_bendungan', [])->data['perlu_perhatian'])
            ->firstWhere('seri', 'awlr-bendungan.water_level');

        $this->assertStringContainsString('salah setel', $odd['kejanggalan']);
    }

    /* ------------------------------------------------------------ with a model */

    public function test_a_model_reads_the_dam_through_its_tools(): void
    {
        $this->model(
            $this->says(
                ['reasoning_content' => 'perlu data'],
                ['tool_calls' => [['index' => 0, 'id' => 'call_a', 'function' => ['name' => 'data_sensor', 'arguments' => '{"seri":["v-notch.see']]]],
                ['tool_calls' => [['index' => 0, 'function' => ['arguments' => 'page_flow"],"awal":"2026-12-16","akhir":"2026-12-23"}']]]],
            ),
            $this->says(['content' => 'Rembesan '], ['content' => '**turun** sejak 21 Des.']),
        );

        $answer = $this->ask('Rembesan minggu ini gimana?');

        $this->assertSame('Rembesan **turun** sejak 21 Des.', $answer['text']);
        $this->assertSame(['Membaca Debit Rembesan, 16–23 Des 2026'], $answer['steps']);
        $this->assertSame('model', $answer['done']['mode']);
        $this->assertSame('v-notch', $answer['done']['sources'][0]['station']);
        $this->assertStringNotContainsString('kunci-uji', $answer['raw']);
        $this->assertStringNotContainsString('data_sensor', $answer['raw']);

        [$first, $second] = Http::recorded()->map(fn (array $pair) => $pair[0])->all();

        $this->assertSame(['Bearer kunci-uji'], $first->header('Authorization'));
        $this->assertTrue($first['stream']);
        $this->assertStringContainsString('KATALOG', $first['messages'][0]['content']);
        $this->assertStringContainsString('Rabu 2026-12-23 11:30', $first['messages'][0]['content']);

        [$call, $result] = array_slice($second['messages'], -2);
        $this->assertSame('perlu data', $call['reasoning_content']);
        $this->assertSame('call_a', $result['tool_call_id']);
        $read = json_decode($result['content'], true);
        $this->assertArrayHasKey('ringkasan', $read['data'][0]);
        $this->assertSame('tidak ada', $read['tampil_di_layar_pengguna'], 'or it describes a table only it has seen');
    }

    public function test_a_model_is_told_who_is_asking_but_not_their_name(): void
    {
        $this->model($this->says(['content' => 'Baik.']));
        $this->ask('Halo');

        Http::assertSent(fn (Request $request) => str_contains($request->body(), 'Operator Ruang Kendali')
            && ! str_contains($request->body(), 'Operator Uji'));
    }

    public function test_a_model_is_never_given_two_lines_in_a_row_from_one_side(): void
    {
        $conversation = '0b0e7c5e-5f0a-4a57-9c39-1f5a3f0f1a11';

        // The first question was stopped before a word came back.
        foreach (['Berapa inflow?', 'Dan outflow?'] as $question) {
            AssistantMessage::query()->create(['conversation' => $conversation, 'user_id' => $this->operator->id, 'role' => 'user', 'content' => $question]);
        }

        $this->model($this->says(['content' => 'Baik.']));
        $this->ask('Bandingkan', ['conversation' => $conversation]);

        $this->assertSame(
            [['role' => 'user', 'content' => "Berapa inflow?\n\nDan outflow?\n\nBandingkan"]],
            array_slice(Http::recorded()->first()[0]['messages'], 1),
        );
    }

    public function test_a_field_the_gateway_refuses_is_dropped(): void
    {
        $this->configure();
        Http::fakeSequence('model.test/*')
            ->push(['error' => ['message' => "Unsupported parameter: 'max_completion_tokens'. Use 'max_tokens' instead."]], 400)
            ->push($this->says(['content' => 'Siap.']), 200, ['Content-Type' => 'text/event-stream']);

        $this->assertSame('Siap.', $this->ask('Halo')['text']);

        [$first, $second] = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->all();
        $this->assertArrayHasKey('max_completion_tokens', $first);
        $this->assertArrayNotHasKey('max_completion_tokens', $second);
        $this->assertSame(500, $second['max_tokens']);
    }

    public function test_a_tool_call_written_as_text_never_reaches_the_reader(): void
    {
        $this->model(
            $this->says(['content' => '<'], ['content' => '｜DSML｜function_calls>…'], ['content' => 'kondisi_bendungan']),
            $this->says(['content' => 'Semua normal.']),
        );

        $answer = $this->ask('Aman?');

        $this->assertSame('Semua normal.', $answer['text']);
        $this->assertStringNotContainsString('DSML', $answer['raw']);
    }

    public function test_a_model_that_keeps_asking_is_made_to_answer(): void
    {
        $again = fn (int $round) => $this->says(['tool_calls' => [['index' => 0, 'id' => "call_{$round}", 'function' => ['name' => 'pintu_spillway', 'arguments' => '{rusak']]]]);

        $this->model($again(1), $again(2), $again(3), $again(4), $again(5), $this->says(['content' => 'Pintu terbuka seperlima.']));

        $this->assertSame('Pintu terbuka seperlima.', $this->ask('Pintu?')['text']);
        $this->assertSame('none', Http::recorded()->last()[0]['tool_choice']);
        Http::assertSentCount(6);
    }

    public function test_without_the_model_the_analyst_takes_over_and_the_model_is_left_alone(): void
    {
        $this->configure();
        Http::fake(['model.test/*' => Http::response(['error' => ['message' => 'invalid key']], 401)]);

        $answer = $this->ask('Bagaimana kondisi bendungan sekarang?');

        $this->assertSame('model', $answer['events'][0]['start']['mode']);
        $this->assertSame('local', $answer['done']['mode']);
        $this->assertStringContainsString('Muka air waduk', $answer['text']);

        // The next question does not wait for it again.
        $this->assertSame('local', $this->ask('Berapa muka air waduk?')['events'][0]['start']['mode']);
        Http::assertSentCount(1);

        // Until it has rested.
        $this->travel(3)->minutes();
        $this->assertSame('model', $this->ask('Berapa muka air waduk?')['events'][0]['start']['mode']);
    }

    public function test_one_refused_question_does_not_silence_the_model_for_everybody(): void
    {
        $this->configure();
        Http::fakeSequence('model.test/*')
            ->push(['error' => ['message' => 'content policy']], 400)
            ->push($this->says(['content' => 'Baik.']), 200, ['Content-Type' => 'text/event-stream']);

        $this->assertSame('local', $this->ask('Halo')['done']['mode']);
        $this->assertSame('model', $this->ask('Halo')['done']['mode']);
    }

    public function test_a_model_that_thinks_in_silence_is_waited_for(): void
    {
        $this->configure();
        $silences = 2;
        $body = Utils::streamFor($this->says(['content' => 'Semua normal.']));
        $stream = FnStream::decorate($body, ['read' => function (int $length) use ($body, &$silences) {
            // What the library does when `read_timeout` passes with no word.
            return $silences-- > 0 ? throw new TimeoutException('timed out') : $body->read($length);
        }]);
        Http::fake(['model.test/*' => fn () => Create::promiseFor(new Response(200, ['Content-Type' => 'text/event-stream'], $stream))]);

        $answer = $this->ask('Aman?');

        $this->assertSame('Semua normal.', $answer['text']);
        $this->assertSame('model', $answer['done']['mode']);
        $this->assertSame(2, substr_count($answer['raw'], ': ping'), 'and the reader is kept connected meanwhile');
    }

    public function test_half_an_answer_is_not_passed_off_as_a_whole_one(): void
    {
        $this->model($this->starts(['content' => 'Muka air waduk']));

        $this->assertStringContainsString('terputus', array_column($this->ask('Berapa muka air?')['events'], 'error')[0]);

        // Out of room is another matter, and has another remedy.
        Http::swap(new Factory);
        $this->model($this->starts(['content' => 'Panjang sekali']).'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'length']]])."\n\n");
        $this->assertStringContainsString('lebih ringkas', array_column($this->ask('Jelaskan semuanya')['events'], 'error')[0]);
    }

    public function test_a_damaged_call_is_sent_back_and_a_repeated_one_runs_once(): void
    {
        $call = fn (string $arguments, array $more = []) => ['tool_calls' => [['index' => 0, 'id' => 'call_a', 'function' => ['name' => 'simulasi_waduk', 'arguments' => $arguments]] + $more]];

        $this->model(
            $this->says($call('{"hujan_mm": 150, "ja')),
            // This gateway says the id and the name again with every piece.
            $this->says($call('{"hujan_mm":'), $call(' 150}')),
            $this->says(['content' => 'Naik setengah meter.']),
        );

        $answer = $this->ask('Kalau hujan 150 mm?');
        $results = array_values(array_filter(Http::recorded()->last()[0]['messages'], fn (array $message) => $message['role'] === 'tool'));

        $this->assertStringContainsString('terpotong', $results[0]['content']);
        $this->assertStringContainsString('hujan 150 mm', $results[1]['content']);
        $this->assertSame(['Menjalankan simulasi muka air waduk'], $answer['steps']);
    }

    public function test_an_answer_to_a_deleted_question_goes_with_it(): void
    {
        $this->configure();
        Http::fake(['model.test/*' => function () {
            AssistantMessage::query()->delete();

            return Http::response($this->says(['content' => 'Terlambat.']), 200, ['Content-Type' => 'text/event-stream']);
        }]);

        $this->ask('Halo');
        $this->assertSame(0, AssistantMessage::query()->count());
    }

    public function test_an_answer_cut_short_says_so_and_can_be_asked_again(): void
    {
        $this->model(
            $this->starts(['content' => 'Muka air '])."data: {\"error\":{\"message\":\"upstream reset\"}}\n\n",
            $this->says(['content' => 'Muka air 93,71 mdpl.']),
        );

        $broken = $this->ask('Berapa muka air?');

        $this->assertStringContainsString('terputus', array_column($broken['events'], 'error')[0]);
        $this->assertStringNotContainsString('upstream reset', $broken['raw']);
        $this->assertSame([], $broken['done']['suggestions']);

        $this->ask('Berapa muka air?', ['conversation' => $broken['conversation'], 'retry' => true]);

        $this->assertSame(
            ['Berapa muka air?', 'Muka air 93,71 mdpl.'],
            AssistantMessage::query()->orderBy('id')->pluck('content')->all(),
        );
    }

    public function test_a_retry_never_replaces_a_different_question(): void
    {
        $kept = $this->ask('Berapa muka air waduk sekarang?');
        $this->ask('Berapa inflow sekarang?', ['conversation' => $kept['conversation'], 'retry' => true]);

        $this->assertSame(4, AssistantMessage::query()->count());
    }

    /* ------------------------------------------------------------ whose it is */

    public function test_a_conversation_belongs_to_the_account_that_had_it(): void
    {
        $mine = $this->ask('Berapa inflow sekarang?')['conversation'];
        $other = User::factory()->create(['role' => 'admin']);

        $this->actingAs($other)->getJson('/api/assistant/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($other)->getJson("/api/assistant/conversations/{$mine}")->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/assistant/conversations/{$mine}")->assertOk();
        $this->assertSame(2, AssistantMessage::query()->count());

        // Writing into it starts a thread of their own, with none of the history.
        $this->assertStringNotContainsString('nflow', $this->ask('Kenapa begitu?', ['conversation' => $mine], $other)['steps'][0] ?? '');

        $this->actingAs($this->operator)->getJson('/api/assistant/conversations')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Berapa inflow sekarang?');
        $this->actingAs($this->operator)->deleteJson("/api/assistant/conversations/{$mine}")->assertOk();
        $this->actingAs($this->operator)->getJson("/api/assistant/conversations/{$mine}")->assertNotFound();
    }

    public function test_only_a_signed_in_account_may_ask(): void
    {
        $this->postJson('/api/assistant/chat', ['message' => 'Halo'])->assertUnauthorized();
        $this->getJson('/api/assistant/conversations')->assertUnauthorized();
        $this->getJson('/api/assistant/csv?seri=v-notch.seepage_flow&awal=2026-12-20&akhir=2026-12-23')->assertUnauthorized();
    }

    public function test_questions_are_limited_per_account(): void
    {
        config(['assistant.limit.questions' => 2]);

        $this->ask('Halo');
        $this->ask('Halo');
        $this->actingAs($this->operator)->postJson('/api/assistant/chat', ['message' => 'Halo'])->assertTooManyRequests();

        // A control room is one address; a colleague is not held to it.
        $this->ask('Halo', as: User::factory()->create(['role' => 'operator']));
    }

    /* -------------------------------------------------------------- the file */

    public function test_the_report_it_offers_covers_the_days_it_names(): void
    {
        $card = collect($this->ask('Buatkan laporan PDF tanggal 22 desember')['events'])->pluck('card')->filter()->first();
        $this->assertSame(['2026-12-22', '2026-12-22'], [$card['payload']['period_start'], $card['payload']['period_end']]);

        // The same days as raw figures, where the hours can be counted.
        Storage::fake('local');
        $report = $this->actingAs($this->operator)->postJson('/api/reports', ['format' => 'csv'] + $card['payload'])->assertCreated()->json('data.id');
        $csv = $this->get("/api/reports/{$report}/download")->assertOk()->streamedContent();

        preg_match_all('/2026-12-\d\d \d\d:\d\d/', $csv, $moments);
        $this->assertSame('2026-12-22 00:30', min($moments[0]));
        $this->assertSame('2026-12-22 23:30', max($moments[0]));
    }

    public function test_the_csv_opens_in_an_indonesian_spreadsheet(): void
    {
        $csv = $this->actingAs($this->operator)
            ->get('/api/assistant/csv?seri=v-notch.seepage_flow,awlr-hulu.water_level&awal=2026-12-22&akhir=2026-12-22')
            ->assertOk()
            ->assertDownload('data-sensor-2026-12-22-2026-12-22.csv')
            ->streamedContent();

        $lines = explode("\n", trim($csv));

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"Waktu (WITA)";"Debit Rembesan (V-Notch Rembesan) (l/detik)"', $lines[0]);
        // A whole day on the dam's clock, not on the server's.
        $this->assertCount(25, $lines);
        $this->assertMatchesRegularExpression('/^"2026-12-22 00:30";\d+,\d+;\d+,\d+$/', $lines[1]);

        $this->actingAs($this->operator)->getJson('/api/assistant/csv?seri=tidak.ada&awal=2026-12-22&akhir=2026-12-22')->assertUnprocessable();
    }
}
