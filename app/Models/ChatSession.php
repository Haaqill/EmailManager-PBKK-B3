<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Sesi yang dihapus pengguna masuk ke "Baru dihapus" (soft delete) dan masih bisa dipulihkan
 * selama RETENTION_DAYS hari. Setelah itu model:prune menghapusnya permanen; FK cascade ikut
 * menghapus pesan, log, dan item rencana.
 */
class ChatSession extends Model
{
    use HasFactory;
    use Prunable;
    use SoftDeletes;

    public const RETENTION_DAYS = 7;

    protected $fillable = [
        'user_id',
        'title',
        'mode',
        'status',
        'agent_thread_id',
    ];

    // ChatSession belongsTo User
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // ChatSession memiliki banyak ChatMessage (urut sesuai percakapan)
    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class)->orderBy('id');
    }

    // Item rencana batch (hanya terisi untuk mode = batch)
    public function planItems(): HasMany
    {
        return $this->hasMany(BatchPlanItem::class)->orderBy('id');
    }

    // Semua log tool dalam sesi ini, apa pun sumbernya
    public function toolLogs(): HasMany
    {
        return $this->hasMany(ToolExecutionLog::class);
    }

    /** Sesi terhapus yang sudah melewati masa pemulihan; dihapus permanen oleh model:prune. */
    public function prunable(): Builder
    {
        return static::onlyTrashed()->where('deleted_at', '<=', now()->subDays(self::RETENTION_DAYS));
    }

    /** Hari tersisa sebelum sesi terhapus dihapus permanen (0 = hari ini). */
    public function daysUntilPurge(): int
    {
        if ($this->deleted_at === null) {
            return self::RETENTION_DAYS;
        }

        return max(0, (int) ceil(now()->diffInDays($this->deleted_at->copy()->addDays(self::RETENTION_DAYS), false)));
    }
}
