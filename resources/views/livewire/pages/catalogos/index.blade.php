<?php

use App\Models\Categoria;
use App\Models\Marca;
use App\Models\Subcategoria;
use App\Services\CatalogoService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component {
    public string $tipo = 'marcas';
    public string $buscar = '';
    public string $filtroEstado = '';
    public ?int $filtroMarcaId = null;
    public ?int $filtroCategoriaId = null;
    public ?int $filtroSubcategoriaId = null;
    public bool $mostrarModal = false;
    public ?int $registroId = null;
    public string $nombre = '';
    public ?int $marca_id = null;
    public ?int $categoria_id = null;
    public ?int $subcategoria_id = null;
    public string $abreviatura = '';
    public bool $permite_decimales = false;

    public function mount(): void
    {
        Gate::authorize('viewAny', Marca::class);
    }

    public function updatedTipo(): void
    {
        Gate::authorize('viewAny', app(CatalogoService::class)->clase($this->tipo));
        $this->cerrarModal();
        $this->buscar = '';
        $this->filtroEstado = '';
        $this->filtroMarcaId = null;
        $this->filtroCategoriaId = null;
        $this->filtroSubcategoriaId = null;
    }

    public function updatedCategoriaId(): void
    {
        $this->subcategoria_id = null;
    }

    public function updatedFiltroCategoriaId(): void
    {
        $this->filtroSubcategoriaId = null;
    }

    public function nuevo(): void
    {
        Gate::authorize('create', app(CatalogoService::class)->clase($this->tipo));
        $this->cerrarModal();
        $this->mostrarModal = true;
    }

    public function cerrarModal(): void
    {
        $this->reset(['mostrarModal', 'registroId', 'nombre', 'marca_id', 'categoria_id', 'subcategoria_id', 'abreviatura', 'permite_decimales']);
        $this->resetValidation();
    }

    public function registros()
    {
        $clase = app(CatalogoService::class)->clase($this->tipo);
        Gate::authorize('viewAny', $clase);
        $query = $clase::query();
        if ($this->tipo === 'modelos') {
            $query->with('marca', 'categoria', 'subcategoria');
        }

        return $query
            ->when(trim($this->buscar) !== '', fn ($q) => $q->whereRaw('LOWER(nombre) LIKE ?', ['%'.mb_strtolower(trim($this->buscar)).'%']))
            ->when($this->filtroEstado !== '', fn ($q) => $q->where('activo', $this->filtroEstado === 'activo'))
            ->when($this->tipo === 'modelos' && $this->filtroMarcaId, fn ($q) => $q->where('marca_id', (int) $this->filtroMarcaId))
            ->when($this->tipo === 'modelos' && $this->filtroCategoriaId, fn ($q) => $q->where('categoria_id', (int) $this->filtroCategoriaId))
            ->when($this->tipo === 'modelos' && $this->filtroSubcategoriaId, fn ($q) => $q->where('subcategoria_id', (int) $this->filtroSubcategoriaId))
            ->orderBy('nombre')
            ->get();
    }

    public function marcasFiltro()
    {
        return Marca::orderBy('nombre')->get();
    }

    public function categoriasFiltro()
    {
        return Categoria::orderBy('orden')->get();
    }

    public function subcategoriasFiltro()
    {
        return Subcategoria::when($this->filtroCategoriaId, fn ($q) => $q->where('categoria_id', (int) $this->filtroCategoriaId))
            ->orderBy('orden')
            ->get();
    }

    public function marcas()
    {
        return Marca::where('activo', true)->orderBy('nombre')->get();
    }

    public function categorias()
    {
        return Categoria::where('activo', true)->orderBy('orden')->get();
    }

    public function subcategorias()
    {
        if (! $this->categoria_id) {
            return collect();
        }

        return Subcategoria::where('activo', true)->where('categoria_id', (int) $this->categoria_id)->orderBy('orden')->get();
    }

    public function editar(int $id): void
    {
        $clase = app(CatalogoService::class)->clase($this->tipo);
        $registro = $clase::findOrFail($id);
        Gate::authorize('update', $registro);
        $this->registroId = $id;
        $this->nombre = $registro->nombre;
        $this->marca_id = $registro->marca_id;
        $this->categoria_id = $registro->categoria_id;
        $this->subcategoria_id = $registro->subcategoria_id;
        $this->abreviatura = $registro->abreviatura ?? '';
        $this->permite_decimales = (bool) $registro->permite_decimales;
        $this->resetValidation();
        $this->mostrarModal = true;
    }

    public function guardar(CatalogoService $service): void
    {
        $service->guardar($this->tipo, [
            'nombre' => $this->nombre, 'marca_id' => $this->marca_id, 'categoria_id' => $this->categoria_id,
            'subcategoria_id' => $this->subcategoria_id, 'abreviatura' => $this->abreviatura, 'permite_decimales' => $this->permite_decimales,
        ], $this->registroId);
        $this->cerrarModal();
        session()->flash('mensaje', 'Catálogo actualizado correctamente.');
    }

    public function alternarActivo(int $id, CatalogoService $service): void
    {
        $service->alternarActivo($this->tipo, $id);
        session()->flash('mensaje', 'Estado actualizado; los registros históricos se conservan.');
    }

    public function eliminar(int $id, CatalogoService $service): void
    {
        $service->eliminar($this->tipo, $id);
        session()->flash('mensaje', 'Registro eliminado correctamente.');
    }
}; ?>

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-5">
    <div class="bg-white border border-slate-200 rounded-xl p-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Catálogos</h1>
            <p class="text-sm text-slate-500 mt-1">Marcas, modelos y unidades compartidos. Las reservas se configuran desde la ficha del producto.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
        <x-intercambio-botones :modulo="$tipo" :filtros="['q' => $buscar]" />
        @can('create', app(CatalogoService::class)->clase($tipo))
            <button type="button" wire:click="nuevo" class="w-full sm:w-auto shrink-0 inline-flex items-center justify-center gap-2 px-4 py-2 bg-red-700 hover:bg-red-800 text-white font-medium text-sm rounded-md shadow-sm transition">
                <svg class="w-5 h-5" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                Agregar nuevo
            </button>
        @endcan
        </div>
    </div>
    @if(session()->has('mensaje'))
        <div class="bg-green-50 text-green-800 rounded-lg p-4 text-sm" role="status">{{ session('mensaje') }}</div>
    @endif
    <div class="flex flex-wrap gap-2" role="group" aria-label="Tipo de catálogo">
        @foreach(['marcas' => 'Marcas', 'modelos' => 'Modelos', 'unidades' => 'Unidades de medida', 'areas' => 'Áreas de proveedores'] as $clave => $titulo)
            @if($clave !== 'areas' || auth()->user()->isAdmin())
                <button type="button" wire:click="$set('tipo', '{{ $clave }}')" aria-pressed="{{ $tipo === $clave ? 'true' : 'false' }}" class="px-4 py-2 text-sm rounded-lg {{ $tipo === $clave ? 'bg-red-700 text-white' : 'bg-white border border-slate-200 text-slate-700' }}">{{ $titulo }}</button>
            @endif
        @endforeach
    </div>
    <div class="bg-white border border-slate-200 rounded-xl p-5 space-y-4">
        <label class="block text-sm font-medium sm:max-w-md">Buscar<input wire:model.live.debounce.300ms="buscar" type="search" class="block mt-1 w-full rounded-md border-slate-300 text-sm"></label>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <label class="block text-sm font-medium">Estado
                <select wire:model.live="filtroEstado" class="block mt-1 w-full rounded-md border-slate-300 text-sm">
                    <option value="">Todos</option>
                    <option value="activo">Activo</option>
                    <option value="inactivo">Inactivo</option>
                </select>
            </label>
            @if($tipo === 'modelos')
                <label class="block text-sm font-medium">Marca
                    <select wire:model.live="filtroMarcaId" class="block mt-1 w-full rounded-md border-slate-300 text-sm">
                        <option value="">Todas las marcas</option>
                        @foreach($this->marcasFiltro() as $marca)<option value="{{ $marca->id }}">{{ $marca->nombre }}{{ $marca->activo ? '' : ' (Inactivo)' }}</option>@endforeach
                    </select>
                </label>
                <label class="block text-sm font-medium">Categoría
                    <select wire:model.live="filtroCategoriaId" class="block mt-1 w-full rounded-md border-slate-300 text-sm">
                        <option value="">Todas las categorías</option>
                        @foreach($this->categoriasFiltro() as $categoria)<option value="{{ $categoria->id }}">{{ $categoria->nombre }}{{ $categoria->activo ? '' : ' (Inactivo)' }}</option>@endforeach
                    </select>
                </label>
                <label class="block text-sm font-medium">Subcategoría
                    <select wire:model.live="filtroSubcategoriaId" class="block mt-1 w-full rounded-md border-slate-300 text-sm">
                        <option value="">Todas las subcategorías</option>
                        @foreach($this->subcategoriasFiltro() as $subcategoria)<option value="{{ $subcategoria->id }}">{{ $subcategoria->nombre }}{{ $subcategoria->activo ? '' : ' (Inactivo)' }}</option>@endforeach
                    </select>
                </label>
            @endif
        </div>
        <div class="max-h-[60vh] overflow-auto overscroll-contain" tabindex="0" role="region" aria-label="Valores del catálogo">
            <table class="min-w-full text-sm divide-y divide-slate-200">
                <thead class="sticky top-0 z-10 bg-slate-50">
                    <tr>
                        <th class="p-3 text-left">{{ $tipo === 'modelos' ? 'Modelo' : 'Nombre' }}</th>
                        @if($tipo === 'modelos')
                            <th class="p-3 text-left">Marca</th>
                            <th class="p-3 text-left">Categoría</th>
                            <th class="p-3 text-left">Subcategoría</th>
                        @elseif($tipo === 'unidades')
                            <th class="p-3 text-left">Abreviatura</th>
                            <th class="p-3 text-left">Tipo de cantidad</th>
                        @endif
                        <th class="p-3 text-left">Estado</th>
                        @if(auth()->user()->isAdmin())
                            <th class="p-3 text-right">Acciones</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($this->registros() as $registro)
                        <tr wire:key="catalogo-{{ $tipo }}-{{ $registro->id }}">
                            <td class="p-3 font-medium">{{ $registro->nombre }}</td>
                            @if($tipo === 'modelos')
                                <td class="p-3">{{ $registro->marca->nombre }}</td>
                                <td class="p-3">{{ $registro->categoria?->nombre ?? '—' }}</td>
                                <td class="p-3">{{ $registro->subcategoria?->nombre ?? '—' }}</td>
                            @elseif($tipo === 'unidades')
                                <td class="p-3">{{ $registro->abreviatura }}</td>
                                <td class="p-3">{{ $registro->permite_decimales ? 'Decimales' : 'Enteros' }}</td>
                            @endif
                            <td class="p-3">
                                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-semibold {{ $registro->activo ? 'bg-green-100 text-green-800' : 'bg-gray-200 text-gray-700' }}">{{ $registro->activo ? 'Activo' : 'Inactivo' }}</span>
                            </td>
                            @can('update', $registro)
                                <td class="p-3 text-right whitespace-nowrap">
                                    <div class="flex flex-col items-end gap-2">
                                        <button type="button" wire:click="editar({{ $registro->id }})" class="text-red-700 underline">Editar</button>
                                        <button type="button" wire:click="alternarActivo({{ $registro->id }})" class="text-slate-600 underline">{{ $registro->activo ? 'Desactivar' : 'Activar' }}</button>
                                        @can('delete', $registro)
                                            <button type="button" wire:confirm="¿Eliminar definitivamente este registro?" wire:click="eliminar({{ $registro->id }})" class="text-red-700 underline">Eliminar</button>
                                        @endcan
                                    </div>
                                </td>
                            @endcan
                        </tr>
                    @empty
                        <tr><td colspan="{{ ($tipo === 'modelos' ? 5 : ($tipo === 'unidades' ? 4 : 2)) + (auth()->user()->isAdmin() ? 1 : 0) }}" class="p-6 text-center text-slate-500">Sin registros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($mostrarModal)
        <div x-data x-trap.inert.noscroll="true" x-on:keydown.escape.window="$wire.cerrarModal()" wire:click.self="cerrarModal" class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <form wire:submit="guardar" role="dialog" aria-modal="true" aria-labelledby="catalogo-modal-titulo" class="w-full max-w-lg bg-white rounded-xl shadow-xl p-6 space-y-5 max-h-[90vh] overflow-y-auto">
                <div class="flex items-center justify-between gap-4 border-b border-slate-200 pb-3">
                    <div>
                        <h2 id="catalogo-modal-titulo" class="text-lg font-bold text-slate-900">{{ $registroId ? 'Editar valor' : 'Agregar nuevo valor' }}</h2>
                        <p class="text-sm text-slate-500">{{ ['marcas' => 'Marcas', 'modelos' => 'Modelos', 'unidades' => 'Unidades de medida', 'areas' => 'Áreas de proveedores'][$tipo] }}</p>
                    </div>
                    <button type="button" wire:click="cerrarModal" aria-label="Cerrar formulario" class="text-slate-400 hover:text-slate-700 text-2xl leading-none">&times;</button>
                </div>
                @if($tipo === 'modelos')
                    <div>
                        <label for="catalogo-marca" class="block text-sm font-medium mb-1">Marca</label>
                        <select id="catalogo-marca" wire:model="marca_id" class="w-full rounded-md border-slate-300 text-sm">
                            <option value="">Seleccionar marca</option>
                            @foreach($this->marcas() as $marca)<option value="{{ $marca->id }}">{{ $marca->nombre }}</option>@endforeach
                        </select>
                        @error('marca_id') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="catalogo-categoria" class="block text-sm font-medium mb-1">Categoría</label>
                        <select id="catalogo-categoria" wire:model.live="categoria_id" class="w-full rounded-md border-slate-300 text-sm">
                            <option value="">Seleccionar categoría</option>
                            @foreach($this->categorias() as $categoria)<option value="{{ $categoria->id }}">{{ $categoria->nombre }}</option>@endforeach
                        </select>
                        @error('categoria_id') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="catalogo-subcategoria" class="block text-sm font-medium mb-1">Subcategoría</label>
                        <select id="catalogo-subcategoria" wire:model="subcategoria_id" @disabled(! $categoria_id) class="w-full rounded-md border-slate-300 text-sm disabled:bg-slate-100">
                            <option value="">Sin subcategoría</option>
                            @foreach($this->subcategorias() as $subcategoria)<option value="{{ $subcategoria->id }}">{{ $subcategoria->nombre }}</option>@endforeach
                        </select>
                        @error('subcategoria_id') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                    </div>
                @endif
                <div>
                    <label for="catalogo-nombre" class="block text-sm font-medium mb-1">{{ $tipo === 'modelos' ? 'Modelo' : 'Nombre' }}</label>
                    <input id="catalogo-nombre" wire:model="nombre" type="text" maxlength="255" class="w-full rounded-md border-slate-300 text-sm">
                    @error('nombre') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                    @error('clave') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                </div>
                @if($tipo === 'unidades')
                    <div>
                        <label for="catalogo-abreviatura" class="block text-sm font-medium mb-1">Abreviatura</label>
                        <input id="catalogo-abreviatura" wire:model="abreviatura" type="text" maxlength="20" placeholder="Ej.: m, kg, un" class="w-full rounded-md border-slate-300 text-sm">
                        @error('abreviatura') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                    </div>
                    <label class="flex gap-2 items-center text-sm"><input wire:model="permite_decimales" type="checkbox" class="rounded border-slate-300 text-red-700">Admite cantidades decimales</label>
                    @error('permite_decimales') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                @endif
                <div class="flex justify-end gap-3 border-t border-slate-200 pt-4">
                    <button type="button" wire:click="cerrarModal" class="px-4 py-2 text-sm text-slate-700 hover:bg-slate-100 rounded-md">Cancelar</button>
                    <button type="submit" wire:loading.attr="disabled" class="px-4 py-2 bg-red-700 hover:bg-red-800 text-white font-medium text-sm rounded-md disabled:opacity-50">{{ $registroId ? 'Guardar cambios' : 'Guardar' }}</button>
                </div>
            </form>
        </div>
    @endif
</div>
