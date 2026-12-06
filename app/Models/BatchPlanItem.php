<?php

namespace App\Models;

use App\Enums\PlanAction;
use App\Enums\PlanCategory;
use App\Enums\PlanDecision;
use App\Enums\PlanPriority;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Kolom kekal: item_id, thread_id, subject, from_name, category, priority, action,
 * chosen_action, chosen_also_archive, decision, result_status, applied. Kolom SEMENTARA: review_data dan
 * edited_draft_body (dikosongkan saat batch berakhir).
 *
 * chat_session_id, gmail_thread_id, draft_body, dan reason adalah kolom skema lama;
 * baris dari kontrak agen (batch_id terisi) tidak mengisinya.
 */
class BatchPlanItem extends Model
{
    use HasFactory;

    /** Kolom yang wajib null setelah batch berakhir. */
    public const TRANSIENT_COLUMNS = ['review_data', 'edited_draft_body'];

    protected $fillable = [
        'batch_id',
        'item_id',
        'thread_id',
        'from_name',
        'result_status',
        'applied',
        'review_data',
        'edited_draft_body',
        'chat_session_id',
        'gmail_thread_id',
        'subject',
        'category',
        'priority',
        'action',
        'chosen_action',
        'chosen_also_archive',
        'draft_body',
        'reason',
        'decision',
    ];

    protected function casts(): array
    {
        return [
            'category' => PlanCategory::class,
            'priority' => PlanPriority::class,
            'action' => PlanAction::class,
            'chosen_action' => PlanAction::class,
            'chosen_also_archive' => 'boolean',
            'decision' => PlanDecision::class,
            'applied' => 'array',
            'review_data' => 'array',
        ];
    }

    /** Aksi yang akan dijalankan: pilihan pengguna, atau usulan agen. */
    public function effectiveAction(): PlanAction
    {
        return $this->chosen_action ?? $this->action;
    }

    /** Untuk aksi draf: arsipkan thread setelah draf dibuat. */
    public function effectiveAlsoArchive(): bool
    {
        if ($this->chosen_action !== null) {
            return $this->chosen_action === PlanAction::DraftReply && (bool) $this->chosen_also_archive;
        }

        return $this->action === PlanAction::DraftReply && (bool) ($this->review_data['also_archive'] ?? false);
    }

    /** Pindah ke Sampah selalu butuh konfirmasi per item, termasuk bila dipilih pengguna. */
    public function needsTrashConfirmation(): bool
    {
        return $this->effectiveAction() === PlanAction::Trash;
    }

    /** Agen sudah menyusun draf untuk item ini. */
    public function hasAgentDraft(): bool
    {
        return $this->action === PlanAction::DraftReply && is_string($this->review_data['draft']['body'] ?? null);
    }

    protected static function booted(): void
    {
        static::deleting(function (BatchPlanItem $item) {
            $item->toolLogs()->delete();
        });
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function chatSession(): BelongsTo
    {
        return $this->belongsTo(ChatSession::class);
    }

    public function toolLogs(): MorphMany
    {
        return $this->morphMany(ToolExecutionLog::class, 'loggable')->orderBy('id');
    }
}
