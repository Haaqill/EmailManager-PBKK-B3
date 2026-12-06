<?php

namespace App\Services\Agent;

use App\Enums\BatchStatus;
use App\Enums\PlanDecision;
use App\Models\Batch;
use App\Models\BatchPlanItem;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Menyalin status batch dari agen (JSON GET /v1/batches/{id} yang sudah di-decode)
 * ke tabel batches dan batch_plan_items, dengan kebijakan penyimpanan minimal:
 *
 * - kolom kekal di-upsert dari payload;
 * - review_data (SEMENTARA) hanya terisi selama awaiting_review/executing;
 * - decision dan edited_draft_body adalah status lokal Laravel, tidak pernah ditimpa;
 * - saat batch berakhir, kolom sementara dikosongkan untuk semua item.
 */
class BatchSyncService
{
    /** Langkah dan kode alasan gagal per item (kontrak bagian 5). */
    public const FAILURE_STEPS = ['label', 'archive', 'draft', 'trash'];

    public const FAILURE_CODES = ['validation', 'not_found', 'not_allowed', 'internal'];

    /** Langkah status kegiatan agen (kontrak bagian 5, field progress). */
    public const PROGRESS_STEPS = ['scan', 'classify', 'draft', 'plan', 'execute'];

    public const FALLBACK_PROVIDERS = ['senopati', 'ollama', 'campus', 'mock'];

    public function pull(AgentClient $agent, Batch $batch, ?Closure $canWrite = null): ?Batch
    {
        $payload = $agent->getBatch($batch->user_id, $batch->agent_batch_id);
        if ($canWrite !== null && ! $canWrite()) {
            return null;
        }
        if (($payload['batch_id'] ?? null) !== $batch->agent_batch_id) {
            throw InvalidAgentPayload::field('batch_id');
        }

        return $this->sync($batch->user_id, $payload);
    }

    public function persistAgentError(Batch $batch, AgentUnavailable|InvalidAgentPayload $exception): void
    {
        $code = $exception instanceof AgentUnavailable ? $exception->safeCode() : 'invalid_agent_payload';
        if ($code === 'batch_not_found') {
            DB::transaction(function () use ($batch, $code): void {
                $failed = $this->sync($batch->user_id, [
                    'batch_id' => $batch->agent_batch_id,
                    'status' => BatchStatus::Failed->value,
                ]);
                $failed->update(['pending_operation' => null, 'agent_error' => Batch::agentError($code)]);
            });

            return;
        }

        if ($batch->isReconciling()) {
            return;
        }
        $batch->update(['agent_error' => Batch::agentError($code)]);
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws InvalidAgentPayload
     */
    public function sync(int $userId, array $payload): Batch
    {
        $agentBatchId = $payload['batch_id'] ?? null;
        if (! is_string($agentBatchId) || $agentBatchId === '') {
            throw InvalidAgentPayload::field('batch_id', 'wajib berupa string');
        }

        $status = BatchStatus::tryFrom((string) ($payload['status'] ?? ''));
        if ($status === null || $status === BatchStatus::Expired) {
            throw InvalidAgentPayload::field('status');
        }

        [$planVersion, $items] = $this->parsePlan($payload['plan'] ?? null);
        if ($status === BatchStatus::AwaitingReview && $planVersion === null) {
            throw InvalidAgentPayload::field('plan');
        }
        if ($status === BatchStatus::Done && (! is_array($payload['report']['summary'] ?? null)
            || ! is_array($payload['report']['results'] ?? null))) {
            throw InvalidAgentPayload::field('report');
        }
        $results = $status->isFinished() ? $this->parseResults($payload['report'] ?? null) : [];

        return DB::transaction(function () use ($userId, $agentBatchId, $status, $planVersion, $items, $results, $payload) {
            $batch = Batch::query()->where('agent_batch_id', $agentBatchId)->lockForUpdate()->first();

            if ($batch !== null && $batch->user_id !== $userId) {
                throw InvalidAgentPayload::field('batch_id', 'milik pengguna lain');
            }
            if ($batch !== null && $batch->status->isFinished()) {
                return $batch;
            }
            if ($batch?->status === BatchStatus::Executing && $status !== BatchStatus::Executing && ! $status->isFinished()) {
                return $batch;
            }
            if ($batch !== null && $planVersion !== null && $planVersion < $batch->plan_version) {
                throw InvalidAgentPayload::field('plan.plan_version');
            }

            $batch ??= new Batch(['user_id' => $userId, 'agent_batch_id' => $agentBatchId]);
            $versionChanged = $batch->exists && $planVersion !== null && $planVersion !== $batch->plan_version;

            $batch->status = $status;
            if (array_key_exists('filters', $payload)) {
                $batch->filters = is_array($payload['filters']) ? $payload['filters'] : null;
            }
            if ($planVersion !== null) {
                $batch->plan_version = $planVersion;
            }
            // Agen hanya mengirim models selama batch ada di memorinya; nilai lama dipertahankan.
            $models = $this->llmModels($payload['models'] ?? null);
            if ($models !== []) {
                $batch->llm_models = $models;
            }
            // Sama seperti models: hanya ada selama batch di memori agen.
            $progress = $this->progress($payload['progress'] ?? null);
            if ($progress !== null) {
                $batch->progress = $progress;
            }
            if ($status->isFinished()) {
                $batch->summary = $this->numericSummary($payload['report']['summary'] ?? null);
                $batch->finished_at ??= now();
            }
            $batch->save();

            if ($status->inReview() && ! $batch->isReconciling()) {
                $this->syncReviewItems($batch, $items, $versionChanged);
            } elseif ($status->isFinished()) {
                $this->finishItems($batch, $items, $results);
            }

            return $batch->refresh();
        });
    }

    /**
     * @param  list<PlanItemData>  $items
     */
    private function syncReviewItems(Batch $batch, array $items, bool $versionChanged): void
    {
        if ($versionChanged) {
            // Keputusan untuk plan lama tidak boleh terbawa ke plan baru.
            BatchPlanItem::query()->where('batch_id', $batch->id)->update([
                'decision' => PlanDecision::Pending,
                'edited_draft_body' => null,
            ]);
        }

        foreach ($items as $data) {
            $this->upsertItem($batch, $data, withReviewData: true);
        }

        // Item yang tidak ada lagi di plan terbaru dibuang (beserta log tool-nya).
        BatchPlanItem::query()
            ->where('batch_id', $batch->id)
            ->whereNotIn('item_id', array_map(fn (PlanItemData $d) => $d->itemId, $items))
            ->get()
            ->each->delete();
    }

    /**
     * @param  list<PlanItemData>  $items
     * @param  array<string, array{status: string, applied: array<string, mixed>|null}>  $results
     */
    private function finishItems(Batch $batch, array $items, array $results): void
    {
        if ($batch->status === BatchStatus::Done) {
            $expected = $items === [] ? $batch->items()->pluck('item_id')->all() : array_map(fn (PlanItemData $item) => $item->itemId, $items);
            if (array_diff($expected, array_keys($results)) !== []) {
                throw InvalidAgentPayload::field('report.results', 'belum lengkap');
            }
        }
        foreach ($items as $data) {
            $this->upsertItem($batch, $data, withReviewData: false);
        }

        BatchPlanItem::query()
            ->where('batch_id', $batch->id)
            ->update(array_fill_keys(BatchPlanItem::TRANSIENT_COLUMNS, null));

        foreach ($results as $itemId => $result) {
            $updated = BatchPlanItem::query()
                ->where('batch_id', $batch->id)
                ->where('item_id', $itemId)
                ->update([
                    'result_status' => $result['status'],
                    'applied' => $result['applied'] === null ? null : json_encode($result['applied']),
                ]);
            if ($updated === 0) {
                throw InvalidAgentPayload::field("report.results[{$itemId}]", 'merujuk item yang tidak ada');
            }
        }
    }

    private function upsertItem(Batch $batch, PlanItemData $data, bool $withReviewData): void
    {
        $row = BatchPlanItem::query()->firstOrNew([
            'batch_id' => $batch->id,
            'item_id' => $data->itemId,
        ]);
        // decision dan edited_draft_body sengaja tidak disentuh.
        $row->fill($data->permanentColumns());
        if ($withReviewData) {
            $row->review_data = $data->reviewData;
        }
        if (! $row->exists) {
            $row->decision = PlanDecision::Pending;
        }
        $row->save();
    }

    /**
     * @return array{0: int|null, 1: list<PlanItemData>}
     */
    private function parsePlan(mixed $plan): array
    {
        if ($plan === null) {
            return [null, []];
        }
        if (! is_array($plan)) {
            throw InvalidAgentPayload::field('plan');
        }

        $version = $plan['plan_version'] ?? null;
        if (! is_int($version) || $version < 1) {
            throw InvalidAgentPayload::field('plan.plan_version');
        }
        if (! is_array($plan['items'] ?? null) || ! array_is_list($plan['items'])) {
            throw InvalidAgentPayload::field('plan.items');
        }

        $items = [];
        foreach ($plan['items'] as $index => $item) {
            if (! is_array($item)) {
                throw InvalidAgentPayload::field("plan.items[{$index}]");
            }
            $data = PlanItemData::fromArray($item, $index);
            if (isset($items[$data->itemId])) {
                throw InvalidAgentPayload::field("plan.items[{$index}].item_id", 'duplikat');
            }
            $items[$data->itemId] = $data;
        }

        return [$version, array_values($items)];
    }

    /**
     * @return array<string, array{status: string, applied: array<string, mixed>|null}>
     */
    private function parseResults(mixed $report): array
    {
        $results = is_array($report) ? ($report['results'] ?? []) : [];
        if (! is_array($results)) {
            throw InvalidAgentPayload::field('report.results');
        }

        $out = [];
        foreach ($results as $index => $result) {
            $itemId = $result['item_id'] ?? null;
            $status = $result['status'] ?? null;
            if (! is_string($itemId) || $itemId === '' || ! is_string($status) || strlen($status) > 32) {
                throw InvalidAgentPayload::field("report.results[{$index}]");
            }
            $out[$itemId] = [
                'status' => $status,
                'applied' => $this->applied($result['applied'] ?? null, $result['failures'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * Hanya nama label, flag arsip, draft_id, dan alasan gagal (enum langkah + kode) yang
     * disimpan. Entri alasan yang tidak dikenal diabaikan; tidak ada teks bebas dari agen.
     *
     * @return array{labels: list<string>, archived: bool, draft_id: string|null, failures?: list<array{step: string, code: string}>}|null
     */
    private function applied(mixed $applied, mixed $failures = null): ?array
    {
        if (! is_array($applied)) {
            return null;
        }

        $out = [
            'labels' => array_values(array_filter((array) ($applied['labels'] ?? []), 'is_string')),
            'archived' => (bool) ($applied['archived'] ?? false),
            'draft_id' => is_string($applied['draft_id'] ?? null) ? $applied['draft_id'] : null,
        ];

        $clean = [];
        foreach (is_array($failures) ? array_slice($failures, 0, 4) : [] as $failure) {
            $step = is_array($failure) ? ($failure['step'] ?? null) : null;
            $code = is_array($failure) ? ($failure['code'] ?? null) : null;
            if (in_array($step, self::FAILURE_STEPS, true) && in_array($code, self::FAILURE_CODES, true)) {
                $clean[] = ['step' => $step, 'code' => $code];
            }
        }
        if ($clean !== []) {
            $out['failures'] = $clean;
        }

        return $out;
    }

    /**
     * Hanya nama provider, nama model, dan penanda cadangan yang disimpan. Entri yang
     * bentuknya tidak dikenal diabaikan: info ini tidak boleh menggagalkan sinkronisasi.
     *
     * @return list<array{provider: string, model: string, fallback: bool}>
     */
    private function llmModels(mixed $models): array
    {
        $out = [];
        foreach (is_array($models) ? $models : [] as $model) {
            $provider = $model['provider'] ?? null;
            $name = $model['model'] ?? null;
            if (is_string($provider) && is_string($name) && $provider !== '' && $name !== '') {
                $out[] = [
                    'provider' => mb_substr($provider, 0, 32),
                    'model' => mb_substr($name, 0, 100),
                    'fallback' => ($model['fallback'] ?? false) === true,
                ];
            }
        }

        return array_slice($out, 0, 5);
    }

    /**
     * Status kegiatan agen: hanya nama langkah (enum), hitungan, waktu, dan provider cadangan.
     * Bentuk yang tidak dikenal diabaikan, tidak menggagalkan sinkronisasi.
     *
     * @return array{steps: list<array{step: string, done: int, total: int, at: string}>, fallback: array{provider: string, at: string}|null}|null
     */
    private function progress(mixed $progress): ?array
    {
        if (! is_array($progress) || ! is_array($progress['steps'] ?? null)) {
            return null;
        }

        $steps = [];
        foreach (array_slice($progress['steps'], 0, 10) as $step) {
            $name = is_array($step) ? ($step['step'] ?? null) : null;
            $at = $this->isoTime($step['at'] ?? null);
            if (! in_array($name, self::PROGRESS_STEPS, true) || $at === null) {
                continue;
            }
            $steps[] = [
                'step' => $name,
                'done' => max(0, min(100, (int) ($step['done'] ?? 0))),
                'total' => max(0, min(100, (int) ($step['total'] ?? 0))),
                'at' => $at,
            ];
        }

        $fallback = $progress['fallback'] ?? null;
        $fallbackAt = is_array($fallback) ? $this->isoTime($fallback['at'] ?? null) : null;
        $fallback = $fallbackAt !== null && in_array($fallback['provider'] ?? null, self::FALLBACK_PROVIDERS, true)
            ? ['provider' => $fallback['provider'], 'at' => $fallbackAt]
            : null;

        return $steps === [] ? null : ['steps' => $steps, 'fallback' => $fallback];
    }

    private function isoTime(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 40) {
            return null;
        }
        try {
            return Carbon::parse($value)->utc()->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, int|float>|null
     */
    private function numericSummary(mixed $summary): ?array
    {
        if (! is_array($summary)) {
            return null;
        }

        return array_filter($summary, fn ($v, $k) => is_string($k) && (is_int($v) || is_float($v)), ARRAY_FILTER_USE_BOTH);
    }
}
