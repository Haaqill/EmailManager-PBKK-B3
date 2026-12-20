<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\ChatAi\ChatConversation;
use App\Services\ChatAi\ChatRun;
use App\Services\ChatAi\ChatTools;
use App\Services\Llm\LlmClient;
use App\Services\Llm\LlmResult;
use App\Services\Llm\LlmUnavailableException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Menjawab pesan user terakhir di satu sesi obrolan, di luar request web.
 *
 * Server PHP aplikasi desktop hanya memproses satu request sekali jalan; menunggu LLM di dalam
 * request membuat seluruh aplikasi (pindah tab, pindah chat) terkunci. Job ini berjalan di
 * antrean "chat" dan melaporkan kemajuan lewat ChatRun.
 */
class GenerateChatReply implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'chat';

    /** Nama provider LLM untuk status kegiatan di UI. */
    private const PROVIDER_NAMES = ['senopati' => 'Senopati', 'ollama' => 'Ollama (lokal)'];

    /** Selang minimum antar penulisan teks sementara ke cache. */
    private const FLUSH_SECONDS = 0.4;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $userId, public readonly int $sessionId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(LlmClient $llm, ChatConversation $conversation, ChatTools $tools): void
    {
        try {
            $this->respond($llm, $conversation, $tools);
        } catch (LlmUnavailableException) {
            ChatRun::fail($this->sessionId, ChatRun::ERROR_UNAVAILABLE);
        } catch (Throwable $e) {
            report($e);
            ChatRun::fail($this->sessionId, ChatRun::ERROR_UNAVAILABLE);
        } finally {
            ChatRun::end($this->sessionId);
        }
    }

    public function failed(?Throwable $exception): void
    {
        ChatRun::fail($this->sessionId, ChatRun::ERROR_UNAVAILABLE);
        ChatRun::end($this->sessionId);
    }

    private function respond(LlmClient $llm, ChatConversation $conversation, ChatTools $tools): void
    {
        $id = $this->sessionId;
        $user = User::query()->find($this->userId);
        $session = $user?->chatSessions()->find($id);
        if ($user === null || $session === null || $conversation->pendingUserMessage($session) === null) {
            return;
        }

        // Status kegiatan (bukan isi pemikiran model): provider yang dihubungi, peralihan ke
        // cadangan, memahami permintaan, dan memulai proses email.
        $status = fn (string $text) => ChatRun::update($id, status: $text);
        $previous = null;
        $onProvider = function (string $provider, int $index) use ($status, &$previous): void {
            $name = self::PROVIDER_NAMES[$provider] ?? $provider;
            $status($index === 0 || $previous === null
                ? "Menghubungi {$name}…"
                : "{$previous} tidak merespons, mencoba {$name}…");
            $previous = $name;
        };

        $stream = $llm->stream(
            $conversation->buildMessagesFromHistory($session, withTools: true),
            $tools->definitions(),
            $onProvider,
        );
        $status('Menunggu jawaban dari ' . $previous . '…');

        // LlmStream hanya memberi tanda mulai/selesai berpikir, bukan teks reasoning.
        $onReasoning = fn (bool $thinking) => $status($thinking ? 'Memahami permintaan…' : '');

        $text = '';
        $lastFlush = 0.0;
        foreach ($stream->deltas($onReasoning) as $chunk) {
            $text .= $chunk;
            if (microtime(true) - $lastFlush >= self::FLUSH_SECONDS) {
                ChatRun::update($id, text: $text);
                $lastFlush = microtime(true);
            }
        }

        $result = $stream->result();

        if ($stream->toolCalls() !== []) {
            $status('Memulai proses email…');
        }
        $outcome = $stream->toolCalls() === [] ? null : $tools->run($user, $stream->toolCalls());
        if ($outcome === null && trim($result->content) === '') {
            // Hanya tool yang tidak dikenal: tidak ada yang bisa ditampilkan.
            ChatRun::fail($id, ChatRun::ERROR_UNAVAILABLE);

            return;
        }

        if ($outcome === null) {
            $conversation->storeReply($session, $result);

            return;
        }

        // Teks balasan disusun aplikasi, bukan model, supaya tidak ada klaim yang keliru.
        $reply = $conversation->storeReply($session, new LlmResult(
            content: $outcome->content,
            model: $result->model,
            provider: $result->provider,
            promptTokens: $result->promptTokens,
            completionTokens: $result->completionTokens,
            latencyMs: $result->latencyMs,
        ), $outcome->batchId);
        $reply->toolLogs()->create($outcome->log + ['chat_session_id' => $session->id]);
    }
}
