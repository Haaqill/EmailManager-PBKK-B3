<?php

namespace App\Listeners;

use App\Events\LlmKeyChanged;
use App\Services\Agent\AgentLauncher;

/** Kunci Senopati berubah di Pengaturan: nyalakan ulang agen agar memakai kunci baru. */
class RestartAgentOnKeyChange
{
    public function handle(LlmKeyChanged $event, AgentLauncher $launcher): void
    {
        $launcher->restart();
    }
}
