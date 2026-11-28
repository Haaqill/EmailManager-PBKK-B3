<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ChatHistoryDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function sessionWithMessage(User $user, string $title = 'Tugas 3'): ChatSession
    {
        $session = ChatSession::factory()->for($user)->create(['mode' => 'chat', 'title' => $title]);
        $session->messages()->create(['role' => 'user', 'content' => 'Halo']);

        return $session;
    }

    public function test_hapus_memindahkan_ke_baru_dihapus_dengan_pesan_flash(): void
    {
        $user = User::factory()->create();
        $session = $this->sessionWithMessage($user, 'Rencana skripsi');

        $this->actingAs($user)
            ->delete(route('riwayat.destroy', $session))
            ->assertRedirect(route('riwayat.index'))
            ->assertSessionHas('status');

        $this->assertSoftDeleted($session);
        $this->assertSame(1, ChatMessage::count());

        $this->get(route('riwayat.index'))
            ->assertOk()
            ->assertSee('Obrolan dihapus.')
            ->assertSee('Baru dihapus')
            ->assertSee('Rencana skripsi')
            ->assertSee('dihapus permanen dalam 7 hari')
            ->assertSee(route('riwayat.restore', $session->id));
        $this->get(route('riwayat.show', $session->id))->assertNotFound();
        $this->get(route('chat.show', $session->id))->assertNotFound();
    }

    public function test_pulihkan_mengembalikan_sesi(): void
    {
        $user = User::factory()->create();
        $session = $this->sessionWithMessage($user);
        $session->delete();

        $this->actingAs($user)
            ->patch(route('riwayat.restore', $session->id))
            ->assertRedirect(route('riwayat.index'))
            ->assertSessionHas('status', 'Obrolan dipulihkan.');

        $this->assertNotSoftDeleted($session);
        $this->get(route('riwayat.show', $session->id))->assertOk();
    }

    public function test_tidak_bisa_menghapus_atau_memulihkan_milik_orang_lain(): void
    {
        $other = $this->sessionWithMessage(User::factory()->create());
        $trashed = $this->sessionWithMessage(User::factory()->create());
        $trashed->delete();

        $this->actingAs(User::factory()->create());
        $this->delete(route('riwayat.destroy', $other))->assertNotFound();
        $this->patch(route('riwayat.restore', $trashed->id))->assertNotFound();

        $this->assertNotSoftDeleted($other);
        $this->assertSoftDeleted($trashed);
        $this->get(route('riwayat.index'))->assertDontSee($trashed->title);
    }

    public function test_tamu_dan_tanpa_csrf_ditolak(): void
    {
        $session = $this->sessionWithMessage(User::factory()->create());

        $this->delete(route('riwayat.destroy', $session))->assertRedirect(route('login'));
        $this->assertNotSoftDeleted($session);
    }

    public function test_prune_menghapus_permanen_setelah_masa_pemulihan(): void
    {
        $user = User::factory()->create();
        $old = $this->sessionWithMessage($user, 'Lama');
        $recent = $this->sessionWithMessage($user, 'Baru');
        $active = $this->sessionWithMessage($user, 'Aktif');

        $this->travel(-(ChatSession::RETENTION_DAYS + 1))->days();
        $old->delete();
        $this->travelBack();
        $recent->delete();

        Artisan::call('model:prune', ['--model' => [ChatSession::class]]);

        $this->assertDatabaseMissing('chat_sessions', ['id' => $old->id]);
        $this->assertDatabaseMissing('chat_messages', ['chat_session_id' => $old->id]);
        $this->assertSoftDeleted($recent);
        $this->assertNotSoftDeleted($active);
        $this->assertSame(2, ChatMessage::count());
    }

    public function test_hapus_permanen_dijadwalkan_harian(): void
    {
        Artisan::call('schedule:list');

        $this->assertStringContainsString('model:prune', Artisan::output());
    }
}
