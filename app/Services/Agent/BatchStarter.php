<?php

namespace App\Services\Agent;

use App\Enums\BatchStatus;
use App\Jobs\SyncBatchStatusJob;
use App\Models\Batch;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Memulai batch untuk satu pengguna. Dipakai halaman /batch dan tool Obrolan, sehingga
 * batas laju, kunci klik ganda, dan aturan satu batch aktif sama di kedua jalur.
 *
 * Jumlah email divalidasi pemanggil (1..config('agent.max_threads')).
 */
class BatchStarter
{
    public const RATE_LIMIT = 5;

    public const RATE_WINDOW_SECONDS = 60;

    public function __construct(private readonly AgentClient $agent)
    {
    }

    public function start(User $user, int $count): BatchStartResult
    {
        $key = 'batch-start:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, self::RATE_LIMIT)) {
            return BatchStartResult::failed(
                'Terlalu sering memulai batch. Coba lagi dalam ' . RateLimiter::availableIn($key) . ' detik.',
            );
        }

        // Kunci per pengguna: dua klik cepat tidak boleh memulai dua batch.
        $result = Cache::lock('batch-start-lock:' . $user->id, 30)->get(function () use ($user, $count, $key) {
            if ($this->activeBatch($user) !== null) {
                return BatchStartResult::failed('Masih ada batch yang berjalan. Selesaikan atau batalkan dulu.', 'batch_active');
            }
            RateLimiter::hit($key, self::RATE_WINDOW_SECONDS);

            $filters = ['max_results' => $count];
            try {
                $id = $this->agent->startBatch($user->id, $filters);
            } catch (AgentUnavailable|InvalidAgentPayload $exception) {
                $code = $exception instanceof AgentUnavailable ? $exception->safeCode() : 'invalid_agent_payload';

                return BatchStartResult::failed(Batch::agentError($code)['message'], $code);
            }

            return BatchStartResult::started($user->batches()->create([
                'agent_batch_id' => $id,
                'status' => BatchStatus::Queued,
                'filters' => $filters,
                'gmail_account' => $this->gmailAccount($user),
            ]));
        });

        if ($result === false) {
            return BatchStartResult::failed('Permintaan sebelumnya masih diproses.');
        }
        if ($result->batch !== null) {
            SyncBatchStatusJob::dispatch($result->batch->id);
        }

        return $result;
    }

    /**
     * Alamat Gmail yang sedang terhubung, untuk tautan "Buka di Gmail" di laporan. Tanpa alamat,
     * tautan tetap ada tetapi Gmail membuka akun bawaan browser.
     */
    private function gmailAccount(User $user): ?string
    {
        try {
            return $this->agent->getGmailStatus($user->id)['email'] ?? null;
        } catch (AgentUnavailable|InvalidAgentPayload) {
            return null;
        }
    }

    public function activeBatch(User $user): ?Batch
    {
        return $user->batches()
            ->whereNotIn('status', array_map(
                fn (BatchStatus $s) => $s->value,
                array_filter(BatchStatus::cases(), fn (BatchStatus $s) => $s->isFinished()),
            ))
            ->latest('id')
            ->first(['id', 'status']);
    }
}
