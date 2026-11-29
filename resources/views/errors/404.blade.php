<x-public-layout title="Halaman tidak ditemukan">
    <section class="mx-auto max-w-xl px-4 py-16 text-center sm:px-6">
        <p class="text-sm font-semibold text-indigo-700">404</p>
        <h1 class="mt-2 text-2xl font-semibold text-slate-900">Halaman tidak ditemukan</h1>
        <p class="mt-3 text-sm text-slate-600">
            Alamat yang Anda buka tidak ada, sudah dipindahkan, atau bukan milik akun Anda.
        </p>
        <a href="{{ auth()->check() ? route('chat') : url('/') }}"
           class="mt-6 inline-flex min-h-10 items-center rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">
            {{ auth()->check() ? 'Kembali ke Obrolan' : 'Kembali ke beranda' }}
        </a>
    </section>
</x-public-layout>
