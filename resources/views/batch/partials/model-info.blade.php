@php
    $providerNames = ['senopati' => 'Senopati', 'ollama' => 'Ollama, lokal', 'campus' => 'LLM kampus'];
    $used = collect($models)->map(fn (array $m) => $m['provider'] === 'mock'
        ? 'model tiruan (bukan AI)'
        : $m['model'] . ' (' . ($providerNames[$m['provider']] ?? $m['provider']) . ')');
@endphp

<p class="text-sm text-slate-600 [overflow-wrap:anywhere]">
    Diproses oleh: <span class="font-medium text-slate-900">{{ $used->join(', lalu ') }}</span>
</p>

@if (collect($models)->contains('fallback', true))
    <p role="status" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        Model cadangan dipakai karena model utama tidak tersedia. Periksa usulan dengan lebih teliti.
    </p>
@endif
