<?php

namespace App\Livewire;

use App\Services\Llm\LlmHealth;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

/**
 * Status provider LLM (Senopati, Ollama) di halaman Pengaturan.
 *
 * Koneksi hanya diperiksa saat pengguna menekan tombol, supaya halaman tidak menunggu jaringan.
 * Kunci API tidak pernah ditampilkan; hanya ada atau tidaknya.
 */
class LlmStatus extends Component
{
    public const RATE_LIMIT = 6;

    public const RATE_WINDOW_SECONDS = 60;

    /** @var array<string, array{reachable: bool, reason: string, status: ?int}> */
    public array $results = [];

    public ?string $errorMessage = null;

    public function check(LlmHealth $health): void
    {
        $key = 'llm-health:' . (int) auth()->id();
        if (RateLimiter::tooManyAttempts($key, self::RATE_LIMIT)) {
            $this->errorMessage = 'Terlalu sering memeriksa. Coba lagi dalam ' . RateLimiter::availableIn($key) . ' detik.';

            return;
        }
        RateLimiter::hit($key, self::RATE_WINDOW_SECONDS);

        $this->errorMessage = null;
        $this->results = [];
        foreach ($health->providers() as $row) {
            $this->results[$row['provider']] = $health->check($row['provider']);
        }
    }

    public function render(LlmHealth $health): View
    {
        return view('livewire.llm-status', ['providers' => $health->providers()]);
    }
}
