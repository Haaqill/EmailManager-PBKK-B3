<?php

namespace App\Livewire;

use App\Jobs\PullOllamaModel;
use App\Services\Llm\LlmHealth;
use App\Services\Llm\LlmSettings;
use App\Services\Llm\OllamaModels;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

/**
 * Status provider LLM (Senopati, Ollama), formulir kunci Senopati, dan unduhan model Ollama
 * di halaman Pengaturan.
 *
 * Koneksi hanya diperiksa saat pengguna menekan tombol, supaya halaman tidak menunggu jaringan.
 * Kunci API tidak pernah ditampilkan atau dikirim balik ke browser; hanya ada atau tidaknya.
 */
class LlmStatus extends Component
{
    public const RATE_LIMIT = 6;

    public const RATE_WINDOW_SECONDS = 60;

    /** Hasil periksa koneksi disimpan per pengguna agar tidak hilang saat pindah halaman. */
    public const RESULT_TTL_MINUTES = 30;

    /** @var array<string, array{reachable: bool, reason: string, status: ?int}> */
    public array $results = [];

    /** @var array{reachable: bool, installed: bool}|null */
    public ?array $ollama = null;

    /** Isian formulir; dikosongkan segera setelah disimpan. */
    public string $senopatiKey = '';

    /** Waktu pemeriksaan terakhir (jam:menit), untuk hasil yang dimuat dari cache. */
    public ?string $checkedAt = null;

    public ?string $errorMessage = null;

    public ?string $notice = null;

    public function mount(): void
    {
        $saved = Cache::get($this->resultKey());
        if (is_array($saved) && is_array($saved['results'] ?? null)) {
            $this->results = $saved['results'];
            $this->ollama = is_array($saved['ollama'] ?? null) ? $saved['ollama'] : null;
            $this->checkedAt = is_string($saved['checked_at'] ?? null) ? $saved['checked_at'] : null;
        }
    }

    public function check(LlmHealth $health, OllamaModels $ollama): void
    {
        if (! $this->hit('llm-health')) {
            return;
        }

        $this->errorMessage = null;
        $this->results = [];
        foreach ($health->providers() as $row) {
            $this->results[$row['provider']] = $health->check($row['provider']);
        }
        $this->ollama = $ollama->status();
        $this->checkedAt = now()->format('H:i');
        Cache::put($this->resultKey(), [
            'results' => $this->results,
            'ollama' => $this->ollama,
            'checked_at' => $this->checkedAt,
        ], now()->addMinutes(self::RESULT_TTL_MINUTES));
    }

    public function saveKey(LlmSettings $settings): void
    {
        if (! $this->hit('llm-key')) {
            return;
        }

        $key = trim($this->senopatiKey);
        $this->senopatiKey = '';
        if ($key === '' || mb_strlen($key) > LlmSettings::KEY_MAX || preg_match('/[\s\x00-\x1f\x7f]/', $key) === 1) {
            $this->addError('senopatiKey', 'Kunci tidak valid. Tempel kunci tanpa spasi atau baris baru.');

            return;
        }

        $settings->setSenopatiKey($key);
        $this->resetErrorBag('senopatiKey');
        $this->clearResults();
        $this->notice = 'Kunci Senopati disimpan. Tekan "Periksa koneksi" untuk mengujinya.';
    }

    public function forgetKey(LlmSettings $settings): void
    {
        if (! $this->hit('llm-key')) {
            return;
        }

        $settings->forgetSenopatiKey();
        $this->clearResults();
        $this->notice = 'Kunci Senopati dari Pengaturan dihapus.';
    }

    public function pullModel(OllamaModels $ollama): void
    {
        if (! $this->hit('llm-pull')) {
            return;
        }
        if (($ollama->progress()['state'] ?? null) === 'pulling') {
            return;
        }

        $ollama->setProgress('pulling');
        PullOllamaModel::dispatch();
    }

    /** wire:poll selama unduhan berjalan; status model diperbarui saat selesai. */
    public function refreshPull(OllamaModels $ollama): void
    {
        if (($ollama->progress()['state'] ?? null) === 'done') {
            $this->ollama = $ollama->status();
        }
    }

    public function render(LlmHealth $health, LlmSettings $settings, OllamaModels $ollama): View
    {
        return view('livewire.llm-status', [
            'providers' => $health->providers(),
            'keySource' => $settings->hasStoredKey() ? 'pengaturan' : 'env',
            'ollamaModel' => $ollama->model(),
            'pull' => $ollama->progress(),
        ]);
    }

    /** Kunci berubah, jadi hasil lama tidak berlaku lagi. */
    private function clearResults(): void
    {
        $this->results = [];
        $this->checkedAt = null;
        Cache::forget($this->resultKey());
    }

    private function resultKey(): string
    {
        return 'llm-health-result:' . (int) auth()->id();
    }

    private function hit(string $name): bool
    {
        $key = $name . ':' . (int) auth()->id();
        if (RateLimiter::tooManyAttempts($key, self::RATE_LIMIT)) {
            $this->errorMessage = 'Terlalu sering mencoba. Coba lagi dalam ' . RateLimiter::availableIn($key) . ' detik.';

            return false;
        }
        RateLimiter::hit($key, self::RATE_WINDOW_SECONDS);

        return true;
    }
}
