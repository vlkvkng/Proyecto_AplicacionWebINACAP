@props(['preview' => null, 'insumo' => null, 'eliminar' => false])

<div class="space-y-2">
    <label class="block text-xs font-semibold text-gray-700 uppercase">Fotografía de referencia</label>
    @if($preview)
        <img src="{{ $preview }}" alt="Vista previa de la fotografía del insumo" class="w-20 h-20 rounded-lg object-cover border border-gray-200">
    @elseif($insumo?->tieneFotografia() && ! $eliminar)
        <div class="flex items-center gap-3">
            <x-insumo-foto-miniatura :insumo="$insumo" tamano="lg" />
            <button type="button" wire:click="$set('eliminarFotografia', true)" class="text-xs text-red-700 hover:underline">Quitar fotografía</button>
        </div>
    @elseif($eliminar)
        <p class="text-xs text-amber-800">La fotografía se quitará al guardar. <button type="button" wire:click="$set('eliminarFotografia', false)" class="underline">Deshacer</button></p>
    @endif
    <input type="file" wire:model="fotografia" accept="image/jpeg,image/png,image/webp" class="w-full text-sm text-gray-500">
    <p class="text-xs text-gray-500">JPG, PNG o WEBP. Máximo 5 MB. Se guarda en almacenamiento privado.</p>
    <p wire:loading wire:target="fotografia" class="text-xs text-gray-500">Cargando fotografía...</p>
    @error('fotografia') <p class="text-xs text-red-700">{{ $message }}</p> @enderror
</div>
