<?php

namespace App\Services\Assistant;

/**
 * An answer as it comes in.
 *
 * Filled event by event while the reply streams, so whatever has arrived can
 * be kept when the reader stops it halfway or walks off to another page.
 */
final class Answer
{
    public string $text = '';

    /** @var list<string> */
    public array $steps = [];

    /** @var list<array<string, mixed>> */
    public array $cards = [];

    /** @var array<string, array<string, mixed>> one per station, whatever was read there */
    public array $sources = [];

    /** @var list<array{name: string, args: array<string, mixed>}> */
    public array $tools = [];

    /** @var list<string> */
    public array $suggestions = [];

    public ?string $error = null;

    public bool $stopped = false;

    private readonly float $startedAt;

    public function __construct(public string $mode)
    {
        $this->startedAt = microtime(true);
    }

    /** @param  array<string, mixed>  $event */
    public function absorb(array $event): void
    {
        $this->text .= $event['token'] ?? '';
        $this->mode = $event['mode'] ?? $this->mode;
        $this->error = $event['error'] ?? $this->error;

        if (isset($event['step'])) {
            $this->steps[] = $event['step'];
        }

        if (isset($event['tool'])) {
            $this->tools[] = ['name' => $event['tool'], 'args' => $event['args'] ?? []];
        }

        if (isset($event['card'])) {
            $this->cards[] = $event['card'];
        }

        foreach ($event['sources'] ?? [] as $source) {
            $known = $this->sources[$source['station']] ?? $source + ['read' => []];
            $known['read'] = array_values(array_unique([...$known['read'], $source['label']]));
            $this->sources[$source['station']] = $known;
        }
    }

    public function seconds(): float
    {
        return round(microtime(true) - $this->startedAt, 1);
    }

    /**
     * What the next question may refer back to: the parameters the reader
     * asked about, not everything that was looked at along the way.
     *
     * @return array{refs?: list<string>, from?: string, to?: string}
     */
    public function focus(): array
    {
        $refs = [];
        $window = [];
        $subject = null;

        foreach ($this->tools as ['args' => $args]) {
            $named = array_filter((array) ($args['seri'] ?? []), is_string(...));
            $refs = $named === [] ? $refs : array_values($named);
            // The one parameter a cause or a projection was worked out for is
            // the subject, however many others were drawn beside it after.
            $subject ??= is_string($args['parameter'] ?? null) ? $args['parameter'] : null;

            if (is_string($args['awal'] ?? null) && is_string($args['akhir'] ?? null)) {
                $window = ['from' => $args['awal'], 'to' => $args['akhir']];
            }
        }

        $refs = array_values(array_unique(array_filter([$subject, ...$refs])));

        return $refs === [] ? [] : ['refs' => array_slice($refs, 0, 4)] + $window;
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        return array_filter([
            'mode' => $this->mode,
            'steps' => $this->steps,
            'cards' => $this->cards,
            'sources' => array_values($this->sources),
            'suggestions' => $this->suggestions,
            'focus' => $this->focus(),
            'seconds' => $this->seconds(),
            'error' => $this->error,
            'stopped' => $this->stopped,
        ]);
    }
}
