<?php

namespace App\Services\Agent;

use App\Services\Llm\LlmSettings;
use Illuminate\Support\Facades\Log;
use Native\Desktop\Facades\ChildProcess;
use Throwable;

/**
 * Menjalankan agen Python (hasil PyInstaller) sebagai proses anak aplikasi desktop.
 *
 * Aktif hanya bila driver http, AGENT_URL kosong, dan file agim-agent.exe ada. Token dibuat
 * sekali per instalasi dan disimpan di storage; Laravel dan agen memakai token yang sama.
 */
class AgentLauncher
{
    public const ALIAS = 'agim-agent';

    public function __construct(private readonly LlmSettings $settings)
    {
    }

    public function exe(): string
    {
        return (string) (config('agent.bin') ?: base_path('agent-dist/agim-agent/agim-agent.exe'));
    }

    public function enabled(): bool
    {
        return config('agent.driver') === 'http'
            && (string) config('agent.url') === ''
            && is_file($this->exe());
    }

    public function url(): string
    {
        return 'http://127.0.0.1:' . $this->port();
    }

    public function port(): int
    {
        return (int) config('agent.port', 8765);
    }

    public function token(): string
    {
        $path = storage_path('app/agent.token');
        $token = is_file($path) ? trim((string) file_get_contents($path)) : '';
        if (strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
            file_put_contents($path, $token);
        }

        return $token;
    }

    public function start(): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            ChildProcess::start(
                cmd: [$this->exe()],
                alias: self::ALIAS,
                cwd: dirname($this->exe()),
                env: $this->env(),
                persistent: true,
            );
        } catch (Throwable $e) {
            Log::error('Agen Python gagal dijalankan', ['error' => $e->getMessage()]);
        }
    }

    public function restart(): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            ChildProcess::stop(self::ALIAS);
        } catch (Throwable $e) {
            Log::warning('Agen Python gagal dihentikan sebelum restart', ['error' => $e->getMessage()]);
        }
        $this->start();
    }

    /**
     * @return array<string, string>
     */
    private function env(): array
    {
        $llm = $this->settings->applyTo((array) config('services.llm', []));
        $senopati = (array) ($llm['senopati'] ?? []);
        $ollama = (array) ($llm['ollama'] ?? []);
        $dir = dirname($this->exe());

        return array_map('strval', [
            'AGENT_TOKEN' => $this->token(),
            'AGENT_PORT' => $this->port(),
            'AGENT_REGISTRY_PATH' => storage_path('app/agent_registry.sqlite'),
            'GMAIL_BACKEND' => 'gmail',
            'GMAIL_CREDENTIALS_FILE' => $dir . DIRECTORY_SEPARATOR . 'credentials.json',
            'LLM_BACKEND' => 'campus',
            'LLM_API_STYLE' => 'openai',
            'LLM_TOOL_MODE' => config('agent.llm_tool_mode', 'json'),
            'LLM_PROVIDERS' => implode(',', (array) ($llm['providers'] ?? [])),
            'LLM_SENOPATI_URL' => $senopati['base_url'] ?? '',
            'LLM_SENOPATI_KEY' => $senopati['api_key'] ?? '',
            'LLM_SENOPATI_MODEL' => $senopati['model'] ?? '',
            'LLM_OLLAMA_URL' => $ollama['base_url'] ?? '',
            'LLM_OLLAMA_MODEL' => $ollama['model'] ?? '',
            'PYTHONUTF8' => '1',
        ]);
    }
}
