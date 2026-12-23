<?php

namespace App\Services\Assistant;

use App\Models\AssistantMessage;
use App\Models\User;

/** One question, with everything needed to understand it. */
final class Turn
{
    /**
     * @param  list<AssistantMessage>  $history  earlier lines, oldest first
     * @param  array{path?: ?string, title?: ?string, station?: ?string, metric?: ?string, range?: ?string}  $page
     */
    public function __construct(
        public readonly User $user,
        public readonly string $question,
        public readonly array $history = [],
        public readonly array $page = [],
    ) {}

    /**
     * What the previous answer was about, so "tampilkan grafiknya" has a
     * subject.
     *
     * @return array{refs?: list<string>, from?: string, to?: string}
     */
    public function focus(): array
    {
        foreach (array_reverse($this->history) as $message) {
            if (! empty($message->meta['focus'])) {
                return $message->meta['focus'];
            }
        }

        return [];
    }
}
