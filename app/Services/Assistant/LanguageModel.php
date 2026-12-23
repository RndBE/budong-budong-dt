<?php

namespace App\Services\Assistant;

use App\Models\AssistantMessage;
use Generator;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Answers with a language model that works the toolbox itself.
 *
 * Speaks the chat-completions protocol, streaming, so any gateway or provider
 * that offers it will do. The model asks for tools, they run here, it reads
 * the results and asks for more or answers; six rounds at most, or half the time
 * allowed, and on the last one it is told to answer with what it has.
 */
class LanguageModel
{
    private const MAX_ROUNDS = 6;

    private const MAX_TRIES = 3;

    private const HISTORY = 16;

    /** Seconds of silence before the reader's connection is given a sign of life. */
    private const IDLE = 15;

    /** When this answer has to be finished, in unix time. */
    private float $deadline = 0.0;

    /** Did the stream just read say it was over? */
    private bool $ended = false;

    public function __construct(
        private readonly Prompt $prompt,
    ) {}

    public static function configured(): bool
    {
        return filled(config('assistant.model.base_url'))
            && filled(config('assistant.model.api_key'))
            && filled(config('assistant.model.name'));
    }

    /**
     * @return Generator<int, array<string, mixed>>
     *
     * @throws ModelUnavailable
     */
    public function answer(Turn $turn, Toolbox $toolbox): Generator
    {
        $messages = [['role' => 'system', 'content' => $this->prompt->system($turn)]];

        foreach ([...array_slice($turn->history, -self::HISTORY), new AssistantMessage(['role' => 'user', 'content' => $turn->question])] as $message) {
            $last = array_key_last($messages);

            // A question that was stopped has no answer after it, and some
            // providers refuse two lines in a row from the same side.
            if ($messages[$last]['role'] === $message->role) {
                $messages[$last]['content'] .= "\n\n{$message->content}";
            } elseif (trim($message->content) !== '') {
                $messages[] = ['role' => $message->role, 'content' => $message->content];
            }
        }

        $tools = $toolbox->definitions();
        $thinking = $this->needsThought($turn->question);
        $spoke = false;
        $this->deadline = microtime(true) + (int) config('assistant.model.timeout');

        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            // The web server ends a request that runs too long, and takes the
            // answer with it. Better a round fewer.
            $final = $round === self::MAX_ROUNDS || $this->remaining() < (int) config('assistant.model.timeout') / 2;

            $reply = yield from $this->ask(
                $final ? [...$messages, [
                    'role' => 'system',
                    'content' => 'Batas pengambilan data untuk pertanyaan ini tercapai. Jangan memanggil tool lagi. Jawab sekarang dengan data yang sudah ada, dan sebutkan bagian yang belum sempat diperiksa.',
                ]] : $messages,
                $tools,
                $final ? 'none' : null,
                $thinking,
                // A paragraph said before a tool call and the one after it are
                // two paragraphs.
                $spoke ? "\n\n" : '',
            );

            $spoke = $spoke || $reply['text'] !== '';

            if ($reply['leaked'] && ! $final) {
                Log::warning('Assistant model wrote its tool call as text.', ['round' => $round]);
                $round = self::MAX_ROUNDS - 1;

                continue;
            }

            if ($reply['calls'] === []) {
                // "Saya periksa dulu datanya." from an earlier round is not
                // the answer to anything.
                if ($reply['text'] === '') {
                    throw new ModelUnavailable('Model selesai tanpa jawaban.', 200);
                }

                if ($reply['finish'] === 'length') {
                    yield ['error' => 'Jawabannya terpotong karena terlalu panjang. Coba minta versi yang lebih ringkas.'];
                }

                return;
            }

            // The last round was asked for words; a request beside them is late.
            if ($final && $reply['text'] !== '') {
                return;
            }

            if ($final) {
                break;
            }

            $messages[] = array_filter([
                'role' => 'assistant',
                'content' => $reply['text'],
                // DeepSeek refuses the next request without its own reasoning.
                'reasoning_content' => $reply['reasoning'],
                'tool_calls' => $reply['calls'],
            ], fn ($value, $key) => $value !== '' || $key === 'content', ARRAY_FILTER_USE_BOTH);

            foreach ($reply['calls'] as $call) {
                $args = json_decode($call['function']['arguments'] ?: '{}', true);
                // Half an argument list is not a shorter one: run as if it were
                // empty, a scenario lost its rain and was answered anyway.
                $result = is_array($args) ? yield from $toolbox->perform($call['function']['name'], $args)
                    : ToolResult::error('Argumen tool terpotong atau bukan JSON yang sah. Panggil lagi dengan argumen lengkap.');
                // Or it tells the reader about a table only it has seen.
                $shown = array_map(fn (array $card) => trim($card['type'].' '.($card['title'] ?? $card['name'] ?? $card['label'] ?? '')), $result->cards);

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'],
                    'content' => json_encode(
                        $result->data + ['tampil_di_layar_pengguna' => $shown === [] ? 'tidak ada' : $shown],
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
                    ),
                ];
            }
        }

        throw new ModelUnavailable('Model terus meminta data tanpa menjawab.', 200);
    }

    /** Seconds left for this answer. */
    private function remaining(): float
    {
        return $this->deadline - microtime(true);
    }

    /**
     * Questions worth the wait of a reasoning pass.
     *
     * A lookup answered after twenty seconds of thought is a worse answer than
     * the same one straight away.
     */
    public function needsThought(string $question): bool
    {
        $text = mb_strtolower($question);

        return mb_strlen($text) > 180
            || substr_count($text, '?') > 1
            || preg_match('/kenapa|mengapa|sebab|akibat|dampak|anali|evaluasi|simpul|banding|korelasi|hubungan|pola|anomali|janggal|prediksi|perkira|proyeksi|rekomendasi|saran|sebaik|strategi|risiko|wajar|aman|kalau|jika|seandainya|skenario/u', $text) === 1;
    }

    /**
     * One reply, retried while nothing has reached the reader yet.
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @return Generator<int, array<string, mixed>, mixed, array{text: string, reasoning: string, calls: list<array<string, mixed>>, leaked: bool, finish: ?string}>
     */
    private function ask(array $messages, array $tools, ?string $choice, bool $thinking, string $lead): Generator
    {
        $payload = $this->payload($messages, $tools, $choice, $thinking);
        $repairs = [];

        for ($try = 1; ; $try++) {
            $reply = yield from $this->stream($payload, $lead);

            if ($reply['error'] === null) {
                return $reply;
            }

            Log::warning('Assistant model request failed.', ['try' => $try, 'status' => $reply['status'], 'error' => mb_substr($reply['error'], 0, 300)]);

            if ($reply['text'] !== '' || $try >= self::MAX_TRIES || $this->remaining() < 5 || in_array($reply['status'], [401, 403, 404], true)) {
                throw new ModelUnavailable($reply['error'], $reply['status']);
            }

            if ($reply['status'] === 400) {
                $payload = $this->repair($payload, $reply['error'], $repairs) ?? throw new ModelUnavailable($reply['error'], 400);

                continue;
            }

            // Unreachable is not busy: one more try is enough to find out.
            if ($reply['status'] === 0 && $try >= 2) {
                throw new ModelUnavailable($reply['error']);
            }

            sleep($try);
        }
    }

    /** @return array<string, mixed> */
    private function payload(array $messages, array $tools, ?string $choice, bool $thinking): array
    {
        $model = (string) config('assistant.model.name');
        $limit = (int) config('assistant.model.max_tokens');

        $payload = ['model' => $model, 'messages' => $messages, 'stream' => true, 'tools' => $tools];

        if ($choice !== null) {
            $payload['tool_choice'] = $choice;
        }

        if (! str_contains(strtolower($model), 'deepseek')) {
            return $payload + ['max_completion_tokens' => $limit];
        }

        return $payload + ['max_tokens' => $limit, 'thinking' => ['type' => $thinking ? 'enabled' : 'disabled']]
            + ($thinking ? ['reasoning_effort' => config('assistant.model.reasoning')] : []);
    }

    /**
     * Drop or rename the one field a provider objected to.
     *
     * A gateway's model name says nothing about which dialect stands behind
     * it, so the first refusal is how that is found out.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $done
     * @return array<string, mixed>|null
     */
    private function repair(array $payload, string $error, array &$done): ?array
    {
        $error = strtolower($error);
        $once = function (string $what) use (&$done): bool {
            if (in_array($what, $done, true)) {
                return false;
            }

            $done[] = $what;

            return true;
        };

        foreach ([['max_completion_tokens', 'max_tokens'], ['max_tokens', 'max_completion_tokens']] as [$have, $want]) {
            if (isset($payload[$have]) && (str_contains($error, $want) || str_contains($error, $have)) && $once('limit')) {
                $payload[$want] = $payload[$have];
                unset($payload[$have]);

                return $payload;
            }
        }

        if (isset($payload['tool_choice']) && str_contains($error, 'tool_choice') && $once('choice')) {
            unset($payload['tool_choice'], $payload['tools']);

            return $payload;
        }

        if ((isset($payload['thinking']) || isset($payload['reasoning_effort']))
            && preg_match('/thinking|reasoning/', $error) && $once('thinking')) {
            unset($payload['thinking'], $payload['reasoning_effort']);

            return $payload;
        }

        return null;
    }

    /**
     * Send one request and pass its words on as they arrive.
     *
     * @param  array<string, mixed>  $payload
     * @return Generator<int, array<string, mixed>, mixed, array{text: string, reasoning: string, calls: list<array<string, mixed>>, leaked: bool, finish: ?string, status: int, error: ?string}>
     */
    private function stream(array $payload, string $lead): Generator
    {
        $reply = ['text' => '', 'reasoning' => '', 'calls' => [], 'leaked' => false, 'finish' => null, 'status' => 0, 'error' => null];

        try {
            $response = Http::withToken((string) config('assistant.model.api_key'))
                ->accept('text/event-stream')
                ->connectTimeout(6)
                ->timeout(max(1, (int) $this->remaining()))
                ->withOptions(['stream' => true, 'read_timeout' => self::IDLE])
                ->post(rtrim((string) config('assistant.model.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException $exception) {
            return ['error' => $exception->getMessage()] + $reply;
        }

        $reply['status'] = $response->status();

        if ($response->failed()) {
            $error = $response->json('error.message') ?? $response->json('error') ?? $response->body();

            return ['error' => (is_string($error) ? $error : json_encode($error)) ?: "HTTP {$reply['status']}"] + $reply;
        }

        $held = '';
        $calls = [];

        try {
            foreach ($this->events($response->toPsrResponse()->getBody()) as $event) {
                if ($event === null) {
                    yield ['ping' => true];

                    continue;
                }

                if (! empty($event['error'])) {
                    return ['error' => $event['error']['message'] ?? json_encode($event['error'])] + $reply;
                }

                $reply['finish'] = $event['choices'][0]['finish_reason'] ?? $reply['finish'];
                $delta = $event['choices'][0]['delta'] ?? [];
                $thought = $delta['reasoning_content'] ?? '';

                if ($thought !== '') {
                    if ($reply['reasoning'] === '') {
                        yield ['thinking' => true];
                    }

                    $reply['reasoning'] .= $thought;
                }

                $this->collect($calls, $delta['tool_calls'] ?? []);
                $words = $delta['content'] ?? '';

                if ($words === '' || $reply['leaked']) {
                    continue;
                }

                if ($reply['text'] === '') {
                    /*
                    | DeepSeek now and then writes a tool call into the answer
                    | as "<｜DSML｜…". The first characters are held until it
                    | is clear they are not that; no real answer starts so.
                    */
                    $held .= $words;
                    $start = ltrim($held);

                    if ($start === '' || $start === '<') {
                        continue;
                    }

                    if (str_starts_with($start, '<｜')) {
                        $reply['leaked'] = true;

                        continue;
                    }

                    $reply['text'] = $start;
                    yield ['token' => $lead.$start];

                    continue;
                }

                $reply['text'] .= $words;
                yield ['token' => $words];
            }
        } catch (RuntimeException $exception) {
            return ['error' => $exception->getMessage()] + $reply;
        }

        // A connection that dropped looks exactly like a short answer, except
        // that nobody said it was finished.
        if ($reply['finish'] === null && ! $this->ended) {
            return ['error' => 'Aliran jawaban berhenti sebelum selesai.'] + $reply;
        }

        if ($reply['text'] === '' && $calls === [] && ! $reply['leaked']) {
            return ['error' => 'Model membalas kosong.'] + $reply;
        }

        foreach ($calls as $position => $call) {
            $reply['calls'][] = [
                'id' => $call['id'] !== '' ? $call['id'] : "call_{$position}", 'type' => 'function', 'function' => $call['function'],
            ];
        }

        return $reply;
    }

    /**
     * The `data:` lines of an event stream; null for a stretch of silence.
     *
     * @return Generator<int, array<string, mixed>|null>
     */
    private function events(StreamInterface $body): Generator
    {
        $buffer = '';
        $this->ended = false;

        while (! $body->eof()) {
            try {
                $chunk = $body->read(8192);
            } catch (TimeoutException) {
                // Only quiet, not gone: a model that is thinking says nothing
                // for a while, and the stream reads on after it.
                $chunk = '';
            }

            if ($this->remaining() <= 0) {
                throw new RuntimeException('Model terlalu lama menjawab.');
            }

            if ($chunk === '') {
                yield null;

                continue;
            }

            $buffer .= $chunk;

            while (($end = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $end));
                $buffer = substr($buffer, $end + 1);

                if ($line === 'data: [DONE]') {
                    $this->ended = true;
                }

                if ($this->ended || ! str_starts_with($line, 'data:')) {
                    continue;
                }

                $event = json_decode(trim(substr($line, 5)), true);

                if (is_array($event)) {
                    yield $event;
                }
            }
        }
    }

    /**
     * Put a tool call back together; it arrives in pieces.
     *
     * Gateways differ in what they repeat. A piece belongs to the call with its
     * id, or, when it carries none, to the last one at its index; an id not
     * seen before is a new call even if it claims an index already taken.
     *
     * @param  list<array{index: ?int, id: string, function: array{name: string, arguments: string}}>  $calls
     * @param  list<array<string, mixed>>  $pieces
     */
    private function collect(array &$calls, array $pieces): void
    {
        foreach ($pieces as $piece) {
            $id = (string) ($piece['id'] ?? '');
            $index = $piece['index'] ?? null;
            $name = (string) ($piece['function']['name'] ?? '');
            $at = null;

            foreach ($calls as $position => $call) {
                if ($id !== '' ? $call['id'] === $id : ($index === null || $call['index'] === $index)) {
                    $at = $position;
                }
            }

            if ($at === null) {
                $at = count($calls);
                $calls[] = ['index' => $index, 'id' => $id, 'function' => ['name' => '', 'arguments' => '']];
            }

            // Sent whole once, or whole again with every piece.
            if ($name !== $calls[$at]['function']['name']) {
                $calls[$at]['function']['name'] .= $name;
            }

            $calls[$at]['function']['arguments'] .= $piece['function']['arguments'] ?? '';
        }
    }
}
