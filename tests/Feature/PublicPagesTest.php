<?php

namespace Tests\Feature;

use App\Models\ChatSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_landing_untuk_tamu(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Inbox Gmail yang rapi')
            ->assertSee('Tidak mengirim, tidak menghapus')
            ->assertSee(route('login'))
            ->assertSee(route('register'))
            ->assertDontSee('Laracasts')
            ->assertDontSee('Buka aplikasi');
    }

    public function test_landing_untuk_pengguna_masuk(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertOk()
            ->assertSee('Buka aplikasi')
            ->assertSee(route('batch'))
            ->assertDontSee('Saya sudah punya akun');
    }

    public function test_url_tidak_dikenal_menampilkan_404_aplikasi(): void
    {
        $this->get('/tidak-ada/sama-sekali')
            ->assertNotFound()
            ->assertSee('Halaman tidak ditemukan')
            ->assertSee('Kembali ke beranda');

        $this->actingAs(User::factory()->create())
            ->get('/tidak-ada')
            ->assertNotFound()
            ->assertSee('Kembali ke Obrolan');
    }

    public function test_404_dari_data_milik_orang_lain_memakai_halaman_yang_sama(): void
    {
        $other = ChatSession::factory()->create();

        $this->actingAs(User::factory()->create())
            ->get(route('riwayat.show', $other->id))
            ->assertNotFound()
            ->assertSee('Halaman tidak ditemukan')
            ->assertDontSee((string) $other->title);
    }
}
