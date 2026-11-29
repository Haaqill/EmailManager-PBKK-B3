<?php

namespace App\Livewire;

use App\Models\Batch;
use App\Services\Agent\BatchStarter;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Component;

/**
 * Halaman /batch: mulai batch baru dan daftar batch terakhir milik pengguna.
 */
class BatchIndex extends Component
{
    public const LIST_LIMIT = 20;

    public const RATE_LIMIT = BatchStarter::RATE_LIMIT;

    public const RATE_WINDOW_SECONDS = BatchStarter::RATE_WINDOW_SECONDS;

    public int $threadCount = 10;

    public ?string $errorMessage = null;

    /** Kode galat agen terakhir, mis. gmail_not_connected (untuk tautan ke Pengaturan). */
    public ?string $errorCode = null;

    public function start(BatchStarter $starter): void
    {
        $max = (int) config('agent.max_threads', 10);
        $this->validate(
            ['threadCount' => ['required', 'integer', 'min:1', "max:{$max}"]],
            [
                'threadCount.required' => 'Jumlah email wajib diisi.',
                'threadCount.integer' => 'Jumlah email harus berupa angka.',
                'threadCount.min' => 'Jumlah email minimal 1.',
                'threadCount.max' => "Jumlah email maksimal {$max}.",
            ],
        );

        $result = $starter->start(auth()->user(), $this->threadCount);
        $this->errorMessage = $result->errorMessage;
        $this->errorCode = $result->errorCode;
        if ($result->batch !== null) {
            $this->redirectRoute('batch.show', $result->batch);
        }
    }

    public function render(): View
    {
        return view('livewire.batch-index', [
            'batches' => $this->batches(),
            'active' => app(BatchStarter::class)->activeBatch(auth()->user()),
            'maxThreads' => (int) config('agent.max_threads', 10),
            'demo' => config('agent.driver') === 'fake',
        ]);
    }

    /**
     * @return Collection<int, Batch>
     */
    private function batches(): Collection
    {
        return auth()->user()->batches()
            ->withCount('items')
            ->latest('id')
            ->limit(self::LIST_LIMIT)
            ->get(['id', 'user_id', 'status', 'filters', 'summary', 'created_at', 'finished_at']);
    }
}
