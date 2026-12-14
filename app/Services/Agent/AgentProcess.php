<?php

namespace App\Services\Agent;

use App\Models\AppSetting;
use App\Services\Llm\LlmSettings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Sleep;
use Native\Desktop\Facades\ChildProcess;

/**
 * Agen Python beku (PyInstaller) di aplikasi desktop: lokasi, token, environment, dan
 * menyalakan/memulai ulang lewat ChildProcess NativePHP.
 *
 * Hanya aktif bila aplikasi berjalan di NativePHP dan extras/agim-agent ada; di `composer run dev`
 * agen tetap dijalankan dari gmail-agent/.venv seperti biasa (routes/console.php).
 * Kunci LLM hanya dikirim ke proses agen lewat environment, tidak pernah ditulis ke file atau log.
 */
class AgentProcess
{
    public const ALIAS = 'agim-agent';

    public const TOKEN_SETTING = 'agent.token';

    /** Batas tunggu proses lama berhenti sebelum dinyalakan lagi (50 × 100 ms). */
    private const STOP_POLLS = 50;

    public function __construct(private readonly LlmSettings $llm)
    {
    }

    /** Path agim-agent(.exe) bila agen beku ikut terpasang, selain itu null. */
    public function executable(): ?string
    {
        $dir = config('agent.desktop.dir');
        if (! is_string($dir) || $dir === '') {
            return null;
        }

        $exe = $dir . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'agim-agent.exe' : 'agim-agent');

        return is_file($exe) ? $exe : null;
    }

    /** Berjalan sebagai aplikasi desktop dengan agen beku: Laravel memakai agen ini. */
    public function bundled(): bool
    {
        return (bool) config('nativephp-internal.running') && $this->executable() !== null;
    }

    public function url(): string
    {
        return 'http://127.0.0.1:' . (int) config('agent.desktop.port', 8766);
    }

    /** Token Laravel ↔ agen, dibuat sekali per komputer dan disimpan terenkripsi. */
    public function token(): string
    {
        try {
            $stored = AppSetting::query()->where('key', self::TOKEN_SETTING)->first()?->value;
        } catch (DecryptException) {
            // Kunci instalasi hilang: token lama tak terbaca, buat yang baru (agen ikut dinyalakan ulang).
            $stored = null;
        }
        if (is_string($stored) && strlen($stored) >= 32) {
            return $stored;
        }

        $token = bin2hex(random_bytes(32));
        try {
            AppSetting::query()->updateOrCreate(['key' => self::TOKEN_SETTING], ['value' => $token]);
        } catch (UniqueConstraintViolationException) {
            // Permintaan lain membuatnya bersamaan; pakai yang sudah tersimpan.
            return (string) AppSetting::query()->where('key', self::TOKEN_SETTING)->value('value');
        }

        return $token;
    }

    /**
     * Environment proses agen. Senopati hanya diikutkan bila alamat, model, dan kuncinya
     * lengkap (agen menolak provider yang tidak lengkap); Ollama selalu ada sebagai cadangan.
     *
     * @return array<string, string>
     */
    public function environment(): array
    {
        $llm = $this->llm->applyTo((array) config('services.llm', []));
        $senopati = (array) ($llm['senopati'] ?? []);
        $ollama = (array) ($llm['ollama'] ?? []);

        $senopatiReady = filled($senopati['base_url'] ?? null) && filled($senopati['model'] ?? null)
            && filled($senopati['api_key'] ?? null);
        $providers = array_values(array_filter(
            (array) ($llm['providers'] ?? []),
            fn ($name) => $name === 'ollama' || ($name === 'senopati' && $senopatiReady),
        ));
        if (! in_array('ollama', $providers, true)) {
            $providers[] = 'ollama';
        }

        $env = [
            'AGENT_TOKEN' => $this->token(),
            'AGENT_PORT' => (string) (int) config('agent.desktop.port', 8766),
            'AGENT_REGISTRY_PATH' => storage_path('app' . DIRECTORY_SEPARATOR . 'agent_registry.sqlite'),
            'GMAIL_BACKEND' => 'gmail',
            'GMAIL_CLIENT_SECRET_FILE' => dirname((string) $this->executable()) . DIRECTORY_SEPARATOR . 'credentials.json',
            'LLM_BACKEND' => 'campus',
            'LLM_API_STYLE' => 'openai',
            'LLM_TOOL_MODE' => 'native',
            'LLM_PROVIDERS' => implode(',', $providers),
            'LLM_OLLAMA_URL' => (string) ($ollama['base_url'] ?? 'http://127.0.0.1:11434/v1'),
            'LLM_OLLAMA_MODEL' => (string) ($ollama['model'] ?? 'qwen3:4b'),
            'PYTHONUTF8' => '1',
        ];
        if ($senopatiReady) {
            $env['LLM_SENOPATI_URL'] = (string) $senopati['base_url'];
            $env['LLM_SENOPATI_MODEL'] = (string) $senopati['model'];
            $env['LLM_SENOPATI_KEY'] = (string) $senopati['api_key'];
        }

        return $env;
    }

    public function start(): void
    {
        $exe = $this->executable();
        if ($exe === null) {
            return;
        }

        ChildProcess::start([$exe], self::ALIAS, dirname($exe), $this->environment(), true);
    }

    /**
     * Matikan lalu nyalakan dengan environment baru (mis. kunci Senopati berubah).
     * ChildProcess::restart() tidak dipakai karena memakai ulang environment lama.
     */
    public function restart(): void
    {
        if (! $this->bundled()) {
            return;
        }

        ChildProcess::stop(self::ALIAS);
        for ($i = 0; $i < self::STOP_POLLS && ChildProcess::get(self::ALIAS) !== null; $i++) {
            Sleep::for(100)->milliseconds();
        }
        $this->start();
    }
}
