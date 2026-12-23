<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssistantMessage;
use App\Services\Assistant\Answer;
use App\Services\Assistant\Assistant;
use App\Services\Assistant\Toolbox;
use App\Services\Assistant\Turn;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The assistant's conversations.
 *
 *   POST /api/assistant/chat   { message, conversation?, retry?, page? }  -> text/event-stream
 *
 *   data: {"start": {"conversation": "…", "mode": "model|local"}}
 *   data: {"step": "Membaca Debit Rembesan, 16–23 Des 2026"}
 *   data: {"thinking": true}
 *   data: {"card": {"type": "readings|chart|gauge|station|download|ticket", …}}
 *   data: {"token": "…"}
 *   data: {"error": "…"}
 *   data: {"done": {"id": 12, "mode": "…", "seconds": 3.2, "sources": […], "suggestions": […]}}
 *   data: [DONE]
 */
class AssistantController extends Controller
{
    private const HISTORY = 20;

    public function chat(Request $request, Assistant $assistant): StreamedResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'conversation' => ['nullable', 'uuid'],
            'retry' => ['nullable', 'boolean'],
            'page' => ['nullable', 'array'],
            'page.title' => ['nullable', 'string', 'max:120'],
            'page.station' => ['nullable', 'string', 'max:60'],
            'page.metric' => ['nullable', 'string', 'max:60'],
            'page.range' => ['nullable', 'string', 'max:20'],
        ]);

        $user = $request->user();
        $conversation = $data['conversation'] ?? (string) Str::uuid();
        $question = trim($data['message']);
        $thread = fn () => AssistantMessage::query()->where('user_id', $user->id)->where('conversation', $conversation);

        /*
        | "Tanya lagi" takes the place of the answer that failed. The words are
        | compared as well: a question that never got here was not kept, and
        | the last one that was is then a different, finished one.
        */
        if ($data['retry'] ?? false) {
            $last = $thread()->where('role', 'user')->latest('id')->first();

            if ($last?->content === $question) {
                $thread()->where('id', '>=', $last->id)->delete();
            }
        }

        $history = $thread()
            ->latest('id')
            ->limit(self::HISTORY)
            ->get()
            ->reverse()
            ->values()
            ->all();

        $asked = AssistantMessage::query()->create([
            'conversation' => $conversation, 'user_id' => $user->id, 'role' => 'user', 'content' => $question,
        ]);

        $turn = new Turn($user, $question, $history, $data['page'] ?? []);

        return response()->stream(function () use ($assistant, $turn, $asked) {
            /*
            | Stay alive when the reader leaves, long enough to notice and to
            | keep what was already said. Left to itself PHP drops the request
            | on the next write and the half answer with it.
            */
            ignore_user_abort(true);
            set_time_limit(300);

            $answer = new Answer(Assistant::mode());
            $this->send(['start' => ['conversation' => $asked->conversation, 'mode' => $answer->mode]]);

            Cache::funnel("assistant.{$turn->user->id}")
                ->limit(config('assistant.limit.at_once'))
                ->releaseAfter(config('assistant.model.timeout') + 30)
                ->block(5)
                ->then(
                    fn () => $this->reply($assistant, $turn, $asked, $answer),
                    fn () => $this->send(['error' => 'Masih ada jawaban lain yang sedang ditulis untuk akun ini. Tunggu sebentar lalu coba lagi.']),
                );

            $this->write("data: [DONE]\n\n");
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function reply(Assistant $assistant, Turn $turn, AssistantMessage $asked, Answer $answer): void
    {
        try {
            foreach ($assistant->answer($turn) as $event) {
                $answer->absorb($event);
                $this->send($event);

                if (connection_aborted()) {
                    $answer->stopped = true;

                    break;
                }
            }
        } catch (Throwable $exception) {
            report($exception);
            $answer->error = 'Terjadi kesalahan saat menyusun jawaban. Coba tanyakan lagi.';
            $this->send(['error' => $answer->error]);
        }

        if (! $answer->stopped && $answer->error === null) {
            $answer->suggestions = $assistant->suggest($turn, $answer);
        }

        /*
        | Stopped or failed before a word was said, there is nothing to keep,
        | and the question alone is enough to ask it again. And a question that
        | was deleted while it was being answered takes its answer along.
        */
        $keep = ($answer->text !== '' || $answer->cards !== []) && AssistantMessage::query()->whereKey($asked->id)->exists();
        $message = ! $keep ? null : AssistantMessage::query()->create([
            'conversation' => $asked->conversation, 'user_id' => $turn->user->id, 'role' => 'assistant',
            'content' => $answer->text, 'meta' => $answer->meta(),
        ]);

        $this->send(['done' => [
            'id' => $message?->id,
            'mode' => $answer->mode,
            'seconds' => $answer->seconds(),
            'sources' => array_values($answer->sources),
            'suggestions' => $answer->suggestions,
        ]]);
    }

    /** This account's conversations, newest first, named by their first question. */
    public function index(Request $request): JsonResponse
    {
        $threads = AssistantMessage::query()
            ->where('user_id', $request->user()->id)
            ->selectRaw('conversation, MIN(id) as first_id, MAX(id) as last_id, MAX(created_at) as last_at')
            ->groupBy('conversation')
            ->orderByDesc('last_id')
            ->limit(30)
            ->get();

        $titles = AssistantMessage::query()->whereKey($threads->pluck('first_id'))->pluck('content', 'id');

        return response()->json(['data' => $threads->map(fn (AssistantMessage $thread) => [
            'id' => $thread->conversation,
            'title' => Str::limit($titles[$thread->first_id] ?? '', 90),
            'at' => Carbon::parse($thread->last_at)->toIso8601String(),
        ])]);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $messages = AssistantMessage::query()
            ->where('user_id', $request->user()->id)
            ->where('conversation', $conversation)
            ->latest('id')
            ->limit(200)
            ->get()
            ->reverse()
            ->values();

        abort_if($messages->isEmpty(), 404);

        return response()->json(['data' => $messages->map(fn (AssistantMessage $message) => [
            'id' => $message->id,
            'role' => $message->role,
            'text' => $message->content,
            'at' => $message->created_at->toIso8601String(),
        ] + ($message->meta ?? []))]);
    }

    public function destroy(Request $request, string $conversation): JsonResponse
    {
        AssistantMessage::query()
            ->where('user_id', $request->user()->id)
            ->where('conversation', $conversation)
            ->delete();

        return response()->json(['status' => 'dihapus']);
    }

    /** The readings behind an "Unduh CSV" button. */
    public function csv(Request $request, Toolbox $toolbox): StreamedResponse
    {
        $data = $request->validate([
            'seri' => ['required', 'string', 'max:400'],
            'awal' => ['required', 'string', 'max:20'],
            'akhir' => ['required', 'string', 'max:20'],
        ]);

        $table = $toolbox->actingAs($request->user())->table(explode(',', $data['seri']), $data['awal'], $data['akhir']);
        abort_if($table === null, 422, 'Parameter atau rentang tanggal tidak dikenali.');

        [$header, $rows] = $table;

        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            // Excel only reads UTF-8 with this in front, and only splits the
            // columns on a semicolon where the comma is the decimal mark.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header, ';', escape: '');

            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($cell) => is_float($cell) ? str_replace('.', ',', (string) $cell) : $cell, $row), ';', escape: '');
            }

            fclose($out);
        }, 'data-sensor-'.Str::slug(substr($data['awal'], 0, 10).' '.substr($data['akhir'], 0, 10)).'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param  array<string, mixed>  $event */
    private function send(array $event): void
    {
        // What the tools were called with is the server's business.
        unset($event['tool'], $event['args'], $event['sources']);

        if (isset($event['ping'])) {
            $this->write(": ping\n\n");
        } elseif ($event !== []) {
            $this->write('data: '.json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n");
        }
    }

    private function write(string $chunk): void
    {
        echo $chunk;

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }
}
