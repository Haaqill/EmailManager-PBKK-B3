<?php

namespace App\Services\Llm;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;

/**
 * Status dan unduhan model Ollama untuk halaman Pengaturan.
 *
 * Memakai API Ollama bawaan (/api/tags, /api/pull) pada host yang sama dengan
 * services.llm.ollama.base_url, tanpa akhiran /v1. Tidak mengirim prompt apa pun.
 */
class OllamaModels
{
    public const TIMEOUT_SECONDS = 5;

    public const PULL_TIMEOUT_SECONDS = 3600;

    public const PROGRESS_TTL_SECONDS = 7200;

    /** Status "pulling" tanpa kabar selama ini dianggap terhenti (pekerja antrean mati/ditutup). */
    public const STALL_SECONDS = 120;

    /** Job memperbarui kemajuan paling lambat setiap sekian detik walau persen tidak berubah. */
    public const HEARTBEAT_SECONDS = 30;

    /**
     * @param  array<string, mixed>  $config  config('services.llm.ollama')
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly array $config,
    ) {
    }

    public function model(): string
    {
        return (string) ($this->config['model'] ?? '');
    }

    /** Alamat API Ollama bawaan, mis. http://127.0.0.1:11434; null bila belum diatur. */
    public function baseUrl(): ?string
    {
        $url = rtrim((string) ($this->config['base_url'] ?? ''), '/');
        $url = preg_replace('#/v1$#', '', $url) ?? '';

        return $url === '' ? null : $url;
    }

    /**
     * @return array{reachable: bool, installed: bool}
     */
    public function status(): array
    {
        $base = $this->baseUrl();
        if ($base === null || $this->model() === '') {
            return ['reachable' => false, 'installed' => false];
        }

        try {
            $response = $this->http->acceptJson()->timeout(self::TIMEOUT_SECONDS)->get($base . '/api/tags');
        } catch (ConnectionException) {
            return ['reachable' => false, 'installed' => false];
        }
        if (! $response->successful()) {
            return ['reachable' => false, 'installed' => false];
        }

        $names = collect($response->json('models') ?? [])
            ->flatMap(fn ($m) => is_array($m) ? [$m['name'] ?? null, $m['model'] ?? null] : [])
            ->filter(fn ($n) => is_string($n))
            ->all();
        $model = $this->model();
        $wanted = str_contains($model, ':') ? [$model] : [$model, $model . ':latest'];

        return ['reachable' => true, 'installed' => array_intersect($wanted, $names) !== []];
    }

    /**
     * Kemajuan unduhan terakhir: state pulling|done|failed, percent 0..100.
     * "pulling" yang tidak diperbarui lebih dari STALL_SECONDS dilaporkan sebagai failed,
     * supaya pengguna bisa mencoba lagi bila job hilang di tengah jalan.
     *
     * @return array{state: string, percent: int}|null
     */
    public function progress(): ?array
    {
        $value = Cache::get($this->progressKey());
        if (! is_array($value) || ! isset($value['state'], $value['percent'])) {
            return null;
        }

        $state = (string) $value['state'];
        if ($state === 'pulling' && now()->getTimestamp() - (int) ($value['at'] ?? 0) > self::STALL_SECONDS) {
            $state = 'failed';
        }

        return ['state' => $state, 'percent' => (int) $value['percent']];
    }

    public function setProgress(string $state, int $percent = 0): void
    {
        Cache::put($this->progressKey(), [
            'state' => $state,
            'percent' => max(0, min(100, $percent)),
            'at' => now()->getTimestamp(),
        ], self::PROGRESS_TTL_SECONDS);
    }

    /**
     * Unduh model lewat /api/pull (stream baris JSON). $onProgress menerima persen 0..100.
     * Mengembalikan true bila Ollama melaporkan status success.
     *
     * @param  Closure(int): void  $onProgress
     */
    public function pull(Closure $onProgress): bool
    {
        $base = $this->baseUrl();
        if ($base === null || $this->model() === '') {
            return false;
        }

        try {
            $response = $this->http->timeout(self::PULL_TIMEOUT_SECONDS)
                ->withOptions(['stream' => true])
                ->post($base . '/api/pull', ['model' => $this->model(), 'stream' => true]);
        } catch (ConnectionException) {
            return false;
        }
        if (! $response->successful()) {
            return false;
        }

        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $success = false;
        while (! $body->eof()) {
            $buffer .= $body->read(8192);
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);
                $event = $line === '' ? null : json_decode($line, true);
                if (! is_array($event)) {
                    continue;
                }
                if (isset($event['error'])) {
                    return false;
                }
                if (($event['status'] ?? null) === 'success') {
                    $success = true;
                }
                $total = (int) ($event['total'] ?? 0);
                if ($total > 0) {
                    $onProgress((int) floor(100 * (int) ($event['completed'] ?? 0) / $total));
                }
            }
        }

        return $success;
    }

    private function progressKey(): string
    {
        return 'ollama-pull:' . $this->model();
    }
}
