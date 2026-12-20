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
        Senopati hanya bisa diakses dari jaringan kampus atau lewat VPN kampus; Ollama adalah cadangan di komputer ini.
        Model yang dipakai proses email tampil di halaman proses email.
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
                            @if ($p['needs_key']) · kunci API {{ $p['has_key'] ? 'terisi' : 'belum diisi' }}@if ($p['provider'] === 'senopati' && $p['has_key']) ({{ $keySource === 'pengaturan' ? 'dari Pengaturan' : 'dari .env' }})@endif @endif
                        </p>
                        @if ($p['provider'] === 'ollama' && $ollama !== null)
                            <p data-ollama-model class="mt-1 text-xs {{ $ollama['installed'] ? 'text-green-700' : 'text-amber-800' }}">
                                @if (! $ollama['reachable'])
                                    Ollama tidak terdeteksi di komputer ini.
                                    <a href="https://ollama.com/download" target="_blank" rel="noopener noreferrer" class="font-medium underline {{ $focus }}">Unduh Ollama<span class="sr-only"> (tab baru)</span></a>, pasang, lalu periksa lagi.
                                @elseif ($ollama['installed'])
                                    Model {{ $ollamaModel }} sudah terpasang.
                                @else
                                    Model {{ $ollamaModel }} belum terpasang.
                                @endif
                            </p>
                        @endif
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
        @if ($checkedAt !== null && $results !== [])
            <span class="mt-4 ml-3 text-xs text-slate-500">Diperiksa pukul {{ $checkedAt }}</span>
        @endif
    @endif

    {{-- Unduhan model Ollama cadangan: hanya ditawarkan bila Ollama terdeteksi dan model belum ada. --}}
    @php $pulling = ($pull['state'] ?? null) === 'pulling'; @endphp
    @if ($pulling || ($ollama !== null && $ollama['reachable'] && ! $ollama['installed']))
        <div class="mt-4 rounded-md border border-slate-200 bg-slate-50 p-3 text-sm" @if ($pulling) wire:poll.3s="refreshPull" @endif>
            @if ($pulling)
                <p aria-live="polite">Mengunduh model {{ $ollamaModel }}… {{ $pull['percent'] }}%</p>
                <div class="mt-2 h-2 overflow-hidden rounded bg-slate-200" aria-hidden="true">
                    <div class="h-2 bg-indigo-600" style="width: {{ $pull['percent'] }}%"></div>
                </div>
                <p class="mt-2 text-xs text-slate-500">Unduhan berjalan di latar belakang; halaman ini boleh ditinggal.</p>
            @else
                <p>Model cadangan dipakai saat Senopati tidak bisa dihubungi. Ukurannya beberapa GB.</p>
                @if (($pull['state'] ?? null) === 'failed')
                    <p class="mt-1 text-red-800">Unduhan sebelumnya gagal. Periksa koneksi internet lalu coba lagi.</p>
                @endif
                <button type="button" wire:click="pullModel" wire:loading.attr="disabled" wire:target="pullModel"
                        class="mt-2 min-h-10 rounded-md bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-500 disabled:opacity-50 {{ $focus }}">
                    Unduh model {{ $ollamaModel }}
                </button>
            @endif
        </div>
    @endif

    {{-- Kunci Senopati: disimpan terenkripsi di komputer ini, tidak pernah ditampilkan lagi. --}}
    <form wire:submit="saveKey" class="mt-6 border-t border-slate-200 pt-4">
        <label for="kunci-senopati" class="block text-sm font-medium text-slate-900">Kunci Senopati</label>
        <p id="petunjuk-kunci" class="mt-1 text-sm text-slate-600">
            Tempel kunci dari kelompok. Kunci disimpan terenkripsi di komputer ini dan tidak ditampilkan lagi.
            @if ($keySource === 'pengaturan') Mengisi kunci baru akan menggantikan kunci yang tersimpan. @endif
        </p>
        <div class="mt-2 flex flex-col gap-2 sm:flex-row">
            <input id="kunci-senopati" type="password" wire:model="senopatiKey" autocomplete="off" spellcheck="false"
                   maxlength="{{ \App\Services\Llm\LlmSettings::KEY_MAX }}"
                   aria-describedby="petunjuk-kunci @error('senopatiKey') galat-kunci @enderror"
                   @error('senopatiKey') aria-invalid="true" @enderror
                   class="min-h-10 min-w-0 flex-1 rounded-md border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
            <button type="submit" wire:loading.attr="disabled" wire:target="saveKey"
                    class="min-h-10 rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-500 disabled:opacity-50 {{ $focus }}">
                Simpan kunci
            </button>
        </div>
        @error('senopatiKey')
            <p id="galat-kunci" class="mt-1 text-sm text-red-700">{{ $message }}</p>
        @enderror
        @if ($keySource === 'pengaturan')
            <button type="button" wire:click="forgetKey" wire:confirm="Hapus kunci Senopati yang tersimpan di Pengaturan?"
                    class="mt-2 min-h-10 rounded-md px-3 text-sm font-medium text-red-700 hover:bg-red-50 {{ $focus }}">
                Hapus kunci tersimpan
            </button>
        @endif
    </form>

    @if ($notice)
        <p role="status" class="mt-3 rounded-md border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800">{{ $notice }}</p>
    @endif

    @if ($errorMessage)
        <p role="alert" class="mt-3 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">{{ $errorMessage }}</p>
    @endif
</section>
