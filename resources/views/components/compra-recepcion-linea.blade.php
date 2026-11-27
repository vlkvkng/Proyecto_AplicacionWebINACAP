@props(['prefijo', 'linea', 'indice', 'catalogos', 'pendientes' => false])
@php
    $tipo = $linea['tipo_item'] ?? (!empty($linea['insumo_id']) ? 'insumo' : 'otro');
    $maximo = $linea['pendiente'] ?? $linea['cantidad'] ?? 0;
    $ficha = $linea['ficha_equipo'] ?? [];
    $bloqueada = (bool) ($linea['ficha_bloqueada'] ?? false);
    $categoriaId = $ficha['categoria_id'] ?? null;
    $subcategoriaId = $ficha['subcategoria_id'] ?? null;
    $marcaId = $ficha['marca_id'] ?? null;
    $modeloId = $ficha['modelo_equipo_id'] ?? null;
    $modelosCategoria = $catalogos['modelos']->filter(fn ($modelo) => $modelo->categoria_id !== null && (int) $modelo->categoria_id === (int) $categoriaId);
    $modelosSubcategoria = $subcategoriaId
        ? $modelosCategoria->filter(fn ($modelo) => $modelo->subcategoria_id !== null && (int) $modelo->subcategoria_id === (int) $subcategoriaId)
        : $modelosCategoria;
    $modeloActual = $catalogos['modelos']->firstWhere('id', $modeloId);
    if ($modeloActual && ! $modelosSubcategoria->contains('id', $modeloActual->id)) {
        $modelosSubcategoria->push($modeloActual);
    }
    $marcasFiltradas = $catalogos['marcas']->filter(fn ($marca) => $modelosSubcategoria->contains('marca_id', $marca->id));
    $marcaActual = $catalogos['marcas']->firstWhere('id', $marcaId);
    if ($marcaActual && ! $marcasFiltradas->contains('id', $marcaActual->id)) {
        $marcasFiltradas->push($marcaActual);
    }
    $modelosFiltrados = $modelosSubcategoria->filter(fn ($modelo) => empty($marcaId) || (int) $modelo->marca_id === (int) $marcaId);
@endphp
@if($tipo !== 'otro')
    <div class="p-3 border border-slate-200 rounded-lg bg-white space-y-3">
        <div class="flex flex-wrap items-end gap-3">
            <label class="text-xs font-semibold text-slate-700">{{ $pendientes ? 'Recibir en esta entrega' : 'Recibido ahora' }} (máx. {{ (float)$maximo }})
                <input wire:model="{{ $prefijo }}.cantidad_recibida" type="number" min="0" max="{{ $maximo }}" step="{{ $tipo === 'equipo' ? '1' : '0.01' }}" class="block mt-1 w-28 text-sm rounded-md border-slate-300">
            </label>
            @if($tipo === 'equipo')<button type="button" wire:click="prepararUnidades({{ $indice }}, {{ $pendientes ? 'true' : 'false' }})" class="px-3 py-2 text-xs font-semibold border border-red-200 rounded-md text-red-700 hover:bg-red-50">Completar unidades</button>@endif
        </div>
        <p class="text-xs text-slate-500">Indique solo lo que llegó físicamente. Cero deja esta línea pendiente de recepción.</p>
        @if($tipo === 'equipo')
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <label class="text-xs font-semibold text-slate-700 sm:col-span-2">Nombre del equipo<input wire:model="{{ $prefijo }}.ficha_equipo.nombre" @disabled($bloqueada) class="block mt-1 w-full text-sm rounded-md border-slate-300 disabled:bg-slate-100"></label>
                <label class="text-xs font-semibold text-slate-700">Categoría
                    <select wire:model.live="{{ $prefijo }}.ficha_equipo.categoria_id" @disabled($bloqueada) class="block mt-1 w-full text-sm rounded-md border-slate-300 disabled:bg-slate-100"><option value="">Seleccionar categoría</option>@foreach($catalogos['categorias'] as $categoria)<option value="{{ $categoria->id }}">{{ $categoria->nombre }}</option>@endforeach</select>
                </label>
                <label class="text-xs font-semibold text-slate-700">Subcategoría
                    <select wire:model.live="{{ $prefijo }}.ficha_equipo.subcategoria_id" @disabled($bloqueada || empty($categoriaId)) class="block mt-1 w-full text-sm rounded-md border-slate-300 disabled:bg-slate-100"><option value="">Todas las subcategorías</option>@foreach($catalogos['subcategorias']->where('categoria_id', $categoriaId) as $sub)<option value="{{ $sub->id }}">{{ $sub->nombre }}</option>@endforeach</select>
                </label>
                <label class="text-xs font-semibold text-slate-700">Marca
                    <select wire:model.live="{{ $prefijo }}.ficha_equipo.marca_id" @disabled($bloqueada || empty($categoriaId)) class="block mt-1 w-full text-sm rounded-md border-slate-300 disabled:bg-slate-100"><option value="">Seleccionar marca</option>@foreach($marcasFiltradas as $marca)<option value="{{ $marca->id }}">{{ $marca->nombre }}</option>@endforeach</select>
                </label>
                <label class="text-xs font-semibold text-slate-700">Modelo
                    <select wire:model.live="{{ $prefijo }}.ficha_equipo.modelo_equipo_id" @disabled($bloqueada || empty($marcaId)) class="block mt-1 w-full text-sm rounded-md border-slate-300 disabled:bg-slate-100"><option value="">Seleccionar modelo</option>@foreach($modelosFiltrados as $modelo)<option value="{{ $modelo->id }}">{{ $modelo->nombre }}</option>@endforeach</select>
                </label>
                <label class="text-xs font-semibold text-slate-700">Ubicación por defecto para nuevas unidades
                    <select wire:model="{{ $prefijo }}.ubicacion_id" class="block mt-1 w-full text-sm rounded-md border-slate-300"><option value="">Seleccionar ubicación</option>@foreach($catalogos['ubicaciones'] as $ubicacion)<option value="{{ $ubicacion->id }}">{{ $ubicacion->nombre }}</option>@endforeach</select>
                </label>
            </div>
            @if($bloqueada)<p class="text-xs text-slate-500">Esta línea ya tiene unidades recibidas. Las siguientes utilizarán la misma ficha base.</p>@else<p class="text-xs text-slate-500">La ficha base se completa al recibir la primera unidad. Puede registrar la factura con cero unidades mientras espera la entrega.</p>@endif
            <div class="flex flex-wrap items-center gap-3 text-xs"><a href="{{ route('panol.catalogos') }}" target="_blank" rel="noopener" class="text-red-700 underline">Registrar marca o modelo</a><button type="button" wire:click="$refresh" class="text-slate-600 underline">Actualizar catálogos</button></div>
            <div x-data data-unidades-recepcion class="space-y-2 max-h-72 overflow-y-auto overscroll-contain">
                @foreach($linea['unidades'] ?? [] as $j => $unidad)
                    <div wire:key="{{ str_replace('.', '-', $prefijo) }}-unidad-{{ $j }}" class="grid grid-cols-1 sm:grid-cols-2 gap-2 bg-slate-50 border border-slate-200 rounded-md p-3">
                        <label class="text-xs font-semibold text-slate-700">Unidad {{ $j + 1 }} · Número de serie<input data-serie-equipo wire:model="{{ $prefijo }}.unidades.{{ $j }}.numero_serie" x-on:keydown.enter.prevent="const campos = [...$el.closest('[data-unidades-recepcion]').querySelectorAll('[data-serie-equipo]')]; campos[campos.indexOf($el) + 1]?.focus()" maxlength="255" placeholder="Escanear o escribir serie real" class="block mt-1 w-full text-sm rounded-md border-slate-300"></label>
                        <label class="text-xs font-semibold text-slate-700">Ubicación<select wire:model="{{ $prefijo }}.unidades.{{ $j }}.ubicacion_id" class="block mt-1 w-full text-sm rounded-md border-slate-300"><option value="">Seleccionar ubicación</option>@foreach($catalogos['ubicaciones'] as $ubicacion)<option value="{{ $ubicacion->id }}">{{ $ubicacion->nombre }}</option>@endforeach</select></label>
                        <label class="flex items-center gap-2 text-xs sm:col-span-2"><input wire:model="{{ $prefijo }}.unidades.{{ $j }}.reservado_clases" type="checkbox" class="rounded text-red-700 border-slate-300">Exclusivo para clases (bloquear solo a estudiantes)</label>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
@endif
