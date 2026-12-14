<?php

namespace Tests\Feature;

use App\Enums\BatchStatus;
use App\Livewire\OnboardingChecklist;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentUnavailable;
use App\Services\Agent\FakeAgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class OnboardingChecklistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.llm.senopati' => ['base_url' => 'https://llm.kampus.test/v1', 'model' => 'qwen3:14b', 'api_key' => null],
            'services.llm.ollama' => ['base_url' => 'http://127.0.0.1:11434/v1', 'model' => 'qwen3:4b', 'api_key' => ''],
        ]);
    }

    /**
     * @param  list<string>  $models
     */
    private function fakeOllama(array $models): void
    {
        Http::fake(['127.0.0.1:11434/*' => Http::response(['models' => array_map(fn ($name) => ['name' => $name], $models)])]);
    }

    public function test_pengguna_baru_melihat_tiga_langkah_yang_belum_selesai(): void
    {
        $this->fakeOllama([]);
        $this->app->instance(AgentClient::class, new FakeAgentClient());

        Livewire::actingAs(User::factory()->create())->withoutLazyLoading()->test(OnboardingChecklist::class)
            ->assertSet('steps', ['gmail' => false, 'model' => false, 'batch' => false])
            ->assertSee('Langkah awal')
            ->assertSee('Hubungkan Gmail')
            ->assertSee('Siapkan model AI')
            ->assertSee('Proses email pertama');
    }

    public function test_model_siap_dengan_kunci_senopati(): void
    {
        $this->fakeOllama([]);
        config(['services.llm.senopati.api_key' => 'sk-uji']);
        $this->app->instance(AgentClient::class, new ConnectedGmailAgentClient());

        Livewire::actingAs(User::factory()->create())->withoutLazyLoading()->test(OnboardingChecklist::class)
            ->assertSet('steps', ['gmail' => true, 'model' => true, 'batch' => false]);
    }

    public function test_model_siap_dengan_model_ollama_terunduh(): void
    {
        $this->fakeOllama(['qwen3:4b']);
        $this->app->instance(AgentClient::class, new FakeAgentClient());

        Livewire::actingAs(User::factory()->create())->withoutLazyLoading()->test(OnboardingChecklist::class)
            ->assertSet('steps.model', true);
    }

    public function test_hilang_setelah_semua_selesai_dan_tidak_memeriksa_lagi(): void
    {
        config(['services.llm.senopati.api_key' => 'sk-uji']);
        $this->app->instance(AgentClient::class, new ConnectedGmailAgentClient());
        $user = User::factory()->create();
        $user->batches()->create(['agent_batch_id' => 'b_1', 'status' => BatchStatus::Done, 'filters' => ['max_results' => 1]]);

        Livewire::actingAs($user)->withoutLazyLoading()->test(OnboardingChecklist::class)
            ->assertSet('steps', null)
            ->assertDontSee('Langkah awal');
        $this->assertTrue(Cache::get(OnboardingChecklist::doneKey($user->id)));

        // Gmail diputus setelahnya: daftar tidak kembali.
        $this->app->instance(AgentClient::class, new FakeAgentClient());
        Livewire::actingAs($user)->withoutLazyLoading()->test(OnboardingChecklist::class)
            ->assertSet('steps', null);
    }

    public function test_agen_mati_dianggap_gmail_belum_terhubung(): void
    {
        $this->fakeOllama([]);
        $this->app->instance(AgentClient::class, new class () extends FakeAgentClient {
            public function getGmailStatus(int $userId): array
            {
                throw new AgentUnavailable('mati');
            }
        });

        Livewire::actingAs(User::factory()->create())->withoutLazyLoading()->test(OnboardingChecklist::class)
            ->assertSet('steps.gmail', false);
    }

    public function test_halaman_obrolan_memuat_daftar_langkah_awal(): void
    {
        $this->fakeOllama([]);
        $this->actingAs(User::factory()->create())->get(route('chat'))
            ->assertOk()
            ->assertSeeLivewire(OnboardingChecklist::class);
    }
}
