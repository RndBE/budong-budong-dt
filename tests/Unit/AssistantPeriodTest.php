<?php

namespace Tests\Unit;

use App\Services\Assistant\Period;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Stretches of time as the control room writes them. */
class AssistantPeriodTest extends TestCase
{
    /** A Wednesday, late in the morning. */
    private const NOW = '2026-12-23 11:30';

    /** @return array<string, array{0: string, 1: ?string, 2: ?string}> */
    public static function phrases(): array
    {
        return [
            'days back' => ['tren rembesan 7 hari terakhir', '2026-12-16 11:30', '2026-12-23 11:30'],
            'in words' => ['hujan seminggu terakhir', '2026-12-16 11:30', '2026-12-23 11:30'],
            'yesterday' => ['berapa muka air kemarin', '2026-12-22 00:00', '2026-12-22 23:59'],
            'since yesterday' => ['naik berapa sejak kemarin', '2026-12-22 00:00', '2026-12-23 11:30'],
            'last week, said the other way' => ['hujan minggu kemarin', '2026-12-14 00:00', '2026-12-20 23:59'],
            'last week is the calendar one' => ['hujan minggu lalu', '2026-12-14 00:00', '2026-12-20 23:59'],
            'a range of dates' => ['data 15-18 desember', '2026-12-15 00:00', '2026-12-18 23:59'],
            'across two months' => ['28 november sampai 3 desember', '2026-11-28 00:00', '2026-12-03 23:59'],
            'since a date' => ['sejak 15 desember', '2026-12-15 00:00', '2026-12-23 11:30'],
            'a date never ahead of us' => ['tanggal 28 desember', '2025-12-28 00:00', '2025-12-28 23:59'],
            'a date that does not exist' => ['tanggal 31 november', null, null],
            'hours ahead are not hours past' => ['muka air 24 jam ke depan', null, null],
            'no time at all' => ['kondisi bendungan', null, null],
        ];
    }

    #[DataProvider('phrases')]
    public function test_a_phrase_names_a_stretch_of_time(string $text, ?string $from, ?string $to): void
    {
        $period = Period::past($text, CarbonImmutable::parse(self::NOW, 'Asia/Makassar'));

        $this->assertSame($from, $period?->from->format('Y-m-d H:i'));
        $this->assertSame($to, $period?->to->format('Y-m-d H:i'));
    }

    public function test_a_phrase_can_look_ahead(): void
    {
        $this->assertSame(48, Period::ahead('muka air dua hari ke depan'));
        $this->assertSame(12, Period::ahead('kalau hujan deras malam ini'));
        $this->assertSame(168, Period::ahead('selama 30 hari'), 'a week is as far as anything here is projected');
        $this->assertNull(Period::ahead('muka air 7 hari terakhir'));
    }
}
