@props(['insumo', 'tamano' => 'md'])

@php
    $url = $insumo?->urlFotografia();
    $dimensiones = $tamano === 'lg' ? 'w-20 h-20' : 'w-10 h-10';
    $detalle = ['url' => $url, 'nombre' => $insumo?->nombre, 'subtitulo' => 'Unidad: '.$insumo?->unidad, 'codigo' => $insumo?->codigo_barras];
@endphp

<div wire:key="insumo-foto-{{ $insumo?->id ?? 'nuevo' }}-{{ substr(sha1((string) $url), 0, 8) }}" x-data="{ fallo: false }" class="shrink-0">
    @if($url)
        <button type="button" x-show="!fallo" data-foto="{{ json_encode($detalle, JSON_THROW_ON_ERROR) }}" x-on:click.stop.prevent="$dispatch('abrir-visor-foto', JSON.parse($el.dataset.foto))" title="Ver fotografía de {{ $insumo->nombre }}" class="{{ $dimensiones }} block rounded-lg overflow-hidden border border-gray-200 hover:border-red-500 focus:ring-2 focus:ring-red-500">
            <img src="{{ $url }}" alt="Fotografía de {{ $insumo->nombre }}" loading="lazy" decoding="async" x-on:error="fallo = true" class="w-full h-full object-cover">
        </button>
    @endif
    <span @if($url) x-show="fallo" style="display: none;" @endif title="Sin fotografía de referencia" class="{{ $dimensiones }} flex items-center justify-center rounded-lg bg-slate-100 border border-slate-200 text-slate-400">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 002 2v12a2 2 0 002 2z"/></svg>
    </span>
</div>
