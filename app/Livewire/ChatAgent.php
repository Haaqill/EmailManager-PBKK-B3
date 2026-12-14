<?php

namespace App\Livewire;

use App\Http\Requests\ChatAiRequest;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Services\ChatAi\ChatConversation;
use App\Services\ChatAi\ChatTools;
use App\Services\Llm\LlmClient;
use App\Services\Llm\LlmResult;
use App\Services\Llm\LlmUnavailableException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Chat dengan LLM lewat wire:stream. Pemanggilan LLM (termasuk fallback
 * Senopati -> Ollama) ada di LlmClient; penyimpanan pesan dan metadata
 * (model/token/latensi) di ChatConversation, jalur yang sama dengan /api/chat-ai.
 *
 * Model boleh memanggil satu tool, start_email_batch (lihat ChatTools). Batch yang dimulai
 * tampil sebagai kartu BatchRun di bawah pesan balasannya; persetujuan hanya lewat kartu.
 *
 * Pesan user disimpan sebelum LLM dipanggil, supaya tetap ada bila LLM gagal
 * dan bisa diproses ulang lewat retry() tanpa digandakan. Sesi baru dibuat
 * saat pesan pertama dikirim.
 */
class ChatAgent extends Component
{
    public const MESSAGE_LIMIT = 100;

    public const RATE_LIMIT = 10;

    public const RATE_WINDOW_SECONDS = 60;

    /** Nama provider LLM untuk status kegiatan di UI. */
    private const PROVIDER_NAMES = ['senopati' => 'Senopati', 'ollama' => 'Ollama (lokal)'];

    public const ERROR_UNAVAILABLE = 'Model AI tidak terjangkau. Nyalakan VPN kampus untuk Senopati, atau siapkan Ollama di Pengaturan. Pesan Anda sudah tersimpan; tekan Coba lagi.';

    #[Locked]
    public ?int $sessionId = null;

    public string $prompt = '';

    public ?string $errorMessage = null;

    public function mount(?int $sessionId = null): void
    {
        if ($sessionId !== null) {
            $this->authorize('view', ChatSession::query()->findOrFail($sessionId));
            $this->sessionId = $sessionId;
        }
    }

    public function sendMessage(LlmClient $llm, ChatConversation $conversation): void
    {
        $session = $this->authorizedSession();

        $this->prompt = trim($this->prompt);
        $request = new ChatAiRequest();
        $this->validate(
            ['prompt' => $request->rules()['prompt']],
            Arr::only($request->messages(), ['prompt.required', 'prompt.string', 'prompt.max']),
        );

        if (! $this->hitRateLimit()) {
            return;
        }

        $isNew = $session === null;
        $session = $conversation->startTurn(auth()->user(), $session, $this->prompt);
        $this->sessionId = $session->id;
        $this->prompt = '';

        if ($isNew) {
            $this->js('history.replaceState(null, "", ' . json_encode(route('chat.show', $session)) . ')');
        }

        $this->respond($llm, $conversation, $session);
    }

    /**
     * Proses ulang pesan user terakhir yang belum dijawab (tidak membuat pesan baru).
     */
    public function retry(LlmClient $llm, ChatConversation $conversation): void
    {
        $session = $this->authorizedSession();
        if ($session === null || $conversation->pendingUserMessage($session) === null) {
            return;
        }

        if (! $this->hitRateLimit()) {
            return;
        }

        $this->respond($llm, $conversation, $session);
    }

    /**
     * @return Collection<int, ChatMessage>
     */
    #[Computed]
    public function messages(): Collection
    {
        if ($this->sessionId === null) {
            return collect();
        }

        return ChatMessage::query()
            ->where('chat_session_id', $this->sessionId)
            ->whereIn('role', ['user', 'assistant'])
            ->orderByDesc('id')
            ->limit(self::MESSAGE_LIMIT)
            ->get(['id', 'role', 'content', 'model', 'latency_ms', 'batch_id'])
            ->reverse()
            ->values();
    }

    public function render(): View
    {
        $messages = $this->messages;

        return view('livewire.chat-agent', [
            'messages' => $messages,
            'canRetry' => $messages->last()?->role === 'user',
        ]);
    }

    private function respond(LlmClient $llm, ChatConversation $conversation, ChatSession $session): void
    {
        $this->errorMessage = null;

        $tools = app(ChatTools::class);

        // Status kegiatan (bukan isi pemikiran model): provider yang dihubungi, peralihan ke
        // cadangan, memahami permintaan, dan memulai proses email.
        $status = fn (string $text) => $this->stream(content: $text, replace: true, name: 'thinkingIndicator');
        $previous = null;
        $onProvider = function (string $provider, int $index) use ($status, &$previous): void {
            $name = self::PROVIDER_NAMES[$provider] ?? $provider;
            $status($index === 0 || $previous === null
                ? "Menghubungi {$name}…"
                : "{$previous} tidak merespons, mencoba {$name}…");
            $previous = $name;
        };

        try {
            $stream = $llm->stream(
                $conversation->buildMessagesFromHistory($session, withTools: true),
                $tools->definitions(),
                $onProvider,
            );
            $status('Menunggu jawaban dari ' . $previous . '…');

            // LlmStream hanya memberi tanda mulai/selesai berpikir, bukan teks reasoning.
            $onReasoning = function (bool $thinking) use ($status): void {
                $status($thinking ? 'Memahami permintaan…' : '');
            };
            foreach ($stream->deltas($onReasoning) as $chunk) {
                // wire:stream menyisipkan HTML; keluaran model wajib di-escape.
                $this->stream(content: e($chunk), name: 'streamedReply');
            }

            $result = $stream->result();
        } catch (LlmUnavailableException) {
            $this->errorMessage = self::ERROR_UNAVAILABLE;
            $this->dispatch('chat-session-updated', id: $session->id);

            return;
        }

        if ($stream->toolCalls() !== []) {
            $status('Memulai proses email…');
        }
        $outcome = $stream->toolCalls() === [] ? null : $tools->run(auth()->user(), $stream->toolCalls());
        if ($outcome === null && trim($result->content) === '') {
            // Hanya tool yang tidak dikenal: tidak ada yang bisa ditampilkan.
            $this->errorMessage = self::ERROR_UNAVAILABLE;
            $this->dispatch('chat-session-updated', id: $session->id);

            return;
        }

        if ($outcome === null) {
            $conversation->storeReply($session, $result);
        } else {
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
        unset($this->messages);
        $this->dispatch('chat-session-updated', id: $session->id);
    }

    private function authorizedSession(): ?ChatSession
    {
        if ($this->sessionId === null) {
            return null;
        }

        $session = ChatSession::query()->findOrFail($this->sessionId);
        $this->authorize('view', $session);

        return $session;
    }

    private function hitRateLimit(): bool
    {
        $key = 'chat-agent:' . auth()->id();
        if (RateLimiter::tooManyAttempts($key, self::RATE_LIMIT)) {
            $this->addError('prompt', 'Terlalu banyak pesan. Coba lagi dalam ' . RateLimiter::availableIn($key) . ' detik.');

            return false;
        }
        RateLimiter::hit($key, self::RATE_WINDOW_SECONDS);

        return true;
    }
}
