<?php

namespace Tests\Feature;

use App\Enums\BatchStatus;
use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\BatchPlanItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPageTest extends TestCase
{
    use RefreshDatabase;

    private function batchFor(User $user, BatchStatus $status): Batch
    {
        return $user->batches()->create([
            'agent_batch_id' => 'b_' . uniqid(),
            'status' => $status,
            'filters' => ['max_results' => 5],
        ]);
    }

    public function test_akses_admin(): void
    {
        $this->get(route('admin'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('admin'))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get(route('admin'))->assertOk()->assertSee('Ringkasan pemakaian');
    }

    public function test_menu_admin_hanya_untuk_admin(): void
    {
        $this->actingAs(User::factory()->create())->get(route('chat'))
            ->assertOk()->assertDontSee(route('admin'));

        $html = $this->actingAs(User::factory()->admin()->create())->get(route('admin'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<a\b[^>]*aria-current="page"[^>]*>\s*Admin\s*<\/a>/', $html);
    }

    public function test_registrasi_selalu_membuat_tester(): void
    {
        $this->post('/register', [
            'name' => 'Penguji',
            'email' => 'penguji@contoh.test',
            'password' => 'rahasia-uji-123',
            'password_confirmation' => 'rahasia-uji-123',
            'role' => 'admin',
        ])->assertRedirect();

        $user = User::where('email', 'penguji@contoh.test')->firstOrFail();
        $this->assertSame(UserRole::Tester, $user->role);
        $this->assertFalse($user->isAdmin());
    }

    public function test_ringkasan_dan_tanpa_isi_email_pengguna(): void
    {
        $tester = User::factory()->create();
        $done = $this->batchFor($tester, BatchStatus::Done);
        $this->batchFor($tester, BatchStatus::Failed);
        BatchPlanItem::factory()->create([
            'batch_id' => $done->id,
            'item_id' => 'i_01',
            'subject' => 'Rahasia skripsi tester',
            'result_status' => 'ok',
        ]);

        $this->actingAs(User::factory()->admin()->create())->get(route('admin'))
            ->assertOk()
            ->assertSeeInOrder(['Pengguna', '2', '1 admin'])
            ->assertSeeInOrder(['Batch', '2', '1 selesai'])
            ->assertSeeInOrder(['Thread terproses', '1', 'dari 1 usulan'])
            ->assertSee('Selesai')
            ->assertSee('Gagal')
            ->assertDontSee('Rahasia skripsi tester');
    }

    public function test_pencarian_dan_filter_dengan_when(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Admin Satu', 'email' => 'admin@contoh.test']);
        $sari = User::factory()->create(['name' => 'Sari Wulandari', 'email' => 'sari@contoh.test']);
        $budi = User::factory()->create(['name' => 'Budi', 'email' => 'budi@contoh.test']);
        $this->batchFor($budi, BatchStatus::Failed);
        $this->actingAs($admin);

        $this->get(route('admin', ['q' => 'wulan']))
            ->assertSee('sari@contoh.test')->assertDontSee('budi@contoh.test');
        $this->get(route('admin', ['role' => 'admin']))
            ->assertSee('admin@contoh.test')->assertDontSee('sari@contoh.test');
        $this->get(route('admin', ['status' => 'failed']))
            ->assertSee('budi@contoh.test')->assertDontSee('sari@contoh.test');
        $this->get(route('admin'))
            ->assertSee('sari@contoh.test')->assertSee('budi@contoh.test');
    }

    public function test_filter_tidak_valid_ditolak(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin', ['role' => 'superuser']))
            ->assertSessionHasErrors('role');
    }

    public function test_perintah_set_role(): void
    {
        $user = User::factory()->create(['email' => 'calon@contoh.test']);

        $this->artisan('app:set-role', ['email' => 'calon@contoh.test', 'role' => 'admin'])
            ->assertSuccessful();
        $this->assertTrue($user->fresh()->isAdmin());

        $this->artisan('app:set-role', ['email' => 'calon@contoh.test', 'role' => 'root'])->assertFailed();
        $this->artisan('app:set-role', ['email' => 'tidak@ada.test', 'role' => 'admin'])->assertFailed();
        $this->assertTrue($user->fresh()->isAdmin());
    }
}
