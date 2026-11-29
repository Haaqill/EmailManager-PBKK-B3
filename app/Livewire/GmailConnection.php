<?php

namespace App\Livewire;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentUnavailable;
use App\Services\Agent\InvalidAgentPayload;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

/**
 * Status Gmail pengguna dan tombol Hubungkan Gmail (kontrak 6f).
 *
 * Token Gmail tidak pernah sampai ke Laravel: agen hanya memberi status dan URL login.
 * Selama menunggu login, status di-poll setiap 2 detik sampai terhubung atau batas waktu.
 */
class GmailConnection extends Component
{
    public const RATE_LIMIT = 5;

    public const RATE_WINDOW_SECONDS = 60;

    public const WAIT_SECONDS = 300;

    /** connected | not_connected | expired | null (belum diketahui) */
    public ?string $status = null;

    public ?string $authUrl = null;

    public ?int $waitingUntil = null;

    public ?string $errorMessage = null;

    public function mount(AgentClient $agent): void
    {
        $this->refreshStatus($agent);
    }

    public function refreshStatus(AgentClient $agent): void
    {
        try {
            $this->status = $agent->getGmailStatus((int) auth()->id())['status'];
            $this->errorMessage = null;
        } catch (AgentUnavailable|InvalidAgentPayload) {
            $this->errorMessage = 'Agen sedang tidak bisa dihubungi, jadi status Gmail belum diketahui.';
        }

        if ($this->status === 'connected' || ($this->waitingUntil !== null && now()->getTimestamp() >= $this->waitingUntil)) {
            $this->stopWaiting();
        }
    }

    public function connect(AgentClient $agent): void
    {
        $key = 'gmail-login:' . (int) auth()->id();
        if (RateLimiter::tooManyAttempts($key, self::RATE_LIMIT)) {
            $this->errorMessage = 'Terlalu sering mencoba. Coba lagi dalam ' . RateLimiter::availableIn($key) . ' detik.';

            return;
        }
        RateLimiter::hit($key, self::RATE_WINDOW_SECONDS);

        try {
            $this->authUrl = $agent->startGmailLogin((int) auth()->id())['auth_url'];
        } catch (AgentUnavailable|InvalidAgentPayload) {
            $this->errorMessage = 'Agen sedang tidak bisa dihubungi. Coba lagi nanti.';

            return;
        }

        $this->errorMessage = null;
        $this->waitingUntil = now()->addSeconds(self::WAIT_SECONDS)->getTimestamp();
    }

    public function cancelWaiting(): void
    {
        $this->stopWaiting();
    }

    public function isWaiting(): bool
    {
        return $this->waitingUntil !== null;
    }

    public function render(): View
    {
        return view('livewire.gmail-connection');
    }

    private function stopWaiting(): void
    {
        $this->waitingUntil = null;
        $this->authUrl = null;
    }
}
