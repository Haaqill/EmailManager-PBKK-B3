<?php

namespace Tests\Feature;

use App\Enums\BatchStatus;
use App\Livewire\BatchRun;
use App\Livewire\GmailConnection;
use App\Models\Batch;
use App\Models\BatchPlanItem;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\BatchStarter;
use App\Services\Agent\FakeAgentClient;
use App\Services\Agent\HttpAgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Native\Desktop\Facades\Shell;
use Tests\TestCase;

/**
 * Laporan memberi tanda "belum terkirim" pada draf dan tombol "Buka di Gmail" yang membuka thread
 * di akun Gmail yang terhubung; di aplikasi desktop tautan dibuka di browser, bukan jendela AGIM.
 */
class GmailLinkTest extends TestCase
{
    use RefreshDatabase;

    private const THREAD = '18c2f0a9b7d4e611';

    public function test_status_gmail_membawa_alamat_hanya_bila_terhubung_dan_valid(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['status' => 'connected', 'email' => 'mahasiswa@gmail.test'])
            ->push(['status' => 'connected', 'email' => 'bukan email'])
            ->push(['status' => 'expired', 'email' => 'mahasiswa@gmail.test'])]);
        $agent = new HttpAgentClient(app(HttpFactory::class), 'http://127.0.0.1:8765', str_repeat('t', 32), 10);

        $this->assertSame(['status' => 'connected', 'email' => 'mahasiswa@gmail.test'], $agent->getGmailStatus(1));
        $this->assertSame(['status' => 'connected'], $agent->getGmailStatus(1));
        $this->assertSame(['status' => 'expired'], $agent->getGmailStatus(1));
    }

    public function test_batch_mencatat_akun_gmail_saat_dimulai(): void
    {
        Queue::fake();
        $this->app->instance(AgentClient::class, new ConnectedGmailAgentClient());
        $user = User::factory()->create();

        $result = app(BatchStarter::class)->start($user, 3);

        $this->assertSame('mahasiswa@gmail.test', $result->batch->gmail_account);
    }

    public function test_laporan_menandai_draf_belum_terkirim_dan_menaut_ke_thread_gmail(): void
    {
        $user = User::factory()->create();
        $batch = $this->doneBatch($user, 'mahasiswa@gmail.test', [
            ['item_id' => 'i_01', 'thread_id' => self::THREAD, 'action' => 'draft_reply', 'applied' => ['labels' => ['AGIM/Akademik'], 'archived' => false, 'draft_id' => 'r-1']],
            ['item_id' => 'i_02', 'thread_id' => 'abc123', 'action' => 'label_only', 'applied' => ['labels' => ['AGIM/Promosi'], 'archived' => false]],
        ]);

        $html = $this->actingAs($user)->get(route('batch.show', $batch))->assertOk()
            ->assertSee('Draf tersimpan, belum terkirim. Periksa dan kirim dari Gmail.')
            ->getContent();

        $this->assertSame(1, substr_count($html, 'data-draf-belum-terkirim'));
        $this->assertStringContainsString(
            e('https://mail.google.com/mail/?authuser=mahasiswa%40gmail.test#all/' . self::THREAD),
            $html,
        );
        $this->assertStringContainsString(e('https://mail.google.com/mail/?authuser=mahasiswa%40gmail.test#all/abc123'), $html);
        $this->assertStringNotContainsString('wire:click.prevent="openInGmail', $html);
    }

    public function test_tanpa_aksi_berhasil_atau_thread_bukan_gmail_tidak_ada_tautan(): void
    {
        $user = User::factory()->create();
        $batch = $this->doneBatch($user, null, [
            ['item_id' => 'i_01', 'thread_id' => 'demo-thread-01', 'action' => 'archive', 'applied' => ['labels' => [], 'archived' => true]],
            ['item_id' => 'i_02', 'thread_id' => self::THREAD, 'action' => 'archive', 'result_status' => 'rejected', 'applied' => null],
        ]);

        $html = $this->actingAs($user)->get(route('batch.show', $batch))->assertOk()->getContent();

        $this->assertStringNotContainsString('mail.google.com', $html);
    }

    public function test_tanpa_alamat_tautan_tetap_ada_tanpa_authuser(): void
    {
        $user = User::factory()->create();
        $batch = $this->doneBatch($user, null, [
            ['item_id' => 'i_01', 'thread_id' => self::THREAD, 'action' => 'archive', 'applied' => ['labels' => [], 'archived' => true]],
        ]);

        $this->actingAs($user)->get(route('batch.show', $batch))->assertOk()
            ->assertSee(e('https://mail.google.com/mail/#all/' . self::THREAD), false);
    }

    public function test_aplikasi_desktop_membuka_thread_di_browser(): void
    {
        $shell = Shell::fake();
        config(['nativephp-internal.running' => true]);
        $user = User::factory()->create();
        $batch = $this->doneBatch($user, 'mahasiswa@gmail.test', [
            ['item_id' => 'i_01', 'thread_id' => self::THREAD, 'action' => 'archive', 'applied' => ['labels' => [], 'archived' => true]],
        ]);

        Livewire::actingAs($user)->test(BatchRun::class, ['batchId' => $batch->id])
            ->assertSeeHtml('wire:click.prevent="openInGmail(\'i_01\')"')
            ->call('openInGmail', 'i_01');

        $shell->assertOpenedExternal('https://mail.google.com/mail/?authuser=mahasiswa%40gmail.test#all/' . self::THREAD);
    }

    public function test_batch_milik_orang_lain_tidak_bisa_dibuka_lewat_aksi(): void
    {
        Shell::fake();
        $owner = User::factory()->create();
        $batch = $this->doneBatch($owner, null, [
            ['item_id' => 'i_01', 'thread_id' => self::THREAD, 'action' => 'archive', 'applied' => ['labels' => [], 'archived' => true]],
        ]);

        Livewire::actingAs(User::factory()->create())->test(BatchRun::class, ['batchId' => $batch->id])
            ->assertForbidden();
    }

    public function test_aplikasi_desktop_membuka_login_google_di_browser(): void
    {
        $shell = Shell::fake();
        config(['nativephp-internal.running' => true]);
        $this->app->instance(AgentClient::class, new FakeAgentClient());

        Livewire::actingAs(User::factory()->create())->test(GmailConnection::class)
            ->call('connect');

        $shell->assertOpenedExternal('https://gmail-auth.invalid/authorize');
    }

    public function test_browser_biasa_tidak_memanggil_shell(): void
    {
        $shell = Shell::fake();
        $this->app->instance(AgentClient::class, new FakeAgentClient());

        Livewire::actingAs(User::factory()->create())->test(GmailConnection::class)
            ->call('connect')
            ->assertSee('Buka halaman login Google');

        $this->assertSame([], $shell->openExternalCalls);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function doneBatch(User $user, ?string $account, array $items): Batch
    {
        $batch = $user->batches()->create([
            'agent_batch_id' => 'b_' . uniqid(),
            'status' => BatchStatus::Done,
            'plan_version' => 1,
            'filters' => ['max_results' => count($items)],
            'gmail_account' => $account,
            'finished_at' => now(),
        ]);
        foreach ($items as $item) {
            BatchPlanItem::query()->create([
                'batch_id' => $batch->id,
                'subject' => 'Subjek ' . $item['item_id'],
                'from_name' => 'Pengirim',
                'category' => 'akademik',
                'priority' => 'normal',
                'decision' => 'approve',
                'result_status' => 'ok',
                ...$item,
            ]);
        }

        return $batch;
    }
}
