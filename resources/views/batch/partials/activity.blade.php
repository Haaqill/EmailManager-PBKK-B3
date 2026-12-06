@use('App\Enums\BatchStatus')
@php
    // Status kegiatan agen (batches.progress): hanya nama langkah, hitungan, dan waktu.
    $progress = $batch->progress ?? [];
    $steps = $progress['steps'] ?? [];
    $fallback = $progress['fallback'] ?? null;
    $executing = $status === BatchStatus::Executing || $operation === 'execute';
    // Saat eksekusi baru dimulai, langkah terakhir yang tersimpan masih dari tahap persiapan.
    $current = end($steps) ?: null;
    if ($executing && ($current['step'] ?? null) !== 'execute') {
        $current = null;
    }
    $describe = function (array $step, bool $finished): string {
        $n = $step['done'] . ' dari ' . $step['total'];

        return match ($step['step']) {
            'scan' => $finished ? "Membaca {$step['total']} email terbaru dan menyamarkan data pribadi" : "Membaca email {$n}",
            'classify' => $finished ? "Mengklasifikasi {$step['total']} email" : "Mengklasifikasi email {$n}",
            'draft' => $finished ? "Menyusun {$step['total']} draf balasan" : "Menyusun draf balasan {$n}",
            'plan' => 'Menyiapkan rencana untuk ditinjau',
            'execute' => $finished ? "Menjalankan aksi untuk {$step['total']} email" : "Menjalankan aksi email {$n}",
            default => 'Memproses',
        };
    };
    $time = fn (string $iso) => \Illuminate\Support\Carbon::parse($iso)->timezone(config('app.timezone'))->format('H.i.s');
    // Langkah dan peralihan ke cadangan ditampilkan berurutan menurut waktu.
    $entries = array_map(fn (array $s, int $i) => $s + ['current' => $current !== null && $i === count($steps) - 1], $steps, array_keys($steps));
    if ($fallback) {
        $entries[] = ['step' => 'fallback', 'provider' => $fallback['provider'], 'at' => $fallback['at'], 'current' => false];
    }
    usort($entries, fn (array $a, array $b) => strcmp($a['at'], $b['at']));
    $providers = ['senopati' => 'Senopati', 'ollama' => 'Ollama (lokal)', 'campus' => 'LLM kampus', 'mock' => 'model tiruan'];
@endphp

<div class="text-sm">
    <p aria-live="polite" class="flex items-center gap-2 font-medium text-slate-900">
        <svg class="h-4 w-4 shrink-0 animate-spin text-indigo-600 motion-reduce:animate-none" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".25" stroke-width="3" />
            <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
        </svg>
        @if ($operation === 'cancel')
            Menunggu pembatalan batch…
        @elseif ($current !== null)
            {{ $describe($current, false) }}…
        @elseif ($executing)
            Menjalankan aksi yang Anda setujui…
        @elseif ($status === BatchStatus::Queued)
            Menunggu giliran diproses agen…
        @else
            Agen sedang memproses email…
        @endif
    </p>

    @if ($steps || $fallback)
        <ol class="mt-3 space-y-1 text-slate-600" aria-label="Langkah yang sudah dikerjakan agen">
            @foreach ($entries as $entry)
                @if ($entry['step'] === 'fallback')
                    <li class="flex gap-2 text-amber-800">
                        <span class="w-14 shrink-0 tabular-nums">{{ $time($entry['at']) }}</span>
                        <span aria-hidden="true">!</span>
                        <span>Model utama tidak merespons; beralih ke model cadangan {{ $providers[$entry['provider']] ?? $entry['provider'] }}.</span>
                    </li>
                @else
                    <li class="flex gap-2">
                        <span class="w-14 shrink-0 tabular-nums text-slate-400">{{ $time($entry['at']) }}</span>
                        <span aria-hidden="true">{{ $entry['current'] ? '…' : '✓' }}</span>
                        <span>{{ $describe($entry, ! $entry['current']) }}</span>
                    </li>
                @endif
            @endforeach
        </ol>
    @endif
    <p class="mt-3 text-xs text-slate-500">Halaman ini diperbarui otomatis. Isi email tidak ditampilkan di sini.</p>
</div>
