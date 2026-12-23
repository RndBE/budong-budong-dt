<?php

namespace App\Services\Assistant;

use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Decides who answers, and what could be asked next.
 *
 * Two brains share one toolbox: a language model when one is configured, the
 * built-in analyst otherwise — or when the model cannot be reached and nothing
 * has been said yet.
 */
class Assistant
{
    /** How long to stop knocking after the model did not answer, in seconds. */
    private const REST = 120;

    private const DOWN = 'assistant.model-down';

    /** How a suggestion begins, and the tool that has already answered it. */
    private const ANSWERED_BY = [
        'Bagaimana kondisi bendungan' => 'kondisi_bendungan',
        'Bagaimana kondisi piezometer' => 'potongan_piezometer',
        'Patok mana' => 'deformasi_patok',
        'Parameter mana' => 'proyeksi_ambang',
        'Pekerjaan perawatan' => 'daftar_perawatan',
        'Logger mana' => 'kesehatan_perangkat',
        'Tampilkan peringatan' => 'daftar_peringatan',
    ];

    public function __construct(
        private readonly Toolbox $toolbox,
        private readonly Instruments $instruments,
        private readonly LanguageModel $model,
        private readonly LocalAnalyst $analyst,
    ) {}

    /** Who will answer the next question: `model` or `local`. */
    public static function mode(): string
    {
        return match (config('assistant.driver')) {
            'model' => 'model',
            'local' => 'local',
            default => LanguageModel::configured() && ! Cache::has(self::DOWN) ? 'model' : 'local',
        };
    }

    /**
     * The answer, as events for the wire.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function answer(Turn $turn): Generator
    {
        $toolbox = $this->toolbox->actingAs($turn->user);

        if (self::mode() === 'model') {
            $spoke = false;

            try {
                foreach ($this->model->answer($turn, $toolbox) as $event) {
                    $spoke = $spoke || isset($event['token']);
                    yield $event;
                }

                return;
            } catch (ModelUnavailable $exception) {
                Log::error('Assistant model unavailable.', ['error' => mb_substr($exception->getMessage(), 0, 300)]);

                if ($spoke) {
                    yield ['error' => 'Koneksi ke model AI terputus sebelum jawaban selesai. Coba tanyakan lagi.'];

                    return;
                }

                if (config('assistant.driver') === 'model') {
                    yield ['error' => 'Model AI sedang tidak dapat dihubungi. Coba lagi beberapa saat lagi.'];

                    return;
                }

                // The next questions go straight to the analyst instead of
                // each waiting out the same timeout.
                if ($exception->lasting()) {
                    Cache::put(self::DOWN, true, self::REST);
                }

                yield ['mode' => 'local', 'step' => 'Model AI tidak menjawab, beralih ke analisis lokal'];
            }
        }

        yield from $this->analyst->answer($turn, $toolbox);
    }

    /**
     * Where a reader could go from here: at most three questions, each one the
     * assistant can really answer.
     *
     * @return list<string>
     */
    public function suggest(Turn $turn, Answer $answer): array
    {
        $tools = array_column($answer->tools, 'name');
        $ref = $answer->focus()['refs'][0] ?? null;
        $found = $ref === null ? null : $this->instruments->resolve($ref);
        $label = $found === null ? null : Instruments::spoken($found[1]->label);
        // Two stations can share a parameter name, and then the name alone
        // would ask about the wrong one.
        $label = match ($ref) {
            'awlr-hilir.water_level' => 'muka air hilir',
            'awlr-bendungan.water_level' => 'muka air inlet',
            'adr-01.displacement_h' => 'pergeseran ADR-01',
            'adr-02.displacement_h' => 'pergeseran ADR-02',
            default => $label === null ? null : (string) preg_replace('/\s+24 jam$/u', '', $label),
        };
        $asked = fn (string ...$names) => array_intersect($names, $tools) !== [];

        $ideas = match (true) {
            $asked('simulasi_waduk') => ['Kalau hujannya 150 mm?', 'Kalau pintu dibuka 60 cm selama 12 jam?', 'Seberapa dekat muka air waduk ke ambang siaga?'],
            $asked('siapkan_unduhan') => ['Buatkan catatan serah terima shift', 'Parameter mana yang paling dekat ke ambang?', 'Tampilkan peringatan 30 hari terakhir'],
            $asked('siapkan_tiket') => ['Pekerjaan perawatan apa saja yang masih terbuka?', 'Logger mana yang baterainya paling lemah?'],
            $asked('kondisi_bendungan') => ['Parameter mana yang paling dekat ke ambang?', 'Patok mana yang bergeser paling jauh?', 'Kalau hujan 100 mm, muka air jadi berapa?'],
            $asked('analisa_penyebab') && $label !== null => ["Seberapa dekat {$label} ke ambangnya?", "Bandingkan {$label} minggu ini dan sebelumnya", "Unduh CSV {$label} 30 hari terakhir"],
            $asked('proyeksi_ambang') && $label !== null => ["Kenapa {$label} berubah?", "Tampilkan grafik {$label} 14 hari terakhir", 'Kalau hujan 100 mm, muka air jadi berapa?'],
            $asked('proyeksi_ambang') => ['Kenapa debit rembesan berubah?', 'Kalau hujan 100 mm, muka air jadi berapa?', 'Bagaimana kondisi piezometer tiap titik?'],
            $asked('pintu_spillway') => ['Tampilkan grafik outflow 7 hari terakhir', 'Kalau pintu dibuka 60 cm selama 12 jam?'],
            $asked('deformasi_patok') => ['Buatkan tiket pemeriksaan untuk ADR-02', 'Tampilkan grafik pergeseran ADR-02 30 hari terakhir', 'Bagaimana kondisi piezometer tiap titik?'],
            $asked('potongan_piezometer') => ['Kenapa tekanan air pori berubah?', 'Bandingkan tekanan air pori dan muka air waduk', 'Buatkan tiket pemeriksaan untuk piezometer'],
            $asked('kesehatan_perangkat') => ['Pekerjaan perawatan apa saja yang masih terbuka?', 'Tampilkan peringatan 30 hari terakhir'],
            $asked('daftar_peringatan') => ['Parameter mana yang paling dekat ke ambang?', 'Bagaimana kondisi bendungan sekarang?'],
            $asked('daftar_perawatan') => ['Logger mana yang baterainya paling lemah?', 'Buatkan catatan serah terima shift'],
            $label !== null => ["Kenapa {$label} berubah?", "Seberapa dekat {$label} ke ambangnya?", "Unduh CSV {$label} 7 hari terakhir"],
            default => ['Bagaimana kondisi bendungan sekarang?', 'Parameter mana yang paling dekat ke ambang?', 'Tren debit rembesan 7 hari terakhir'],
        };

        if ($ref === 'awr-01.rainfall_24h' && ! $asked('simulasi_waduk')) {
            $ideas = ['Apa pengaruh hujan ke rembesan?', 'Apa pengaruh hujan ke inflow?', 'Kalau hujan 100 mm, muka air jadi berapa?'];
        }

        $said = array_map(fn ($message) => mb_strtolower($message->content), array_filter($turn->history, fn ($message) => $message->role === 'user'));
        $said[] = mb_strtolower($turn->question);

        // Something is always left to ask, whatever the list above has lost.
        $ideas = array_unique([...$ideas, 'Apa pengaruh hujan ke debit rembesan?', 'Buatkan catatan serah terima shift', 'Tren muka air waduk 14 hari terakhir']);

        return array_slice(array_values(array_filter($ideas, fn (string $idea) => ! in_array(mb_strtolower($idea), $said, true)
            && $this->worthAsking($turn, $idea, $tools))), 0, 3);
    }

    /**
     * Nothing this answer already covered, and nothing that would only be met
     * with "akun ini tidak punya akses".
     *
     * @param  list<string>  $tools
     */
    private function worthAsking(Turn $turn, string $idea, array $tools): bool
    {
        foreach (self::ANSWERED_BY as $opening => $tool) {
            if (str_starts_with($idea, $opening) && in_array($tool, $tools, true)) {
                return false;
            }
        }

        return match (true) {
            str_contains($idea, 'tiket') => $turn->user->can('maintenance.request'),
            str_contains($idea, 'perawatan') => $turn->user->can('maintenance.view'),
            default => true,
        };
    }
}
