<?php

namespace App\Http\Controllers;

use App\Models\ChatSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ChatHistoryController extends Controller
{
    public const TRASH_LIMIT = 20;

    public function index(Request $request): View
    {
        $sessions = $request->user()
            ->chatSessions()
            ->withCount(['messages', 'toolLogs'])
            ->latest('updated_at')
            ->paginate(15);

        $trashed = $request->user()
            ->chatSessions()
            ->onlyTrashed()
            ->latest('deleted_at')
            ->limit(self::TRASH_LIMIT)
            ->get(['id', 'user_id', 'title', 'mode', 'deleted_at']);

        return view('chat-history.index', compact('sessions', 'trashed'));
    }

    public function show(Request $request, int $chatSession): View
    {
        $session = $request->user()
            ->chatSessions()
            ->with([
                'messages.toolLogs',
                'planItems.toolLogs',
            ])
            ->findOrFail($chatSession);

        return view('chat-history.show', compact('session'));
    }

    /** Pindahkan sesi ke "Baru dihapus"; masih bisa dipulihkan selama RETENTION_DAYS hari. */
    public function destroy(Request $request, int $chatSession): RedirectResponse
    {
        $session = $request->user()->chatSessions()->findOrFail($chatSession);
        Gate::authorize('delete', $session);

        DB::transaction(fn () => $session->delete());

        return redirect()->route('riwayat.index')->with(
            'status',
            'Obrolan dihapus. Anda bisa memulihkannya dari "Baru dihapus" selama ' . ChatSession::RETENTION_DAYS . ' hari.',
        );
    }

    public function restore(Request $request, int $chatSession): RedirectResponse
    {
        $session = $request->user()->chatSessions()->onlyTrashed()->findOrFail($chatSession);
        Gate::authorize('restore', $session);

        DB::transaction(fn () => $session->restore());

        return redirect()->route('riwayat.index')->with('status', 'Obrolan dipulihkan.');
    }
}
