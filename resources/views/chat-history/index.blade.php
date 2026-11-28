@php
    $focus = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';
@endphp

<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            Riwayat Obrolan
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto space-y-6 sm:px-6 lg:px-8">
            @if (session('status'))
                <p role="status" class="mx-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 sm:mx-0">
                    {{ session('status') }}
                </p>
            @endif

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6 text-gray-900">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead>
                                <tr class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wider text-gray-600">
                                    <th class="px-4 py-3">Judul</th>
                                    <th class="px-4 py-3">Mode</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3">Pesan</th>
                                    <th class="px-4 py-3">Log</th>
                                    <th class="px-4 py-3">Waktu</th>
                                    <th class="px-4 py-3"><span class="sr-only">Aksi</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 text-sm text-gray-700">
                                @forelse ($sessions as $session)
                                    <tr>
                                        <td class="px-4 py-3">
                                            <a href="{{ route('riwayat.show', $session) }}" class="text-indigo-600 hover:underline [overflow-wrap:anywhere]">
                                                {{ $session->title ?: 'Tanpa judul' }}
                                            </a>
                                            @if ($session->mode === 'chat')
                                                <a href="{{ route('chat.show', $session) }}" class="ml-2 text-xs text-slate-500 hover:text-indigo-700 hover:underline">
                                                    Lanjutkan<span class="sr-only"> obrolan {{ $session->title }}</span>
                                                </a>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 uppercase">{{ $session->mode }}</td>
                                        <td class="px-4 py-3">{{ $session->status }}</td>
                                        <td class="px-4 py-3">{{ $session->messages_count }}</td>
                                        <td class="px-4 py-3">{{ $session->tool_logs_count }}</td>
                                        <td class="px-4 py-3">{{ $session->updated_at->format('d M Y, H:i') }}</td>
                                        <td class="px-4 py-3 text-right">
                                            <form method="POST" action="{{ route('riwayat.destroy', $session) }}"
                                                  onsubmit="return confirm('Hapus obrolan ini? Anda masih bisa memulihkannya selama {{ \App\Models\ChatSession::RETENTION_DAYS }} hari.')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit"
                                                        class="min-h-10 rounded-md px-3 text-xs font-medium text-red-700 hover:bg-red-50 {{ $focus }}">
                                                    Hapus<span class="sr-only"> obrolan {{ $session->title ?: 'tanpa judul' }}</span>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="px-4 py-6 text-center text-gray-500">
                                            Belum ada riwayat obrolan.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-6">
                        {{ $sessions->links() }}
                    </div>
                </div>
            </div>

            @if ($trashed->isNotEmpty())
                <section aria-labelledby="judul-terhapus" class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 id="judul-terhapus" class="font-semibold text-gray-900">Baru dihapus</h3>
                        <p class="mt-1 text-sm text-gray-600">
                            Obrolan di sini dihapus permanen {{ \App\Models\ChatSession::RETENTION_DAYS }} hari setelah Anda menghapusnya.
                        </p>
                        <ul class="mt-4 divide-y divide-gray-100">
                            @foreach ($trashed as $session)
                                <li class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div class="min-w-0">
                                        <p class="text-sm font-medium text-gray-900 [overflow-wrap:anywhere]">{{ $session->title ?: 'Tanpa judul' }}</p>
                                        <p class="text-xs text-gray-500">
                                            Dihapus {{ $session->deleted_at->format('d M Y, H:i') }} ·
                                            @php $days = $session->daysUntilPurge(); @endphp
                                            {{ $days > 0 ? "dihapus permanen dalam {$days} hari" : 'dihapus permanen hari ini' }}
                                        </p>
                                    </div>
                                    <form method="POST" action="{{ route('riwayat.restore', $session->id) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button type="submit"
                                                class="min-h-10 rounded-md bg-white px-3 text-sm font-medium text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50 {{ $focus }}">
                                            Pulihkan<span class="sr-only"> obrolan {{ $session->title ?: 'tanpa judul' }}</span>
                                        </button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
