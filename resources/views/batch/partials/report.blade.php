@use('App\Enums\PlanDecision')
@php
    $focus = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';
    $resultLabels = ['ok' => 'Berhasil', 'failed' => 'Gagal', 'skipped' => 'Dilewati', 'rejected' => 'Ditolak'];
    // Alasan gagal dari agen hanya berupa enum; teksnya disusun di sini.
    $failureSteps = ['label' => 'Memberi label', 'archive' => 'Mengarsipkan', 'draft' => 'Membuat draf', 'trash' => 'Memindahkan ke Sampah'];
    $failureCodes = [
        'not_found' => 'thread tidak ditemukan di Gmail (mungkin sudah dihapus atau dipindah)',
        'internal' => 'kesalahan Gmail atau jaringan; coba proses lagi nanti',
        'not_allowed' => 'aksi ini tidak diizinkan untuk item tersebut',
        'validation' => 'data aksi tidak valid',
    ];
    // Akun Gmail saat batch dimulai (authuser) dan mode desktop (tautan dibuka lewat Shell).
    $gmailAccount = isset($batch) ? $batch->gmail_account : null;
    $desktop ??= false;
@endphp

<section aria-labelledby="judul-laporan" class="space-y-4">
    <div class="rounded-lg border border-slate-200 bg-white p-4 sm:p-6">
        <h2 id="judul-laporan" class="font-semibold text-slate-900">Laporan batch</h2>
        <dl class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach ($resultCounts as $label => $count)
                <div class="rounded-md bg-slate-50 px-3 py-2">
                    <dt class="text-xs text-slate-500">{{ $label }}</dt>
                    <dd class="text-lg font-semibold text-slate-900">{{ $count }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="mt-3 text-xs text-slate-500">
            AGIM tidak pernah mengirim email. Draf balasan tersimpan di Gmail dan baru terkirim bila Anda
            mengirimnya sendiri dari Gmail. Isi email dan draf sudah dihapus dari aplikasi setelah batch selesai.
        </p>
    </div>

    <ul class="divide-y divide-slate-200 rounded-lg border border-slate-200 bg-white" aria-label="Hasil per item">
        @foreach ($items as $item)
            @php $applied = $item->applied ?? []; @endphp
            <li wire:key="hasil-{{ $item->item_id }}" class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-start sm:justify-between sm:gap-4">
                <div class="min-w-0">
                    <p class="break-words text-sm font-medium text-slate-900">{{ $item->subject ?: '(tanpa subjek)' }}</p>
                    <p class="text-xs text-slate-500">
                        {{ $item->category->label() }} ·
                        @if ($item->chosen_action !== null)
                            {{ $item->chosen_action->label() }} (diubah dari usulan agen: {{ Str::lower($item->action->label()) }}) ·
                        @else
                            {{ $item->action->label() }} ·
                        @endif
                        {{ $item->decision === PlanDecision::Pending ? 'Belum diputuskan' : $item->decision->label() }}
                    </p>
                    @if ($applied)
                        <p class="mt-1 break-words text-xs text-slate-600">
                            @if ($applied['labels'] ?? []) Label: {{ implode(', ', $applied['labels']) }}. @endif
                            @if ($applied['archived'] ?? false) Diarsipkan. @endif
                        </p>
                        @if ($applied['draft_id'] ?? null)
                            <p class="mt-1 text-xs font-medium text-amber-800" data-draf-belum-terkirim>
                                Draf tersimpan, belum terkirim. Periksa dan kirim dari Gmail.
                            </p>
                        @endif
                    @endif
                    @php
                        $gmailUrl = ($applied['draft_id'] ?? null) || ($applied['labels'] ?? []) || ($applied['archived'] ?? false)
                            ? $item->gmailUrl($gmailAccount) : null;
                    @endphp
                    @if ($gmailUrl)
                        <a href="{{ $gmailUrl }}" target="_blank" rel="noopener noreferrer"
                           @if ($desktop) wire:click.prevent="openInGmail('{{ $item->item_id }}')" @endif
                           class="mt-2 inline-flex min-h-9 items-center gap-1 rounded-md bg-white px-3 text-xs font-medium text-indigo-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50 {{ $focus }}">
                            Buka di Gmail
                            <span class="sr-only">(terbuka di browser)</span>
                            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5h5v5M19 5l-8 8M10 5H5v14h14v-5" />
                            </svg>
                        </a>
                    @endif
                    @if ($applied['failures'] ?? [])
                        <ul class="mt-1 space-y-0.5 text-xs text-red-800" aria-label="Alasan gagal">
                            @foreach ($applied['failures'] as $failure)
                                <li>{{ $failureSteps[$failure['step']] ?? 'Aksi' }} gagal: {{ $failureCodes[$failure['code']] ?? 'alasan tidak diketahui' }}.</li>
                            @endforeach
                        </ul>
                    @elseif ($item->result_status === 'failed')
                        <p class="mt-1 text-xs text-red-800">Alasan gagal tidak tercatat.</p>
                    @endif
                </div>
                <span class="shrink-0 self-start rounded px-2 py-0.5 text-xs font-medium
                             {{ $item->result_status === 'ok' ? 'bg-green-50 text-green-800' : ($item->result_status === 'failed' ? 'bg-red-50 text-red-800' : 'bg-slate-100 text-slate-700') }}">
                    {{ $resultLabels[$item->result_status] ?? 'Tidak diketahui' }}
                </span>
            </li>
        @endforeach
    </ul>

    <a href="{{ route('batch') }}"
       class="inline-flex min-h-10 items-center rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-500 {{ $focus }}">
        Mulai batch baru
    </a>
</section>
