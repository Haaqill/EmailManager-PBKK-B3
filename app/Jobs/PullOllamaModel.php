<?php

namespace App\Jobs;

use App\Services\Llm\OllamaModels;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Mengunduh model Ollama cadangan (beberapa GB) di latar belakang. Kemajuan disimpan di
 * cache lewat OllamaModels::setProgress() dan dibaca halaman Pengaturan.
 */
class PullOllamaModel implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $timeout = OllamaModels::PULL_TIMEOUT_SECONDS + 60;

    public int $tries = 1;

    public int $uniqueFor = OllamaModels::PULL_TIMEOUT_SECONDS;

    /** Antrean sendiri agar unduhan berjam-jam tidak menahan job proses email. */
    public const QUEUE = 'downloads';

    public function __construct()
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(OllamaModels $ollama): void
    {
        $ollama->setProgress('pulling');
        $last = -1;
        $lastWrite = time();
        $ok = $ollama->pull(function (int $percent) use ($ollama, &$last, &$lastWrite): void {
            // Tulis saat persen berubah, atau sebagai tanda hidup agar tidak dianggap terhenti.
            if ($percent !== $last || time() - $lastWrite >= OllamaModels::HEARTBEAT_SECONDS) {
                $last = $percent;
                $lastWrite = time();
                $ollama->setProgress('pulling', $percent);
            }
        });
        $ollama->setProgress($ok ? 'done' : 'failed', $ok ? 100 : max(0, $last));
    }

    public function failed(?Throwable $exception): void
    {
        app(OllamaModels::class)->setProgress('failed');
    }
}
