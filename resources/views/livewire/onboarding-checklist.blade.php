@php
    $focus = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';
    $rows = [
        'gmail' => [
            'title' => 'Hubungkan Gmail',
            'hint' => 'AGIM membaca email lewat izin Gmail Anda dan tidak pernah mengirim email.',
            'route' => 'pengaturan',
            'cta' => 'Buka Pengaturan',
        ],
        'model' => [
            'title' => 'Siapkan model AI',
            'hint' => 'Tempel kunci Senopati (butuh jaringan kampus atau VPN), atau unduh model Ollama untuk dipakai tanpa VPN.',
            'route' => 'pengaturan',
            'cta' => 'Buka Pengaturan',
        ],
        'batch' => [
            'title' => 'Proses email pertama',
            'hint' => 'Agen mengusulkan label, arsip, atau draf balasan. Tidak ada yang dijalankan sebelum Anda setujui.',
            'route' => 'batch',
            'cta' => 'Buka Proses email',
        ],
    ];
@endphp

<div>
    @if ($steps !== null)
        <section aria-labelledby="judul-langkah-awal" class="mb-4 rounded-lg border border-indigo-200 bg-indigo-50/60 p-4 sm:p-5" data-langkah-awal>
            <h2 id="judul-langkah-awal" class="font-semibold text-slate-900">Langkah awal</h2>
            <p class="mt-1 text-sm text-slate-600">Tiga langkah sebelum AGIM siap dipakai. Daftar ini hilang setelah semuanya selesai.</p>
            <ol class="mt-3 space-y-2">
                @foreach ($rows as $key => $row)
                    @php $done = $steps[$key]; @endphp
                    <li class="flex items-start gap-3 rounded-md bg-white px-3 py-2 ring-1 ring-inset ring-slate-200">
                        <span @class([
                            'mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-xs font-semibold',
                            'bg-green-600 text-white' => $done,
                            'bg-slate-200 text-slate-700' => ! $done,
                        ]) aria-hidden="true">{{ $done ? '✓' : $loop->iteration }}</span>
                        <div class="min-w-0 flex-1">
                            <p @class(['text-sm font-medium', 'text-slate-500 line-through' => $done, 'text-slate-900' => ! $done])>
                                {{ $row['title'] }}<span class="sr-only">{{ $done ? ' (selesai)' : ' (belum)' }}</span>
                            </p>
                            @unless ($done)
                                <p class="text-xs text-slate-600">{{ $row['hint'] }}</p>
                            @endunless
                        </div>
                        @unless ($done)
                            <a href="{{ route($row['route']) }}"
                               class="shrink-0 self-center text-sm font-medium text-indigo-700 underline hover:text-indigo-600 {{ $focus }}">
                                {{ $row['cta'] }}
                            </a>
                        @endunless
                    </li>
                @endforeach
            </ol>
        </section>
    @endif
</div>
