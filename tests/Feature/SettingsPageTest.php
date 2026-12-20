<?php

namespace Tests\Feature;

use App\Enums\BatchStatus;
use App\Events\LlmKeyChanged;
use App\Jobs\PullOllamaModel;
use App\Livewire\BatchIndex;
use App\Livewire\GmailConnection;
use App\Livewire\LlmStatus;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentUnavailable;
use App\Services\Agent\FakeAgentClient;
use App\Services\Llm\LlmClient;
use App\Services\Llm\LlmSettings;
use App\Services\Llm\OllamaModels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** Agen yang tidak bisa dihubungi untuk semua operasi Gmail dan batch. */
class UnreachableAgentClient extends FakeAgentClient
{
    public function __construct(private readonly ?string $agentCode = null)
    {
    }

    public function getGmailStatus(int $userId): array
    {
        throw new AgentUnavailable('mati', agentCode: $this->agentCode);
    }

    public function startGmailLogin(int $userId, ?string $loginHint = null): array
    {
        throw new AgentUnavailable('mati', agentCode: $this->agentCode);
    }

    public function disconnectGmail(int $userId): array
    {
        throw new AgentUnavailable('mati', agentCode: $this->agentCode);
    }

    public function startBatch(int $userId, array $filters): string
    {
        throw new AgentUnavailable('ditolak', agentCode: $this->agentCode);
    }
}

class SettingsPageTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'kunci-rahasia-uji-123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent.driver' => 'fake']);
        config(['services.llm' => [
            'providers' => ['senopati', 'ollama'],
            'senopati' => ['base_url' => 'https://llm.kampus.test/v1', 'model' => 'qwen3:14b', 'api_key' => self::KEY],
            'ollama' => ['base_url' => 'http://127.0.0.1:11434/v1', 'model' => 'qwen3:4b', 'api_key' => ''],
            'timeout' => 60,
            'max_tokens' => 1024,
        ]]);
    }

    // ------------------------------------------------------------- halaman

    public function test_tamu_diarahkan_ke_login(): void
    {
        $this->get(route('pengaturan'))->assertRedirect(route('login'));
    }

    public function test_halaman_tampil_dengan_tautan_nav_aktif(): void
    {
        $html = $this->actingAs(User::factory()->create())->get(route('pengaturan'))
            ->assertOk()
            ->assertSee('Akun Gmail')
            ->assertSee('Model AI')
            ->assertSee('Mode demo:')
            ->getContent();

        $this->assertMatchesRegularExpression('/<a\b[^>]*aria-current="page"[^>]*>\s*Pengaturan\s*<\/a>/', $html);
    }

    public function test_halaman_tidak_memanggil_jaringan_llm_dan_tidak_menampilkan_kunci(): void
    {
        Http::fake();

        $this->actingAs(User::factory()->create())->get(route('pengaturan'))
            ->assertOk()
            ->assertSee('qwen3:14b')
            ->assertSee('kunci API terisi')
            ->assertDontSee(self::KEY);

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------- Gmail

    public function test_status_awal_belum_terhubung(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(GmailConnection::class)
            ->assertSet('status', 'not_connected')
            ->assertSee('Hubungkan Gmail')
            ->assertDontSee('wire:poll', false);
    }

    public function test_hubungkan_menunggu_lalu_terhubung(): void
    {
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(GmailConnection::class)
            ->call('connect')
            ->assertSet('authUrl', 'https://gmail-auth.invalid/authorize')
            ->assertSee('Buka halaman login Google')
            ->assertSee('wire:poll.2s="refreshStatus"', false);

        $this->travel(5)->seconds();

        $component->call('refreshStatus')
            ->assertSet('status', 'connected')
            ->assertSet('waitingUntil', null)
            ->assertSet('authUrl', null)
            ->assertDontSee('wire:poll', false)
            ->assertDontSee('Hubungkan Gmail');
    }

    public function test_menunggu_berhenti_setelah_batas_waktu(): void
    {
        $this->actingAs(User::factory()->create());
        $this->app->instance(AgentClient::class, new class () extends FakeAgentClient {
            public function getGmailStatus(int $userId): array
            {
                return ['status' => 'not_connected'];
            }
        });

        $component = Livewire::test(GmailConnection::class)->call('connect');
        $this->travel(GmailConnection::WAIT_SECONDS + 1)->seconds();

        $component->call('refreshStatus')
            ->assertSet('status', 'not_connected')
            ->assertSet('waitingUntil', null)
            ->assertSee('Hubungkan Gmail');
    }

    public function test_status_gmail_per_pengguna(): void
    {
        $alice = User::factory()->create();
        $this->actingAs($alice);
        Livewire::test(GmailConnection::class)->call('connect');
        $this->travel(5)->seconds();

        $this->actingAs(User::factory()->create());
        Livewire::test(GmailConnection::class)->assertSet('status', 'not_connected');

        $this->actingAs($alice);
        Livewire::test(GmailConnection::class)->assertSet('status', 'connected');
    }

    public function test_agen_tidak_bisa_dihubungi_menampilkan_pesan(): void
    {
        $this->actingAs(User::factory()->create());
        $this->app->instance(AgentClient::class, new UnreachableAgentClient());

        Livewire::test(GmailConnection::class)
            ->assertSet('status', null)
            ->assertSee('Agen sedang tidak bisa dihubungi')
            ->call('connect')
            ->assertSet('waitingUntil', null)
            ->assertSet('authUrl', null);
    }

    public function test_hubungkan_dibatasi_frekuensinya(): void
    {
        $this->actingAs(User::factory()->create());
        $component = Livewire::test(GmailConnection::class);

        for ($i = 0; $i < GmailConnection::RATE_LIMIT; $i++) {
            $component->call('connect');
        }

        $component->set('authUrl', null)->call('connect')
            ->assertSet('authUrl', null)
            ->assertSee('Terlalu sering mencoba');
    }

    public function test_hubungkan_menyarankan_email_akun_ke_google(): void
    {
        $user = User::factory()->create(['email' => 'andi@example.test']);
        $this->actingAs($user);
        $agent = new class () extends FakeAgentClient {
            public array $hints = [];

            public function startGmailLogin(int $userId, ?string $loginHint = null): array
            {
                $this->hints[] = $loginHint;

                return parent::startGmailLogin($userId, $loginHint);
            }
        };
        $this->app->instance(AgentClient::class, $agent);

        Livewire::test(GmailConnection::class)
            ->assertSee('andi@example.test')
            ->call('connect');

        $this->assertSame(['andi@example.test'], $agent->hints);
    }

    public function test_putuskan_gmail(): void
    {
        $this->actingAs(User::factory()->create());
        $component = Livewire::test(GmailConnection::class)
            ->assertDontSee('Putuskan Gmail')
            ->call('connect');
        $this->travel(5)->seconds();

        $component->call('refreshStatus')
            ->assertSet('status', 'connected')
            ->assertSee('Putuskan Gmail')
            ->call('disconnect')
            ->assertSet('status', 'not_connected')
            ->assertSet('errorMessage', null)
            ->assertSee('Hubungkan Gmail')
            ->assertDontSee('Putuskan Gmail');

        // Status dari agen juga sudah terputus, bukan hanya di komponen.
        Livewire::test(GmailConnection::class)->assertSet('status', 'not_connected');
    }

    public function test_putuskan_gmail_ditolak_selama_proses_email_aktif(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $component = Livewire::test(GmailConnection::class)->call('connect');
        $this->travel(5)->seconds();
        $component->call('refreshStatus')->assertSet('status', 'connected');
        $batch = $user->batches()->create(['agent_batch_id' => 'b_aktif', 'status' => BatchStatus::AwaitingReview]);

        $component->call('disconnect')
            ->assertSet('status', 'connected')
            ->assertSee("Proses email #{$batch->id} belum selesai");
    }

    public function test_putuskan_gmail_saat_agen_mati(): void
    {
        $this->actingAs(User::factory()->create());
        $this->app->instance(AgentClient::class, new UnreachableAgentClient());

        Livewire::test(GmailConnection::class)
            ->set('status', 'connected')
            ->call('disconnect')
            ->assertSet('status', 'connected')
            ->assertSee('Gmail belum bisa diputus');
    }

    // ------------------------------------------------------------- LLM

    public function test_periksa_koneksi_per_provider(): void
    {
        Http::fake([
            'llm.kampus.test/*' => Http::response(['data' => []], 200),
            '127.0.0.1:11434/*' => fn () => throw new ConnectionException('mati'),
        ]);
        $this->actingAs(User::factory()->create());

        Livewire::test(LlmStatus::class)
            ->assertSee('Belum diperiksa')
            ->call('check')
            ->assertSet('results.senopati.reason', 'ok')
            ->assertSet('results.ollama.reason', 'koneksi_gagal')
            ->assertSee('Terhubung')
            ->assertSee('Tidak bisa dihubungi')
            ->assertDontSee(self::KEY);

        Http::assertSent(fn ($request) => $request->url() === 'https://llm.kampus.test/v1/models'
            && $request->hasHeader('Authorization', 'Bearer ' . self::KEY)
            && $request->method() === 'GET');
    }

    public function test_hasil_periksa_koneksi_bertahan_saat_halaman_dibuka_ulang(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 200)]);
        $this->actingAs(User::factory()->create());

        Livewire::test(LlmStatus::class)->call('check');

        Livewire::test(LlmStatus::class)
            ->assertSet('results.senopati.reason', 'ok')
            ->assertSet('results.ollama.reason', 'ok')
            ->assertDontSee('Belum diperiksa')
            ->assertSee('Diperiksa pukul');
    }

    public function test_hasil_periksa_koneksi_tidak_dibagi_antar_pengguna(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 200)]);
        $this->actingAs(User::factory()->create());
        Livewire::test(LlmStatus::class)->call('check');

        $this->actingAs(User::factory()->create());
        Livewire::test(LlmStatus::class)->assertSet('results', [])->assertSee('Belum diperiksa');
    }

    public function test_ollama_diperiksa_tanpa_kunci(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 200)]);
        $this->actingAs(User::factory()->create());

        Livewire::test(LlmStatus::class)->call('check')
            ->assertSet('results.ollama.reason', 'ok');

        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:11434/v1/models'
            && ! $request->hasHeader('Authorization'));
    }

    public function test_kunci_ditolak_dan_kunci_kosong(): void
    {
        Http::fake(['llm.kampus.test/*' => Http::response([], 401)]);
        $this->actingAs(User::factory()->create());

        Livewire::test(LlmStatus::class)->call('check')
            ->assertSet('results.senopati.reason', 'kunci_ditolak')
            ->assertSee('Kunci API ditolak');

        config(['services.llm.senopati.api_key' => '']);
        Http::fake();
        Livewire::test(LlmStatus::class)->call('check')
            ->assertSet('results.senopati.reason', 'kunci_kosong');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'llm.kampus.test'));
    }

    // ------------------------------------------------------------- kunci dan Ollama

    public function test_kunci_senopati_disimpan_terenkripsi_dan_dipakai_obrolan(): void
    {
        Event::fake([LlmKeyChanged::class]);
        Http::fake(['llm.kampus.test/*' => Http::response(['data' => []], 200), '*' => Http::response([], 500)]);
        $this->actingAs(User::factory()->create());

        Livewire::test(LlmStatus::class)
            ->set('senopatiKey', '  kunci-dari-form-789  ')
            ->call('saveKey')
            ->assertSet('senopatiKey', '')
            ->assertSee('Kunci Senopati disimpan')
            ->assertSee('dari Pengaturan')
            ->assertDontSee('kunci-dari-form-789');

        Event::assertDispatchedTimes(LlmKeyChanged::class, 1);
        $this->assertSame('kunci-dari-form-789', app(LlmSettings::class)->senopatiKey());
        $raw = DB::table('app_settings')->value('value');
        $this->assertStringNotContainsString('kunci-dari-form-789', (string) $raw);

        // LlmClient dan pemeriksaan koneksi memakai kunci tersimpan, bukan .env.
        $this->app->forgetInstance(LlmClient::class);
        Livewire::test(LlmStatus::class)->call('check')->assertSet('results.senopati.reason', 'ok');
        Http::assertSent(fn ($request) => $request->url() === 'https://llm.kampus.test/v1/models'
            && $request->hasHeader('Authorization', 'Bearer kunci-dari-form-789'));
    }

    public function test_kunci_tidak_valid_ditolak_dan_bisa_dihapus(): void
    {
        Event::fake([LlmKeyChanged::class]);
        $this->actingAs(User::factory()->create());

        Livewire::test(LlmStatus::class)
            ->set('senopatiKey', "dua\nbaris")
            ->call('saveKey')
            ->assertHasErrors('senopatiKey');
        $this->assertNull(app(LlmSettings::class)->senopatiKey());

        app(LlmSettings::class)->setSenopatiKey('kunci-lama');
        Livewire::test(LlmStatus::class)
            ->assertSee('Hapus kunci tersimpan')
            ->call('forgetKey')
            ->assertSee('dari .env');
        $this->assertNull(app(LlmSettings::class)->senopatiKey());
        // Tanpa kunci tersimpan, nilai .env kembali dipakai.
        $this->assertSame(self::KEY, app(LlmSettings::class)->applyTo(config('services.llm'))['senopati']['api_key']);
        Event::assertDispatchedTimes(LlmKeyChanged::class, 2);
    }

    public function test_status_model_ollama_dan_tombol_unduh(): void
    {
        Queue::fake();
        Http::fake([
            '127.0.0.1:11434/api/tags' => Http::response(['models' => [['name' => 'qwen2.5:1.5b']]]),
            '*' => Http::response(['data' => []], 200),
        ]);
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(LlmStatus::class)
            ->call('check')
            ->assertSet('ollama', ['reachable' => true, 'installed' => false])
            ->assertSee('Model qwen3:4b belum terpasang')
            ->call('pullModel')
            ->assertSee('Mengunduh model qwen3:4b');

        Queue::assertPushed(PullOllamaModel::class);
        $component->assertSeeHtml('wire:poll.3s="refreshPull"');
    }

    public function test_ollama_tidak_terdeteksi_menautkan_unduhan(): void
    {
        Http::fake(['127.0.0.1:11434/*' => fn () => throw new ConnectionException('mati'), '*' => Http::response([], 200)]);
        $this->actingAs(User::factory()->create());

        Livewire::test(LlmStatus::class)->call('check')
            ->assertSee('Ollama tidak terdeteksi')
            ->assertSee('https://ollama.com/download')
            ->assertDontSee('Unduh model qwen3:4b');
    }

    public function test_job_unduh_model_mencatat_kemajuan(): void
    {
        $lines = implode("\n", [
            json_encode(['status' => 'pulling manifest']),
            json_encode(['status' => 'downloading', 'total' => 200, 'completed' => 50]),
            json_encode(['status' => 'downloading', 'total' => 200, 'completed' => 200]),
            json_encode(['status' => 'success']),
        ]) . "\n";
        Http::fake(['127.0.0.1:11434/api/pull' => Http::response($lines)]);
        $ollama = app(OllamaModels::class);

        (new PullOllamaModel())->handle($ollama);

        $this->assertSame(['state' => 'done', 'percent' => 100], $ollama->progress());
        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:11434/api/pull'
            && $request['model'] === 'qwen3:4b');

        Http::fake(['127.0.0.1:11434/api/pull' => Http::response(json_encode(['error' => 'tidak ada']) . "\n")]);
        (new PullOllamaModel())->handle(app(OllamaModels::class));
        $this->assertSame('failed', app(OllamaModels::class)->progress()['state']);
    }

    public function test_unduhan_terhenti_bisa_diulang(): void
    {
        Queue::fake();
        Http::fake([
            '127.0.0.1:11434/api/tags' => Http::response(['models' => []]),
            '*' => Http::response(['data' => []], 200),
        ]);
        $this->actingAs(User::factory()->create());
        $ollama = app(OllamaModels::class);
        $ollama->setProgress('pulling', 0);

        // Job hilang (mis. pekerja antrean dimatikan): status tidak diperbarui lagi.
        $this->travel(OllamaModels::STALL_SECONDS + 1)->seconds();
        $this->assertSame('failed', $ollama->progress()['state']);

        Livewire::test(LlmStatus::class)
            ->call('check')
            ->assertSee('Unduhan sebelumnya gagal')
            ->call('pullModel')
            ->assertSee('Mengunduh model qwen3:4b');
        Queue::assertPushed(PullOllamaModel::class);
    }

    // ------------------------------------------------------------- batch

    public function test_mulai_batch_tanpa_gmail_menautkan_ke_pengaturan(): void
    {
        $this->actingAs(User::factory()->create());
        $this->app->instance(AgentClient::class, new UnreachableAgentClient('gmail_not_connected'));

        Livewire::test(BatchIndex::class)
            ->call('start')
            ->assertSet('errorCode', 'gmail_not_connected')
            ->assertSee('Gmail belum terhubung')
            ->assertSee(route('pengaturan'));
    }

    public function test_galat_lain_tidak_menautkan_ke_pengaturan(): void
    {
        $this->actingAs(User::factory()->create());
        $this->app->instance(AgentClient::class, new UnreachableAgentClient());

        Livewire::test(BatchIndex::class)
            ->call('start')
            ->assertSet('errorCode', 'agent_unavailable')
            ->assertDontSee('Buka Pengaturan');
    }
}
