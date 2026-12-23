<?php

namespace App\Services\Assistant;

use Carbon\CarbonImmutable;

/**
 * "Seminggu terakhir", "kemarin", "15–18 Desember": a stretch of time as people
 * in the control room write it.
 *
 * Only the built-in analyst needs this. A language model is given the clock and
 * works dates out for itself.
 */
final class Period
{
    private const MONTHS = [
        'januari' => 1, 'jan' => 1, 'februari' => 2, 'feb' => 2, 'maret' => 3, 'mar' => 3, 'april' => 4, 'apr' => 4,
        'mei' => 5, 'juni' => 6, 'jun' => 6, 'juli' => 7, 'jul' => 7, 'agustus' => 8, 'agu' => 8, 'ags' => 8,
        'september' => 9, 'sept' => 9, 'sep' => 9, 'oktober' => 10, 'okt' => 10, 'november' => 11, 'nov' => 11,
        'desember' => 12, 'des' => 12,
    ];

    private const WORDS = [
        'satu' => 1, 'dua' => 2, 'tiga' => 3, 'empat' => 4, 'lima' => 5, 'enam' => 6, 'tujuh' => 7,
        'delapan' => 8, 'sembilan' => 9, 'sepuluh' => 10, 'dua belas' => 12, 'empat belas' => 14, 'tiga puluh' => 30,
    ];

    private function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly string $label,
    ) {}

    /** The past stretch a sentence names, or null when it names none. */
    public static function past(string $text, CarbonImmutable $now): ?self
    {
        $text = self::digits($text);
        $today = $now->startOfDay();
        $months = implode('|', array_keys(self::MONTHS));

        $day = function (string $number, string $month, ?string $year = null) use ($now): ?CarbonImmutable {
            $month = self::MONTHS[$month];
            $given = $year !== null && $year !== '';
            $year = $given ? (int) $year : $now->year;

            if (! checkdate($month, (int) $number, $year)) {
                return null;
            }

            $date = $now->setDate($year, $month, (int) $number)->startOfDay();

            // "28 Desember" said in January is last month's, not next year's.
            return ! $given && $date > $now ? $date->subYear() : $date;
        };

        // 15–18 Desember, 15 sampai 18 Desember
        if (preg_match("/\\b(\\d{1,2})\\s*(?:-|–|sampai|hingga|sd|s\\.d\\.?)\\s*(\\d{1,2})\\s+({$months})\\b\\s*(\\d{4})?/u", $text, $m)
            && ($from = $day($m[1], $m[3], $m[4] ?? null)) && ($to = $day($m[2], $m[3], $m[4] ?? null))) {
            return new self($from, min($to->endOfDay(), $now), "{$m[1]}–{$m[2]} {$m[3]}");
        }

        // 28 November sampai 3 Desember
        if (preg_match("/\\b(\\d{1,2})\\s+({$months})\\b\\s*(\\d{4})?\\s*(?:-|–|sampai|hingga|sd|s\\.d\\.?|ke)\\s*(\\d{1,2})\\s+({$months})\\b\\s*(\\d{4})?/u", $text, $m)
            && ($from = $day($m[1], $m[2], $m[3] ?? null)) && ($to = $day($m[4], $m[5], $m[6] ?? null)) && $from <= $to) {
            return new self($from, min($to->endOfDay(), $now), "{$m[1]} {$m[2]} sampai {$m[4]} {$m[5]}");
        }

        // sejak 15 Desember / 15 Desember
        if (preg_match("/(sejak|mulai|dari)?\\s*(?:tanggal\\s+)?\\b(\\d{1,2})\\s+({$months})\\b\\s*(\\d{4})?/u", $text, $m)
            && ($from = $day($m[2], $m[3], $m[4] ?? null))) {
            return $m[1] !== ''
                ? new self($from, $now, "sejak {$m[2]} {$m[3]}")
                : new self($from, min($from->endOfDay(), $now), "tanggal {$m[2]} {$m[3]}");
        }

        // 7 hari terakhir, 24 jam, 2 minggu — but not "2 jam ke depan"
        if (preg_match('/\b(\d+)\s*(jam|hari|minggu|pekan|bulan)\b(?!\s*(?:ke\s*depan|mendatang|lagi|nanti))/u', $text, $m) && (int) $m[1] > 0) {
            $count = (int) $m[1];
            $from = match ($m[2]) {
                'jam' => $now->subHours($count),
                'hari' => $now->subDays($count),
                'bulan' => $now->subMonthsNoOverflow($count),
                default => $now->subWeeks($count),
            };

            return new self($from, $now, "{$count} {$m[2]} terakhir");
        }

        $named = [
            'kemarin lusa|dua hari lalu' => [$today->subDays(2), $today->subSecond()->subDay(), 'dua hari lalu'],
            'tadi malam|semalam' => [$today->subHours(6), min($today->addHours(6), $now), 'tadi malam'],
            '(?:sejak|dari) kemarin' => [$today->subDay(), $now, 'sejak kemarin'],
            'hari ini|tadi pagi|pagi ini|siang ini|sore ini|sejak pagi' => [$today, $now, 'hari ini'],
            '(?:minggu|pekan) (?:lalu|kemarin)' => [$today->startOfWeek()->subWeek(), $today->startOfWeek()->subSecond(), 'minggu lalu'],
            '(?:minggu|pekan) ini' => [$today->startOfWeek(), $now, 'minggu ini'],
            'bulan (?:lalu|kemarin)' => [$today->startOfMonth()->subMonth(), $today->startOfMonth()->subSecond(), 'bulan lalu'],
            'bulan ini' => [$today->startOfMonth(), $now, 'bulan ini'],
            // After the two above: "minggu kemarin" is a week, not a day.
            'kemarin|kemaren' => [$today->subDay(), $today->subSecond(), 'kemarin'],
        ];

        foreach ($named as $pattern => $range) {
            if (preg_match("/\\b(?:{$pattern})\\b/u", $text)) {
                return new self(...$range);
            }
        }

        if (preg_match("/\\b(?:bulan|selama)\\s+({$months})\\b/u", $text, $m) && ($from = $day('1', $m[1]))) {
            return new self($from, min($from->endOfMonth(), $now), "bulan {$m[1]}");
        }

        return null;
    }

    /** How many hours ahead a sentence looks, or null when it does not. */
    public static function ahead(string $text): ?int
    {
        $text = self::digits($text);

        if (preg_match('/\b(\d+)\s*(jam|hari|minggu|pekan)\b\s*(?:ke\s*depan|mendatang|lagi|nanti|berturut)/u', $text, $m)
            || preg_match('/\bselama\s+(\d+)\s*(jam|hari|minggu|pekan)\b/u', $text, $m)) {
            return min(168, max(1, (int) $m[1] * ['jam' => 1, 'hari' => 24, 'minggu' => 168, 'pekan' => 168][$m[2]]));
        }

        foreach (['lusa' => 48, 'besok' => 24, 'malam ini|nanti malam' => 12, '(?:minggu|pekan) depan' => 168] as $pattern => $hours) {
            if (preg_match("/\\b(?:{$pattern})\\b/u", $text)) {
                return $hours;
            }
        }

        return null;
    }

    /** "tujuh hari" and "seminggu" as figures. */
    private static function digits(string $text): string
    {
        $text = preg_replace(
            ['/\bse(jam|hari|minggu|pekan|bulan)\b/u', '/\b1 hari ini\b/u'],
            ['1 $1', 'hari ini'],
            mb_strtolower($text),
        );

        $words = self::WORDS;
        // Longest first, or "dua belas" is read as "2 belas".
        uksort($words, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return (string) preg_replace_callback(
            '/\b('.implode('|', array_keys($words)).')\b(?=\s*(?:jam|hari|minggu|pekan|bulan)\b)/u',
            fn (array $m) => (string) self::WORDS[$m[1]],
            (string) $text,
        );
    }
}
