<?php

namespace App\Http\Controllers;

use App\Enums\BatchStatus;
use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\BatchPlanItem;
use App\Models\ChatSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Dasbor admin: angka ringkasan dan daftar pengguna. Sengaja tidak menampilkan subjek
 * email, isi obrolan, atau draf milik pengguna lain.
 */
class AdminController extends Controller
{
    public const PER_PAGE = 15;

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(UserRole::class)],
            'status' => ['nullable', Rule::enum(BatchStatus::class)],
        ]);
        $q = trim((string) ($filters['q'] ?? ''));
        $role = $filters['role'] ?? null;
        $status = $filters['status'] ?? null;

        $batchesByStatus = Batch::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $stats = [
            'users' => User::count(),
            'admins' => User::where('role', UserRole::Admin)->count(),
            'batches' => (int) $batchesByStatus->sum(),
            'batches_done' => (int) ($batchesByStatus[BatchStatus::Done->value] ?? 0),
            'items' => BatchPlanItem::whereNotNull('item_id')->count(),
            'items_executed' => BatchPlanItem::where('result_status', 'ok')->count(),
            'chat_sessions' => ChatSession::count(),
        ];

        $users = User::query()
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('name', 'like', '%' . $q . '%')
                ->orWhere('email', 'like', '%' . $q . '%')))
            ->when($role, fn ($query, $value) => $query->where('role', $value))
            ->when($status, fn ($query, $value) => $query->whereHas('batches', fn ($b) => $b->where('status', $value)))
            ->withCount(['batches', 'chatSessions'])
            ->orderBy('name')
            ->paginate(self::PER_PAGE, ['id', 'name', 'email', 'role', 'created_at'])
            ->withQueryString();

        return view('admin.index', [
            'stats' => $stats,
            'batchesByStatus' => $batchesByStatus,
            'users' => $users,
            'filters' => ['q' => $q, 'role' => $role, 'status' => $status],
        ]);
    }
}
