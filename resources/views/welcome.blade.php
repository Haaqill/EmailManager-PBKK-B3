<x-public-layout>
    <section class="mx-auto max-w-5xl px-4 py-12 sm:px-6 sm:py-20">
        <p class="text-sm font-medium text-indigo-700">AGIM · Agentic Gmail Inbox Manager</p>
        <h1 class="mt-2 max-w-2xl text-3xl font-semibold tracking-tight text-slate-900 sm:text-4xl">
            Inbox Gmail yang rapi, tanpa kehilangan kendali.
        </h1>
        <p class="mt-4 max-w-2xl text-base text-slate-600 sm:text-lg">
            Agen AI memilah email kuliah Anda: memberi label kategori dan prioritas, mengusulkan arsip,
            dan menyiapkan draf balasan. Tidak ada yang dijalankan sebelum Anda menyetujuinya.
        </p>
        <div class="mt-8 flex flex-col gap-3 sm:flex-row">
            @auth
                <a href="{{ route('batch') }}"
                   class="inline-flex min-h-11 items-center justify-center rounded-md bg-indigo-600 px-5 text-sm font-semibold text-white hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">
                    Proses email sekarang
                </a>
            @else
                <a href="{{ route('register') }}"
                   class="inline-flex min-h-11 items-center justify-center rounded-md bg-indigo-600 px-5 text-sm font-semibold text-white hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">
                    Buat akun
                </a>
                <a href="{{ route('login') }}"
                   class="inline-flex min-h-11 items-center justify-center rounded-md bg-white px-5 text-sm font-semibold text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">
                    Saya sudah punya akun
                </a>
            @endauth
        </div>
    </section>

    <section aria-labelledby="judul-cara" class="border-t border-slate-200 bg-white">
        <div class="mx-auto max-w-5xl px-4 py-12 sm:px-6">
            <h2 id="judul-cara" class="text-lg font-semibold text-slate-900">Cara kerjanya</h2>
            <ol class="mt-6 grid gap-6 sm:grid-cols-3">
                <li>
                    <p class="text-sm font-semibold text-indigo-700">1. Pindai</p>
                    <p class="mt-1 text-sm text-slate-600">Agen membaca hingga 10 email terbaru yang belum dibaca.</p>
                </li>
                <li>
                    <p class="text-sm font-semibold text-indigo-700">2. Tinjau</p>
                    <p class="mt-1 text-sm text-slate-600">Anda melihat usulan kategori, prioritas, aksi, dan draf balasan, lalu menyetujui atau menolaknya satu per satu.</p>
                </li>
                <li>
                    <p class="text-sm font-semibold text-indigo-700">3. Jalankan</p>
                    <p class="mt-1 text-sm text-slate-600">Hanya aksi yang disetujui yang dijalankan. Laporan menunjukkan hasilnya.</p>
                </li>
            </ol>
        </div>
    </section>

    <section aria-labelledby="judul-prinsip" class="mx-auto max-w-5xl px-4 py-12 sm:px-6">
        <h2 id="judul-prinsip" class="text-lg font-semibold text-slate-900">Prinsip</h2>
        <ul class="mt-6 grid gap-4 sm:grid-cols-2">
            <li class="rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-sm font-semibold text-slate-900">Persetujuan manusia</p>
                <p class="mt-1 text-sm text-slate-600">Setiap aksi menunggu persetujuan Anda. Memindahkan ke Sampah butuh konfirmasi tersendiri.</p>
            </li>
            <li class="rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-sm font-semibold text-slate-900">Tidak mengirim, tidak menghapus</p>
                <p class="mt-1 text-sm text-slate-600">Agen hanya menyimpan draf balasan. Email tidak pernah dikirim atau dihapus permanen.</p>
            </li>
            <li class="rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-sm font-semibold text-slate-900">Data pribadi diredaksi</p>
                <p class="mt-1 text-sm text-slate-600">Nama, alamat email, dan nomor telepon diganti placeholder sebelum isi email dikirim ke model AI.</p>
            </li>
            <li class="rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-sm font-semibold text-slate-900">AI bisa keliru</p>
                <p class="mt-1 text-sm text-slate-600">Usulan dan tingkat keyakinan model adalah perkiraan. Periksa sebelum menyetujui.</p>
            </li>
        </ul>
    </section>
</x-public-layout>
