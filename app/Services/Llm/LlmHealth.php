<?php

namespace App\Services\Llm;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;

/**
 * Pemeriksaan koneksi provider LLM untuk halaman Pengaturan.
 *
 * Hanya memanggil GET {base_url}/models (tanpa prompt). Hasil berisi kode alasan, bukan
 * pesan galat mentah, dan tidak pernah memuat api_key.
 */
class LlmHealth
{
    public const TIMEOUT_SECONDS = 5;

    /**
     * @param  array<string, mixed>  $config  config('services.llm')
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly array $config,
    ) {
    }

    /**
     * Ringkasan konfigurasi per provider tanpa memanggil jaringan.
     *
     * @return list<array{provider: string, model: string, host: ?string, has_key: bool, needs_key: bool}>
     */
    public function providers(): array
    {
        $rows = [];
        foreach (array_map('strval', $this->config['providers'] ?? []) as $provider) {
            $settings = is_array($this->config[$provider] ?? null) ? $this->config[$provider] : [];
            $baseUrl = (string) ($settings['base_url'] ?? '');
            $rows[] = [
                'provider' => $provider,
                'model' => (string) ($settings['model'] ?? ''),
                'host' => $baseUrl !== '' ? parse_url($baseUrl, PHP_URL_HOST) : null,
                'has_key' => (string) ($settings['api_key'] ?? '') !== '',
                'needs_key' => $provider !== 'ollama',
            ];
        }

        return $rows;
    }

    /**
     * @return array{reachable: bool, reason: 'ok'|'base_url_kosong'|'kunci_kosong'|'koneksi_gagal'|'kunci_ditolak'|'http_error', status: ?int}
     */
    public function check(string $provider): array
    {
        $settings = is_array($this->config[$provider] ?? null) ? $this->config[$provider] : null;
        $baseUrl = $settings !== null ? rtrim((string) ($settings['base_url'] ?? ''), '/') : '';
        if ($baseUrl === '') {
            return ['reachable' => false, 'reason' => 'base_url_kosong', 'status' => null];
        }

        $apiKey = (string) ($settings['api_key'] ?? '');
        if ($apiKey === '' && $provider !== 'ollama') {
            return ['reachable' => false, 'reason' => 'kunci_kosong', 'status' => null];
        }

        $request = $this->http->acceptJson()->timeout(self::TIMEOUT_SECONDS);
        if ($apiKey !== '') {
            $request = $request->withToken($apiKey);
        }

        try {
            $response = $request->get($baseUrl . '/models');
        } catch (ConnectionException) {
            return ['reachable' => false, 'reason' => 'koneksi_gagal', 'status' => null];
        }

        $status = $response->status();

        return match (true) {
            $response->successful() => ['reachable' => true, 'reason' => 'ok', 'status' => $status],
            in_array($status, [401, 403], true) => ['reachable' => false, 'reason' => 'kunci_ditolak', 'status' => $status],
            default => ['reachable' => false, 'reason' => 'http_error', 'status' => $status],
        };
    }
}
