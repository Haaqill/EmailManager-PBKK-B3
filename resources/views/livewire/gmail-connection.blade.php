@php
    $focus = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';
    $waiting = $this->isWaiting();
    [$label, $badge] = match ($status) {
        'connected' => ['Terhubung', 'bg-green-50 text-green-800 ring-green-200'],
        'expired' => ['Sesi kedaluwarsa', 'bg-amber-50 text-amber-900 ring-amber-200'],
        'not_connected' => ['Belum terhubung', 'bg-slate-100 text-slate-700 ring-slate-200'],
        default => ['Tidak diketahui', 'bg-slate-100 text-slate-700 ring-slate-200'],
    };
@endphp

<section aria-labelledby="judul-gmail" class="rounded-lg border border-slate-200 bg-white p-4 sm:p-6"
         @if ($waiting) wire:poll.2s="refreshStatus" @endif>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 id="judul-gmail" class="font-semibold text-slate-900">Akun Gmail</h2>
        <span aria-live="polite" data-gmail-status="{{ $status ?? 'unknown' }}"
              class="rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset {{ $badge }}">{{ $label }}</span>
    </div>

    <p class="mt-2 text-sm text-slate-600">
        Agen membaca email hanya saat Anda memulai proses email, dan tidak pernah mengirim atau menghapus email.
        Token Gmail disimpan oleh agen di komputer ini, tidak di aplikasi web.
    </p>
    @if ($status !== 'connected' && ! $waiting)
        <p class="mt-2 text-sm text-slate-600">
            Halaman Google akan langsung memilih <span class="font-medium text-slate-800">{{ auth()->user()->email }}</span>
            bila itu akun Google. Anda tetap bisa memilih akun lain.
        </p>
    @endif

    @if ($status === 'expired')
        <p class="mt-2 text-sm text-amber-900">Izin Gmail sudah kedaluwarsa atau dicabut. Selama masa uji, izin berakhir sekitar 7 hari sekali. Hubungkan ulang untuk melanjutkan.</p>
    @endif

    @if ($waiting)
        <div class="mt-4 rounded-md border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-900">
            <p>Selesaikan login di halaman Google, lalu kembali ke sini. Status diperbarui otomatis.</p>
            @if ($authUrl)
                <a href="{{ $authUrl }}" target="_blank" rel="noopener noreferrer"
                   @if ($this->isDesktop()) wire:click.prevent="openLogin" @endif
                   class="mt-3 inline-flex min-h-10 items-center rounded-md bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-500 {{ $focus }}">
                    Buka halaman login Google<span class="sr-only"> (tab baru)</span>
                </a>
            @endif
            <button type="button" wire:click="cancelWaiting"
                    class="ml-0 mt-3 min-h-10 rounded-md bg-white px-4 font-medium text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50 sm:ml-2 {{ $focus }}">
                Batal
            </button>
        </div>
    @elseif ($status !== 'connected')
        <button type="button" wire:click="connect" wire:loading.attr="disabled" wire:target="connect"
                class="mt-4 min-h-10 rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-500 disabled:cursor-not-allowed disabled:opacity-50 {{ $focus }}">
            {{ $status === 'expired' ? 'Hubungkan ulang Gmail' : 'Hubungkan Gmail' }}
        </button>
    @endif

    @if ($status === 'connected' || $status === 'expired')
        <button type="button" wire:click="disconnect" wire:loading.attr="disabled" wire:target="disconnect"
                wire:confirm="Putuskan Gmail? Izin AGIM di akun Google Anda dicabut dan token dihapus dari komputer ini. Anda bisa menghubungkannya lagi kapan saja."
                class="mt-4 min-h-10 rounded-md bg-white px-4 text-sm font-medium text-red-700 ring-1 ring-inset ring-red-200 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-50 {{ $focus }}">
            Putuskan Gmail
        </button>
    @endif

    <button type="button" wire:click="refreshStatus" wire:loading.attr="disabled" wire:target="refreshStatus"
            class="mt-4 min-h-10 rounded-md px-3 text-sm font-medium text-slate-700 hover:bg-slate-100 {{ $focus }}">
        Periksa ulang
    </button>

    @if ($errorMessage)
        <p role="alert" class="mt-3 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">{{ $errorMessage }}</p>
    @endif
</section>
