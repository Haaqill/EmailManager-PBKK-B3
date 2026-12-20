@php
    $focus = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';
    $latency = fn (?int $ms) => $ms === null ? null
        : ($ms < 1000 ? $ms . ' ms' : number_format($ms / 1000, 1, ',', '.') . ' dtk');
@endphp

<section x-data="{ sent: '' }" aria-labelledby="judul-obrolan"
         class="flex h-[calc(100dvh-9rem)] min-h-[26rem] min-w-0 flex-col rounded-lg border border-slate-200 bg-white sm:h-[calc(100dvh-10rem)] lg:h-full lg:min-h-0">
    <h2 id="judul-obrolan" class="sr-only">Percakapan</h2>

    {{-- Hanya bagian ini yang bergulir. Ikut turun ke pesan terbaru selama pengguna berada di dekat
         bagian bawah; bila sedang membaca ke atas, posisi gulir dibiarkan. --}}
    <div x-data="{ stick: true }"
         x-init="$el.scrollTop = $el.scrollHeight;
                 new MutationObserver(() => { if (stick) $el.scrollTop = $el.scrollHeight })
                     .observe($el, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['style', 'class'] })"
         @scroll="stick = $el.scrollHeight - $el.scrollTop - $el.clientHeight < 80"
         @chat-sent.window="stick = true"
         class="min-h-0 flex-1 space-y-4 overflow-y-auto px-4 py-4 sm:px-6">
        <div aria-live="polite" class="space-y-4">
            @forelse ($messages as $message)
                @if ($message->role === 'user')
                    <div wire:key="pesan-{{ $message->id }}" class="flex justify-end">
                        <p class="max-w-[85%] select-text whitespace-pre-wrap break-words rounded-lg bg-indigo-600 px-4 py-2 text-sm text-white [overflow-wrap:anywhere]">{{ $message->content }}</p>
                    </div>
                @else
                    <div wire:key="pesan-{{ $message->id }}" class="max-w-[85%]">
                        <div class="chat-markdown rounded-lg bg-slate-100 px-4 py-2 [overflow-wrap:anywhere]">
                            {!! Str::markdown($message->content, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}
                        </div>
                        @if ($message->model)
                            <p class="mt-1 text-xs text-slate-500">
                                {{ $message->model }}@if ($latency($message->latency_ms)) · {{ $latency($message->latency_ms) }}@endif
                            </p>
                        @endif
                    </div>
                    @if ($message->batch_id)
                        <div wire:key="kartu-batch-{{ $message->batch_id }}" class="rounded-lg border border-slate-200 bg-slate-50 p-3 sm:p-4">
                            <p class="mb-3 text-xs text-slate-500">
                                Proses email #{{ $message->batch_id }} ·
                                <a href="{{ route('batch.show', $message->batch_id) }}" class="font-medium text-indigo-700 underline hover:text-indigo-600 {{ $focus }}">buka di halaman Proses email</a>
                            </p>
                            <livewire:batch-run :batch-id="$message->batch_id" :key="'batch-run-' . $message->batch_id" />
                        </div>
                    @endif
                @endif
            @empty
                <div wire:loading.remove wire:target="sendMessage" class="mx-auto max-w-md py-10 text-center">
                    <p class="font-medium text-slate-800">Mulai obrolan baru</p>
                    <p class="mt-1 text-sm text-slate-500">
                        Minta "proses 5 email terbaru" untuk meninjau usulan aksi di sini, atau tempel teks email
                        bila ingin dibantu merangkum, mengategorikan, atau menyusun draf balasan.
                    </p>
                </div>
            @endforelse
        </div>

        {{-- Selama memproses: pesan yang baru dikirim (optimistis) dan jawaban yang mengalir. --}}
        <div wire:loading.flex wire:target="sendMessage" class="hidden justify-end" aria-hidden="true">
            <p x-text="sent" class="max-w-[85%] select-text whitespace-pre-wrap break-words [overflow-wrap:anywhere] rounded-lg bg-indigo-600/80 px-4 py-2 text-sm text-white"></p>
        </div>
        {{-- Sesaat setelah kirim, sebelum job mulai: umpan balik langsung. --}}
        <div wire:loading.block wire:target="sendMessage, retry" class="hidden max-w-[85%]">
            <div aria-hidden="true" class="rounded-lg bg-slate-100 px-4 py-2 text-sm text-slate-800">
                <div class="animate-pulse text-xs italic text-slate-500">Mengirim…</div>
            </div>
        </div>

        {{-- Jawaban dibuat di antrean; kemajuannya dibaca tiap detik. Halaman tetap bebas dipakai. --}}
        @if ($generating)
            <div wire:poll.1s="tick" wire:loading.remove wire:target="sendMessage, retry" class="max-w-[85%]">
                <p role="status" class="sr-only">Asisten sedang menjawab…</p>
                <div aria-hidden="true" class="rounded-lg bg-slate-100 px-4 py-2 text-sm text-slate-800">
                    <div class="animate-pulse text-xs italic text-slate-500">{{ $progress['status'] !== '' ? $progress['status'] : 'Sedang menjawab…' }}</div>
                    @if ($progress['text'] !== '')
                        <div class="whitespace-pre-wrap break-words">{{ $progress['text'] }}</div>
                    @endif
                </div>
            </div>
        @endif

        @if ($error || $canRetry)
            <div wire:loading.remove wire:target="sendMessage, retry" role="alert"
                 class="flex flex-wrap items-center gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <span class="flex-1">{{ $error ?? 'Pesan terakhir belum dijawab.' }}</span>
                @if ($canRetry)
                    <button type="button" wire:click="retry" wire:loading.attr="disabled"
                            class="min-h-10 rounded-md bg-white px-3 text-sm font-medium text-red-800 ring-1 ring-inset ring-red-300 hover:bg-red-100 disabled:opacity-50 {{ $focus }}">
                        Coba lagi
                    </button>
                @endif
            </div>
        @endif
    </div>

    <form wire:submit="sendMessage" @submit="sent = $wire.prompt; $dispatch('chat-sent')" class="border-t border-slate-200 px-4 py-3 sm:px-6">
        <label for="prompt-obrolan" class="sr-only">Pesan</label>
        <div class="flex items-start gap-2">
            <textarea id="prompt-obrolan" wire:model="prompt" rows="2" maxlength="1000"
                      wire:loading.attr="disabled" wire:target="sendMessage, retry" @disabled($generating)
                      @keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); $el.form.requestSubmit(); }"
                      aria-describedby="petunjuk-prompt catatan-ai @error('prompt') galat-prompt @enderror"
                      @error('prompt') aria-invalid="true" @enderror
                      class="min-w-0 flex-1 resize-y rounded-md border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                      placeholder="Tulis pesan…"></textarea>
            <button type="submit" wire:loading.attr="disabled" wire:target="sendMessage, retry" @disabled($generating)
                    class="min-h-10 shrink-0 rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-500 disabled:cursor-not-allowed disabled:opacity-50 {{ $focus }}">
                Kirim
            </button>
        </div>
        @error('prompt')
            <p id="galat-prompt" class="mt-1 text-sm text-red-700">{{ $message }}</p>
        @enderror
        <p id="petunjuk-prompt" class="mt-1 text-xs text-slate-500">Enter untuk kirim, Shift+Enter untuk baris baru. Maksimal 1000 karakter.</p>
        <p id="catatan-ai" class="mt-1 text-xs text-slate-500">
            AI dapat membuat kesalahan. Jawaban obrolan belum disertai tingkat keyakinan; periksa kembali informasi penting.
        </p>
    </form>
</section>
