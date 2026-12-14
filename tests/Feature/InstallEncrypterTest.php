<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Services\Llm\LlmSettings;
use App\Services\Security\InstallEncrypter;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class InstallEncrypterTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = storage_path('framework/testing/install-key-' . uniqid());
        $this->useKeyFile($this->dir . '/laptop-a/install.key');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function test_pengaturan_tidak_terbaca_dengan_app_key_installer(): void
    {
        AppSetting::query()->create(['key' => 'rahasia', 'value' => 'sk-kunci-senopati']);

        $raw = DB::table('app_settings')->where('key', 'rahasia')->value('value');

        $this->assertStringNotContainsString('sk-kunci-senopati', $raw);
        $this->expectException(DecryptException::class);
        Crypt::decryptString($raw);
    }

    public function test_kunci_dibuat_sekali_dan_dipakai_lagi_setelah_aplikasi_dibuka_ulang(): void
    {
        AppSetting::query()->create(['key' => 'rahasia', 'value' => 'sk-kunci-senopati']);
        $this->assertFileExists($this->dir . '/laptop-a/install.key');

        // Instance baru dengan file yang sama, seperti setelah AGIM ditutup lalu dibuka.
        $this->useKeyFile($this->dir . '/laptop-a/install.key');

        $this->assertSame('sk-kunci-senopati', AppSetting::query()->where('key', 'rahasia')->first()->value);
    }

    public function test_nilai_lama_yang_terenkripsi_app_key_tetap_terbaca(): void
    {
        DB::table('app_settings')->insert([
            'key' => LlmSettings::SENOPATI_KEY,
            'value' => Crypt::encryptString('sk-lama'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame('sk-lama', app(LlmSettings::class)->senopatiKey());
    }

    public function test_database_dari_laptop_lain_tidak_terbaca(): void
    {
        app(LlmSettings::class)->setSenopatiKey('sk-laptop-a');

        $this->useKeyFile($this->dir . '/laptop-b/install.key');

        $this->assertNull(app(LlmSettings::class)->senopatiKey());
    }

    private function useKeyFile(string $path): void
    {
        $this->app->singleton(InstallEncrypter::class, fn ($app) => new InstallEncrypter($path, $app->make('encrypter')));
        $this->app->forgetInstance(InstallEncrypter::class);
    }
}
