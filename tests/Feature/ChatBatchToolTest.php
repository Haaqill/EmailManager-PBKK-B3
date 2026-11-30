<?php

namespace Tests\Feature;

use App\Enums\BatchStatus;
use App\Livewire\BatchRun;
use App\Livewire\ChatAgent;
use App\Models\Batch;
use App\Models\BatchPlanItem;
use App\Models\ChatMessage;
use App\Models\ToolExecutionLog;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\BatchSyncService;
use App\Services\Agent\FakeAgentClient;
use App\Services\ChatAi\ChatTools;
use App\Services\Llm\LlmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

class ChatBatchToolTest extends TestCase
{
    use RefreshDatabase;

    private const SENOPATI = 'https://senopati.test/v1/chat/completions';

    private FakeAgentClient $agent;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'agent.driver' => 'fake',
            'agent.fake.step_seconds' => 2,
            'agent.max_threads' => 10,
            'services.llm.providers' => ['senopati'],
            'services.llm.senopati' => [
                'base_url' => 'https://senopati.test/v1',
                'model' => 'qwen3:14b',
                'api_key' => 'rahasia-uji',
            ],
        ]);
        $this->app->forgetInstance(LlmClient::class);
        $this->agent = new FakeAgentClient();
        $this->app->instance(AgentClient::class, $this->agent);
        Http::preventStrayRequests();
        RateLimiter::clear('chat-agent:1');
    }

    public function test_tool_call_memulai_batch_dan_menampilkan_kartu_review(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        Http::fake([self::SENOPATI => Http::response($this->toolCall('{"max_results":3}'))]);

        $component = $this->send('tolong proses 3 email terbaru');

        $batch = Batch::sole();
        $this->assertSame($user->id, $batch->user_id);
        $this->assertSame(['max_results' => 3], $batch->filters);

        $reply = ChatMessage::query()->where('role', 'assistant')->sole();
        $this->assertSame($batch->id, $reply->batch_id);
        $this->assertStringContainsString('3 email terbaru', $reply->content);
        $this->assertStringContainsString('Tidak ada yang dijalankan sebelum Anda menyetujuinya.', $reply->content);
        $this->assertSame('qwen3:14b', $reply->model);

        $log = ToolExecutionLog::sole();
        $this->assertSame([ChatTools::START_BATCH, 'success', 'call_1'], [$log->tool_name, $log->status, $log->tool_call_id]);
        $this->assertSame(['max_results' => 3], $log->arguments);
        $this->assertSame(['batch_id' => $batch->id], $log->result);
        $this->assertSame($reply->chat_session_id, $log->chat_session_id);

        $component->assertSeeLivewire(BatchRun::class)->assertSee('buka di halaman Proses email');

        Http::assertSent(function ($request) {
            $body = $request->data();

            return $body['tools'][0]['function']['name'] === ChatTools::START_BATCH
                && $body['tools'][0]['function']['parameters']['properties']['max_results']['maximum'] === 10
                && $body['messages'][0]['content'] === LlmClient::SYSTEM_PROMPT_WITH_TOOLS;
        });
    }

    public function test_teks_model_saat_tool_call_diganti_balasan_aplikasi(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([self::SENOPATI => Http::response($this->toolCall('{"max_results":2}', 'Sudah saya setujui dan jalankan semuanya.'))]);

        $this->send('proses 2 email');

        $reply = ChatMessage::query()->where('role', 'assistant')->sole();
        $this->assertStringNotContainsString('Sudah saya setujui', $reply->content);
        $this->assertStringContainsString('2 email terbaru', $reply->content);
    }

    public function test_argumen_terpecah_di_beberapa_potongan_stream_digabung(): void
    {
        $this->actingAs(User::factory()->create());
        $body = $this->chunk(['tool_calls' => [['index' => 0, 'id' => 'call_9', 'function' => ['name' => 'start_email_batch', 'arguments' => '{"max_']]]])
            . $this->chunk(['tool_calls' => [['index' => 0, 'function' => ['arguments' => 'results": 4}']]]])
            . "data: [DONE]\n\n";
        Http::fake([self::SENOPATI => Http::response($body)]);

        $this->send('proses 4 email');

        $this->assertSame(['max_results' => 4], Batch::sole()->filters);
    }

    public function test_tanpa_jumlah_memakai_bawaan(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([self::SENOPATI => Http::response($this->toolCall('{}'))]);

        $this->send('proses email saya');

        $this->assertSame(['max_results' => ChatTools::DEFAULT_COUNT], Batch::sole()->filters);
    }

    public function test_jumlah_di_luar_batas_ditolak_tanpa_memulai_batch(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([self::SENOPATI => Http::response($this->toolCall('{"max_results":50}'))]);

        $this->send('proses 50 email');

        $this->assertSame(0, Batch::count());
        $reply = ChatMessage::query()->where('role', 'assistant')->sole();
        $this->assertNull($reply->batch_id);
        $this->assertStringContainsString('Jumlah email harus 1 sampai 10', $reply->content);
        $log = ToolExecutionLog::sole();
        $this->assertSame(['failed', 'invalid_arguments'], [$log->status, $log->error_message]);
    }

    public function test_batch_aktif_menolak_batch_kedua(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $user->batches()->create(['agent_batch_id' => 'b_aktif', 'status' => BatchStatus::AwaitingReview]);
        Http::fake([self::SENOPATI => Http::response($this->toolCall('{"max_results":3}'))]);

        $this->send('proses 3 email');

        $this->assertSame(1, Batch::count());
        $this->assertStringContainsString(
            'Masih ada batch yang berjalan',
            ChatMessage::query()->where('role', 'assistant')->sole()->content,
        );
        $this->assertSame('batch_active', ToolExecutionLog::sole()->error_message);
    }

    public function test_tool_tidak_dikenal_tanpa_teks_menjadi_galat_dan_tidak_menyimpan_balasan(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([self::SENOPATI => Http::response($this->toolCall('{}', name: 'send_email'))]);

        $this->send('kirim email ke dosen')->assertSet('errorMessage', ChatAgent::ERROR_UNAVAILABLE);

        $this->assertSame(0, Batch::count());
        $this->assertSame(0, ChatMessage::query()->where('role', 'assistant')->count());
        $this->assertSame(0, ToolExecutionLog::count());
    }

    public function test_pertanyaan_biasa_tetap_jawaban_teks(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([self::SENOPATI => Http::response($this->chunk(['content' => 'Phishing adalah penipuan.']) . "data: [DONE]\n\n")]);

        $this->send('apa itu phishing?');

        $this->assertSame(0, Batch::count());
        $this->assertSame('Phishing adalah penipuan.', ChatMessage::query()->where('role', 'assistant')->sole()->content);
    }

    public function test_model_obrolan_tidak_pernah_menerima_subjek_email(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        Http::fake([self::SENOPATI => Http::sequence()
            ->push($this->toolCall('{"max_results":10}'))
            ->push($this->chunk(['content' => 'Baik.']) . "data: [DONE]\n\n")]);

        $component = $this->send('proses 10 email');
        $batch = Batch::sole();
        $this->travel(10)->seconds();
        app(BatchSyncService::class)->pull($this->agent, $batch);
        $subjects = BatchPlanItem::query()->where('batch_id', $batch->id)->pluck('subject')->filter()->all();
        $this->assertNotEmpty($subjects);

        $this->silently(fn () => $component->set('prompt', 'email mana yang paling penting?')->call('sendMessage'));

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);
        $sent = json_encode($recorded[1][0]->data());
        foreach ($subjects as $subject) {
            // Tanpa tanda kutip: subjek tidak boleh muncul di bagian mana pun dari pesan.
            $this->assertStringNotContainsString(substr(json_encode($subject), 1, -1), $sent);
        }
        $this->assertStringContainsString('10 email terbaru', $sent);
    }

    public function test_kartu_batch_tidak_bisa_dibuka_pengguna_lain(): void
    {
        $owner = User::factory()->create();
        $batch = $owner->batches()->create(['agent_batch_id' => 'b_milik', 'status' => BatchStatus::Queued]);

        $this->actingAs(User::factory()->create());
        Livewire::test(BatchRun::class, ['batchId' => $batch->id])->assertForbidden();
    }

    public function test_review_mengurutkan_keyakinan_rendah_dulu_dan_meringkas_jumlahnya(): void
    {
        $user = User::factory()->create();
        $id = $this->agent->startBatch($user->id, ['max_results' => 10]);
        $this->travel(10)->seconds();
        $batch = app(BatchSyncService::class)->sync($user->id, $this->agent->getBatch($user->id, $id));

        $items = $batch->items()->get();
        $levels = $items->map(fn (BatchPlanItem $i) => $i->review_data['confidence'] ?? null);
        $this->assertContains('rendah', $levels->all());

        $component = Livewire::actingAs($user)->test(BatchRun::class, ['batchId' => $batch->id]);
        $shown = $component->viewData('items')->map(fn (BatchPlanItem $i) => $i->review_data['confidence'] ?? null)->values()->all();
        $rank = ['rendah' => 0, null => 1, 'sedang' => 2, 'tinggi' => 3];
        $ranks = array_map(fn ($level) => $rank[$level ?? null], $shown);
        $sorted = $ranks;
        sort($sorted);
        $this->assertSame($sorted, $ranks);

        $check = $levels->filter(fn ($level) => $level !== 'tinggi')->count();
        $component->assertSee('Keyakinan model:')
            ->assertSee("{$check} perlu dicek")
            ->assertSee('Perlu dicek');
        $this->assertSame($check, $component->viewData('checkCount'));
    }

    private function send(string $prompt): mixed
    {
        return $this->silently(fn () => Livewire::test(ChatAgent::class)->set('prompt', $prompt)->call('sendMessage'));
    }

    private function toolCall(string $arguments, string $text = '', string $name = 'start_email_batch'): string
    {
        $body = $text !== '' ? $this->chunk(['content' => $text]) : '';

        return $body
            . $this->chunk(['tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function',
                'function' => ['name' => $name, 'arguments' => $arguments]]]])
            . "data: [DONE]\n\n";
    }

    /**
     * @param  array<string, mixed>  $delta
     */
    private function chunk(array $delta): string
    {
        return 'data: ' . json_encode(['model' => 'qwen3:14b', 'choices' => [['index' => 0, 'delta' => $delta]]]) . "\n\n";
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function silently(callable $callback): mixed
    {
        ob_start(fn () => '');

        try {
            return $callback();
        } finally {
            ob_end_clean();
        }
    }
}
