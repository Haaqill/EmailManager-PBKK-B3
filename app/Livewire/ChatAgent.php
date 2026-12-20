<?php

namespace App\Livewire;

use App\Http\Requests\ChatAiRequest;
use App\Jobs\GenerateChatReply;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Services\ChatAi\ChatConversation;
use App\Services\ChatAi\ChatRun;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Chat dengan LLM. Jawaban dibuat oleh job GenerateChatReply di antrean (pemanggilan LLM,
 * termasuk fallback Senopati -> Ollama, ada di LlmClient); komponen ini hanya menyimpan pesan
 * user, mengirim job, lalu membaca kemajuannya lewat wire:poll. Request web tidak menunggu LLM,
 * jadi pengguna tetap bisa pindah halaman atau obrolan selama jawaban dibuat.
 * Penyimpanan pesan dan metadata (model/token/latensi) ada di ChatConversation, jalur yang sama
 * dengan /api/chat-ai.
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

    public const ERROR_UNAVAILABLE = ChatRun::ERROR_UNAVAILABLE;

    #[Locked]
    public ?int $sessionId = null;

    /** Dipakai tick() untuk mengenali saat jawaban baru selesai dibuat. */
    #[Locked]
    public bool $wasGenerating = false;

    public string $prompt = '';

    public ?string $errorMessage = null;

    public function mount(?int $sessionId = null): void
    {
        if ($sessionId !== null) {
            $this->authorize('view', ChatSession::query()->findOrFail($sessionId));
            $this->sessionId = $sessionId;
        }

        $this->wasGenerating = $this->isGenerating();
    }

    public function sendMessage(ChatConversation $conversation): void
    {
        $session = $this->authorizedSession();

        $this->prompt = trim($this->prompt);
        $request = new ChatAiRequest();
        $this->validate(
            ['prompt' => $request->rules()['prompt']],
            Arr::only($request->messages(), ['prompt.required', 'prompt.string', 'prompt.max']),
        );

        if ($this->isGenerating()) {
            $this->addError('prompt', 'Tunggu jawaban yang sedang dibuat selesai dulu.');

            return;
        }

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

        $this->queueReply($session);
    }

    /**
     * Proses ulang pesan user terakhir yang belum dijawab (tidak membuat pesan baru).
     */
    public function retry(ChatConversation $conversation): void
    {
        $session = $this->authorizedSession();
        if ($session === null || $this->isGenerating() || $conversation->pendingUserMessage($session) === null) {
            return;
        }

        if (! $this->hitRateLimit()) {
            return;
        }

        $this->queueReply($session);
    }

    /**
     * Dipanggil wire:poll selama jawaban dibuat. Saat job selesai, muat ulang pesan dan
     * beri tahu sidebar.
     */
    public function tick(): void
    {
        $generating = $this->isGenerating();
        if ($this->wasGenerating && ! $generating) {
            unset($this->messages);
            $this->dispatch('chat-session-updated', id: $this->sessionId);
        }
        $this->wasGenerating = $generating;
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
        $generating = $this->isGenerating();

        return view('livewire.chat-agent', [
            'messages' => $messages,
            'generating' => $generating,
            'progress' => $generating ? ChatRun::progress($this->sessionId) : ['status' => '', 'text' => ''],
            'error' => $this->errorMessage ?? ($this->sessionId !== null && ! $generating ? ChatRun::error($this->sessionId) : null),
            'canRetry' => ! $generating && $messages->last()?->role === 'user',
        ]);
    }

    private function queueReply(ChatSession $session): void
    {
        $this->errorMessage = null;

        ChatRun::begin($session->id);
        GenerateChatReply::dispatch((int) auth()->id(), $session->id);

        $this->wasGenerating = true;
        $this->dispatch('chat-session-updated', id: $session->id);
    }

    private function isGenerating(): bool
    {
        return $this->sessionId !== null && ChatRun::running($this->sessionId);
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
