<?php

namespace Tests\Unit;

use App\Services\Llm\LlmClient;
use Illuminate\Http\Client\Factory as HttpFactory;
use PHPUnit\Framework\TestCase;

class LlmClientTimeLimitTest extends TestCase
{
    public function test_batas_waktu_mencakup_semua_provider_dan_margin(): void
    {
        $client = new LlmClient(new HttpFactory(), ['providers' => ['senopati', 'ollama'], 'timeout' => 60]);

        $this->assertSame(2 * 60 + LlmClient::TIME_LIMIT_MARGIN_SECONDS, $client->timeLimitSeconds());
    }

    public function test_batas_waktu_tanpa_provider_tetap_positif(): void
    {
        $client = new LlmClient(new HttpFactory(), ['providers' => [], 'timeout' => 0]);

        $this->assertSame(1 + LlmClient::TIME_LIMIT_MARGIN_SECONDS, $client->timeLimitSeconds());
    }

    public function test_prompt_menyatakan_tidak_punya_akses_gmail(): void
    {
        $this->assertStringContainsString('tidak punya akses ke Gmail', LlmClient::SYSTEM_PROMPT);
        $this->assertStringContainsString('jangan pernah mengaku sudah', LlmClient::SYSTEM_PROMPT);
        $this->assertStringContainsString('Kamu tidak pernah mengirim atau menghapus email', LlmClient::SYSTEM_PROMPT);
    }
}
