<?php

namespace App\Services\Assistant;

use App\Models\SensorMetric;
use App\Models\SensorStation;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Answers without a language model.
 *
 * Works out what is being asked from the words, runs the same tools the model
 * would, and writes the answer from what they return. It knows the questions a
 * control room asks and says so plainly when it is given another kind; what it
 * never does is guess a figure. It is what keeps the assistant useful with no
 * API key and on the day the site's connection is down.
 */
class LocalAnalyst
{
    /**
     * What people call each parameter. Most specific first: a phrase that
     * matched is taken out of the sentence, so "kekeruhan rembesan" does not
     * go on to count as "rembesan" as well.
     */
    private const SUBJECTS = [
        'v-notch.seepage_turbidity' => 'kekeruhan rembesan|rembesan(?:nya)? (?:keruh|jernih)|kejernihan rembesan',
        'v-notch.seepage_flow' => '(?:debit )?(?:air )?rembesan|seepage|kebocoran|bocor|v ?notch',
        'awlr-hilir.water_level' => '(?:muka air|tma|elevasi|level)(?: air)?(?: sungai)?(?: di)? hilir|muka air sungai|awlr hilir',
        'awlr-hilir.discharge' => 'debit (?:sungai|hilir)(?: hilir)?',
        'awlr-bendungan.water_level' => 'awlr bendungan|(?:muka air )?inlet(?: waduk)?',
        'awlr-hulu.storage_volume' => 'volume(?: air)?(?: tampungan| waduk)?|tampungan|isi waduk',
        'awlr-hulu.inflow' => 'inflow|(?:debit|air|aliran) masuk|q ?in',
        'awgc-01.discharge' => 'outflow|(?:debit|air|aliran) keluar|q ?out|pelepasan(?: air)?|debit (?:limpasan|spillway)',
        'awgc-01.head_over_crest' => 'tinggi limpasan',
        'awgc-01.gate_opening' => 'bukaan(?: pintu)?(?: spillway)?',
        'awlr-hulu.water_level' => '(?:tinggi )?muka air(?: waduk| hulu| bendungan)?|elevasi(?: muka)?(?: air| waduk)|tma(?: waduk| hulu)?|level (?:air|waduk)|awlr hulu|air waduk|waduk',
        'awr-01.rainfall_24h' => '(?:curah )?hujan(?:nya)?|gerimis',
        'avwr-01.piezo_level' => '(?:tinggi )?piezometrik|(?:garis|muka) freatik|freatik',
        'avwr-01.pore_pressure' => 'tekanan(?: air)? pori|pore pressure|piezometer|avwr',
        'osp-ow.well_level' => '(?:muka air )?sumur(?: pantau)?|osp|observation well|standpipe',
        'gnss-tilt.tilt' => 'kemiringan(?: lereng)?|tilt(?:meter)?',
        'adr-02.displacement_v' => '(?:deformasi|pergeseran) vertikal adr ?0?2',
        'adr-01.displacement_h' => '(?:deformasi |pergeseran )?adr ?0?1',
        'adr-02.displacement_h' => '(?:deformasi |pergeseran )?adr ?0?2',
        'gnss-tilt.displacement_v' => '(?:deformasi|pergeseran) vertikal|penurunan (?:tanah|tubuh|puncak)|settlement',
        'gnss-tilt.displacement_h' => '(?:deformasi|pergeseran)(?: horizontal| lereng| tubuh)?|gnss|bergeser',
        'sedimen-bendungan.sediment_load' => '(?:muatan )?sedimen(?:tasi)?',
        'awqr-bendungan.turbidity' => 'kekeruhan|keruh|turbidity|kualitas air|awqr',
        'awqr-bendungan.ph' => 'ph|keasaman',
        'awqr-bendungan.dissolved_oxygen' => 'oksigen(?: terlarut)?',
        'awr-01.temperature' => 'suhu(?: udara)?|temperatur',
        'awr-01.humidity' => 'kelembapan(?: udara)?|kelembaban(?: udara)?',
        'awr-01.wind_speed' => '(?:kecepatan )?angin',
        'awr-01.solar_radiation' => 'radiasi(?: matahari)?',
        'awr-01.air_pressure' => 'tekanan udara',
        'awr-01.illuminance' => 'iluminasi|cahaya',
        'ews-01.siren_battery' => 'sirene?|ews',
        'cctv-01.stream_bitrate' => 'cctv|kamera',
        'radio-ap.signal_strength' => 'radio(?: ap)?|sinyal|jaringan',
    ];

    /** Terms worth a sentence of explanation, and the reading that shows it. */
    private const GLOSSARY = [
        'piezometer|tekanan(?: air)? pori' => ['Piezometer mengukur **tekanan air di pori-pori** tubuh dan pondasi bendungan. Tekanan yang naik di luar pola biasanya berarti air menembus lebih jauh dari rencana, dan itu mengurangi kekuatan geser timbunan.', 'avwr-01.pore_pressure'],
        'v ?notch|rembesan' => ['V-notch adalah **ambang ukur berbentuk V** di saluran drainase kaki hilir. Tinggi air di takiknya diubah menjadi debit rembesan. Yang dicari bukan nol, melainkan kestabilan: rembesan jernih yang mengikuti hujan dan muka air itu wajar, sedangkan yang naik sendiri atau keruh bisa menjadi tanda erosi internal.', 'v-notch.seepage_flow'],
        'freeboard|(?:garis|muka) freatik' => ['Garis freatik adalah **batas atas zona jenuh air** di dalam tubuh bendungan. Freeboard di potongan piezometer adalah jarak garis itu ke garis desain: di bawah 2 m waspada, di bawah 1 m siaga, dan bila terlampaui berarti bahaya.', 'avwr-01.piezo_level'],
        'inflow|outflow' => ['**Inflow** adalah debit yang masuk ke waduk, **outflow** debit yang keluar lewat spillway dan pengambilan. Selama inflow lebih besar, muka air naik.', 'awlr-hulu.inflow'],
        'mdpl' => ['**mdpl** adalah meter di atas permukaan laut, satuan elevasi yang dipakai untuk muka air dan bangunan bendungan.', 'awlr-hulu.water_level'],
        'waspada|siaga|bahaya|level|status' => ['Ada tiga tingkat di atas normal: **waspada** (di luar rentang normal, pantau lebih rapat), **siaga** (ambang siaga terlampaui, verifikasi dan siapkan tindakan), dan **bahaya** (tindakan segera). Ambangnya disetel per parameter di menu Pengaturan.', null],
        'patok|prisma|adr|total station' => ['ADR adalah **robotic total station** yang membidik prisma pada patok geser di lereng bendungan. Dari situ terlihat berapa milimeter tiap titik bergerak sejak dipasang.', 'adr-02.displacement_h'],
        'gnss|tilt' => ['GNSS mengukur **pergeseran lereng dalam milimeter** lewat satelit, sedangkan tiltmeter mengukur perubahan kemiringannya. Keduanya memberi tahu bila lereng mulai bergerak.', 'gnss-tilt.displacement_h'],
        'awlr' => ['AWLR adalah **alat duga muka air otomatis**. Di sini memakai radar yang membaca jarak ke permukaan air.', 'awlr-hulu.water_level'],
        'awr' => ['AWR adalah **stasiun cuaca otomatis**: hujan, suhu, kelembapan, angin, tekanan udara, dan radiasi matahari.', 'awr-01.rainfall_24h'],
        'awgc|spillway|pelimpah' => ['Spillway adalah **pelimpah** yang membuang kelebihan air waduk dengan aman. AWGC memantau bukaan tiga pintunya, arus motor pengangkat, dan debit yang keluar.', 'awgc-01.discharge'],
        'ews|sirene?' => ['EWS adalah **sistem peringatan dini** untuk desa di hilir. Sirenenya mengikuti muka air di AWLR Hilir.', 'ews-01.siren_battery'],
        'osp|sumur|standpipe' => ['Sumur pantau dan pipa tegak (OSP) mengukur **muka air tanah di lereng hilir**, sebagai pembanding garis rembesan yang dibaca piezometer.', 'osp-ow.well_level'],
        'ntu|kekeruhan' => ['**NTU** adalah satuan kekeruhan. Makin tinggi angkanya, makin banyak partikel melayang di air.', 'awqr-bendungan.turbidity'],
    ];

    /** How the control room abbreviates, and how it is spelled in the patterns. */
    private const SPELLING = [
        'gimana' => 'bagaimana', 'gmn' => 'bagaimana', 'bgmn' => 'bagaimana', 'brp' => 'berapa', 'brapa' => 'berapa', 'knp' => 'kenapa', 'knapa' => 'kenapa',
        'skrg' => 'sekarang', 'skr' => 'sekarang', 'yg' => 'yang', 'dgn' => 'dengan', 'hr' => 'hari', 'mgg' => 'minggu', 'bln' => 'bulan', 'tgl' => 'tanggal',
        'kmrn' => 'kemarin', 'klo' => 'kalau', 'kalo' => 'kalau', 'jk' => 'jika', 'bikin' => 'buat', 'bikinin' => 'buat', 'liat' => 'lihat', 'ujan' => 'hujan', 'chart' => 'grafik',
    ];

    /** Words worth recognising through a typing slip. */
    private const VOCABULARY = [
        'rembesan', 'inflow', 'outflow', 'piezometer', 'tekanan', 'hujan', 'waduk', 'deformasi', 'pergeseran', 'kekeruhan', 'sedimen', 'peringatan',
        'perawatan', 'kondisi', 'grafik', 'bandingkan', 'kenapa', 'mengapa', 'penyebab', 'pintu', 'spillway', 'baterai', 'laporan', 'kemarin', 'minggu',
        'terakhir', 'ambang', 'waspada', 'siaga', 'bahaya', 'patok', 'sirene', 'cuaca', 'bendungan', 'ringkasan', 'tampilkan', 'tunjukkan', 'volume',
        'tampungan', 'jadwal', 'kalibrasi', 'bagaimana', 'sekarang', 'perangkat', 'pengaruh', 'hubungan',
    ];

    /** Everyday words one letter away from one of ours. */
    private const LOOKALIKES = ['siapa', 'hutan', 'hubungi', 'peringkat', 'kemari', 'pinta', 'warga', 'harus', 'bahasa', 'cuma', 'patuh', 'pasok'];

    private Turn $turn;

    private Toolbox $toolbox;

    /** The question in lower case, spelled out and cleaned of punctuation. */
    private string $text = '';

    /** @var list<string> parameters named in the question, `station.metric` */
    private array $refs = [];

    private ?Period $period = null;

    /** Did this answer quote readings as they stand? */
    private bool $quoted = false;

    public function __construct(
        private readonly Instruments $instruments,
    ) {}

    /** @return Generator<int, array<string, mixed>> */
    public function answer(Turn $turn, Toolbox $toolbox): Generator
    {
        $this->turn = $turn;
        $this->toolbox = $toolbox;
        $this->quoted = false;
        $this->text = $this->normalise($turn->question);
        $this->refs = $this->mentioned();
        $this->period = Period::past($this->text, $this->instruments->now());

        yield from match (true) {
            $this->asks('^(?:halo|hai|hi|hello|hei|pagi|siang|sore|malam|selamat (?:pagi|siang|sore|malam)|assalamualaikum|tes|test)\b') && str_word_count($this->text) <= 4 => $this->greet(),
            $this->asks('^(?:terima ?kasih|makasih|thanks|thank you|ok(?:e|ay)?|siap|sip|mantap|baik)\b') && str_word_count($this->text) <= 4 => $this->say('Sama-sama. Kalau ada angka lain yang perlu dicek, tanyakan saja.'),
            $this->asks('(?:siapa (?:kamu|anda)|(?:kamu|anda) (?:siapa|ini apa|itu apa|ai|robot|manusia|pakai model)|model (?:ai|apa)|chatgpt|gemini|claude)') => $this->identity(),
            $this->asks('(?:bisa apa|apa saja yang bisa|bantu apa|cara (?:pakai|menggunakan)|fitur(?:nya)?)\b') => $this->abilities(),
            $this->asks('(?:data|angka|bacaan|ini)\w*\b.*\b(?:asli|beneran|nyata|simulasi|real|dummy|bohongan|palsu)\b') && ! $this->asks('kalau|jika|bila') => $this->provenance(),
            $this->orders() => $this->refuse(),
            $this->asks('(?:serah terima|pergantian shift|shift|laporan jaga|catatan jaga)') => $this->handover(),
            $this->asks('(?:ajukan|buat(?:kan)?|siapkan|buka|kirim)\b.*\b(?:tiket|permintaan|perawatan|perbaikan|laporan kerusakan)') => $this->ticket(),
            $this->asks('(?:buat(?:kan)?|unduh|download|cetak|siapkan|minta|ekspor)\b.*\b(?:laporan|report|pdf)|\bpdf\b') => $this->report(),
            $this->asks('\b(?:csv|excel|unduh|download|ekspor|export)\w*') => $this->export(),
            $this->asks('\b(?:kalau|jika|bila|andai\w*|seandainya|misal\w*|simulasi\w*|skenario|apabila)\b') && $this->scenario() !== null => $this->whatIf(),
            $this->asks('\b(?:tunjukkan|arahkan|buka|di ?mana|lokasi|letak|panorama|360)\b') && ! $this->asks('grafik|tren|peringatan|data') && $this->place() !== null => $this->show(),
            $this->asks('\b(?:kenapa|mengapa|penyebab\w*|sebab|gara gara|dipengaruhi|pengaruh\w*|hubungan\w*|korelasi\w*|akibat|faktor)\b') && ($this->subjects() !== [] || ! $this->asks('peringatan|alarm|siaga|waspada')) => $this->why(),
            $this->asks('\b(?:apa itu|apa sih|apa fungsi|fungsi|maksud\w*|arti\w*|pengertian|definisi|apa beda\w*|jelaskan apa)\b') && $this->term() !== null => $this->define(),
            $this->asks('\b(?:peringatan|alarm|alert|notifikasi)\b') => $this->alerts(),
            $this->asks('\b(?:ambang|batas|kritis|mendekati|terdekat|prediksi|perkira\w*|proyeksi|diperkirakan|berapa lama|sisa|margin|akan)\b') || $this->asks('\bkapan\b.*\b(?:mencapai|capai|menyentuh|tembus|melewati|sampai|siaga|waspada|bahaya)\b') => $this->outlook(),
            $this->asks('\b(?:perawatan|pemeliharaan|maintenance|tiket|pekerjaan|jadwal|kalibrasi|teknisi)\b') => $this->maintenance(),
            $this->asks('\b(?:patok|prisma|petak)\b') => $this->prisms(),
            $this->asks('\b(?:potongan|freeboard|garis freatik)\b') || ($this->asks('\bpiezometer\b') && $this->asks('titik|mana|semua|status|kondisi|tiap')) => $this->section(),
            $this->asks('\b(?:baterai|aki|logger|perangkat|kelengkapan|bolong|offline|terputus|mati|rusak|alat (?:mana|apa)|alat yang)\b') => $this->devices(),
            $this->asks('\b(?:pintu|gate|hoist|spillway)\b') && ! $this->asks('tren|grafik|riwayat') => $this->gates(),
            $this->asks('\b(?:tinggi bendungan|panjang (?:puncak|bendungan)|luas (?:genangan|waduk)|kapasitas|manfaat|tipe bendungan|jenis bendungan|profil|elevasi puncak|sungai apa|di mana bendungan|spesifikasi)\b') => $this->facts(),
            $this->asks('\b(?:banding\w*|versus|vs|dibanding\w*|beda\w*|selisih)\b') && (count($this->subjects()) > 1 || $this->subjects() !== []) => $this->compare(),
            $this->asks('\b(?:cuaca|langit|mendung|cerah)\b') => $this->weather(),
            $this->refs === ['gnss-tilt.displacement_h'] && ! $this->period && ! $this->asks('horizontal|gnss|lereng|tren|grafik') => $this->deformation(),
            array_intersect($this->refs, ['ews-01.siren_battery', 'cctv-01.stream_bitrate', 'radio-ap.signal_strength']) !== [] && ! $this->period => $this->station(),
            $this->subjects() !== [] => $this->parameters(),
            $this->asks('\b(?:kondisi|keadaan|status|aman|ringkas\w*|rangkum\w*|situasi|perhatian|(?:di)?perhatikan|waspadai|masalah|bermasalah|penting|bagaimana|gawat|bahaya|siaga|waspada)\b') => $this->overview(),
            default => $this->lost(),
        };
    }

    /* ------------------------------------------------------------------ *
     |  About itself
     * ------------------------------------------------------------------ */

    private function greet(): Generator
    {
        $hour = $this->instruments->now()->hour;
        $part = match (true) {
            $hour < 11 => 'pagi', $hour < 15 => 'siang', $hour < 18 => 'sore', default => 'malam',
        };

        yield from $this->say(
            "Selamat {$part}, ".Str::before($this->turn->user->name, ' ').'. Muka air waduk sekarang **'.$this->display('awlr-hulu.water_level').'** dan debit rembesan **'.$this->display('v-notch.seepage_flow').'**.',
            'Mau saya periksa kondisi seluruh bendungan, atau ada parameter tertentu yang ingin dilihat?',
        );
    }

    private function identity(): Generator
    {
        $count = $this->instruments->stations()->sum(fn (SensorStation $station) => $station->metrics->count());
        $stations = $this->instruments->stations()->filter(fn (SensorStation $station) => $station->metrics->isNotEmpty())->count();

        yield from $this->say(
            'Saya **'.config('assistant.name')."**, asisten AI ruang kendali {$this->instruments->dam()->name}. Saya membaca {$count} parameter dari {$stations} stasiun, menghitung tren dan hubungannya, lalu menjelaskan apa artinya.",
            'Saat ini saya berjalan dalam **mode lokal**: jawaban disusun dari aturan dan statistik di server ini, bukan dari model bahasa. Angkanya tetap dibaca langsung dari sistem.',
        );
    }

    private function abilities(): Generator
    {
        yield from $this->say(
            'Beberapa hal yang bisa saya kerjakan:',
            implode("\n", [
                '- **Menilai kondisi**: "Bagaimana kondisi bendungan sekarang?"',
                '- **Membaca riwayat**: "Tren debit rembesan 7 hari terakhir"',
                '- **Mencari penyebab**: "Kenapa tekanan air pori naik?"',
                '- **Melihat ke depan**: "Parameter mana yang paling dekat ke ambang?"',
                '- **Menguji skenario**: "Kalau hujan 100 mm, muka air jadi berapa?"',
                '- **Menunjukkan lokasi**: "Tunjukkan V-Notch di Digital Twin"',
                '- **Menyiapkan berkas dan tiket**: laporan PDF, CSV, atau draf permintaan perawatan',
            ]),
        );
    }

    private function provenance(): Generator
    {
        yield from config('assistant.simulated')
            ? $this->say(
                'Belum dari lapangan. Bacaan yang saya pakai sekarang **dihasilkan simulator**, karena perangkat di lokasi belum tersambung ke sistem ini.',
                'Perhitungannya sungguhan: tren, korelasi, jarak ke ambang, dan simulasi dijalankan atas angka itu saat Anda bertanya. Begitu logger mulai mengirim data, cara kerjanya sama persis dengan data asli.',
            )
            : $this->say('Ya, bacaannya berasal dari logger di lapangan dan diperbarui setiap kali perangkat mengirim data. Waktu bacaan terakhir tercantum di sumber di bawah tiap jawaban.');
    }

    /** Is this an instruction to change something rather than a question? */
    private function orders(): bool
    {
        return ! $this->asks('\b(?:siapa|kapan|kalau|jika|bila|berapa|kenapa|mengapa)\b') && (
            $this->asks('\b(?:hapus|tutup|akui|selesaikan|matikan|nyalakan|reset|ubah|ganti|setel|naikkan|turunkan)\b.*\b(?:peringatan|ambang|batas|alarm|data|sirene|penanda)\b')
            || $this->asks('\b(?:buka|tutup|naikkan|turunkan|gerakkan|atur)\b.*\bpintu\b')
        );
    }

    private function refuse(): Generator
    {
        yield from $this->asks('\bpintu\b')
            ? $this->say(
                '**Saya tidak bisa menggerakkan pintu.** Perintah bukaan diberikan petugas yang berwenang lewat **Kontrol Pintu** di Digital Twin, supaya tercatat siapa yang memberi dan kapan.',
                'Yang bisa saya bantu sebelum itu: menghitung akibatnya. Coba tanyakan *"kalau pintu dibuka 60 cm selama 12 jam?"*.',
            )
            : $this->say(
                '**Saya hanya membaca, tidak mengubah.** Peringatan ditangani di menu Peringatan dan ambang batas disetel di Pengaturan, oleh akun yang punya haknya.',
                'Saya bisa menjelaskan peringatannya atau menyiapkan draf tiket bila ada alat yang perlu diperiksa.',
            );
    }

    private function lost(): Generator
    {
        yield from $this->say(
            'Saya belum bisa menjawab yang itu. Dalam mode lokal saya paham pertanyaan seputar bendungan ini: kondisi dan tren sensor, penyebab perubahan, jarak ke ambang, skenario hujan atau pintu, peringatan, dan perawatan.',
            'Coba sebut parameternya, misalnya *"tren debit rembesan 7 hari terakhir"* atau *"kenapa inflow naik?"*.',
        );
    }

    /* ------------------------------------------------------------------ *
     |  The whole dam
     * ------------------------------------------------------------------ */

    private function overview(): Generator
    {
        $data = yield from $this->call('kondisi_bendungan');

        if ($data === null) {
            return;
        }

        [$verdict, $follow] = $this->judge($data);
        $vital = collect($data['parameter_vital'])->keyBy('seri');
        $rain = $data['hujan'];
        $lines = [];

        if ($level = $vital->get('awlr-hulu.water_level')) {
            $normal = $data['acuan_elevasi']['muka_air_normal'];
            $gap = $normal - $level['nilai'];
            $lines[] = "- **Muka air waduk {$this->number($level['nilai'], 2)} mdpl**, ".$this->metres(abs($gap)).($gap >= 0 ? ' di bawah' : ' di atas').' muka air normal. '
                .ucfirst($this->moved($level['perubahan_24_jam'], 'm')).' dalam 24 jam.';
        }

        if (($in = $vital->get('awlr-hulu.inflow')) && ($out = $vital->get('awgc-01.discharge'))) {
            $lines[] = "- Inflow {$this->number($in['nilai'], 1)} m³/s, outflow {$this->number($out['nilai'], 1)} m³/s.";
        }

        if ($rain) {
            $lines[] = $rain['24_jam_terakhir_mm'] > 0
                ? "- Hujan {$this->number($rain['24_jam_terakhir_mm'], 1)} mm dalam 24 jam terakhir, total {$this->number($rain['total_mm'], 0)} mm dalam 7 hari."
                : '- Tidak ada hujan 24 jam terakhir'.($rain['hujan_terakhir'] ? '; terakhir turun '.$this->when($rain['hujan_terakhir']).", total {$this->number($rain['total_mm'], 0)} mm dalam 7 hari." : '.');
        }

        if ($seep = $vital->get('v-notch.seepage_flow')) {
            $lines[] = "- Rembesan {$this->number($seep['nilai'], 2)} l/detik".$this->toLimit($seep).'.';
        }

        if ($pore = $vital->get('avwr-01.pore_pressure')) {
            $lines[] = "- Tekanan air pori {$this->number($pore['nilai'], 1)} kPa, ".$this->moved($pore['perubahan_24_jam'], 'kPa').' dari kemarin.';
        }

        yield from $this->say(
            $verdict,
            implode("\n", $lines),
            $follow === [] ? null : "**Perlu ditindaklanjuti**\n".implode("\n", array_map(fn (string $line, int $index) => ($index + 1).". {$line}", $follow, array_keys($follow))),
        );
    }

    /** A handover note: what is, what happened, what is still open. */
    private function handover(): Generator
    {
        $data = yield from $this->call('kondisi_bendungan');
        $alerts = yield from $this->call('daftar_peringatan', ['status' => 'semua', 'hari' => 1]);
        $jobs = $this->turn->user->can('maintenance.view') ? yield from $this->call('daftar_perawatan') : null;

        if ($data === null) {
            return;
        }

        [$verdict, $follow] = $this->judge($data);
        $now = $this->instruments->now();

        $rows = array_map(function (array $row) {
            [$station, $metric] = $this->instruments->resolve($row['seri']);

            return sprintf(
                '| %s | %s | %s | %s |',
                Str::before($metric->label, ' ('),
                $this->instruments->reading($station, $metric)['display'],
                $row['perubahan_24_jam'] === null ? '-' : $this->signed($row['perubahan_24_jam'], $metric->decimals),
                ucfirst($row['status']),
            );
        }, $data['parameter_vital']);

        $events = array_map(
            fn (array $row) => "- {$this->titled($row)}, mulai ".$this->when($row['mulai']).(isset($row['selesai']) ? ', selesai '.$this->when($row['selesai']) : ', **masih aktif**').'.',
            $alerts['peringatan'] ?? [],
        );

        $open = array_map(
            fn (array $job) => "- {$job['judul']} ({$job['stasiun']}), {$job['status']}".(isset($job['jadwal']) ? ', jadwal '.$this->date($job['jadwal']) : '').'.',
            array_slice(array_filter($jobs['pekerjaan'] ?? [], fn (array $job) => $job['prioritas'] === 'tinggi' || $job['status'] === 'berjalan'), 0, 4),
        );

        yield from $this->say(
            "## Catatan serah terima, {$this->date($now->toDateString())} pukul {$now->format('H.i')}",
            $verdict,
            "| Parameter | Sekarang | 24 jam | Status |\n|---|---|---|---|\n".implode("\n", $rows),
            "**Kejadian 24 jam terakhir**\n".($events === [] ? '- Tidak ada peringatan.' : implode("\n", $events)),
            $open === [] ? null : "**Pekerjaan yang masih terbuka**\n".implode("\n", $open),
            $follow === [] ? null : "**Titipan untuk regu berikutnya**\n".implode("\n", array_map(fn (string $line) => "- {$line}", $follow)),
        );
    }

    /**
     * One line of verdict, and what somebody should do about it.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function judge(array $data): array
    {
        $odd = array_filter($data['perlu_perhatian'], fn (array $row) => isset($row['kejanggalan']));
        $real = array_filter($data['perlu_perhatian'], fn (array $row) => ! isset($row['kejanggalan']));
        $stakes = $data['temuan_per_titik']['patok_geser']['siaga_dan_bahaya'] ?? [];
        $piezo = $data['temuan_per_titik']['piezometer']['siaga_dan_bahaya'] ?? [];
        $silent = $data['stasiun_terputus'];
        $levels = array_column($real, 'status');
        $points = [...array_column($stakes, 'status'), ...array_column($piezo, 'keadaan')];
        $safe = $data['parameter_dipantau'] - $data['parameter_di_luar_normal'];

        // The worst thing known decides the sentence, wherever it was
        // measured; "umumnya aman" is no word for a dam with a point past its
        // danger limit, or for one that is partly out of sight.
        $verdict = match (true) {
            in_array('bahaya', $levels, true) => '**Ada parameter di level bahaya yang perlu ditangani sekarang.**',
            in_array('bahaya', $points, true) => '**Ada titik di tubuh bendungan di level bahaya yang perlu segera diperiksa.**',
            in_array('siaga', $levels, true) => '**Ada parameter di level siaga yang perlu diverifikasi.**',
            $points !== [] => '**Ada titik di tubuh bendungan di level siaga yang perlu diperiksa.**',
            $silent !== [] => '**Belum bisa dinilai utuh: '.count($silent).' stasiun tidak mengirim data.**',
            $real !== [] => '**Umumnya aman, tetapi '.count($real).' parameter di luar batas normal.**',
            default => '**Semua yang dipantau dalam keadaan normal.**',
        }.($safe === $data['parameter_dipantau'] ? " Seluruh {$safe}" : " {$safe} dari {$data['parameter_dipantau']}")." parameter yang terbaca berada dalam batas per {$this->when($data['waktu'])}.";

        $follow = array_map(
            fn (array $row) => "**{$row['nama']}** berstatus {$row['status']}: ".(is_numeric($row['nilai']) ? $this->number($row['nilai'], 2)." {$row['satuan']}" : $row['nilai']).$this->toLimit($row).'. Verifikasi bacaannya dan pantau lebih rapat.',
            array_values($real),
        );

        foreach (array_slice($silent, 0, 3) as $row) {
            $follow[] = "**{$row['stasiun']}** tidak mengirim data".($row['data_terakhir'] === null ? '' : " sejak {$this->when($row['data_terakhir'])}").'. Cek logger dan jaringannya.';
        }

        if ($stakes !== []) {
            $top = $stakes[0];
            $rest = count($stakes) - 1;
            $follow[] = "Patok **{$top['patok']}** ({$top['garis']}) sudah bergeser {$this->number($top['total_mm'], 1)} mm, level {$top['status']}"
                .($rest > 0 ? "; {$rest} patok lain di level siaga atau lebih" : '').'. Sebaiknya diukur ulang manual untuk memastikan.';
        }

        if ($piezo !== []) {
            $near = array_slice($piezo, 0, 2);
            $follow[] = 'Garis freatik di piezometer '.implode(' dan ', array_map(fn (array $point) => "**{$point['kode']}**", $near))
                .' tinggal '.implode(' dan ', array_map(fn (array $point) => $this->metres($point['freeboard_m']), $near))
                .' di bawah garis desain. Bandingkan dengan sumur pantau di lereng hilir.';
        }

        foreach ($odd as $row) {
            if (str_starts_with($row['kejanggalan'], 'Terbaca')) {
                $follow[] = "**{$row['nama']}** janggal. {$row['kejanggalan']}";
            }
        }

        return [$verdict, $follow];
    }

    /* ------------------------------------------------------------------ *
     |  Parameters
     * ------------------------------------------------------------------ */

    /** A figure now, or a history when the question is about one. */
    private function parameters(): Generator
    {
        $refs = $this->subjects();

        if ($refs === ['awr-01.rainfall_24h']) {
            yield from $this->rain();

            return;
        }

        $history = $this->period !== null
            || $this->asks('\b(?:tren|trend|grafik|riwayat|histori\w*|naik|turun|perubahan|berubah|perkembangan|pola|tertinggi|terendah|puncak|maksimum|minimum|rata rata|kapan|analis\w*|evaluasi)\b');

        yield from $history ? $this->history($refs) : $this->reading($refs);
    }

    /** @param  list<string>  $refs */
    private function reading(array $refs): Generator
    {
        [$station, $metric] = $this->instruments->resolve($refs[0]);
        $now = $this->instruments->now();
        $data = yield from $this->call('data_sensor', ['seri' => $refs, 'awal' => $now->subDay()->format('Y-m-d H:i'), 'akhir' => $now->format('Y-m-d H:i')]);

        if ($data === null) {
            return;
        }

        if (count($refs) > 1) {
            yield from $this->say(implode("\n", array_map(function (string $ref) {
                [$station, $metric] = $this->instruments->resolve($ref);
                $reading = $this->instruments->reading($station, $metric);

                return "- {$metric->label} ({$station->short_name}): **{$reading['display']}**, {$reading['status']}.";
            }, $refs)));

            return;
        }

        $reading = $this->instruments->reading($station, $metric);
        $summary = $data['data'][0]['ringkasan'] ?? null;
        $margin = $reading['value'] === null ? null : $this->instruments->margin($metric, $reading['value']);

        yield from $this->say(
            '**'.Str::before($metric->label, ' (')." sekarang {$reading['display']}**".($reading['at'] ? " (pukul {$reading['at']->format('H.i')})" : '').", status {$reading['status']}."
            .($summary && ! $metric->states ? ' '.ucfirst($this->moved($summary['perubahan'], $this->unit($metric), $metric)).' dalam 24 jam terakhir, bergerak antara '
                ."{$this->number($summary['terendah'], $this->digits($metric))} dan {$this->number($summary['tertinggi'], $this->digits($metric))}." : ''),
            $margin === null ? null : "Jaraknya {$this->instruments->difference($margin['gap'], $metric)} dari {$margin['label']} ({$this->instruments->format($margin['value'], $metric)}).",
            ($why = $this->instruments->suspicion($station, $metric)) === null ? null : $why,
        );
    }

    /** @param  list<string>  $refs */
    private function history(array $refs): Generator
    {
        [$from, $to, $label] = $this->window(7, '7 hari terakhir');
        $window = ['awal' => $from, 'akhir' => $to];
        $data = yield from $this->call('data_sensor', ['seri' => array_slice($refs, 0, 4)] + $window);

        if ($data === null) {
            return;
        }

        yield from $this->toolbox->perform('tampilkan_grafik', ['seri' => $this->drawable($refs)] + $window);

        $paragraphs = [];

        // Parameters carried over from the last chart are drawn again, but only
        // the one it was about is talked through again.
        foreach ($this->refs === [] ? array_slice($data['data'], 0, 1) : $data['data'] as $row) {
            [$station, $metric] = $this->instruments->resolve($row['seri']);

            if (isset($row['hujan'])) {
                $paragraphs[] = 'Hujan pada rentang itu '.$this->rained($row['hujan']);

                continue;
            }

            if (! isset($row['ringkasan'])) {
                $paragraphs[] = "{$metric->label}: {$row['catatan']}";

                continue;
            }

            $summary = $row['ringkasan'];
            $digits = $this->digits($metric);
            $unit = $metric->unit;

            // "Turun 14 kPa" is a different sentence when the usual wobble is
            // two and when it is twenty.
            $span = $summary['tertinggi'] - $summary['terendah'];
            $steady = $span > 0 && abs($summary['perubahan']) < 0.15 * $span;

            $name = Instruments::spoken($metric->label);

            // A question about the peak is answered with the peak.
            $extreme = match (true) {
                $this->asks('\b(?:tertinggi|maksimum|puncak|paling tinggi|terbesar)\b') => ['tertinggi', $summary['tertinggi'], $summary['waktu_tertinggi']],
                $this->asks('\b(?:terendah|minimum|paling rendah|terkecil)\b') => ['terendah', $summary['terendah'], $summary['waktu_terendah']],
                default => null,
            };

            if ($extreme !== null) {
                $paragraphs[] = ucfirst($name)." {$extreme[0]} **{$this->number($extreme[1], $digits)} {$unit}**, {$this->on($extreme[2])} (dilihat dari {$label}).";
            }

            $paragraphs[] = ucfirst($label).", **{$name} ".($steady ? 'relatif tetap' : $this->moved($summary['perubahan'], $this->unit($metric), $metric)).'**, '
                ."dari {$this->number($summary['awal'], $digits)} menjadi {$this->number($summary['terakhir'], $digits)} {$unit}. "
                .($extreme === null ? "Tertinggi {$this->number($summary['tertinggi'], $digits)} {$this->on($summary['waktu_tertinggi'])}, terendah {$this->number($summary['terendah'], $digits)} {$this->on($summary['waktu_terendah'])}, " : 'Rentangnya '
                    ."{$this->number($summary['terendah'], $digits)} sampai {$this->number($summary['tertinggi'], $digits)}, ")
                ."rata-rata {$this->number($summary['rata_rata'], $digits)}."
                .(is_array($row['terhadap_ambang'])
                    ? ' '.implode(' ', array_map(fn (array $cross) => ucfirst($cross['batas'])." {$this->number($cross['nilai_batas'], $digits)} ".($cross['persen_waktu'] < 1 ? 'sempat terlewati sebentar' : "terlewati selama {$this->number($cross['persen_waktu'], 0)}% waktu").", terakhir {$this->when($cross['terakhir'])}.", $row['terhadap_ambang']))
                    : ' Tidak pernah keluar dari batas normal.');
        }

        yield from $this->say(...$paragraphs);
    }

    private function rain(): Generator
    {
        $now = $this->instruments->now();
        [$from, $to, $label] = $this->window(7, '7 hari terakhir');
        $data = yield from $this->call('data_sensor', ['seri' => ['awr-01.rainfall_24h'], 'awal' => $from, 'akhir' => $to]);
        $rain = $data['data'][0]['hujan'] ?? null;

        if ($rain === null) {
            yield from $this->say('Belum ada data hujan pada rentang itu.');

            return;
        }

        $days = count($rain['per_hari_mm']);
        $rolling = $this->display('awr-01.rainfall_24h');

        if ($days <= 1) {
            $label = $this->period?->label === 'hari ini' ? 'hari ini' : $label;
            $note = $rain['total_mm'] > 0
                ? ucfirst($label)." turun **{$this->number($rain['total_mm'], 1)} mm** hujan".($rain['hujan_terakhir'] === null ? '' : ", terakhir {$this->when($rain['hujan_terakhir'])}").'.'
                : ucfirst($label).' **tidak ada hujan** yang tercatat.';

            yield from $this->say($note, "Akumulasi 24 jam sampai pukul {$now->format('H.i')} adalah {$rolling}; ambang waspadanya 50 mm.");

            return;
        }

        yield from $this->toolbox->perform('tampilkan_grafik', ['seri' => ['awr-01.rainfall_24h'], 'awal' => $from, 'akhir' => $to]);

        if ($rain['hari_terbasah'] === null) {
            yield from $this->say(ucfirst($label)." **kering**: tidak ada hari dengan hujan 1 mm atau lebih. Akumulasi 24 jam sekarang {$rolling}.");

            return;
        }

        yield from $this->say(
            "Hujan {$label} ".$this->rained($rain),
            ($rain['hujan_terakhir'] === null ? '' : "Hujan terakhir tercatat {$this->when($rain['hujan_terakhir'])}. ")."Akumulasi 24 jam sekarang {$rolling}, dengan ambang waspada 50 mm.",
        );
    }

    /** "total 107,6 mm dalam 5 hari hujan…", for a stretch of days. */
    private function rained(array $rain): string
    {
        return $rain['hari_terbasah'] === null
            ? "hampir tidak ada: total {$this->number($rain['total_mm'], 1)} mm."
            : "total **{$this->number($rain['total_mm'], 1)} mm** dalam {$rain['hari_hujan']} hari hujan dari {$rain['hari_tercatat']} hari, terbasah {$this->date($rain['hari_terbasah']['tanggal'])} dengan {$this->number($rain['hari_terbasah']['mm'], 1)} mm.";
    }

    /** Two parameters against each other, or one against its own past. */
    private function compare(): Generator
    {
        $refs = array_slice($this->subjects(), 0, 3);

        if (count($refs) > 1) {
            [$from, $to, $label] = $this->window(7, '7 hari terakhir');
            $window = ['awal' => $from, 'akhir' => $to];
            $data = yield from $this->call('data_sensor', ['seri' => $refs] + $window);

            if ($data === null) {
                return;
            }

            yield from $this->toolbox->perform('tampilkan_grafik', ['seri' => $this->drawable($refs)] + $window);

            $rows = array_map(function (array $row) {
                [$station, $metric] = $this->instruments->resolve($row['seri']);
                $digits = $this->digits($metric);
                $summary = $row['ringkasan'] ?? null;

                return $summary === null ? "| {$row['nama']} | - | - | - | - |" : sprintf(
                    '| %s | %s %s | %s | %s | %s |',
                    $row['nama'], $this->number($summary['terakhir'], $digits), $metric->unit, $this->number($summary['rata_rata'], $digits),
                    $this->number($summary['terendah'], $digits).' – '.$this->number($summary['tertinggi'], $digits), $this->signed($summary['perubahan'], $digits),
                );
            }, $data['data']);

            $link = yield from $this->call('analisa_penyebab', ['parameter' => $refs[0], 'pembanding' => array_slice($refs, 1)]);
            $factor = $link['faktor'][0] ?? null;

            $over = $this->period !== null && $this->period->to < $this->instruments->now()->subHour();

            yield from $this->say(
                "Perbandingan {$label}:",
                '| Parameter | '.($over ? 'Akhir periode' : 'Sekarang')." | Rata-rata | Rentang | Perubahan |\n|---|---|---|---|---|\n".implode("\n", $rows),
                $factor === null ? null : 'Dalam 30 hari keduanya bergerak **'.($factor['kekuatan'] === 'tidak berarti' ? 'sendiri-sendiri' : "{$factor['arah']} dengan hubungan {$factor['kekuatan']}")."** (korelasi {$this->number($factor['korelasi'], 2)}).",
            );

            return;
        }

        // One subject: this stretch against the one before it.
        [$station, $metric] = $this->instruments->resolve($refs[0]);
        $now = $this->instruments->now();
        // "Minggu ini dengan minggu lalu" is seven days against the seven
        // before, whichever weekday it happens to be; the store holds thirty.
        $days = match (true) {
            $this->asks('\bbulan\b') => 15,
            $this->period === null, $this->asks('\b(?:minggu|pekan)\b') => 7,
            in_array($this->period->label, ['hari ini', 'kemarin'], true) => 1,
            default => max(1, min(15, (int) ceil($this->period->from->diffInHours($now) / 24))),
        };
        $recent = yield from $this->call('data_sensor', ['seri' => $refs, 'awal' => $now->subDays($days)->format('Y-m-d H:i'), 'akhir' => $now->format('Y-m-d H:i')]);
        $before = yield from $this->call('data_sensor', ['seri' => $refs, 'awal' => $now->subDays($days * 2)->format('Y-m-d H:i'), 'akhir' => $now->subDays($days)->format('Y-m-d H:i')]);
        $a = $recent['data'][0] ?? null;
        $b = $before['data'][0] ?? null;

        if (! isset($a['ringkasan'], $b['ringkasan'])) {
            yield from $this->say('Data untuk salah satu periode belum cukup, jadi belum bisa dibandingkan.');

            return;
        }

        if (isset($a['hujan'], $b['hujan'])) {
            $change = $a['hujan']['total_mm'] - $b['hujan']['total_mm'];

            yield from $this->say(
                "{$days} hari terakhir turun **{$this->number($a['hujan']['total_mm'], 1)} mm** hujan, ".($change >= 0 ? 'lebih basah' : 'lebih kering')." {$this->number(abs($change), 1)} mm dari {$days} hari sebelumnya ({$this->number($b['hujan']['total_mm'], 1)} mm).",
                "Hari hujannya {$a['hujan']['hari_hujan']} berbanding {$b['hujan']['hari_hujan']}.",
            );

            return;
        }

        $digits = $this->digits($metric);
        $change = $a['ringkasan']['rata_rata'] - $b['ringkasan']['rata_rata'];

        yield from $this->say(
            "Rata-rata {$this->lower($metric->label)} {$days} hari terakhir **{$this->number($a['ringkasan']['rata_rata'], $digits)} {$metric->unit}**, ".($change >= 0 ? 'lebih tinggi ' : 'lebih rendah ').$this->instruments->difference(abs($change), $metric)
            ." dari {$days} hari sebelumnya ({$this->number($b['ringkasan']['rata_rata'], $digits)}).",
            "Puncaknya {$this->number($a['ringkasan']['tertinggi'], $digits)} {$this->on($a['ringkasan']['waktu_tertinggi'])}, sedangkan periode sebelumnya {$this->number($b['ringkasan']['tertinggi'], $digits)} {$this->on($b['ringkasan']['waktu_tertinggi'])}.",
        );
    }

    private function why(): Generator
    {
        $refs = $this->subjects();
        // "Pengaruh hujan ke rembesan": what drives is not what is asked
        // about, and rain is never the thing being driven.
        $targets = array_values(array_filter($refs, fn (string $ref) => $ref !== 'awr-01.rainfall_24h'));
        $target = $targets[0] ?? null;

        if ($target === null) {
            yield from $refs === []
                ? $this->say('Parameter mana yang ingin dicari penyebabnya? Misalnya debit rembesan, tekanan air pori, muka air waduk, atau inflow.')
                : $this->say('Hujan datang dari cuaca, jadi tidak ada penyebabnya di data bendungan. Yang bisa saya hitung adalah **pengaruhnya**: coba tanyakan "apa pengaruh hujan ke rembesan" atau "ke inflow".');

            return;
        }

        $others = array_values(array_diff($refs, [$target]));
        $data = yield from $this->call('analisa_penyebab', array_filter(['parameter' => $target, 'pembanding' => $others]));

        if ($data === null) {
            return;
        }

        [$station, $metric] = $this->instruments->resolve($target);
        $top = $data['faktor'][0] ?? null;
        $now = $this->instruments->now();

        yield from $this->toolbox->perform('tampilkan_grafik', [
            'seri' => $this->drawable(array_filter([$target, $top['seri'] ?? null])),
            'awal' => $now->subDays(14)->toDateString(),
            'akhir' => $now->toDateString(),
        ]);

        if ($top === null || $top['kekuatan'] === 'tidak berarti') {
            yield from $this->say("Dalam 30 hari terakhir, {$this->lower($metric->label)} **tidak jelas mengikuti** hujan maupun muka air waduk. Perubahannya kemungkinan variasi biasa atau faktor yang tidak dipantau; periksa juga alatnya bila polanya terasa asing.");

            return;
        }

        $digits = $this->digits($metric);
        $rise = $data['kenaikan_terbesar_24_jam'];
        $rest = array_slice($data['faktor'], 1);
        $label = Str::before($top['faktor'], ' (');

        yield from $this->say(
            "Yang paling sejalan dengan {$this->lower($metric->label)} adalah **{$this->lower($label)}** (korelasi {$this->number($top['korelasi'], 2)}, {$top['kekuatan']})".($top['jeda_jam'] > 0 ? ", dengan jeda sekitar {$top['jeda_jam']} jam" : '').". Dari data 30 hari, {$this->lower($top['efek'])}.",
            $rise === null ? null : "Contoh paling jelas: dari {$this->when($rise['mulai'])}, dalam 24 jam {$this->lower($metric->label)} naik dari {$this->number($rise['dari'], $digits)} ke {$this->number($rise['ke'], $digits)} {$metric->unit}, sementara {$this->lower($label)} {$top['saat_kenaikan_terbesar']}.",
            $rest === [] ? null : 'Faktor lain: '.implode('; ', array_map(
                fn (array $factor) => $this->lower(Str::before($factor['faktor'], ' (')).($factor['kekuatan'] === 'tidak berarti' ? ' tidak terlihat berpengaruh' : " berhubungan {$factor['kekuatan']} ({$this->number($factor['korelasi'], 2)})"),
                $rest,
            )).'.',
            $this->meaning($target, $top),
        );
    }

    /** What a relation says about the dam, for the parameters where it says something. */
    private function meaning(string $target, array $top): ?string
    {
        $wet = in_array($top['seri'], ['awr-01.rainfall_24h', 'awlr-hulu.water_level'], true) && $top['korelasi'] > 0.3;

        return match (true) {
            str_starts_with($target, 'v-notch.seepage') && $wet => 'Rembesan yang naik turun bersama hujan umumnya wajar. Yang perlu diwaspadai adalah kenaikan tanpa hujan, atau air rembesan yang berubah keruh; kekeruhannya sekarang '.$this->display('v-notch.seepage_turbidity').'.',
            str_starts_with($target, 'avwr-01') && $wet => 'Tekanan pori yang mengikuti hujan lalu turun kembali menandakan drainase tubuh bendungan masih bekerja. Bila tetap tinggi setelah beberapa hari kering, sebaiknya diperiksa.',
            default => 'Korelasi menunjukkan keduanya bergerak bersama, bukan bukti sebab-akibat.',
        };
    }

    private function outlook(): Generator
    {
        $refs = array_values(array_filter($this->subjects(), fn (string $ref) => $ref !== 'awr-01.rainfall_24h'));
        $hours = Period::ahead($this->text) ?? 72;

        if ($refs === [] && $this->subjects() !== []) {
            yield from $this->say('Hujan ke depan tidak bisa saya ramalkan; saya tidak punya data prakiraan cuaca. Yang bisa saya hitung adalah dampaknya bila hujan turun, misalnya **"kalau hujan 100 mm, muka air jadi berapa?"**.');

            return;
        }

        if ($refs !== []) {
            $data = yield from $this->call('proyeksi_ambang', ['parameter' => $refs[0], 'jam' => $hours]);

            if ($data === null) {
                return;
            }

            [$station, $metric] = $this->instruments->resolve($refs[0]);
            $digits = $this->digits($metric);
            $limit = $data['ke_batas_berikutnya'];
            $past = $data['batas_terlewati'] ?? null;
            $reached = $data['batas_tercapai_bila_tren_berlanjut'];

            yield from $this->say(
                "**{$metric->label} {$this->number($data['nilai'], $digits)} {$metric->unit}**, ".implode(', dan ', array_filter([
                    $past === null ? null : 'sudah '.($past['sisi'] === 'atas' ? 'melewati' : 'di bawah')." {$past['batas']} ({$this->number($past['nilai_batas'], $digits)})",
                    $limit === null ? null : $this->instruments->difference($limit['jarak'], $metric)." dari {$limit['batas']} ({$this->number($limit['nilai_batas'], $digits)})",
                ]) ?: ['tidak punya ambang yang disetel']).'.',
                match (true) {
                    ! $data['tren_tetap'] => "Tidak saya proyeksikan: dalam 72 jam terakhir arahnya berubah, jadi menarik garis lurus akan menyesatkan. Laju 24 jam terakhir {$this->signed($data['laju_24_jam_per_hari'] ?? 0, $digits)} {$this->unit($metric)} per hari.",
                    is_array($reached) => "Bila laju sekarang ({$this->signed($data['laju_72_jam_per_hari'], $digits)} {$this->unit($metric)} per hari) berlanjut, {$reached[0]['batas']} tercapai dalam **sekitar {$this->duration($reached[0]['dalam_jam'])}**.",
                    default => "Dengan laju sekarang ({$this->signed($data['laju_72_jam_per_hari'], $digits)} {$this->unit($metric)} per hari), tidak ada batas yang tercapai dalam 30 hari ke depan. Perkiraan {$this->duration($hours)} lagi: {$this->number($data['proyeksi']['nilai'], $digits)} {$metric->unit}.",
                },
                'Perhitungan ini hanya meneruskan tren. Hujan baru atau perubahan pintu langsung mengubahnya.',
            );

            return;
        }

        $data = yield from $this->call('proyeksi_ambang', ['jam' => $hours]);

        if ($data === null) {
            return;
        }

        $rows = array_map(function (array $row) {
            [$station, $metric] = $this->instruments->resolve($row['seri']);
            $digits = $this->digits($metric);
            // Past a limit already: that one is the news, not the next.
            $limit = $row['batas_terlewati'] ?? $row['ke_batas_berikutnya'];

            return sprintf('| %s | %s | %s | %s |', $row['nama'], $this->number($row['nilai'], $digits)." {$metric->unit}",
                "{$this->number($limit['nilai_batas'], $digits)} (".str_replace('ambang ', '', $limit['batas']).')',
                isset($row['batas_terlewati']) ? '**terlewati**' : $this->instruments->difference($limit['jarak'], $metric));
        }, $data['paling_dekat_ke_ambang']);

        $first = $data['paling_dekat_ke_ambang'][0] ?? null;
        $reached = array_values(array_filter($data['paling_dekat_ke_ambang'], fn (array $row) => is_array($row['batas_tercapai_bila_tren_berlanjut'])));

        yield from $this->say(
            match (true) {
                $first === null => 'Tidak ada parameter yang mendekati ambangnya.',
                isset($first['batas_terlewati']) => "Yang paling kritis **{$first['nama']}**: batasnya sudah terlewati.",
                default => "Yang paling dekat ke ambangnya adalah **{$first['nama']}**.",
            },
            $rows === [] ? null : "| Parameter | Sekarang | Batas | Sisa |\n|---|---|---|---|\n".implode("\n", $rows),
            $reached === []
                ? 'Tidak satu pun sedang bergerak menuju batasnya dengan laju yang tetap.'
                : 'Yang sedang bergerak ke arah batasnya: '.implode('; ', array_map(fn (array $row) => "{$row['nama']}, sekitar {$this->duration($row['batas_tercapai_bila_tren_berlanjut'][0]['dalam_jam'])} lagi ke {$row['batas_tercapai_bila_tren_berlanjut'][0]['batas']}", $reached)).'.',
            $data['janggal'] === [] ? null : "Tidak ikut diurutkan karena bacaannya janggal: {$data['janggal'][0]['parameter']}. {$data['janggal'][0]['kejanggalan']}",
        );
    }

    private function whatIf(): Generator
    {
        $scenario = $this->scenario();
        $data = yield from $this->call('simulasi_waduk', $scenario);

        if ($data === null) {
            return;
        }

        $end = $data['muka_air_dengan_skenario_mdpl'];
        $reached = $data['batas_yang_tercapai'];
        $limit = $data['jarak_ke_batas_berikutnya'];
        $effect = $data['selisih_akibat_skenario_cm'];

        $flow = fn (string $key, string $name) => abs($data['debit_skenario'][$key] - $data['sekarang'][$key]) < 0.05
            ? "{$name} tetap {$this->number($data['sekarang'][$key], 1)} m³/s"
            : "{$name} dari {$this->number($data['sekarang'][$key], 1)} menjadi {$this->number($data['debit_skenario'][$key], 1)} m³/s";

        yield from $this->say(
            ! $this->asks('\baman\b') ? null : ($reached === [] && $data['status_akhir'] === 'normal' ? '**Masih aman menurut simulasi ini.**' : '**Perlu diantisipasi.**'),
            "Dengan {$data['skenario']}, muka air waduk diperkirakan **{$this->number($end, 2)} mdpl** setelah {$this->duration($data['lama_jam'])}, dari {$this->number($data['sekarang']['muka_air_mdpl'], 2)} sekarang."
            .($reached === []
                ? ($limit === null ? '' : " Masih {$this->metres($limit['jarak'])} ".($limit['sisi'] === 'atas' ? 'di bawah' : 'di atas')." {$limit['batas']}.")
                : ' '.ucfirst($reached[0]['batas'])." {$this->number($reached[0]['nilai_batas'], 1)} mdpl terlewati setelah **sekitar {$this->duration($reached[0]['tercapai_dalam_jam'])}**.".(count($reached) > 1 ? ' '.ucfirst(end($reached)['batas'])." menyusul pada jam ke-{$this->number(end($reached)['tercapai_dalam_jam'], 0)}." : '')),
            implode("\n", [
                "- {$flow('inflow_m3s', 'Inflow')}, {$flow('outflow_m3s', 'outflow')}.",
                "- Tanpa skenario ini muka airnya {$this->number($data['muka_air_tanpa_skenario_mdpl'], 2)} mdpl, jadi pengaruhnya {$this->signed($effect, 0)} cm.",
            ]),
            "**Asumsi**\n".implode("\n", array_map(fn (string $line) => "- {$line}", $data['asumsi'])),
            $data['catatan'],
        );
    }

    /* ------------------------------------------------------------------ *
     |  Operations
     * ------------------------------------------------------------------ */

    private function alerts(): Generator
    {
        $past = $this->period !== null || $this->asks('riwayat|semua|kemarin|terakhir|pernah|selesai');
        $data = yield from $this->call('daftar_peringatan', $past ? ['status' => 'semua'] : []);

        if ($data === null) {
            return;
        }

        if ($data['peringatan'] === []) {
            $history = yield from $this->call('daftar_peringatan', ['status' => 'selesai']);
            $last = $history['peringatan'][0] ?? null;

            yield from $this->say(
                '**Tidak ada peringatan aktif.** Semua parameter yang punya ambang sedang berada di bawahnya.',
                $last === null ? null : "Yang terakhir selesai: {$this->titled($last)}, mulai {$this->when($last['mulai'])}.",
            );

            return;
        }

        // The same limit crossed four times is one line that says so.
        $lines = collect($data['peringatan'])->groupBy($this->titled(...))->take(6)->map(function (Collection $rows, string $title) {
            $row = $rows->first();

            return "- **{$title}**: ".($rows->count() > 1 ? "{$rows->count()} kali, terakhir " : '')
                .match (true) {
                    ! isset($row['selesai']) => "sejak {$this->when($row['mulai'])}, masih aktif",
                    substr($row['mulai'], 0, 10) === substr($row['selesai'], 0, 10) => "{$this->when($row['mulai'])}–".str_replace(':', '.', substr($row['selesai'], 11, 5)),
                    default => "{$this->when($row['mulai'])} sampai {$this->when($row['selesai'])}",
                }.'.'
                .(isset($row['nilai_tercatat'], $row['ambang']) ? " Tercatat {$row['nilai_tercatat']} terhadap ambang {$row['ambang']}, sekarang {$row['nilai_sekarang']}." : '')
                .(isset($row['kejanggalan']) ? " {$row['kejanggalan']}" : '');
        });

        $active = $data['jumlah_aktif'];

        yield from $this->say(
            $active === 0 ? 'Tidak ada yang masih aktif. Riwayat 30 hari terakhir:' : "Ada **{$active} peringatan aktif**".($past ? ', dan ini riwayat 30 hari terakhir:' : ':'),
            $lines->implode("\n"),
            $active === 0 ? null : '**Saran**: cocokkan bacaannya dengan pengukuran manual, lalu akui peringatannya di menu Peringatan supaya tercatat siapa yang menangani.',
        );
    }

    /** "Waspada Curah Hujan" already says its level; "Perubahan Cepat" does not. */
    private function titled(array $alert): string
    {
        return str_starts_with(mb_strtolower($alert['judul']), $alert['level']) ? $alert['judul'] : "{$alert['judul']} ({$alert['level']})";
    }

    private function maintenance(): Generator
    {
        if (! $this->turn->user->can('maintenance.view')) {
            yield from $this->say('Akun ini tidak punya akses ke menu Perawatan, jadi saya tidak bisa menampilkannya.');

            return;
        }

        $done = $this->asks('riwayat|selesai|sudah|pernah');
        $data = yield from $this->call('daftar_perawatan', ['cakupan' => $done ? 'riwayat' : 'aktif']);

        if ($data === null) {
            return;
        }

        if ($data['pekerjaan'] === []) {
            yield from $this->say($done ? 'Belum ada pekerjaan perawatan yang tercatat selesai.' : 'Tidak ada pekerjaan perawatan yang sedang terbuka.');

            return;
        }

        $first = $data['pekerjaan'][0];
        $lines = array_map(
            fn (array $job) => "- **{$job['judul']}** ({$job['stasiun']}): {$job['status']}, prioritas {$job['prioritas']}".(isset($job['pelaksana']) ? ", {$job['pelaksana']}" : '')
                .(isset($job['jadwal']) ? ", {$this->date($job['jadwal'])}" : '').(isset($job['terlambat_hari']) ? ", **terlambat {$job['terlambat_hari']} hari**" : '').'.',
            array_slice($data['pekerjaan'], 0, 7),
        );

        yield from $this->say(
            $done ? "Ada {$data['jumlah']} pekerjaan yang sudah selesai:" : "Ada **{$data['jumlah']} pekerjaan terbuka**. Yang paling mendesak: {$first['judul']} di {$first['stasiun']}.",
            implode("\n", $lines),
            isset($first['pesan_terakhir']) && ! $done ? "Pesan terakhir di tiket itu, {$first['pesan_terakhir']}" : null,
        );
    }

    private function gates(): Generator
    {
        $data = yield from $this->call('pintu_spillway');

        if ($data === null) {
            return;
        }

        $moving = array_filter($data['pintu'], fn (array $leaf) => abs($leaf['bukaan_cm'] - $leaf['target_cm']) > 1);
        $last = $data['perintah_terakhir'][0] ?? null;

        $order = $last === null
            ? 'Belum ada perintah manual yang tercatat; pintu mengikuti jadwal otomatis.'
            : "Perintah terakhir: {$last['pintu']} ke {$this->number($last['perintah_cm'], 0)} cm oleh **{$last['oleh']}**, {$this->when($last['waktu'])}.";

        if ($this->asks('\bsiapa\b')) {
            yield from $this->say($order, 'Bukaan sekarang '.implode(', ', array_map(fn (array $leaf) => "{$leaf['pintu']} {$this->number($leaf['bukaan_cm'], 1)} cm", $data['pintu'])).'.');

            return;
        }

        yield from $this->say(
            'Ketiga pintu **'.strtolower($data['kondisi_pintu'])."**, outflow {$this->number($data['outflow_m3s'], 1)} m³/s dengan tinggi limpasan {$this->number($data['tinggi_limpasan_m'], 2)} m.",
            implode("\n", array_map(
                fn (array $leaf) => "- {$leaf['pintu']}: **{$this->number($leaf['bukaan_cm'], 1)} cm** ({$leaf['persen_langkah']}% langkah)".(abs($leaf['bukaan_cm'] - $leaf['target_cm']) > 1 ? ", menuju {$this->number($leaf['target_cm'], 1)} cm" : '').'.',
                $data['pintu'],
            )),
            $order,
            $moving === [] ? null : 'Pintu masih bergerak, jadi angkanya akan berubah dalam beberapa menit.',
        );
    }

    private function prisms(): Generator
    {
        $data = yield from $this->call('deformasi_patok');

        if ($data === null) {
            return;
        }

        yield from $this->toolbox->perform('tunjukkan_stasiun', ['stasiun' => 'adr-02']);

        $count = $data['jumlah_per_status'];
        $worst = $data['terbesar'][0];
        $over = array_filter($data['terbesar'], fn (array $stake) => in_array($stake['status'], ['siaga', 'bahaya'], true));

        yield from $this->say(
            "Dari {$data['jumlah_patok']} patok geser, **".($count['normal'] ?? 0).' normal**, '.($count['waspada'] ?? 0).' waspada, '.($count['siaga'] ?? 0).' siaga, dan '.($count['bahaya'] ?? 0)." bahaya. Yang terbesar **{$worst['patok']}** di {$worst['garis']}: {$this->number($worst['total_mm'], 1)} mm.",
            $over === [] ? null : "| Patok | Garis | Total | Horizontal | Vertikal | Status |\n|---|---|---|---|---|---|\n".implode("\n", array_map(
                fn (array $stake) => "| {$stake['patok']} | {$stake['garis']} | {$this->number($stake['total_mm'], 1)} mm | {$this->number($stake['horizontal_mm'], 1)} | {$this->number($stake['vertikal_mm'], 1)} | ".ucfirst($stake['status']).' |',
                $over,
            )),
            $over === [] ? null : 'Pergeseran ini kumulatif sejak patok dipasang, jadi yang menentukan adalah apakah lajunya bertambah. **Saran**: ukur ulang patok di level siaga dan bahaya, lalu bandingkan dengan siklus sebelumnya.',
        );
    }

    private function section(): Generator
    {
        $data = yield from $this->call('potongan_piezometer');

        if ($data === null) {
            return;
        }

        yield from $this->toolbox->perform('tunjukkan_stasiun', ['stasiun' => 'avwr-01']);

        yield from $this->say(
            "Garis freatik di as bendungan berada di **{$this->number($data['garis_freatik_di_as_mdpl'], 2)} mdpl**, ".$this->metres($data['garis_freatik_desain_mdpl'] - $data['garis_freatik_di_as_mdpl'])." di bawah garis desain. {$data['basah']} titik terendam, {$data['kering']} kering.",
            "Titik dengan jarak terkecil ke garis desain:\n".implode("\n", array_map(
                fn (array $point) => "- **{$point['kode']}** ({$point['letak']}, +{$this->number($point['elevasi_mdpl'], 1)} m): {$this->metres($point['freeboard_m'])}, {$point['keadaan']}.",
                $data['freeboard_terkecil'],
            )),
            in_array($data['status_terburuk'], ['siaga', 'bahaya'], true)
                ? '**Saran**: cek titik di level siaga dengan bacaan manual dan bandingkan dengan sumur pantau lereng hilir. Bila jaraknya terus menyempit pada hari kering, itu perlu dilaporkan ke geoteknik.'
                : 'Belum ada titik yang mendekati garis desain.',
        );
    }

    private function devices(): Generator
    {
        $station = $this->place(false);
        $data = yield from $this->call('kesehatan_perangkat', $station === null ? [] : ['stasiun' => $station->code]);

        if ($data === null) {
            return;
        }

        $rows = $data['perangkat'];
        $weak = $rows[0] ?? null;

        if ($weak === null) {
            yield from $this->say('Stasiun itu tidak punya logger yang dipantau.');

            return;
        }

        if ($station !== null) {
            yield from $this->say("Logger **{$weak['stasiun']}** ".($weak['online'] ? 'tersambung' : '**terputus**').', '.$this->age($weak['umur_data_menit']).'.'
                .($weak['baterai_v'] === null ? '' : " Baterai {$this->number($weak['baterai_v'], 2)} V".($weak['baterai_terendah_24_jam_v'] === null ? '' : " (terendah 24 jam {$this->number($weak['baterai_terendah_24_jam_v'], 2)} V)").", kelembapan boks {$this->number($weak['kelembapan_boks_persen'], 0)}%.")
                ." Data 24 jam terakhir lengkap {$this->number($weak['kelengkapan_24_jam_persen'], 0)}%.");

            return;
        }

        $offline = array_filter($rows, fn (array $row) => ! $row['online']);
        $trouble = array_filter($rows, fn (array $row) => $row['status_logger'] !== 'normal' || $row['kelengkapan_24_jam_persen'] < 90 || $row['umur_data_menit'] > 60);

        yield from $this->say(
            $offline === [] && $trouble === []
                ? "**Semua {$data['jumlah']} logger sehat**: tersambung, datanya masuk, dan baterainya di atas batas 11,8 V."
                : '**'.count($trouble + $offline).' logger perlu dicek**: '.implode(', ', array_column($trouble + $offline, 'stasiun')).'.',
            "Baterai terlemah dalam 24 jam:\n".implode("\n", array_map(
                fn (array $row) => $row['baterai_terendah_24_jam_v'] === null ? "- {$row['stasiun']}: tidak ada data 24 jam terakhir, {$this->age($row['umur_data_menit'])}." : "- {$row['stasiun']}: {$this->number($row['baterai_terendah_24_jam_v'], 2)} V, boks {$this->number($row['suhu_boks_c'], 0)} °C dan {$this->number($row['kelembapan_boks_persen'], 0)}% lembap.",
                array_slice($rows, 0, 4),
            )),
        );
    }

    /* ------------------------------------------------------------------ *
     |  Showing, making, explaining
     * ------------------------------------------------------------------ */

    private function show(): Generator
    {
        $station = $this->place();
        yield from $this->toolbox->perform('tunjukkan_stasiun', ['stasiun' => $station->code]);
        $primary = $this->instruments->resolve($station->code);

        yield from $this->say("**{$station->name}** ada di {$this->lower((string) $station->zone)}".($station->elevation ? ", elevasi {$this->number($station->elevation, 1)} mdpl" : '').'.'
            .($primary === null ? '' : " {$primary[1]->label} sekarang {$this->instruments->reading(...$primary)['display']}.")
            .' Tekan kartunya untuk melihat panorama 360° di lokasi.');
    }

    private function report(): Generator
    {
        [$from, $to, $label] = $this->window(7, '7 hari terakhir');
        $data = yield from $this->call('siapkan_unduhan', ['jenis' => 'laporan', 'awal' => $from, 'akhir' => $to]);

        if ($data !== null) {
            yield from $this->say("Laporan PDF untuk **{$label}** siap dibuat. Tekan tombolnya, dan berkasnya langsung terunduh sekaligus tersimpan di menu Laporan. Isinya ringkasan, parameter, dan peringatan.");
        }
    }

    private function export(): Generator
    {
        $refs = $this->subjects();

        if ($refs === []) {
            yield from $this->say('Parameter apa yang ingin diunduh? Misalnya **"unduh CSV rembesan 7 hari terakhir"**.');

            return;
        }

        [$from, $to, $label] = $this->window(7, '7 hari terakhir');
        $data = yield from $this->call('siapkan_unduhan', ['jenis' => 'csv', 'seri' => $refs, 'awal' => $from, 'akhir' => $to]);

        if ($data !== null) {
            yield from $this->say("Berkas CSV untuk **{$label}** siap diunduh. Isinya bacaan mentah, satu baris per waktu, dengan jam setempat.");
        }
    }

    private function ticket(): Generator
    {
        if (! $this->turn->user->can('maintenance.request')) {
            yield from $this->say('Akun ini tidak punya hak mengajukan perawatan. Minta operator ruang kendali untuk membuatnya.');

            return;
        }

        $station = $this->place();

        if ($station === null) {
            yield from $this->say('Untuk alat yang mana? Sebutkan stasiunnya, misalnya **"buatkan tiket kalibrasi untuk V-Notch"**.');

            return;
        }

        $kind = match (true) {
            $this->asks('kalibrasi') => 'kalibrasi',
            $this->asks('inspeksi|periksa|cek|pemeriksaan|ukur') => 'inspeksi',
            $this->asks('bersih|rutin|preventif') => 'preventif',
            default => 'korektif',
        };
        $name = $station->short_name ?? $station->name;
        $primary = $this->instruments->resolve($station->code);
        $title = ['kalibrasi' => 'Kalibrasi', 'inspeksi' => 'Pemeriksaan', 'preventif' => 'Perawatan rutin', 'korektif' => 'Perbaikan'][$kind]." {$name}";
        $note = $primary === null ? '' : " {$primary[1]->label} terakhir {$this->instruments->reading(...$primary)['display']} pada {$this->instruments->reading(...$primary)['at']?->format('d/m H.i')}.";

        $data = yield from $this->call('siapkan_tiket', [
            'stasiun' => $station->code,
            'judul' => $title,
            'jenis' => $kind,
            'prioritas' => $this->asks('segera|darurat|penting|urgent|mendesak|tinggi') ? 'tinggi' : 'normal',
            'uraian' => "Mohon {$this->lower($title)}.{$note}",
        ]);

        if ($data !== null) {
            yield from $this->say("Drafnya sudah saya siapkan untuk **{$name}**. Periksa judul dan uraiannya, ubah bila perlu, lalu tekan **Kirim permintaan**. Belum ada yang terkirim sebelum itu.");
        }
    }

    private function define(): Generator
    {
        [$meaning, $ref] = $this->term();
        $live = $ref === null ? null : $this->instruments->resolve($ref);

        yield from $this->say(
            $meaning,
            $live === null ? null : "Di bendungan ini, {$this->lower($live[1]->label)} sekarang **{$this->instruments->reading(...$live)['display']}** ({$this->instruments->reading(...$live)['status']}).",
        );
    }

    private function facts(): Generator
    {
        $dam = $this->instruments->dam();
        $meta = $dam->meta ?? [];

        yield from $this->say(
            "**{$dam->name}** berada di {$dam->river}, Kabupaten {$dam->regency}, {$dam->province}, dikelola {$dam->authority}.",
            implode("\n", array_filter([
                isset($meta['tipe']) ? "- Tipe: {$this->lower($meta['tipe'])}." : null,
                isset($meta['tinggi']) ? "- Tinggi {$meta['tinggi']}, panjang puncak ".($meta['panjang_puncak'] ?? '-').'.' : null,
                "- Elevasi puncak {$this->number($dam->crest_elevation, 1)}, muka air normal {$this->number($dam->normal_water_level, 1)}, banjir {$this->number($dam->flood_water_level, 1)}, minimum {$this->number($dam->minimum_water_level, 1)} mdpl.",
                "- Tampungan {$this->number($dam->gross_storage_mcm, 1)} juta m³".(isset($meta['luas_genangan']) ? " dengan luas genangan {$meta['luas_genangan']}" : '').'.',
                isset($meta['manfaat']) ? '- Manfaat: '.implode(', ', array_map($this->lower(...), $meta['manfaat'])).'.' : null,
            ])),
        );
    }

    private function weather(): Generator
    {
        $data = yield from $this->call('cari_stasiun', ['cari' => 'awr-01']);

        if ($data === null) {
            return;
        }

        [$sky, $reason] = explode('. ', $data['stasiun'][0]['langit'] ?? 'tidak terbaca. ', 2);

        yield from $this->say(
            "Langit di bendungan sekarang **{$this->lower($sky)}**, {$this->display('awr-01.temperature')}, kelembapan {$this->display('awr-01.humidity')}, angin {$this->display('awr-01.wind_speed')}. Hujan 24 jam terakhir {$this->display('awr-01.rainfall_24h')}.",
            $reason,
            'Ini bacaan stasiun cuaca di lokasi, bukan prakiraan. Saya tidak punya data prakiraan cuaca.',
        );
    }

    /** A station that is asked about as a thing rather than by one figure. */
    private function station(): Generator
    {
        $station = $this->instruments->resolve($this->refs[0])[0];
        $data = yield from $this->call('cari_stasiun', ['cari' => $station->code]);

        if ($data === null) {
            return;
        }

        $row = $data['stasiun'][0];
        $own = array_filter($row['parameter'], fn (array $item) => ! str_contains($item['seri'], '.logger_'));

        yield from $this->say(
            "**{$station->name}** ".($row['online'] ? 'tersambung' : '**terputus**').", status {$row['status']}.",
            implode("\n", array_map(function (array $item) {
                [$station, $metric] = $this->instruments->resolve($item['seri']);

                return "- {$metric->label}: **{$this->instruments->reading($station, $metric)['display']}**".($item['status'] === 'normal' ? '' : ", {$item['status']}").'.';
            }, $own)),
        );
    }

    /** "Deformasi bagaimana": every instrument that watches the body move. */
    private function deformation(): Generator
    {
        $prisms = yield from $this->call('deformasi_patok');

        if ($prisms === null) {
            return;
        }

        $lines = array_map(
            fn (string $ref, string $name) => "- {$name}: **{$this->display($ref)}**, {$this->instruments->reading(...$this->instruments->resolve($ref))['status']}.",
            ['gnss-tilt.displacement_h', 'gnss-tilt.displacement_v', 'gnss-tilt.tilt', 'adr-01.displacement_h', 'adr-02.displacement_h'],
            ['GNSS horizontal', 'GNSS vertikal', 'Kemiringan lereng', 'ADR-01 horizontal', 'ADR-02 horizontal'],
        );
        $count = $prisms['jumlah_per_status'];
        $over = ($count['siaga'] ?? 0) + ($count['bahaya'] ?? 0);
        $worst = $prisms['terbesar'][0];

        yield from $this->say(
            $over === 0 ? '**Pergeseran tubuh bendungan masih dalam batas.**' : "**Alat utama normal, tetapi {$over} dari {$prisms['jumlah_patok']} patok geser sudah di level siaga atau bahaya.**",
            implode("\n", $lines),
            "Patok dengan pergeseran terbesar {$worst['patok']} ({$worst['garis']}): **{$this->number($worst['total_mm'], 1)} mm**, {$worst['status']}. Angka patok bersifat kumulatif sejak dipasang, jadi bandingkan dengan siklus sebelumnya sebelum menyimpulkan.",
        );
    }

    /* ------------------------------------------------------------------ *
     |  Understanding the question
     * ------------------------------------------------------------------ */

    private function asks(string $pattern): bool
    {
        return preg_match("/{$pattern}/u", $this->text) === 1;
    }

    private function normalise(string $question): string
    {
        // Figures keep their decimal comma; everything else that is not a
        // letter, a digit or a dash is only punctuation.
        $text = preg_replace(['/(?<=\d),(?=\d)/u', '/(?<=\pL)[-–](?=[\pL\d])/u', '/[^\p{L}\p{N}\s.%–-]+/u', '/\.(?!\d)/u', '/\s+/u'], ['.', ' ', ' ', ' ', ' '], mb_strtolower($question));

        // "Ambangnya" is "ambang" with a finger pointing at it: split off, so
        // the word is recognised and the pointing is still there to be seen.
        $text = preg_replace('/\b(?!bertanya|menanya|tertanya|hanya|punya|nyata)(\p{L}{4,})nya\b/u', '$1 nya', (string) $text);

        $words = array_map(function (string $word) {
            $word = self::SPELLING[$word] ?? $word;

            if (mb_strlen($word) < 5 || in_array($word, [...self::VOCABULARY, ...self::LOOKALIKES], true)) {
                return $word;
            }

            foreach (self::VOCABULARY as $known) {
                // One slip in a short word, two in a long one — and the same
                // first letter, or "pantau" becomes "waduk" by committee.
                if ($known[0] === $word[0] && abs(strlen($known) - strlen($word)) <= 2
                    && levenshtein($known, $word) <= (strlen($known) >= 8 ? 2 : 1)) {
                    return $known;
                }
            }

            return $word;
        }, explode(' ', trim((string) $text)));

        return implode(' ', $words);
    }

    /** @return list<string> */
    private function mentioned(): array
    {
        $rest = $this->text;
        $found = [];

        foreach (self::SUBJECTS as $ref => $pattern) {
            $rest = preg_replace("/\\b(?:{$pattern})\\b/u", ' ', $rest, -1, $count);

            if ($count > 0 && $this->instruments->resolve($ref) !== null) {
                $found[] = $ref;
            }
        }

        // In the order the reader said them, which is the order they mean.
        $position = fn (string $ref) => preg_match('/\b(?:'.self::SUBJECTS[$ref].')/u', $this->text, $match, PREG_OFFSET_CAPTURE) ? $match[0][1] : PHP_INT_MAX;
        $refs = $found;
        usort($refs, fn (string $a, string $b) => $position($a) <=> $position($b));

        return $refs;
    }

    /**
     * The parameters in play: the ones named, else the ones the conversation
     * or the page is already about.
     *
     * @return list<string>
     */
    private function subjects(): array
    {
        if ($this->refs !== []) {
            return $this->refs;
        }

        // A bare "kenapa?" or "kalau kemarin?" leans on what came before; a
        // question with a subject of its own that was not recognised does not.
        $leans = str_word_count($this->text) <= 4 || $this->asks('\b(?:itu|tersebut|tadi|ini|nya)\b');
        $focus = $leans ? array_values(array_filter($this->turn->focus()['refs'] ?? [], fn (string $ref) => $this->instruments->resolve($ref) !== null)) : [];

        if ($focus !== []) {
            return $focus;
        }

        $page = $this->turn->page;

        if ($leans && ! empty($page['station']) && ($found = $this->instruments->resolve(trim($page['station'].'.'.($page['metric'] ?? ''), '.')))) {
            return ["{$found[0]->code}.{$found[1]->key}"];
        }

        return [];
    }

    /** The station a question points at, by its own name or by what it measures. */
    private function place(bool $lean = true): ?SensorStation
    {
        foreach ($this->instruments->stations()->sortByDesc(fn (SensorStation $station) => strlen($station->code)) as $station) {
            foreach ([$station->code, $station->short_name, Str::before($station->name, ' —')] as $name) {
                $name = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $name)));

                if ($name !== '' && preg_match('/\b'.preg_quote($name, '/').'\b/u', $this->text)) {
                    return $station;
                }
            }
        }

        $refs = $lean ? $this->subjects() : $this->refs;
        // Batteries and signal are asked about by the station's own name.
        $refs = array_values(array_diff($refs, $lean ? [] : ['radio-ap.signal_strength']));

        return $refs === [] ? null : $this->instruments->resolve($refs[0])[0];
    }

    /** @return array{0: string, 1: ?string}|null */
    private function term(): ?array
    {
        foreach (self::GLOSSARY as $pattern => $entry) {
            if ($this->asks("\\b(?:{$pattern})")) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * The figures in a "what if", as arguments for the simulation.
     *
     * @return array<string, float|int>|null
     */
    private function scenario(): ?array
    {
        $number = '(\d+(?:\.\d+)?)';
        $scenario = [];

        if (preg_match("/hujan\\D{0,40}?{$number}\\s*(?:mm|mili)/u", $this->text, $m) || preg_match("/{$number}\\s*mm\\b/u", $this->text, $m)) {
            $scenario['hujan_mm'] = (float) $m[1];
        } elseif (preg_match('/hujan (sangat lebat|lebat|deras|ekstrem|sedang|ringan)/u', $this->text, $m)) {
            // BMKG's daily classes, taken at a figure inside each.
            $scenario['hujan_mm'] = ['sangat lebat' => 125, 'lebat' => 75, 'deras' => 75, 'ekstrem' => 175, 'sedang' => 35, 'ringan' => 10][$m[1]];
        }

        foreach (['inflow' => ['inflow|debit masuk', 'awlr-hulu.inflow'], 'outflow' => ['outflow|debit keluar', 'awgc-01.discharge']] as $key => [$pattern, $ref]) {
            if (! preg_match("/(?:{$pattern})\\D{0,30}?{$number}\\s*(kali|x\\b|%|persen|jam|hari|minggu|cm|mm)?/u", $this->text, $m)) {
                continue;
            }

            $now = $this->instruments->reading(...$this->instruments->resolve($ref))['value'] ?? 0.0;
            // "Naik 2 kali lipat" and "naik 50%" are said of what flows now;
            // "selama 2 hari" is not said of the flow at all.
            $flow = match ($m[2] ?? '') {
                '' => (float) $m[1],
                'kali', 'x' => $now * (float) $m[1],
                '%', 'persen' => $now * (1 + ($this->asks('turun|berkurang|menurun') ? -1 : 1) * (float) $m[1] / 100),
                default => null,
            };

            if ($flow !== null) {
                $scenario[$key] = round($flow, 1);
            }
        }

        if ($this->asks('\bpintu\b|\bspillway\b|\bgate\b')) {
            $wanted = match (true) {
                preg_match("/{$number}\\s*(?:cm|senti|%|persen)/u", $this->text, $m) === 1 => (float) $m[1],
                $this->asks('(?:dibuka|buka) (?:penuh|total|semua|maksimal)|terbuka penuh') => 100.0,
                $this->asks('setengah') => 50.0,
                $this->asks('ditutup|tutup') => 0.0,
                default => null,
            };

            if ($wanted !== null) {
                $scenario['bukaan_pintu_cm'] = $this->averageOpening($wanted);
            }
        }

        // In a "what if" any length of time is how long it goes on.
        $lasting = $this->period !== null && preg_match('/^\d+ (?:jam|hari)/', $this->period->label)
            ? min(168, (int) round($this->period->from->diffInHours($this->period->to))) : 24;

        return $scenario === [] ? null : $scenario + ['jam' => Period::ahead($this->text) ?? $lasting];
    }

    /** "Pintu 2 dibuka 60 cm" moves one leaf of three. */
    private function averageOpening(float $wanted): float
    {
        if (! preg_match('/\bpintu ([123])\b/u', $this->text, $m)) {
            return $wanted;
        }

        $total = 0.0;

        foreach ([1, 2, 3] as $gate) {
            $found = $this->instruments->resolve("awgc-01.gate_opening_{$gate}");
            $total += (string) $gate === $m[1] ? $wanted : ($found === null ? $wanted : $this->instruments->reading(...$found)['value'] ?? 0.0);
        }

        return round($total / 3, 1);
    }

    /**
     * The stretch asked about, as tool arguments, else the last answer's, else
     * a sensible default.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function window(int $days, string $label): array
    {
        if ($this->period !== null) {
            $named = preg_replace(['/^1 (hari|minggu|pekan|bulan) terakhir$/', '/^24 jam/'], ['se$1 terakhir', '24 jam'], $this->period->label);
            $named = preg_replace_callback('/\b\pL+$/u', fn (array $m) => in_array($m[0], ['terakhir', 'lalu', 'ini', 'kemarin', 'malam'], true) ? $m[0] : ucfirst($m[0]), (string) $named);

            return [$this->period->from->format('Y-m-d H:i'), $this->period->to->format('Y-m-d H:i'), (string) $named];
        }

        $focus = $this->refs === [] ? $this->turn->focus() : [];

        if (isset($focus['from'], $focus['to'])) {
            $from = CarbonImmutable::parse($focus['from'], $this->instruments->dam()->timezone);
            $to = CarbonImmutable::parse($focus['to'], $this->instruments->dam()->timezone);

            return [$focus['from'], $focus['to'], $this->toolbox->span($from, $to)];
        }

        $now = $this->instruments->now();

        return [$now->subDays($days)->format('Y-m-d H:i'), $now->format('Y-m-d H:i'), $label];
    }

    /* ------------------------------------------------------------------ *
     |  Writing the answer
     * ------------------------------------------------------------------ */

    /**
     * Run a tool; what it could not do is said, and null ends the answer.
     *
     * @param  array<string, mixed>  $args
     * @return Generator<int, array<string, mixed>, mixed, array<string, mixed>|null>
     */
    private function call(string $tool, array $args = []): Generator
    {
        $result = yield from $this->toolbox->perform($tool, $args);
        // Every tool looks at the dam but the two that only prepare something.
        $this->quoted = $this->quoted || ! str_starts_with($tool, 'siapkan_');

        if ($result->failed()) {
            yield from $this->say($result->data['error']);

            return null;
        }

        return $result->data;
    }

    private function say(?string ...$paragraphs): Generator
    {
        $text = implode("\n\n", array_filter($paragraphs, fn (?string $line) => $line !== null && trim($line) !== ''));

        // Before the figures, not after: they are read as they stand now.
        if ($this->quoted && ($silence = $this->instruments->silence()) !== null) {
            $text = "**Ini bukan keadaan sekarang.** {$silence}\n\n{$text}";
            $this->quoted = false;
        }

        // Panels print "65 %" and "0,054 °"; a sentence does not.
        yield ['token' => preg_replace('/(\d) (%|°(?!C))/u', '$1$2', $text)];
    }

    /**
     * Parameters one chart can hold: two units, four lines.
     *
     * @param  array<int, string>  $refs
     * @return list<string>
     */
    private function drawable(array $refs): array
    {
        $units = [];
        $kept = [];

        foreach ($refs as $ref) {
            $unit = (string) $this->instruments->resolve($ref)[1]->unit;

            if (in_array($unit, $units, true) || count($units) < 2) {
                $units[] = $unit;
                $units = array_values(array_unique($units));
                $kept[] = $ref;
            }
        }

        return array_slice($kept, 0, 4);
    }

    private function display(string $ref): string
    {
        $found = $this->instruments->resolve($ref);
        $this->quoted = true;

        return $found === null ? '-' : $this->instruments->reading(...$found)['display'];
    }

    /** "Naik 9 cm", "turun 4,7 l/detik", "tidak berubah". */
    private function moved(?float $change, string $unit, ?SensorMetric $metric = null): string
    {
        if ($change === null) {
            return 'belum ada pembanding';
        }

        $digits = $metric === null ? ($unit === 'm' ? 2 : 1) : $this->digits($metric);

        if (abs($change) < 0.5 * 10 ** -$digits) {
            return 'tidak berubah';
        }

        return ($change > 0 ? 'naik ' : 'turun ').($unit === 'm' ? $this->metres(abs($change)) : trim("{$this->number(abs($change), $digits)} {$unit}"));
    }

    /** ", 0,98 l/detik di bawah ambang waspada 14,5" */
    private function toLimit(array $row): string
    {
        $limit = $row['ke_batas_berikutnya'] ?? null;

        if ($limit === null || ! is_numeric($row['nilai'])) {
            return '';
        }

        return ", {$this->number($limit['jarak'], 2)} {$row['satuan']} ".($limit['sisi'] === 'atas' ? 'di bawah' : 'di atas')." {$limit['batas']} {$this->number($limit['nilai_batas'], 1)}";
    }

    /** Short lengths in centimetres, the way they are said out loud. */
    private function metres(float $value): string
    {
        return abs($value) < 1 ? $this->number($value * 100, abs($value) < 0.1 ? 1 : 0).' cm' : $this->number($value, 2).' m';
    }

    private function unit(SensorMetric $metric): string
    {
        return $metric->unit === 'mdpl' ? 'm' : (string) $metric->unit;
    }

    private function digits(SensorMetric $metric): int
    {
        return min(2, max($metric->decimals, 1));
    }

    private function number(float|int $value, int $digits): string
    {
        return number_format($value, $digits, ',', '.');
    }

    private function signed(float $value, int $digits): string
    {
        return ($value > 0 ? '+' : '').$this->number($value, $digits);
    }

    /** "Data terakhir 5 menit lalu", up to "3 hari lalu". */
    private function age(?int $minutes): string
    {
        return $minutes === null ? 'belum pernah mengirim data' : 'data terakhir '.($minutes < 120 ? "{$minutes} menit" : $this->duration($minutes / 60)).' lalu';
    }

    private function duration(float $hours): string
    {
        return match (true) {
            $hours < 48 => $this->number($hours, 0).' jam',
            default => $this->number($hours / 24, 0).' hari',
        };
    }

    private function lower(string $text): string
    {
        return Instruments::spoken($text);
    }

    /** "kemarin pukul 09.11", but "pada 17 Desember pukul 14.56". */
    private function on(string $stamp): string
    {
        $when = $this->when($stamp);

        return preg_match('/^\d/', $when) ? "pada {$when}" : $when;
    }

    /** "hari ini pukul 10.56", "20 Des pukul 16.41" */
    private function when(string $stamp): string
    {
        $moment = CarbonImmutable::parse($stamp, $this->instruments->dam()->timezone);
        $now = $this->instruments->now();

        return match (true) {
            $moment->isSameDay($now) => 'hari ini',
            $moment->isSameDay($now->subDay()) => 'kemarin',
            default => $this->date($moment->toDateString()),
        }.' pukul '.$moment->format('H.i');
    }

    private function date(string $date): string
    {
        $day = CarbonImmutable::parse($date);
        $months = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

        return "{$day->day} {$months[$day->month - 1]}".($day->year === $this->instruments->now()->year ? '' : " {$day->year}");
    }
}
