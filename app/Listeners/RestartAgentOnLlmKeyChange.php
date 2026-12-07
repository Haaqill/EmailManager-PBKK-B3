<?php

namespace App\Listeners;

use App\Events\LlmKeyChanged;
use App\Services\Agent\AgentProcess;

/**
 * Agen desktop membaca kunci Senopati dari environment saat dinyalakan,
 * jadi kunci baru dari Pengaturan baru berlaku setelah agen dimulai ulang.
 */
class RestartAgentOnLlmKeyChange
{
    public function __construct(private readonly AgentProcess $agent)
    {
    }

    public function handle(LlmKeyChanged $event): void
    {
        $this->agent->restart();
    }
}
