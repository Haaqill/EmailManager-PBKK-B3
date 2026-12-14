<?php

namespace App\Services\Agent;

/**
 * Perintah Laravel ke agen batch (lihat docs/contract-laravel-python.md, bagian
 * "Perintah Laravel → agen"). Implementasi dipilih lewat config('agent.driver').
 */
interface AgentClient
{
    /**
     * Mulai batch baru. Mengembalikan agent_batch_id.
     *
     * @param  array<string, mixed>  $filters
     *
     * @throws AgentUnavailable
     */
    public function startBatch(int $userId, array $filters): string;

    /**
     * Status batch saat ini, dalam bentuk yang diterima BatchSyncService::sync().
     *
     * @return array<string, mixed>
     *
     * @throws AgentUnavailable
     */
    public function getBatch(int $userId, string $agentBatchId): array;

    /**
     * Jalankan item yang diputuskan eksplisit. Item yang tidak ada di $decisions tidak
     * dijalankan (default-deny). Idempoten: panggilan ulang pada batch executing/done
     * tidak mengeksekusi ulang.
     *
     * @param  list<array{item_id: string, decision: 'approve'|'reject', edited_draft_body?: string, confirmed_trash?: true, action?: string, also_archive?: bool}>  $decisions
     *
     * @throws PlanVersionMismatch
     * @throws AgentUnavailable
     */
    public function execute(int $userId, string $agentBatchId, int $planVersion, array $decisions): void;

    /**
     * @throws AgentUnavailable
     */
    public function cancel(int $userId, string $agentBatchId): void;

    /**
     * `email` adalah alamat akun Gmail yang terhubung bila agen mengetahuinya (hanya saat connected).
     *
     * @return array{status: 'connected'|'not_connected'|'expired', email?: string}
     *
     * @throws AgentUnavailable
     */
    public function getGmailStatus(int $userId): array;

    /**
     * @param  string|null  $loginHint  email yang disarankan agar akun itu langsung terpilih
     *                                  di halaman Google; pengguna tetap bisa memilih akun lain
     * @return array{auth_url: string}
     *
     * @throws AgentUnavailable
     */
    public function startGmailLogin(int $userId, ?string $loginHint = null): array;

    /**
     * Putuskan Gmail: agen mencabut izin di Google dan menghapus token pengguna ini.
     *
     * @return array{status: 'not_connected'}
     *
     * @throws AgentUnavailable
     */
    public function disconnectGmail(int $userId): array;
}
