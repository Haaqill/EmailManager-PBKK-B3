<?php

namespace Tests\Feature;

use App\Events\LlmKeyChanged;
use App\Jobs\PullOllamaModel;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentProcess;
use App\Services\Agent\HttpAgentClient;
use App\Services\Llm\LlmSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use Native\Desktop\Facades\ChildProcess;
use Tests\TestCase;

class AgentProcessTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = storage_path('framework/testing/agim-agent-' . uniqid());
        File::ensureDirectoryExists($this->dir);
        $exe = PHP_OS_FAMILY === 'Windows' ? 'agim-agent.exe' : 'agim-agent';
        File::put($this->dir . DIRECTORY_SEPARATOR . $exe, '');

        config([
            'agent.desktop.dir' => $this->dir,
            'agent.desktop.port' => 8766,
            'nativephp-internal.running' => true,
            'services.llm.providers' => ['senopati', 'ollama'],
            'services.llm.senopati' => ['base_url' => 'https://llm.kampus.test/v1', 'model' => 'qwen3:14b', 'api_key' => null],
            'services.llm.ollama' => ['base_url' => 'http://127.0.0.1:11434/v1', 'model' => 'qwen3:4b', 'api_key' => ''],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function test_tanpa_agen_beku_tidak_dianggap_desktop(): void
    {
        config(['agent.desktop.dir' => null]);
        $this->assertFalse(app(AgentProcess::class)->bundled());

        config(['agent.desktop.dir' => $this->dir, 'nativephp-internal.running' => false]);
        $this->assertFalse(app(AgentProcess::class)->bundled());
    }

    public function test_desktop_memakai_agen_beku_dengan_token_tetap(): void
    {
        $agent = app(AgentProcess::class);
        $this->assertTrue($agent->bundled());

        $token = $agent->token();
        $this->assertSame(64, strlen($token));
        $this->assertSame($token, app(AgentProcess::class)->token());
        $this->assertInstanceOf(HttpAgentClient::class, app(AgentClient::class));
    }

    public function test_environment_tanpa_kunci_hanya_ollama(): void
    {
        $env = app(AgentProcess::class)->environment();

        $this->assertSame('ollama', $env['LLM_PROVIDERS']);
        $this->assertArrayNotHasKey('LLM_SENOPATI_KEY', $env);
        $this->assertSame('qwen3:4b', $env['LLM_OLLAMA_MODEL']);
        $this->assertSame('8766', $env['AGENT_PORT']);
        $this->assertSame('gmail', $env['GMAIL_BACKEND']);
        $this->assertSame($this->dir . DIRECTORY_SEPARATOR . 'credentials.json', $env['GMAIL_CLIENT_SECRET_FILE']);
    }

    public function test_environment_memakai_kunci_dari_pengaturan(): void
    {
        Event::fake([LlmKeyChanged::class]);
        app(LlmSettings::class)->setSenopatiKey('kunci-dari-form-123');

        $env = app(AgentProcess::class)->environment();

        $this->assertSame('senopati,ollama', $env['LLM_PROVIDERS']);
        $this->assertSame('kunci-dari-form-123', $env['LLM_SENOPATI_KEY']);
        $this->assertSame('https://llm.kampus.test/v1', $env['LLM_SENOPATI_URL']);
    }

    public function test_start_menyalakan_agen_persisten(): void
    {
        ChildProcess::fake();

        app(AgentProcess::class)->start();

        ChildProcess::assertStarted(fn ($cmd, $alias, $cwd, $env, $persistent) => $alias === AgentProcess::ALIAS
            && $cwd === $this->dir
            && $persistent === true
            && is_array($env) && strlen($env['AGENT_TOKEN']) === 64);
    }

    public function test_kunci_berubah_memulai_ulang_agen_dengan_kunci_baru(): void
    {
        Sleep::fake();
        $fake = ChildProcess::fake();

        app(LlmSettings::class)->setSenopatiKey('kunci-baru-456');

        ChildProcess::assertStop(AgentProcess::ALIAS);
        ChildProcess::assertStarted(fn ($cmd, $alias, $cwd, $env, $persistent) => $alias === AgentProcess::ALIAS
            && ($env['LLM_SENOPATI_KEY'] ?? null) === 'kunci-baru-456');
        $this->assertCount(1, $fake->starts);
    }

    public function test_di_luar_desktop_kunci_berubah_tidak_menyentuh_proses(): void
    {
        config(['nativephp-internal.running' => false]);
        $fake = ChildProcess::fake();

        app(LlmSettings::class)->setSenopatiKey('kunci-lain');

        $this->assertSame([], $fake->stops);
        $this->assertSame([], $fake->starts);
    }

    public function test_unduhan_model_memakai_antrean_sendiri(): void
    {
        $this->assertSame(PullOllamaModel::QUEUE, (new PullOllamaModel())->queue);
        $this->assertSame(['downloads'], config('nativephp.queue_workers.downloads.queues'));
    }
}
