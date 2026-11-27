@props(['modulo', 'filtros' => [], 'etiqueta' => 'Exportar CSV'])

<div {{ $attributes->merge(['class' => 'flex flex-wrap items-center gap-2']) }}>
    @can('datos.exportar', $modulo)
        <a href="{{ route('datos.exportar', ['modulo' => $modulo, ...$filtros]) }}" class="inline-flex items-center justify-center gap-1.5 px-3 py-2 text-xs font-semibold text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50">
            <svg class="w-4 h-4" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v12m0 0l-4-4m4 4l4-4M4 16v4h16v-4"/></svg>
            {{ $etiqueta }}
        </a>
    @endcan
    @can('datos.importar', $modulo)
        <a href="{{ route('datos.index', ['modulo' => $modulo]) }}" wire:navigate class="inline-flex items-center justify-center gap-1.5 px-3 py-2 text-xs font-semibold text-red-700 bg-red-50 border border-red-200 rounded-md hover:bg-red-100">
            <svg class="w-4 h-4" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 16V4m0 0l-4 4m4-4l4 4M4 16v4h16v-4"/></svg>
            Importar CSV
        </a>
    @endcan
</div>
