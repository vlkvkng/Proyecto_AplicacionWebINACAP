<?php

use App\Models\Insumo;
use App\Models\CambioUnidadInsumo;
use App\Models\UnidadMedida;
use App\Services\CatalogoService;
use App\Services\FormatoHelper;
use App\Models\MovimientoInventario;
use App\Models\Ubicacion;
use App\Services\InventarioService;
use App\Services\UbicacionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.app')] class extends Component
{
    use WithFileUploads;

    public string $buscar = '';
    public bool $soloCriticos = false;
    public ?int $filtroUbicacionId = null;

    // Modal Crear Insumo
    public bool $mostrarModalCrear = false;
    public string $codigo_barras = '';
    public string $nombre = '';
    public string $unidad = 'unidad';
    public bool $es_retornable = false;
    public float $stock_actual = 0;
    public float $stock_minimo = 5;
    public float $stock_minimo_clases = 0;
    public bool $mostrarNuevaUnidad = false;
    public string $nuevaUnidad = '';
    public string $abreviaturaUnidad = '';
    public bool $decimalesUnidad = false;
    public string $minimoReposicion = '';
    public string $reservaClases = '';
    public ?int $ubicacion_id = null;
    public $fotografia = null;
    public bool $eliminarFotografia = false;
    #[Locked]
    public ?int $insumoEditarId = null;

    // Modal Movimiento (Ingreso / Salida / Ajuste)
    public bool $mostrarModalMovimiento = false;
    public ?int $insumoSeleccionadoId = null;
    public string $tipoOperacion = 'ingreso'; // ingreso, salida, ajuste
    public ?float $cantidadMovimiento = null;
    public string $justificacionAjuste = '';
    public string $unidadAjuste = '';
    #[Locked]
    public string $unidadOriginalAjuste = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Insumo::class);
        $primera = Ubicacion::first();
        if ($primera) {
            $this->ubicacion_id = $primera->id;
        }
    }

    public function insumos()
    {
        $query = Insumo::with(['ubicacion.carrera', 'ubicacion.padre']);

        if (trim($this->buscar) !== '') {
            $t = '%' . trim($this->buscar) . '%';
            $query->where(function ($q) use ($t) {
                $q->where('nombre', 'LIKE', $t)
                  ->orWhere('codigo_barras', 'LIKE', $t);
            });
        }

        if ($this->soloCriticos) {
            $query->whereRaw('stock_actual <= stock_minimo');
        }

        if ($this->filtroUbicacionId) {
            $query->where('ubicacion_id', $this->filtroUbicacionId);
        }

        return $query->orderBy('nombre')->get();
    }

    public function ubicaciones()
    {
        return Ubicacion::with('carrera')->orderBy('nombre')->get();
    }

    public function unidades()
    {
        return UnidadMedida::where('activo', true)->orderBy('nombre')->get();
    }

    public function pasoUnidad(string $unidad): string
    {
        return UnidadMedida::permiteDecimalesPara($unidad) ? '0.01' : '1';
    }

    public function agregarUnidad(CatalogoService $service): void
    {
        $this->validate(['nuevaUnidad' => 'required|string|max:255', 'abreviaturaUnidad' => 'required|string|max:20']);
        $registro = $service->guardar('unidades', ['nombre' => $this->nuevaUnidad, 'abreviatura' => $this->abreviaturaUnidad, 'permite_decimales' => $this->decimalesUnidad]);
        $this->unidad = $registro->nombre;
        $this->reset(['nuevaUnidad', 'abreviaturaUnidad', 'decimalesUnidad', 'mostrarNuevaUnidad']);
    }

    public function insumoMovimiento(): ?Insumo
    {
        return $this->insumoSeleccionadoId ? Insumo::find($this->insumoSeleccionadoId) : null;
    }

    public function ultimoCambioUnidad(): ?CambioUnidadInsumo
    {
        return $this->insumoSeleccionadoId
            ? CambioUnidadInsumo::with('usuario')->where('insumo_id', $this->insumoSeleccionadoId)->latest('id')->first()
            : null;
    }

    public function updatedUnidadAjuste(string $valor): void
    {
        $this->cantidadMovimiento = null;
        if ($valor === $this->unidadOriginalAjuste) {
            $insumo = $this->insumoMovimiento();
            $this->minimoReposicion = (string) $insumo?->stock_minimo;
            $this->reservaClases = (string) $insumo?->stock_minimo_clases;
        } else {
            $this->minimoReposicion = '';
            $this->reservaClases = '';
        }
        $this->resetValidation();
    }

    public function totalCriticos(): int
    {
        return Insumo::whereRaw('stock_actual <= stock_minimo')->count();
    }

    public function insumosCriticos()
    {
        return Insumo::with(['ubicacion.carrera'])
            ->whereRaw('stock_actual <= stock_minimo')
            ->orderBy('stock_actual')
            ->get();
    }

    public function abrirModalCrear(): void
    {
        Gate::authorize('create', Insumo::class);
        $this->resetErrorBag();
        $this->reset(['fotografia', 'eliminarFotografia', 'insumoEditarId', 'mostrarNuevaUnidad']);
        $this->codigo_barras = 'INS-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $this->nombre = '';
        $this->unidad = UnidadMedida::where('activo', true)->where('clave', 'unidad')->value('nombre') ?? UnidadMedida::where('activo', true)->orderBy('nombre')->value('nombre') ?? '';
        $this->es_retornable = false;
        $this->stock_actual = 0;
        $this->stock_minimo = 5;
        $this->stock_minimo_clases = 0;
        $this->mostrarModalCrear = true;
    }

    public function guardarInsumo(InventarioService $inventarioService): void
    {
        $insumo = $this->insumoEditarId ? Insumo::findOrFail($this->insumoEditarId) : null;
        Gate::authorize($insumo ? 'update' : 'create', $insumo ?? Insumo::class);
        $reglas = [
            'nombre' => 'required|string|max:255',
            'ubicacion_id' => 'required|integer|exists:ubicaciones,id',
            'es_retornable' => 'boolean',
            'fotografia' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
        ];
        if (! $insumo) {
            $reglas['unidad'] = ['required', \Illuminate\Validation\Rule::exists('unidades_medida', 'nombre')->where('activo', true)];
        }
        $this->validate($reglas, [
            'nombre.required' => 'El nombre del insumo es obligatorio.',
            'nombre.max' => 'El nombre del insumo no debe superar los 255 caracteres.',
            'ubicacion_id.required' => 'Debe seleccionar una ubicación física.',
            'ubicacion_id.exists' => 'La ubicación seleccionada no existe.',
            'fotografia.mimes' => 'La fotografía debe ser JPG, PNG o WEBP.',
            'fotografia.max' => 'La fotografía no debe superar 5 MB.',
        ]);

        try {
            if ($insumo) {
                $inventarioService->actualizarFicha($insumo, [
                    'nombre' => $this->nombre,
                    'ubicacion_id' => $this->ubicacion_id,
                    'es_retornable' => $this->es_retornable,
                ], $this->fotografia, $this->eliminarFotografia);
            } else {
                $inventarioService->registrarInsumo([
                    'codigo_barras' => $this->codigo_barras,
                    'nombre' => $this->nombre,
                    'unidad' => $this->unidad,
                    'es_retornable' => $this->es_retornable,
                    'stock_actual' => $this->stock_actual,
                    'stock_minimo' => $this->stock_minimo,
                    'stock_minimo_clases' => $this->stock_minimo_clases,
                    'ubicacion_id' => (int) $this->ubicacion_id,
                    'fotografia' => $this->fotografia,
                ]);
            }

            $this->reset(['mostrarModalCrear', 'insumoEditarId', 'fotografia', 'eliminarFotografia']);
            session()->flash('mensaje', $insumo ? 'Ficha del insumo actualizada correctamente.' : 'Insumo registrado correctamente en su ubicación física granular.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $campo => $mensajes) {
                $this->addError($campo, $mensajes[0]);
            }
        }
    }

    public function updatedFotografia(): void
    {
        $this->eliminarFotografia = false;
        $this->resetErrorBag('fotografia');
    }

    public function previewFotografiaUrl(): ?string
    {
        if (! $this->fotografia instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile
            || ! in_array(strtolower($this->fotografia->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'webp'], true)
            || ! $this->fotografia->isPreviewable()) {
            return null;
        }

        return $this->fotografia->temporaryUrl();
    }

    public function insumoEditar(): ?Insumo
    {
        return $this->insumoEditarId ? Insumo::find($this->insumoEditarId) : null;
    }

    public function abrirModalEditar(int $insumoId): void
    {
        $insumo = Insumo::findOrFail($insumoId);
        Gate::authorize('update', $insumo);
        $this->resetValidation();
        $this->reset(['fotografia', 'eliminarFotografia', 'mostrarNuevaUnidad']);
        $this->insumoEditarId = $insumoId;
        $this->nombre = $insumo->nombre;
        $this->ubicacion_id = $insumo->ubicacion_id;
        $this->es_retornable = $insumo->es_retornable;
        $this->mostrarModalCrear = true;
    }

    public function abrirModalMovimiento(int $insumoId, string $operacion): void
    {
        $insumo = Insumo::findOrFail($insumoId);
        Gate::authorize('ajustarStock', $insumo);
        $this->resetErrorBag();
        $this->insumoSeleccionadoId = $insumoId;
        $this->tipoOperacion = $operacion;
        $this->cantidadMovimiento = $operacion === 'ajuste' ? null : 1;
        $this->minimoReposicion = (string) $insumo->stock_minimo;
        $this->reservaClases = (string) $insumo->stock_minimo_clases;
        $this->justificacionAjuste = '';
        $this->unidadAjuste = $insumo->unidad;
        $this->unidadOriginalAjuste = $insumo->unidad;
        $this->mostrarModalMovimiento = true;
    }

    public function cerrarModalMovimiento(): void
    {
        $this->reset(['mostrarModalMovimiento', 'insumoSeleccionadoId', 'tipoOperacion', 'cantidadMovimiento', 'minimoReposicion', 'reservaClases', 'justificacionAjuste', 'unidadAjuste', 'unidadOriginalAjuste']);
        $this->resetValidation();
    }

    public function procesarMovimiento(InventarioService $inventarioService): void
    {
        $insumo = Insumo::findOrFail($this->insumoSeleccionadoId);
        Gate::authorize('ajustarStock', $insumo);
        $cambiaUnidad = $this->tipoOperacion === 'ajuste' && $this->unidadAjuste !== $this->unidadOriginalAjuste;
        $this->validate([
            'cantidadMovimiento' => [$this->tipoOperacion === 'ajuste' && ! $cambiaUnidad ? 'nullable' : 'required', 'numeric', 'min:0', 'max:99999999.99'],
            'tipoOperacion' => 'required|in:ingreso,salida,ajuste',
            'unidadAjuste' => 'required|string',
        ], ['cantidadMovimiento.required' => 'Ingrese el stock verificado en la unidad seleccionada.']);

        try {
            if ($this->tipoOperacion === 'ingreso') {
                $inventarioService->registrarIngreso(
                    $insumo,
                    (float) $this->cantidadMovimiento,
                    Auth::user(),
                    'ingreso_manual'
                );
                session()->flash('mensaje', 'Ingreso de existencias procesado y registrado en kardex.');
            } elseif ($this->tipoOperacion === 'salida') {
                $inventarioService->registrarSalida(
                    $insumo,
                    (float) $this->cantidadMovimiento,
                    Auth::user(),
                    'salida_consumo'
                );
                session()->flash('mensaje', 'Salida de insumo debitada correctamente del stock.');
            } elseif ($this->tipoOperacion === 'ajuste') {
                $umbrales = ['stock_minimo' => $this->minimoReposicion, 'stock_minimo_clases' => $this->reservaClases];
                if ($cambiaUnidad) {
                    $inventarioService->cambiarUnidadConStock($insumo, $this->unidadAjuste, $this->cantidadMovimiento, Auth::user(), $this->justificacionAjuste, $umbrales, $this->unidadOriginalAjuste);
                    session()->flash('mensaje', 'Unidad, stock y umbrales actualizados con conteo físico. El historial conserva sus unidades originales.');
                } else {
                    $movimiento = $inventarioService->registrarAjusteConUmbrales(
                        $insumo, $this->cantidadMovimiento, Auth::user(), $this->justificacionAjuste ?: 'Ajuste operativo', $umbrales, $this->unidadOriginalAjuste
                    );
                    session()->flash('mensaje', $movimiento
                        ? 'Existencias, mínimo de reposición y reserva para clases actualizados. Ajuste registrado en el historial.'
                        : 'Mínimo de reposición y reserva para clases actualizados. Las existencias físicas no cambiaron.');
                }
            }

            $this->cerrarModalMovimiento();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());
        } catch (\Exception $e) {
            $this->addError('movimiento', $e->getMessage());
        }
    }
}; ?>

<div class="py-6">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
        <!-- Encabezado Renombrado (Sección 3.3.1) -->
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 bg-white p-6 rounded-lg shadow-sm border border-gray-100">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Inventario y Mantención de Equipo</h1>
                <p class="text-sm text-gray-500 mt-1">Control de existencias, ubicaciones físicas y alertas de stock crítico.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
            <x-intercambio-botones modulo="insumos" :filtros="['q' => $buscar, 'ubicacion_id' => $filtroUbicacionId, 'solo_criticos' => (int) $soloCriticos]" />
            @if(Auth::user()->rol !== 'docente')
                <button wire:click="abrirModalCrear" class="inline-flex items-center px-4 py-2 bg-red-700 hover:bg-red-800 text-white font-medium text-sm rounded-md shadow-sm transition">
                    <svg class="w-5 h-5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                    Nuevo Insumo
                </button>
            @endif
            </div>
        </div>

        @if(session()->has('mensaje'))
            <div class="p-4 bg-green-50 border-l-4 border-green-600 text-green-800 text-sm rounded-r-md">
                {{ session('mensaje') }}
            </div>
        @endif

        {{-- Monitor reactivo y Dashboard de Stock Crítico con Acción Cotizar (KPI-04, CP-24, Sección 3.3.2) --}}
        @php
            $criticos = $this->insumosCriticos();
            $criticosCount = $criticos->count();
        @endphp
        @if($criticosCount > 0)
            <div class="bg-red-50/90 border border-red-200 rounded-xl p-5 shadow-xs space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-red-200/80 pb-3">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-lg bg-red-600 text-white flex items-center justify-center shrink-0 shadow-xs">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                        </div>
                        <div>
                            <div class="font-extrabold text-base text-red-950" data-kpi="Alertas de Stock Crítico (KPI-04 / CP-24)">Alertas de Stock Crítico</div>
                            <div class="text-xs text-red-800">
                                Existen <strong>{{ $criticosCount }}</strong> insumo(s) con existencias iguales o inferiores al umbral mínimo operativo.
                            </div>
                        </div>
                    </div>
                    <button wire:click="$toggle('soloCriticos')" class="px-3.5 py-1.5 text-xs font-bold rounded-lg transition {{ $soloCriticos ? 'bg-red-700 text-white shadow-xs' : 'bg-red-200 text-red-900 hover:bg-red-300' }}">
                        {{ $soloCriticos ? 'Ver Todo el Catálogo' : 'Filtrar Solo Críticos en Tabla' }}
                    </button>
                </div>

                {{-- Tarjetas de Ítems Críticos con Botón "Cotizar" Directo para Administrador --}}
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3 max-h-[35vh] overflow-y-auto overscroll-contain">
                    @foreach($criticos as $critico)
                        @php
                            $sugerido = max(1, (int)(($critico->stock_minimo * 2) - $critico->stock_actual));
                        @endphp
                        <div class="bg-white rounded-lg border border-red-200 p-3.5 flex flex-col justify-between shadow-2xs">
                            <div class="space-y-1">
                                <div class="flex items-start justify-between gap-2">
                                    <span class="font-mono text-[11px] font-bold text-slate-500">{{ $critico->codigo_barras }}</span>
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-red-100 text-red-800">
                                        Crítico
                                    </span>
                                </div>
                                <h4 class="font-bold text-slate-900 text-xs sm:text-sm leading-tight">{{ $critico->nombre }}</h4>
                                <div class="text-[11px] text-slate-500">
                                    {{ $critico->ubicacion?->nombre ?? 'Sin ubicación' }}
                                    @if($critico->ubicacion?->carrera)
                                        &bull; {{ $critico->ubicacion->carrera->codigo }}
                                    @endif
                                </div>
                                <div class="flex items-center gap-2 pt-1 text-xs">
                                    <span class="text-red-700 font-extrabold">Stock: {{ FormatoHelper::formatearCantidad($critico->stock_actual, UnidadMedida::permiteDecimalesPara($critico->unidad)) }} {{ $critico->unidad }}</span>
                                    <span class="text-slate-400">/ Mín: {{ FormatoHelper::formatearCantidad($critico->stock_minimo, UnidadMedida::permiteDecimalesPara($critico->unidad)) }}</span>
                                </div>
                            </div>

                            <div class="pt-3 mt-2 border-t border-slate-100 flex items-center justify-between gap-2">
                                <span class="text-[11px] text-slate-500">
                                    Sugerido: <strong>{{ $sugerido }} {{ $critico->unidad }}</strong>
                                </span>
                                @if(auth()->user()->rol === 'administrador')
                                    <a
                                        href="{{ route('admin.cotizaciones', ['insumo_id' => $critico->id]) }}"
                                        class="inline-flex items-center gap-1 px-3 py-1.5 bg-red-700 hover:bg-red-800 text-white rounded-md text-xs font-bold shadow-2xs transition"
                                        wire:navigate
                                    >
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                                        Cotizar
                                    </a>
                                @else
                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded text-[11px] font-semibold bg-slate-100 text-slate-600 border border-slate-200">
                                        Requiere Reposición
                                    </span>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <!-- Filtros y Búsqueda -->
        <div class="bg-white p-4 rounded-lg shadow-sm border border-gray-100 grid grid-cols-1 md:grid-cols-3 gap-4">
            <div>
                <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Buscar</label>
                <input wire:model.live.debounce.300ms="buscar" type="text" placeholder="Nombre de insumo o código de barras..." class="w-full text-sm rounded-md border-gray-300 focus:border-red-500 focus:ring-red-500">
            </div>
            <div>
                <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Ubicación Física</label>
                <select wire:model.live="filtroUbicacionId" class="w-full text-sm rounded-md border-gray-300 focus:border-red-500 focus:ring-red-500">
                    <option value="">Todas las ubicaciones</option>
                    @foreach($this->ubicaciones() as $ub)
                        <option value="{{ $ub->id }}">{{ $ub->nombre }} ({{ $ub->tipo }})</option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-end">
                <label class="inline-flex items-center text-sm text-gray-700 select-none cursor-pointer">
                    <input wire:model.live="soloCriticos" type="checkbox" class="rounded border-gray-300 text-red-600 focus:ring-red-500">
                    <span class="ml-2">Mostrar únicamente stock crítico (&le; mín)</span>
                </label>
            </div>
        </div>

        <!-- Tabla de Insumos -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-100 overflow-hidden">
            <div class="max-h-[60vh] overflow-auto overscroll-contain" tabindex="0" role="region" aria-label="Listado de insumos">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="sticky top-0 z-10 bg-gray-50 text-gray-600 text-xs uppercase font-semibold">
                        <tr>
                            <th class="px-6 py-3 text-left">Código</th>
                            <th class="px-6 py-3 text-left">Insumo / Material</th>
                            <th class="px-6 py-3 text-left">Unidad de medida</th>
                            <th class="px-6 py-3 text-left">Ubicación Física</th>
                            <th class="px-6 py-3 text-center">Stock Actual</th>
                            <th class="px-6 py-3 text-center">Stock Mínimo</th>
                            <th class="px-6 py-3 text-center">Reserva clases</th>
                            <th class="px-6 py-3 text-center">Tipo</th>
                            <th class="px-6 py-3 text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse($this->insumos() as $ins)
                            @php $enCritico = (float) $ins->stock_actual <= (float) $ins->stock_minimo; @endphp
                            <tr wire:key="insumo-{{ $ins->id }}" class="hover:bg-gray-50 transition {{ $enCritico ? 'bg-red-50/40' : '' }}">
                                <td class="px-6 py-4 whitespace-nowrap font-mono font-medium text-gray-900">
                                    {{ $ins->codigo_barras }}
                                </td>
                                <td class="px-6 py-4 font-medium text-gray-900">
                                    <div class="flex items-center gap-2">
                                        <x-insumo-foto-miniatura :insumo="$ins" />
                                        <span>{{ $ins->nombre }}</span>
                                    </div>
                                </td>
                                <td class="px-6 py-4 text-gray-600">{{ $ins->unidad }}</td>
                                <td class="px-6 py-4 text-xs text-gray-600">
                                    @php
                                        $rutaNodos = [];
                                        $curr = $ins->ubicacion;
                                        while ($curr) {
                                            array_unshift($rutaNodos, $curr->nombre . ' (' . $curr->tipo . ')');
                                            $curr = $curr->padre;
                                        }
                                    @endphp
                                    <div class="font-medium text-gray-800">{{ $ins->ubicacion?->nombre }}</div>
                                    <div class="text-gray-400 text-[11px]">{{ implode(' > ', $rutaNodos) }}</div>
                                </td>
                                <td class="px-6 py-4 text-center whitespace-nowrap">
                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-bold {{ $enCritico ? 'bg-red-50 text-red-800 border border-red-300' : 'bg-slate-100 text-slate-800 border border-slate-200' }}">
                                        @if($enCritico)
                                            <svg class="w-3.5 h-3.5 text-red-700 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                                <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                                            </svg>
                                        @endif
                                        {{ FormatoHelper::formatearCantidad($ins->stock_actual, UnidadMedida::permiteDecimalesPara($ins->unidad)) }}
                                    </span>
                                </td>
                                <td class="px-6 py-4 text-center text-xs text-gray-500 whitespace-nowrap">
                                    {{ FormatoHelper::formatearCantidad($ins->stock_minimo, UnidadMedida::permiteDecimalesPara($ins->unidad)) }}
                                </td>
                                <td class="px-6 py-4 text-center text-xs text-gray-500">{{ $ins->es_retornable ? FormatoHelper::formatearCantidad($ins->stock_minimo_clases, UnidadMedida::permiteDecimalesPara($ins->unidad)) : 'No aplica' }}</td>
                                <td class="px-6 py-4 text-center whitespace-nowrap">
                                    @if($ins->es_retornable)
                                        <span class="inline-flex px-2 py-0.5 text-xs font-medium rounded bg-purple-100 text-purple-800">Retornable</span>
                                    @else
                                        <span class="inline-flex px-2 py-0.5 text-xs font-medium rounded bg-gray-100 text-gray-600">Consumible</span>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <div class="flex flex-col items-end gap-2">
                                        @can('update', $ins)
                                            <button type="button" wire:click="abrirModalEditar({{ $ins->id }})" class="w-24 text-xs font-semibold text-gray-700 hover:text-gray-900 px-2.5 py-1 bg-gray-50 hover:bg-gray-100 rounded border border-gray-200 transition">Editar</button>
                                        @endcan
                                        @can('ajustarStock', $ins)
                                            <button type="button" wire:click="abrirModalMovimiento({{ $ins->id }}, 'ajuste')" class="w-24 text-xs font-semibold text-blue-700 hover:text-blue-900 px-2.5 py-1 bg-blue-50 hover:bg-blue-100 rounded border border-blue-200 transition">Ajuste</button>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-6 py-8 text-center text-gray-500">No se encontraron insumos registrados.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Modal Registrar Insumo -->
    @if($mostrarModalCrear)
        @php $insumoActual = $this->insumoEditar(); @endphp
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <div class="bg-white rounded-lg shadow-xl max-w-xl w-full p-6 space-y-4 max-h-[90vh] overflow-y-auto">
                <div class="flex justify-between items-center border-b pb-3">
                    <h3 class="text-lg font-bold text-gray-900">{{ $insumoActual ? 'Editar Insumo / Material' : 'Registrar Nuevo Insumo / Material' }}</h3>
                    <button wire:click="$set('mostrarModalCrear', false)" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>

                <div class="space-y-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Nombre Estandarizado</label>
                        <input wire:model="nombre" type="text" placeholder="Ej: Cable UTP Categoría 6 Patch Cord 2m" class="w-full text-sm rounded-md border-gray-300">
                        @error('nombre') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                    </div>

                    @if(! $insumoActual)
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Código de Barras</label>
                            <input wire:model="codigo_barras" type="text" class="w-full text-sm rounded-md border-gray-300 font-mono">
                            @error('codigo_barras') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Unidad de Medida</label>
                            <select wire:model.live="unidad" class="w-full text-sm rounded-md border-gray-300">
                                <option value="">Seleccione una unidad</option>
                                @foreach($this->unidades() as $um)<option value="{{ $um->nombre }}">{{ $um->nombre }} ({{ $um->abreviatura }})</option>@endforeach
                            </select>
                            <button type="button" wire:click="$toggle('mostrarNuevaUnidad')" class="mt-1 text-xs text-red-700 underline">Agregar nueva unidad</button>
                            @error('unidad') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    @if($mostrarNuevaUnidad)
                        <div class="bg-gray-50 p-3 rounded-lg space-y-2">
                            <label class="block text-xs">Nombre<input wire:model="nuevaUnidad" class="w-full text-sm rounded-md border-gray-300"></label>
                            <label class="block text-xs">Abreviatura<input wire:model="abreviaturaUnidad" class="w-full text-sm rounded-md border-gray-300"></label>
                            <label class="flex gap-2 text-xs items-center"><input wire:model="decimalesUnidad" type="checkbox" class="rounded text-red-700">Admite decimales</label>
                            <button type="button" wire:click="agregarUnidad" class="text-sm text-red-700 font-semibold">Guardar unidad</button>
                            @foreach(['nuevaUnidad', 'abreviaturaUnidad', 'nombre', 'clave'] as $errorUnidad) @error($errorUnidad)<p class="text-xs text-red-700">{{ $message }}</p>@enderror @endforeach
                        </div>
                    @endif
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Stock Inicial</label>
                            <input wire:model="stock_actual" type="number" step="{{ $this->pasoUnidad($unidad) }}" min="0" class="w-full text-sm rounded-md border-gray-300">
                            @error('stock_actual') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Stock Mínimo</label>
                            <input wire:model="stock_minimo" type="number" step="{{ $this->pasoUnidad($unidad) }}" min="0" class="w-full text-sm rounded-md border-gray-300">
                            @error('stock_minimo') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                    </div>
                    @else
                        <div class="p-3 rounded-lg bg-gray-50 border border-gray-200 text-xs text-gray-600 space-y-1">
                            <p>Código de barras: <span class="font-mono font-semibold">{{ $insumoActual->codigo_barras }}</span></p>
                            <p>Unidad: {{ $insumoActual->unidad }} · Stock: {{ FormatoHelper::formatearCantidad($insumoActual->stock_actual, true) }}</p>
                            <p>Las existencias, la unidad, el mínimo y la reserva se modifican desde Ajuste.</p>
                        </div>
                    @endif

                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Ubicación Física</label>
                        <select wire:model="ubicacion_id" class="w-full text-sm rounded-md border-gray-300">
                            @foreach($this->ubicaciones() as $ub)
                                <option value="{{ $ub->id }}">{{ $ub->nombre }} ({{ $ub->tipo }}) - {{ $ub->carrera?->codigo }}</option>
                            @endforeach
                        </select>
                        @error('ubicacion_id') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                    </div>

                    @if(! $insumoActual)
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Reserva para clases ({{ $unidad }})</label>
                        <input wire:model="stock_minimo_clases" type="number" step="{{ $this->pasoUnidad($unidad) }}" min="0" class="w-full text-sm rounded-md border-gray-300">
                        <p class="text-xs text-gray-500">Aplica a préstamos a estudiantes de insumos retornables. 0 = sin reserva.</p>
                        @error('stock_minimo_clases') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                    </div>
                    @endif
                    <div>
                        <label class="inline-flex items-center text-sm text-gray-700 cursor-pointer">
                            <input wire:model="es_retornable" type="checkbox" class="rounded border-gray-300 text-red-600">
                            <span class="ml-2">Es retornable (requiere devolución formal en mesón)</span>
                        </label>
                        @error('es_retornable') <p class="text-xs text-red-700">{{ $message }}</p> @enderror
                    </div>
                    <x-insumo-fotografia-campo :preview="$this->previewFotografiaUrl()" :insumo="$insumoActual" :eliminar="$eliminarFotografia" />
                </div>

                <div class="flex justify-end gap-3 border-t pt-4">
                    <button wire:click="$set('mostrarModalCrear', false)" type="button" class="px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 rounded-md">Cancelar</button>
                    <button wire:click="guardarInsumo" wire:loading.attr="disabled" wire:target="fotografia,guardarInsumo" type="button" class="px-4 py-2 text-sm bg-red-700 hover:bg-red-800 text-white font-medium rounded-md disabled:opacity-50">{{ $insumoActual ? 'Guardar cambios' : 'Guardar Insumo' }}</button>
                </div>
            </div>
        </div>
    @endif

    <!-- Modal Movimiento Transaccional (Ingreso / Salida / Ajuste) -->
    @if($mostrarModalMovimiento)
        @php
            $insumoMovimiento = $this->insumoMovimiento();
            $cambioUnidad = $tipoOperacion === 'ajuste' && $unidadAjuste !== $unidadOriginalAjuste;
            $unidadMovimiento = $tipoOperacion === 'ajuste' ? $unidadAjuste : $insumoMovimiento?->unidad;
            $ultimoCambio = $this->ultimoCambioUnidad();
        @endphp
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <div role="dialog" aria-modal="true" aria-labelledby="titulo-ajuste-insumo" class="bg-white rounded-lg shadow-xl max-w-lg w-full p-6 space-y-4 max-h-[90vh] overflow-y-auto">
                <div class="flex justify-between items-center border-b pb-3">
                    <h3 id="titulo-ajuste-insumo" class="text-lg font-bold text-gray-900">
                        {{ $tipoOperacion === 'ingreso' ? 'Registrar Ingreso de Stock' : ($tipoOperacion === 'salida' ? 'Registrar Salida de Consumo' : 'Ajuste de Existencias') }}
                        <span class="block text-sm font-normal mt-1">{{ $insumoMovimiento?->nombre }} — {{ $insumoMovimiento?->unidad }}</span>
                    </h3>
                    <button type="button" wire:click="cerrarModalMovimiento" aria-label="Cerrar ajuste" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>

                @error('movimiento')
                    <div class="p-3 bg-red-50 text-red-800 text-xs rounded border border-red-200">
                        {{ $message }}
                    </div>
                @enderror

                @if($tipoOperacion === 'ajuste')
                    <div>
                        <label for="unidad-ajuste" class="block text-xs font-semibold text-gray-700 mb-1">Unidad de medida del ajuste</label>
                        <select id="unidad-ajuste" wire:model.live="unidadAjuste" class="w-full text-sm rounded-md border-gray-300">
                            <option value="{{ $unidadOriginalAjuste }}">{{ $unidadOriginalAjuste }} (actual al abrir el ajuste)</option>
                            @foreach($this->unidades() as $opcionUnidad)
                                @if($opcionUnidad->nombre !== $unidadOriginalAjuste)<option value="{{ $opcionUnidad->nombre }}">{{ $opcionUnidad->nombre }} ({{ $opcionUnidad->permite_decimales ? 'admite decimales' : 'solo enteros' }})</option>@endif
                            @endforeach
                        </select>
                        @error('unidadAjuste') <p class="text-xs text-red-700">{{ $message }}</p> @enderror
                        @if($cambioUnidad)
                            <p class="mt-2 text-xs text-amber-800">Ingrese de nuevo las existencias, el mínimo y la reserva en {{ $unidadAjuste }}. No se convierte ni se redondea automáticamente. El cambio requiere justificación y no admite operaciones pendientes.</p>
                        @endif
                    </div>
                @endif

                <div>
                    <p class="mb-2 text-sm text-gray-600">Stock actual: {{ FormatoHelper::formatearCantidad($insumoMovimiento?->stock_actual, true) }} {{ $insumoMovimiento?->unidad }}</p>
                    <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">
                        {{ $tipoOperacion === 'ajuste' ? 'Nuevo Stock Físico Verificado' : 'Cantidad a Mover' }}
                        ({{ $unidadMovimiento }})
                        @if($tipoOperacion === 'ajuste' && ! $cambioUnidad)<span class="font-normal normal-case">— opcional</span>@endif
                    </label>
                    <input wire:model="cantidadMovimiento" type="number" step="{{ $this->pasoUnidad($unidadMovimiento ?? '') }}" min="0" placeholder="{{ $cambioUnidad ? 'Ingrese el conteo en la nueva unidad' : ($tipoOperacion === 'ajuste' ? 'Dejar vacío para conservar el stock actual' : '') }}" class="w-full text-sm rounded-md border-gray-300">
                    @error('cantidadMovimiento') <p class="text-xs text-red-700">{{ $message }}</p> @enderror
                    <p class="text-xs text-gray-500 mt-1">
                        {{ $cambioUnidad ? 'El stock debe coincidir con el conteo físico en la nueva unidad.' : ($tipoOperacion === 'ajuste' ? 'Déjelo vacío para cambiar solo el mínimo o la reserva. Solo se registra un movimiento si cambian las existencias.' : ($tipoOperacion === 'salida' ? 'No se permiten cantidades superiores a las existencias ni valores negativos.' : 'Operación registrada en el historial de movimientos.')) }}
                    </p>
                </div>

                @if($tipoOperacion === 'ajuste')
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 border-t border-gray-200 pt-4">
                        <div>
                            <label for="ajuste-minimo" class="block text-xs font-semibold text-gray-700 uppercase mb-1">Mínimo de reposición ({{ $unidadMovimiento }})</label>
                            <input id="ajuste-minimo" wire:model="minimoReposicion" type="number" min="0" step="{{ $this->pasoUnidad($unidadMovimiento ?? '') }}" class="w-full text-sm rounded-md border-gray-300">
                            @error('stock_minimo')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="ajuste-reserva" class="block text-xs font-semibold text-gray-700 uppercase mb-1">Reserva para clases ({{ $unidadMovimiento }})</label>
                            <input id="ajuste-reserva" wire:model="reservaClases" type="number" min="0" step="{{ $this->pasoUnidad($unidadMovimiento ?? '') }}" class="w-full text-sm rounded-md border-gray-300">
                            @error('stock_minimo_clases')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <p class="text-xs text-gray-500">La reserva limita préstamos a estudiantes de insumos retornables. 0 = sin reserva.</p>
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Justificación del Ajuste</label>
                        <textarea wire:model="justificacionAjuste" rows="2" class="w-full text-sm rounded-md border-gray-300" placeholder="Motivo de la discrepancia detectada..."></textarea>
                        @error('justificacionAjuste') <p class="text-xs text-red-700">{{ $message }}</p> @enderror
                    </div>
                @endif

                @if($ultimoCambio)
                    <div class="p-3 rounded-lg bg-gray-50 text-xs text-gray-600 space-y-1">
                        <p class="font-semibold">Último cambio de unidad</p>
                        <p>{{ FormatoHelper::formatearCantidad($ultimoCambio->stock_anterior, true) }} {{ $ultimoCambio->unidad_anterior }} → {{ FormatoHelper::formatearCantidad($ultimoCambio->stock_nuevo, true) }} {{ $ultimoCambio->unidad_nueva }}</p>
                        <p>{{ $ultimoCambio->usuario?->nombre }} · {{ $ultimoCambio->fecha->format('d/m/Y H:i') }}</p>
                        <p class="whitespace-pre-wrap break-words">{{ $ultimoCambio->justificacion }}</p>
                    </div>
                @endif

                <div class="flex justify-end gap-3 border-t pt-4">
                    <button wire:click="cerrarModalMovimiento" type="button" class="px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 rounded-md">Cancelar</button>
                    <button wire:click="procesarMovimiento" type="button" class="px-4 py-2 text-sm font-medium rounded-md text-white {{ $tipoOperacion === 'ingreso' ? 'bg-green-700 hover:bg-green-800' : ($tipoOperacion === 'salida' ? 'bg-red-700 hover:bg-red-800' : 'bg-blue-700 hover:bg-blue-800') }}">
                        {{ $tipoOperacion === 'ajuste' ? 'Guardar ajuste' : 'Confirmar Movimiento' }}
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
