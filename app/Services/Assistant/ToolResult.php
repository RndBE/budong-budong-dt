<?php

namespace App\Services\Assistant;

/**
 * What one tool came back with.
 *
 * `data` is for whoever is reasoning; `cards` are drawn for the person who
 * asked. They are kept apart so a chart of two hundred points does not have to
 * pass through a language model to reach the screen.
 */
final class ToolResult
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $cards
     * @param  list<array<string, mixed>>  $sources
     */
    public function __construct(
        public readonly array $data,
        public readonly array $cards = [],
        public readonly array $sources = [],
    ) {}

    public static function error(string $message): self
    {
        return new self(['error' => $message]);
    }

    public function failed(): bool
    {
        return isset($this->data['error']);
    }
}
