<?php

namespace App\Listeners;

use App\Events\LlmKeyChanged;
use App\Services\Agent\AgentLauncher;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Kunci Senopati berubah di Pengaturan: nyalakan ulang agen agar memakai kunci baru.
 *
 * Berjalan di antrean, bukan di request Livewire: menghentikan proses anak membuat Electron
 * memanggil balik server PHP, yang saat itu masih sibuk melayani request "Simpan kunci"
 * (server PHP aplikasi desktop memproses satu request sekali jalan), sehingga keduanya saling menunggu.
 */
class RestartAgentOnKeyChange implements ShouldQueue
{
    public int $tries = 1;

    public function handle(LlmKeyChanged $event, AgentLauncher $launcher): void
    {
        $launcher->restart();
    }
}
