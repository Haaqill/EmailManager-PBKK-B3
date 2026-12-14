<?php

namespace App\Livewire;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentUnavailable;
use App\Services\Agent\BatchStarter;
use App\Services\Agent\InvalidAgentPayload;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;
use Native\Desktop\Facades\Shell;

/**
 * Status Gmail pengguna, tombol Hubungkan Gmail, dan Putuskan Gmail (kontrak 6f).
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
            // Email akun AGIM disarankan ke Google agar akun yang sama langsung terpilih.
            $this->authUrl = $agent->startGmailLogin((int) auth()->id(), auth()->user()->email)['auth_url'];
        } catch (AgentUnavailable|InvalidAgentPayload) {
            $this->errorMessage = 'Agen sedang tidak bisa dihubungi. Coba lagi nanti.';

            return;
        }

        $this->errorMessage = null;
        $this->waitingUntil = now()->addSeconds(self::WAIT_SECONDS)->getTimestamp();
        $this->openLogin();
    }

    /**
     * Aplikasi desktop: halaman login Google dibuka di browser bawaan. Google menolak login di
     * jendela aplikasi tertanam, dan tautan target="_blank" di NativePHP membuka jendela Electron.
     */
    public function openLogin(): void
    {
        if ($this->authUrl !== null && $this->isDesktop()) {
            Shell::openExternal($this->authUrl);
        }
    }

    public function isDesktop(): bool
    {
        return (bool) config('nativephp-internal.running');
    }

    /**
     * Putuskan Gmail: agen mencabut izin di Google dan menghapus token. Ditolak selama ada
     * proses email yang belum selesai, karena proses itu masih membutuhkan akses Gmail.
     */
    public function disconnect(AgentClient $agent, BatchStarter $starter): void
    {
        $key = 'gmail-login:' . (int) auth()->id();
        if (RateLimiter::tooManyAttempts($key, self::RATE_LIMIT)) {
            $this->errorMessage = 'Terlalu sering mencoba. Coba lagi dalam ' . RateLimiter::availableIn($key) . ' detik.';

            return;
        }
        RateLimiter::hit($key, self::RATE_WINDOW_SECONDS);

        $active = $starter->activeBatch(auth()->user());
        if ($active !== null) {
            $this->errorMessage = "Proses email #{$active->id} belum selesai. Selesaikan atau batalkan dulu sebelum memutus Gmail.";

            return;
        }

        try {
            $this->status = $agent->disconnectGmail((int) auth()->id())['status'];
        } catch (AgentUnavailable|InvalidAgentPayload) {
            $this->errorMessage = 'Gmail belum bisa diputus karena agen sedang tidak bisa dihubungi. Coba lagi nanti.';

            return;
        }

        $this->errorMessage = null;
        $this->stopWaiting();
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
