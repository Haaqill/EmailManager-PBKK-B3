<x-app-layout>
    <div class="mx-auto max-w-4xl space-y-6 p-4 sm:p-6 lg:p-8">
        <div>
            <h1 class="text-xl font-semibold text-slate-900">Pengaturan</h1>
            <p class="mt-1 text-sm text-slate-600">Hubungkan akun Gmail dan periksa koneksi model AI.</p>
        </div>

        @include('batch.partials.demo-banner')

        <livewire:gmail-connection />
        <livewire:llm-status />
    </div>
</x-app-layout>
