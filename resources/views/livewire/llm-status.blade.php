@php
    $focus = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';
    $names = ['senopati' => 'Senopati (LLM kampus)', 'ollama' => 'Ollama (lokal)'];
    $reasons = [
        'ok' => 'Terhubung',
        'base_url_kosong' => 'Alamat belum diatur',
        'kunci_kosong' => 'Kunci API belum diisi',
        'koneksi_gagal' => 'Tidak bisa dihubungi',
        'kunci_ditolak' => 'Kunci API ditolak',
        'http_error' => 'Server menjawab galat',
    ];
@endphp

<section aria-labelledby="judul-llm" class="rounded-lg border border-slate-200 bg-white p-4 sm:p-6">
    <h2 id="judul-llm" class="font-semibold text-slate-900">Model AI</h2>
    <p class="mt-2 text-sm text-slate-600">
        Obrolan memakai provider sesuai urutan di bawah; bila yang pertama gagal, provider berikutnya dicoba.
        Senopati hanya bisa diakses dari jaringan kampus.
        Proses email memakai pengaturan agen sendiri; modelnya tampil di halaman batch.
    </p>

    @if ($providers === [])
        <p class="mt-4 text-sm text-slate-500">Belum ada provider yang diatur.</p>
    @else
        <ul class="mt-4 divide-y divide-slate-200 rounded-md border border-slate-200">
            @foreach ($providers as $p)
                @php $r = $results[$p['provider']] ?? null; @endphp
                <li wire:key="llm-{{ $p['provider'] }}" class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-slate-900">{{ $names[$p['provider']] ?? $p['provider'] }}</p>
                        <p class="text-xs text-slate-500 [overflow-wrap:anywhere]">
                            Model: {{ $p['model'] !== '' ? $p['model'] : 'belum diatur' }}
                            @if ($p['host']) · {{ $p['host'] }} @endif
                            @if ($p['needs_key']) · kunci API {{ $p['has_key'] ? 'terisi' : 'belum diisi' }} @endif
                        </p>
                    </div>
                    <span data-llm-result="{{ $p['provider'] }}" class="text-sm {{ $r === null ? 'text-slate-400' : ($r['reachable'] ? 'text-green-700' : 'text-red-700') }}">
                        {{ $r === null ? 'Belum diperiksa' : $reasons[$r['reason']] ?? $r['reason'] }}
                    </span>
                </li>
            @endforeach
        </ul>

        <button type="button" wire:click="check" wire:loading.attr="disabled" wire:target="check"
                class="mt-4 min-h-10 rounded-md bg-white px-4 text-sm font-medium text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50 disabled:opacity-50 {{ $focus }}">
            <span wire:loading.remove wire:target="check">Periksa koneksi</span>
            <span wire:loading wire:target="check" class="hidden">Memeriksa…</span>
        </button>
    @endif

    @if ($errorMessage)
        <p role="alert" class="mt-3 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">{{ $errorMessage }}</p>
    @endif
</section>
