@use('App\Enums\BatchStatus')
@use('App\Enums\UserRole')
@php
    $focus = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';
    $input = 'mt-1 block w-full rounded-md border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500';
    $cards = [
        ['label' => 'Pengguna', 'value' => $stats['users'], 'note' => $stats['admins'] . ' admin'],
        ['label' => 'Batch', 'value' => $stats['batches'], 'note' => $stats['batches_done'] . ' selesai'],
        ['label' => 'Thread terproses', 'value' => $stats['items_executed'], 'note' => 'dari ' . $stats['items'] . ' usulan'],
        ['label' => 'Sesi obrolan', 'value' => $stats['chat_sessions'], 'note' => 'tidak termasuk yang dihapus'],
    ];
@endphp

<x-app-layout>
    <div class="mx-auto max-w-6xl space-y-6 p-4 sm:p-6 lg:p-8">
        <div>
            <h1 class="text-xl font-semibold text-slate-900">Admin</h1>
            <p class="mt-1 text-sm text-slate-600">Ringkasan pemakaian. Isi email, obrolan, dan draf pengguna tidak ditampilkan di sini.</p>
        </div>

        <section aria-labelledby="judul-ringkasan">
            <h2 id="judul-ringkasan" class="sr-only">Ringkasan</h2>
            <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                @foreach ($cards as $card)
                    <div class="rounded-lg border border-slate-200 bg-white p-4">
                        <dt class="text-sm text-slate-600">{{ $card['label'] }}</dt>
                        <dd class="mt-1 text-2xl font-semibold text-slate-900">{{ number_format($card['value'], 0, ',', '.') }}</dd>
                        <dd class="text-xs text-slate-500">{{ $card['note'] }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>

        <section aria-labelledby="judul-status" class="rounded-lg border border-slate-200 bg-white p-4 sm:p-6">
            <h2 id="judul-status" class="font-semibold text-slate-900">Batch per status</h2>
            @if ($stats['batches'] === 0)
                <p class="mt-2 text-sm text-slate-500">Belum ada batch.</p>
            @else
                <ul class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
                    @foreach (BatchStatus::cases() as $case)
                        @php $n = (int) ($batchesByStatus[$case->value] ?? 0); @endphp
                        @if ($n > 0)
                            <li class="flex items-center justify-between rounded-md bg-slate-50 px-3 py-2 text-sm">
                                <span class="text-slate-700">{{ $case->label() }}</span>
                                <span class="font-semibold text-slate-900">{{ $n }}</span>
                            </li>
                        @endif
                    @endforeach
                </ul>
            @endif
        </section>

        <section aria-labelledby="judul-pengguna" class="rounded-lg border border-slate-200 bg-white p-4 sm:p-6">
            <h2 id="judul-pengguna" class="font-semibold text-slate-900">Pengguna</h2>

            <form method="GET" action="{{ route('admin') }}" role="search" class="mt-4 grid gap-3 sm:grid-cols-4 sm:items-end">
                <div class="sm:col-span-2">
                    <label for="cari" class="block text-sm font-medium text-slate-700">Cari nama atau email</label>
                    <input id="cari" type="search" name="q" value="{{ $filters['q'] }}" maxlength="100" class="{{ $input }}">
                </div>
                <div>
                    <label for="peran" class="block text-sm font-medium text-slate-700">Peran</label>
                    <select id="peran" name="role" class="{{ $input }}">
                        <option value="">Semua</option>
                        @foreach (UserRole::cases() as $r)
                            <option value="{{ $r->value }}" @selected($filters['role'] === $r->value)>{{ $r->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="status-batch" class="block text-sm font-medium text-slate-700">Punya batch berstatus</label>
                    <select id="status-batch" name="status" class="{{ $input }}">
                        <option value="">Semua</option>
                        @foreach (BatchStatus::cases() as $s)
                            <option value="{{ $s->value }}" @selected($filters['status'] === $s->value)>{{ $s->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex gap-2 sm:col-span-4">
                    <button type="submit" class="min-h-10 rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-500 {{ $focus }}">Terapkan</button>
                    <a href="{{ route('admin') }}" class="inline-flex min-h-10 items-center rounded-md px-3 text-sm font-medium text-slate-700 hover:bg-slate-100 {{ $focus }}">Atur ulang</a>
                </div>
            </form>

            @error('role') <p class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
            @error('status') <p class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror

            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead>
                        <tr class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">
                            <th scope="col" class="px-4 py-3">Nama</th>
                            <th scope="col" class="px-4 py-3">Email</th>
                            <th scope="col" class="px-4 py-3">Peran</th>
                            <th scope="col" class="px-4 py-3">Batch</th>
                            <th scope="col" class="px-4 py-3">Obrolan</th>
                            <th scope="col" class="px-4 py-3">Terdaftar</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 text-slate-700">
                        @forelse ($users as $u)
                            <tr>
                                <td class="px-4 py-3 [overflow-wrap:anywhere]">{{ $u->name }}</td>
                                <td class="px-4 py-3 [overflow-wrap:anywhere]">{{ $u->email }}</td>
                                <td class="px-4 py-3">{{ $u->role->label() }}</td>
                                <td class="px-4 py-3">{{ $u->batches_count }}</td>
                                <td class="px-4 py-3">{{ $u->chat_sessions_count }}</td>
                                <td class="px-4 py-3 whitespace-nowrap">{{ $u->created_at->format('d M Y') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-6 text-center text-slate-500">Tidak ada pengguna yang cocok.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-4">{{ $users->links() }}</div>
        </section>
    </div>
</x-app-layout>
