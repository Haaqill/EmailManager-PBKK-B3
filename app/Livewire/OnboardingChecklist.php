<?php

namespace App\Livewire;

use App\Enums\BatchStatus;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentUnavailable;
use App\Services\Agent\InvalidAgentPayload;
use App\Services\Llm\LlmSettings;
use App\Services\Llm\OllamaModels;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Lazy;
use Livewire\Component;

/**
 * Daftar langkah awal di halaman Obrolan: hubungkan Gmail, siapkan model AI (kunci Senopati
 * atau Ollama), lalu proses email pertama. Hilang setelah ketiganya selesai, dan sejak itu tidak
 * memeriksa apa pun lagi untuk pengguna tersebut.
 *
 * Dimuat lazy karena memeriksa agen dan Ollama lewat jaringan lokal; halaman tidak ikut menunggu.
 */
#[Lazy]
class OnboardingChecklist extends Component
{
    /** @var array{gmail: bool, model: bool, batch: bool}|null */
    public ?array $steps = null;

    public function mount(AgentClient $agent, LlmSettings $llm, OllamaModels $ollama): void
    {
        if (Cache::get(self::doneKey((int) auth()->id())) === true) {
            return;
        }

        $steps = [
            'gmail' => $this->gmailConnected($agent),
            'model' => $this->modelReady($llm, $ollama),
            'batch' => auth()->user()->batches()->where('status', BatchStatus::Done)->exists(),
        ];

        if (! in_array(false, $steps, true)) {
            Cache::forever(self::doneKey((int) auth()->id()), true);

            return;
        }

        $this->steps = $steps;
    }

    public static function doneKey(int $userId): string
    {
        return 'onboarding-done:' . $userId;
    }

    public function placeholder(): string
    {
        return '<div></div>';
    }

    public function render(): View
    {
        return view('livewire.onboarding-checklist');
    }

    private function gmailConnected(AgentClient $agent): bool
    {
        try {
            return $agent->getGmailStatus((int) auth()->id())['status'] === 'connected';
        } catch (AgentUnavailable|InvalidAgentPayload) {
            return false;
        }
    }

    private function modelReady(LlmSettings $llm, OllamaModels $ollama): bool
    {
        $senopati = (array) ($llm->applyTo((array) config('services.llm', []))['senopati'] ?? []);
        if (filled($senopati['api_key'] ?? null)) {
            return true;
        }

        return $ollama->status()['installed'];
    }
}
