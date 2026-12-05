@props([
    'equipo' => null,
    'tamano' => 'md',
])

@php
    $clasesTamano = match ($tamano) {
        'sm' => 'w-8 h-8 rounded-md',
        'lg' => 'w-20 h-20 rounded-lg',
        default => 'w-10 h-10 rounded-md',
    };
    $clasesIcono = match ($tamano) {
        'sm' => 'w-4 h-4',
        'lg' => 'w-8 h-8',
        default => 'w-5 h-5',
    };
    $url = $equipo?->urlFotografia();
@endphp

@if($url)
    @php
        $detalle = [
            'url' => $url,
            'nombre' => $equipo->nombre,
            'subtitulo' => trim("{$equipo->marca} {$equipo->modelo}"),
            'codigo' => $equipo->codigo_barras,
            'serie' => $equipo->numero_serie,
        ];
    @endphp
    <div
        wire:key="equipo-foto-{{ $equipo->id }}-{{ substr(sha1($url), 0, 8) }}"
        x-data="{ fallo: false }"
        class="shrink-0"
    >
        <button
            type="button"
            x-show="!fallo"
            data-foto="{{ json_encode($detalle, JSON_THROW_ON_ERROR) }}"
            x-on:click.stop.prevent="$dispatch('abrir-visor-foto', JSON.parse($el.dataset.foto))"
            title="Ver fotografía de referencia"
            aria-label="Ver fotografía de referencia de {{ $equipo->nombre }}"
            class="group relative {{ $clasesTamano }} overflow-hidden border border-gray-200 bg-white hover:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-500 transition block"
        >
            <img
                src="{{ $url }}"
                alt="Fotografía de {{ $equipo->nombre }}"
                loading="lazy"
                decoding="async"
                x-on:error="fallo = true"
                class="w-full h-full object-cover"
            >
            <span class="absolute inset-0 bg-gray-900/35 opacity-0 group-hover:opacity-100 transition flex items-center justify-center text-white" aria-hidden="true">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M11 19a8 8 0 100-16 8 8 0 000 16z" />
                </svg>
            </span>
        </button>
        <span
            x-show="fallo"
            style="display: none;"
            title="Sin fotografía de referencia"
            class="{{ $clasesTamano }} bg-slate-100 border border-slate-200 text-slate-400 flex items-center justify-center"
        >
            <svg class="{{ $clasesIcono }}" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
            </svg>
        </span>
    </div>
@else
    <span
        wire:key="equipo-sin-foto-{{ $equipo?->id ?? 'none' }}"
        title="Sin fotografía de referencia"
        aria-label="Sin fotografía de referencia"
        class="shrink-0 {{ $clasesTamano }} bg-slate-100 border border-slate-200 text-slate-400 flex items-center justify-center"
    >
        <svg class="{{ $clasesIcono }}" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
        </svg>
    </span>
@endif
