<?php

use App\Exceptions\SaldoInsuficienteException;
use App\Models\AreaProveedor;
use App\Models\Carrera;
use App\Models\Cotizacion;
use App\Models\Falla;
use App\Models\Mantenimiento;
use App\Models\Proveedor;
use App\Models\SolicitudCotizacion;
use App\Services\CotizacionService;
use App\Services\PresupuestoService;
use App\Services\ProveedorService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.app')] class extends Component
{
    use WithFileUploads;

    // Filtros
    public ?int $filtroCarreraId = null;
    public string $filtroTipo = '';

    // Modal Crear Solicitud
    public bool $mostrarModalSolicitud = false;
    public ?int $carrera_id = null;
    public string $tipo = 'insumos';
    public ?int $filtroAreaId = null;
    public array $mantenimientosSeleccionados = [];
    public string $descripcion = '';
    public array $proveedoresSeleccionados = [];

    // Modal Despachar Borrador
    public bool $mostrarModalDespachar = false;
    public ?int $solicitudIdParaDespachar = null;
    public ?int $filtroAreaDespachoId = null;
    public array $proveedoresDespachoSeleccionados = [];

    // Modal Cargar Cotización
    public bool $mostrarModalCargarCotizacion = false;
    public ?int $solicitudIdParaCotizacion = null;
    public ?int $proveedorCotizacionId = null;
    public float|string $montoCotizacion = '';
    public string $fechaRecepcion = '';
    public int|string|null $plazoEntregaDias = null;
    public int|string|null $garantiaMeses = null;
    public string $observacionesCotizacion = '';
    public $archivoCotizacion = null;

    // Modal Adjudicación
    public bool $mostrarModalAdjudicar = false;
    public ?int $cotizacionIdParaAdjudicar = null;
    public bool $excepcionAutorizada = false;
    public string $justificacionAdjudicacion = '';

    public function mount(?int $insumo_id = null, ?int $mantenimiento_id = null, ?int $falla_id = null): void
    {
        Gate::authorize('viewAny', Cotizacion::class);
        $this->fechaRecepcion = date('Y-m-d');
        $carrera = Carrera::where('activa', true)->first() ?? Carrera::first();
        if ($carrera) {
            $this->carrera_id = $carrera->id;
        }

        $insumoIdParam = $insumo_id ?? request()->query('insumo_id');
        $mantenimientoIdParam = $mantenimiento_id ?? request()->query('mantenimiento_id');
        $fallaIdParam = $falla_id ?? request()->query('falla_id');

        if ($insumoIdParam) {
            $insumo = \App\Models\Insumo::with('ubicacion.carrera')->find($insumoIdParam);
            if ($insumo) {
                $this->tipo = 'insumos';
                if ($insumo->ubicacion && $insumo->ubicacion->carrera_id) {
                    $this->carrera_id = $insumo->ubicacion->carrera_id;
                }
                $sugerida = max(1, (int) (($insumo->stock_minimo * 2) - $insumo->stock_actual));
                $this->descripcion = "Reposición de stock crítico: Insumo {$insumo->nombre} (Código: {$insumo->codigo_barras}). Cantidad sugerida: {$sugerida} {$insumo->unidad}(s).";
                $this->mostrarModalSolicitud = true;
            }
        } elseif ($mantenimientoIdParam) {
            $mant = Mantenimiento::with(['equipo.ubicacion', 'falla'])->find($mantenimientoIdParam);
            if ($mant) {
                $this->tipo = 'mantenimiento';
                if ($mant->equipo?->ubicacion?->carrera_id) {
                    $this->carrera_id = $mant->equipo->ubicacion->carrera_id;
                }
                if (in_array($mant->estado, ['programado', 'vencido'], true)) {
                    $this->mantenimientosSeleccionados = [(string) $mant->id];
                }
                $this->descripcion = $this->formatearDescripcionMantenimiento($mant);
                $this->mostrarModalSolicitud = true;
            }
        } elseif ($fallaIdParam) {
            $falla = Falla::with(['equipo.ubicacion', 'ubicacion', 'mantenimientos'])->find($fallaIdParam);
            if ($falla) {
                $this->tipo = 'mantenimiento';
                $carreraFalla = $falla->equipo?->ubicacion?->carrera_id ?? $falla->ubicacion?->carrera_id;
                if ($carreraFalla) {
                    $this->carrera_id = $carreraFalla;
                }
                $mantActivo = $falla->mantenimientos->first(fn ($m) => in_array($m->estado, ['programado', 'vencido'], true));
                if ($mantActivo) {
                    $this->mantenimientosSeleccionados = [(string) $mantActivo->id];
                }
                $equipo = $falla->equipo;
                $detalleEquipo = $equipo
                    ? "{$equipo->nombre} ({$equipo->marca} {$equipo->modelo}, Serie: ".($equipo->numero_serie ?? 'S/N').', Código: '.($equipo->codigo_barras ?? 'S/C').')'
                    : 'Equipo reportado';
                $folioFalla = '#INC-'.str_pad((string) $falla->id, 5, '0', STR_PAD_LEFT);
                $this->descripcion = "Servicio técnico correctivo {$folioFalla} para {$detalleEquipo}. Falla reportada: {$falla->descripcion}";
                $this->mostrarModalSolicitud = true;
            }
        }

        $this->precargarProveedoresPorCarrera();
    }

    protected function formatearDescripcionMantenimiento(Mantenimiento $mant): string
    {
        $equipo = $mant->equipo;
        $subNombre = Mantenimiento::SUBTIPOS[$mant->subtipo ?? 'REV-A']['nombre'] ?? ucfirst($mant->tipo);
        $lineaEquipo = $equipo
            ? "{$equipo->nombre} ({$equipo->marca} {$equipo->modelo}, Serie: ".($equipo->numero_serie ?? 'S/N').', Código: '.($equipo->codigo_barras ?? 'S/C').')'
            : 'Equipo';
        $partes = ["Cotización de mantenimiento ({$subNombre}) para {$lineaEquipo}."];

        if ($mant->falla) {
            $partes[] = 'Incidencia reportada: '.$mant->falla->descripcion;
        }
        if ($mant->observaciones) {
            $partes[] = 'Plan / observaciones: '.$mant->observaciones;
        }

        return implode("\n", $partes);
    }

    protected function consultarProveedoresDisponibles(?int $carreraId, string $tipo, ?int $areaId = null)
    {
        $query = Proveedor::with(['carreras', 'areas'])
            ->paraCarrera($carreraId)
            ->orderBy('razon_social');

        if ($tipo === 'mantenimiento') {
            $query->paraMantenimiento();
        } elseif ($tipo === 'equipos') {
            $query->paraEquipos();
        } else {
            $query->paraInsumos();
        }

        if ($areaId) {
            $query->whereHas('areas', fn ($q) => $q->where('areas_proveedor.id', $areaId));
        }

        return $query->get();
    }

    public function updatedCarreraId(?int $val): void
    {
        $this->precargarProveedoresPorCarrera();
    }

    public function updatedTipo(string $val): void
    {
        if ($val !== 'mantenimiento') {
            $this->filtroAreaId = null;
            $this->mantenimientosSeleccionados = [];
        }
        $this->precargarProveedoresPorCarrera();
    }

    public function updatedFiltroAreaId(?int $val): void
    {
        $this->precargarProveedoresPorCarrera();
    }

    public function updatedFiltroAreaDespachoId(?int $val): void
    {
        $this->precargarProveedoresDespacho();
    }

    public function abrirModalSolicitud(): void
    {
        if (! $this->carrera_id) {
            $carrera = Carrera::where('activa', true)->first();
            if ($carrera) {
                $this->carrera_id = $carrera->id;
            }
        }
        $this->precargarProveedoresPorCarrera();
        $this->mostrarModalSolicitud = true;
    }

    public function precargarProveedoresPorCarrera(): void
    {
        if (! $this->carrera_id) {
            $this->proveedoresSeleccionados = [];
            return;
        }

        $provs = $this->consultarProveedoresDisponibles(
            (int) $this->carrera_id,
            $this->tipo,
            $this->tipo === 'mantenimiento' ? $this->filtroAreaId : null
        );

        $this->proveedoresSeleccionados = $provs->pluck('id')->map(fn ($id) => (string) $id)->toArray();
    }

    protected function precargarProveedoresDespacho(): void
    {
        $solicitud = $this->solicitudIdParaDespachar
            ? SolicitudCotizacion::find($this->solicitudIdParaDespachar)
            : null;

        if (! $solicitud) {
            $this->proveedoresDespachoSeleccionados = [];
            return;
        }

        $provs = $this->consultarProveedoresDisponibles(
            $solicitud->carrera_id,
            $solicitud->tipo,
            $solicitud->esMantenimiento() ? $this->filtroAreaDespachoId : null
        );

        $this->proveedoresDespachoSeleccionados = $provs->pluck('id')->map(fn ($id) => (string) $id)->toArray();
    }

    public function areasProveedor()
    {
        return AreaProveedor::where('activo', true)->orderBy('nombre')->get();
    }

    public function mantenimientosCotizables()
    {
        return Mantenimiento::with(['equipo.ubicacion', 'falla'])
            ->whereIn('estado', ['programado', 'vencido'])
            ->orderBy('fecha_programada')
            ->get();
    }

    public function solicitudes(CotizacionService $service)
    {
        return $service->listarSolicitudes($this->filtroCarreraId, $this->filtroTipo ?: null);
    }

    public function guardarSolicitud(CotizacionService $service): void
    {
        Gate::authorize('create', Cotizacion::class);

        try {
            $solicitud = $service->crearSolicitudCotizacion([
                'carrera_id' => (int) $this->carrera_id,
                'tipo' => $this->tipo,
                'descripcion' => $this->descripcion,
                'mantenimientos_ids' => $this->tipo === 'mantenimiento'
                    ? array_map('intval', $this->mantenimientosSeleccionados)
                    : [],
            ], Auth::user());

            $despachada = false;
            if (! empty($this->proveedoresSeleccionados)) {
                $service->despacharSolicitudProveedores($solicitud, array_map('intval', $this->proveedoresSeleccionados));
                $despachada = true;
            }

            $this->reset(['descripcion', 'proveedoresSeleccionados', 'mantenimientosSeleccionados', 'filtroAreaId', 'mostrarModalSolicitud']);
            $this->tipo = 'insumos';
            session()->flash(
                'mensaje',
                $despachada
                    ? 'Solicitud de cotización creada y correos encolados para su envío a los proveedores.'
                    : 'Solicitud de cotización creada en borrador (sin proveedores seleccionados para despacho).'
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());
        }
    }

    public function abrirModalDespachar(int $solicitudId): void
    {
        Gate::authorize('create', Cotizacion::class);
        $this->resetErrorBag();
        $this->solicitudIdParaDespachar = $solicitudId;
        $this->filtroAreaDespachoId = null;
        $this->precargarProveedoresDespacho();
        $this->mostrarModalDespachar = true;
    }

    public function confirmarDespachoBorrador(CotizacionService $service): void
    {
        Gate::authorize('create', Cotizacion::class);

        try {
            $solicitud = SolicitudCotizacion::findOrFail($this->solicitudIdParaDespachar);
            $service->despacharSolicitudProveedores($solicitud, array_map('intval', $this->proveedoresDespachoSeleccionados));

            $this->reset(['mostrarModalDespachar', 'solicitudIdParaDespachar', 'filtroAreaDespachoId', 'proveedoresDespachoSeleccionados']);
            session()->flash('mensaje', 'Solicitud despachada y correos encolados para los proveedores seleccionados.');
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());
        }
    }

    public function abrirCargaCotizacion(int $solicitudId): void
    {
        Gate::authorize('create', Cotizacion::class);
        $this->resetErrorBag();
        $this->reset([
            'proveedorCotizacionId',
            'montoCotizacion',
            'archivoCotizacion',
            'plazoEntregaDias',
            'garantiaMeses',
            'observacionesCotizacion',
        ]);
        $this->fechaRecepcion = date('Y-m-d');
        $this->solicitudIdParaCotizacion = $solicitudId;
        $this->mostrarModalCargarCotizacion = true;
    }

    public function guardarCotizacion(CotizacionService $service): void
    {
        Gate::authorize('create', Cotizacion::class);

        $this->validate([
            'solicitudIdParaCotizacion' => 'required|exists:solicitudes_cotizacion,id',
            'proveedorCotizacionId' => 'required|exists:proveedores,id',
            'montoCotizacion' => 'required|numeric|min:0.01',
            'plazoEntregaDias' => 'nullable|integer|min:1|max:365',
            'garantiaMeses' => 'nullable|integer|min:0|max:120',
            'observacionesCotizacion' => 'nullable|string|max:1000',
            'archivoCotizacion' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ], [
            'montoCotizacion.min' => 'El monto cotizado debe ser superior a cero.',
            'plazoEntregaDias.min' => 'El plazo estimado debe ser de al menos 1 día.',
            'garantiaMeses.min' => 'Los meses de garantía no pueden ser negativos.',
            'archivoCotizacion.mimes' => 'El documento de respaldo debe ser PDF, JPG o PNG.',
            'archivoCotizacion.max' => 'El archivo no debe exceder 10 MB.',
        ]);

        try {
            $solicitud = SolicitudCotizacion::findOrFail($this->solicitudIdParaCotizacion);
            $proveedor = Proveedor::findOrFail($this->proveedorCotizacionId);

            $plazo = $this->plazoEntregaDias !== null && $this->plazoEntregaDias !== '' ? (int) $this->plazoEntregaDias : null;
            $garantia = $this->garantiaMeses !== null && $this->garantiaMeses !== '' ? (int) $this->garantiaMeses : null;

            $service->registrarCotizacion(
                $solicitud,
                $proveedor,
                (float) \App\Services\FormatoHelper::sanitizarMontoEntero($this->montoCotizacion),
                $this->fechaRecepcion,
                $this->archivoCotizacion,
                Auth::user(),
                $plazo,
                $garantia,
                $this->observacionesCotizacion
            );

            $this->reset([
                'solicitudIdParaCotizacion',
                'proveedorCotizacionId',
                'montoCotizacion',
                'plazoEntregaDias',
                'garantiaMeses',
                'observacionesCotizacion',
                'archivoCotizacion',
                'mostrarModalCargarCotizacion',
            ]);
            $this->fechaRecepcion = date('Y-m-d');
            session()->flash('mensaje', 'Propuesta de cotización registrada exitosamente.');
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());
        }
    }

    public function abrirModalAdjudicar(int $cotizacionId): void
    {
        $this->resetValidation();
        $this->cotizacionIdParaAdjudicar = $cotizacionId;
        $this->excepcionAutorizada = false;
        $this->justificacionAdjudicacion = '';
        $this->mostrarModalAdjudicar = true;
    }

    public function confirmarAdjudicacion(CotizacionService $service): void
    {
        try {
            $cotizacion = Cotizacion::with(['solicitudCotizacion.carrera', 'proveedor'])->findOrFail($this->cotizacionIdParaAdjudicar);

            Gate::authorize('adjudicar', $cotizacion);
            if ($this->excepcionAutorizada) {
                Gate::authorize('autorizarExcepcion', Cotizacion::class);
            }

            $service->adjudicarCotizacion(
                $cotizacion,
                Auth::user(),
                $this->excepcionAutorizada,
                $this->justificacionAdjudicacion
            );

            $this->reset(['mostrarModalAdjudicar', 'cotizacionIdParaAdjudicar', 'excepcionAutorizada', 'justificacionAdjudicacion']);
            session()->flash('mensaje', "Adjudicación confirmada para {$cotizacion->proveedor->razon_social}.");
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());
        } catch (SaldoInsuficienteException $e) {
            $this->addError('adjudicacion', $e->getMessage());
        }
    }
}; ?>

<div class="py-6">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (session()->has('mensaje'))
            <div class="p-4 bg-green-50 border-l-4 border-green-500 text-green-700 text-sm rounded shadow">
                {{ session('mensaje') }}
            </div>
        @endif

        <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                <div>
                    <h2 class="text-xl font-bold text-gray-800">Solicitudes de Cotización</h2>
                    <p class="text-sm text-gray-500">Emisión de cotizaciones a proveedores y adjudicación de compras.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <select wire:model.live="filtroTipo" class="border-gray-300 rounded-md shadow-sm text-sm">
                        <option value="">Todos los tipos</option>
                        @foreach(SolicitudCotizacion::TIPOS as $clave => $etiqueta)
                            <option value="{{ $clave }}">{{ $etiqueta }}</option>
                        @endforeach
                    </select>
                    <select wire:model.live="filtroCarreraId" class="border-gray-300 rounded-md shadow-sm text-sm">
                        <option value="">Todas las carreras</option>
                        @foreach(Carrera::where('activa', true)->orderBy('nombre')->get() as $c)
                            <option value="{{ $c->id }}">{{ $c->nombre }}</option>
                        @endforeach
                    </select>
                    <button
                        wire:click="abrirModalSolicitud"
                        class="px-4 py-2 bg-red-700 hover:bg-red-800 text-white font-medium text-sm rounded-md shadow"
                    >
                        + Nueva Solicitud de Cotización
                    </button>
                </div>
            </div>

            <!-- Listado de Solicitudes -->
            <div class="space-y-6">
                @forelse($this->solicitudes(app(\App\Services\CotizacionService::class)) as $solicitud)
                    <div class="border border-gray-200 rounded-lg p-5 bg-gray-50 space-y-4">
                        <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 border-b pb-3">
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="text-xs font-bold uppercase tracking-wider text-gray-500">Solicitud #{{ $solicitud->id }}</span>
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase
                                        @if($solicitud->esMantenimiento()) bg-purple-100 text-purple-800
                                        @elseif($solicitud->tipo === 'equipos') bg-indigo-100 text-indigo-800
                                        @else bg-slate-200 text-slate-700 @endif
                                    ">
                                        {{ SolicitudCotizacion::TIPOS[$solicitud->tipo ?? 'insumos'] ?? 'Insumos' }}
                                    </span>
                                </div>
                                <h3 class="text-base font-bold text-gray-900">{{ $solicitud->carrera->nombre ?? 'Carrera' }}</h3>
                                <p class="text-xs text-gray-500">Emitida el {{ $solicitud->fecha_creacion->format('d/m/Y H:i') }} por {{ $solicitud->creador->name ?? 'Usuario' }}</p>
                            </div>
                            <div class="flex items-center gap-2">
                                <span class="px-2.5 py-1 rounded text-xs font-semibold
                                    @if($solicitud->estado === 'adjudicada') bg-green-100 text-green-800
                                    @elseif($solicitud->estado === 'en_evaluacion') bg-blue-100 text-blue-800
                                    @elseif($solicitud->estado === 'enviada') bg-amber-100 text-amber-800
                                    @else bg-gray-200 text-gray-700 @endif
                                ">
                                    {{ ucfirst(str_replace('_', ' ', $solicitud->estado)) }}
                                </span>
                                @if($solicitud->estado === 'borrador')
                                    <button
                                        wire:click="abrirModalDespachar({{ $solicitud->id }})"
                                        class="px-3 py-1 bg-red-700 hover:bg-red-800 text-xs font-semibold rounded text-white shadow-sm"
                                    >
                                        Despachar a Proveedores
                                    </button>
                                @endif
                                @if($solicitud->estado !== 'borrador' && $solicitud->estado !== 'adjudicada' && $solicitud->estado !== 'cancelada' && $solicitud->envios->isNotEmpty())
                                    <button
                                        wire:click="abrirCargaCotizacion({{ $solicitud->id }})"
                                        class="px-3 py-1 bg-white border border-gray-300 hover:bg-gray-100 text-xs font-semibold rounded text-gray-700 shadow-sm"
                                    >
                                        + Cargar Cotización
                                    </button>
                                @endif
                            </div>
                        </div>

                        <div class="text-sm text-gray-700 bg-white p-3 rounded border border-gray-200 space-y-2">
                            <div>
                                <strong>Requerimiento:</strong> <span class="whitespace-pre-line">{{ $solicitud->descripcion }}</span>
                            </div>
                            @if($solicitud->esMantenimiento() && $solicitud->mantenimientos->isNotEmpty())
                                <div class="flex flex-wrap gap-1.5 pt-1 border-t border-gray-100">
                                    <span class="text-xs font-semibold text-gray-500">Equipos / Mantenimientos vinculados:</span>
                                    @foreach($solicitud->mantenimientos as $mant)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] bg-purple-50 text-purple-800 border border-purple-200">
                                            #MANT-{{ $mant->id }} · {{ $mant->equipo?->nombre ?? 'Equipo' }} ({{ $mant->equipo?->codigo_barras ?? 'S/C' }})
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <!-- Bitácora de Envíos en Cola -->
                        <div>
                            <h4 class="text-xs font-bold uppercase text-gray-600 mb-2">Bitácora de Despacho a Proveedores</h4>
                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                @forelse($solicitud->envios as $envio)
                                    <div class="p-2 bg-white rounded border text-xs flex justify-between items-center">
                                        <div>
                                            <div class="font-medium text-gray-900">{{ $envio->proveedor->razon_social ?? 'Proveedor' }}</div>
                                            <div class="text-gray-400 text-[10px]">{{ $envio->proveedor->correo }} (Intentos: {{ $envio->intentos }})</div>
                                        </div>
                                        <span class="px-2 py-0.5 rounded text-[10px] font-semibold
                                            @if($envio->estado === 'enviado') bg-green-100 text-green-700
                                            @elseif($envio->estado === 'pendiente') bg-yellow-100 text-yellow-700
                                            @else bg-red-100 text-red-700 @endif
                                        ">
                                            {{ ucfirst($envio->estado) }}
                                        </span>
                                    </div>
                                @empty
                                    <div class="text-xs text-gray-400 italic">No se han registrado despachos para esta solicitud.</div>
                                @endforelse
                            </div>
                        </div>

                        <!-- Propuestas Recibidas y Flujo de Adjudicación (KPI-08, CP-18) -->
                        <div>
                            <div class="flex justify-between items-center mb-2">
                                <h4 class="text-xs font-bold uppercase text-gray-600">
                                    Propuestas Comerciales Recibidas (Total: {{ $solicitud->cotizaciones->count() }} de 2-3 exigidas)
                                </h4>
                                @if($solicitud->cotizaciones->count() < 2 && $solicitud->estado !== 'adjudicada')
                                    <span class="text-xs text-amber-700 bg-amber-50 px-2 py-0.5 rounded border border-amber-200">
                                        ⚠️ Cuota incompleta: La adjudicación requerirá justificación de excepción.
                                    </span>
                                @endif
                            </div>

                            @php
                                $menorMonto = $solicitud->cotizaciones->count() >= 2 ? $solicitud->cotizaciones->min('monto_total') : null;
                                $plazosValidos = $solicitud->cotizaciones->pluck('plazo_entrega_dias')->filter(fn ($p) => $p !== null);
                                $menorPlazo = $plazosValidos->count() >= 2 ? $plazosValidos->min() : null;
                            @endphp
                            <div class="overflow-x-auto bg-white rounded border border-gray-200">
                                <table class="min-w-full divide-y divide-gray-200 text-xs">
                                    <thead class="bg-gray-100 text-gray-700 uppercase">
                                        <tr>
                                            <th class="px-3 py-2 text-left">Proveedor / Técnico</th>
                                            <th class="px-3 py-2 text-left">Fecha Recepción</th>
                                            <th class="px-3 py-2 text-left">Plazo / Garantía</th>
                                            <th class="px-3 py-2 text-right">Monto Ofertado</th>
                                            <th class="px-3 py-2 text-center">Respaldo Adjunto</th>
                                            <th class="px-3 py-2 text-center">Estado Adjudicación</th>
                                            <th class="px-3 py-2 text-right">Acción</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-200">
                                        @forelse($solicitud->cotizaciones as $cot)
                                            <tr class="hover:bg-gray-50">
                                                <td class="px-3 py-2">
                                                    <div class="font-medium text-gray-900">{{ $cot->proveedor->razon_social }}</div>
                                                    @if($cot->observaciones)
                                                        <div class="text-[11px] text-gray-500 mt-0.5">{{ $cot->observaciones }}</div>
                                                    @endif
                                                </td>
                                                <td class="px-3 py-2 text-gray-600">{{ $cot->fecha_recepcion->format('d/m/Y') }}</td>
                                                <td class="px-3 py-2 text-gray-700">
                                                    <div>
                                                        {{ $cot->plazo_entrega_dias ? $cot->plazo_entrega_dias.' día(s)' : 'Sin plazo' }}
                                                        @if($menorPlazo !== null && $cot->plazo_entrega_dias === $menorPlazo)
                                                            <span class="ml-1 px-1.5 py-0.5 rounded bg-blue-100 text-blue-800 text-[10px] font-semibold">Menor plazo</span>
                                                        @endif
                                                    </div>
                                                    @if($cot->garantia_meses !== null)
                                                        <div class="text-[11px] text-gray-500">Garantía: {{ $cot->garantia_meses }} mes(es)</div>
                                                    @endif
                                                </td>
                                                <td class="px-3 py-2 text-right font-bold text-gray-900">
                                                    ${{ number_format($cot->monto_total, 0, ',', '.') }}
                                                    @if($menorMonto !== null && (float) $cot->monto_total === (float) $menorMonto)
                                                        <span class="block text-[10px] font-semibold text-emerald-700">Menor precio</span>
                                                    @endif
                                                </td>
                                                <td class="px-3 py-2 text-center">
                                                    @if($cot->documentos->isNotEmpty())
                                                        <div class="space-y-1">
                                                            @foreach($cot->documentos as $documento)
                                                                <a href="{{ $documento->url() }}" target="_blank" rel="noopener noreferrer" class="block w-48 max-w-full truncate mx-auto text-left text-blue-600 hover:text-blue-800 hover:underline" title="Abrir {{ $documento->nombreDescarga() }} en una nueva pestaña">
                                                                    📎 {{ $documento->nombreDescarga() }}
                                                                </a>
                                                            @endforeach
                                                        </div>
                                                    @else
                                                        <span class="text-gray-400">Sin archivo</span>
                                                    @endif
                                                </td>
                                                <td class="px-3 py-2 text-center">
                                                    @if($cot->adjudicacion)
                                                        <span class="px-2 py-0.5 bg-green-100 text-green-800 rounded font-semibold">
                                                            Adjudicada {{ $cot->adjudicacion->excepcion_autorizada ? '(Por Excepción)' : '' }}
                                                        </span>
                                                        <div class="mt-2 max-w-xs text-left text-xs text-gray-700">
                                                            <span class="font-semibold">Justificación:</span>
                                                            <p class="whitespace-pre-wrap break-words">{{ $cot->adjudicacion->justificacion ?: 'Sin justificación registrada' }}</p>
                                                        </div>
                                                    @else
                                                        <span class="text-gray-400">Pendiente</span>
                                                    @endif
                                                </td>
                                                <td class="px-3 py-2 text-right">
                                                    @if(! $cot->adjudicacion && $solicitud->estado !== 'adjudicada' && Auth::user()->rol === 'administrador')
                                                        <button
                                                            wire:click="abrirModalAdjudicar({{ $cot->id }})"
                                                            class="px-2.5 py-1 bg-red-700 hover:bg-red-800 text-white font-medium rounded text-[11px]"
                                                        >
                                                            Adjudicar
                                                        </button>
                                                    @elseif($cot->adjudicacion && Auth::user()->rol === 'administrador')
                                                        @if($cot->adjudicacion->compra && $cot->adjudicacion->compra->estado !== 'anulada')
                                                            <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px] font-semibold">
                                                                Facturada ({{ $cot->adjudicacion->compra->numero_documento }})
                                                            </span>
                                                        @else
                                                            <a
                                                                href="{{ route('admin.compras', ['adjudicacion_id' => $cot->adjudicacion->id]) }}"
                                                                wire:navigate
                                                                class="inline-block px-2.5 py-1 bg-slate-800 hover:bg-slate-900 text-white font-medium rounded text-[11px]"
                                                            >
                                                                Registrar Factura / Gasto
                                                            </a>
                                                        @endif
                                                    @endif
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="7" class="px-3 py-4 text-center text-gray-400">No se han registrado cotizaciones para esta solicitud.</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="p-8 text-center text-gray-400 bg-gray-50 rounded-lg">
                        No hay solicitudes de cotización registradas.
                    </div>
                @endforelse
            </div>
        </div>

        <!-- Modal Nueva Solicitud -->
        @if($mostrarModalSolicitud)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-gray-900 bg-opacity-50 flex items-center justify-center p-4">
                <div class="bg-white rounded-lg shadow-xl max-w-2xl w-full p-6 space-y-4 max-h-[90vh] overflow-y-auto">
                    <div class="flex justify-between items-center border-b pb-2">
                        <h3 class="text-lg font-bold text-gray-800">Nueva Solicitud de Cotización</h3>
                        <button wire:click="$set('mostrarModalSolicitud', false)" class="text-gray-400 hover:text-gray-600 text-xl font-bold">&times;</button>
                    </div>

                    <form wire:submit.prevent="guardarSolicitud" class="space-y-4">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase">Tipo de Solicitud *</label>
                                <select wire:model.live="tipo" class="w-full border-gray-300 rounded-md shadow-sm text-sm">
                                    @foreach(SolicitudCotizacion::TIPOS as $clave => $etiqueta)
                                        <option value="{{ $clave }}">{{ $etiqueta }}</option>
                                    @endforeach
                                </select>
                                @error('tipo') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                            </div>

                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase">Carrera Solicitante *</label>
                                <select wire:model.live="carrera_id" class="w-full border-gray-300 rounded-md shadow-sm text-sm">
                                    @foreach(Carrera::where('activa', true)->orderBy('nombre')->get() as $c)
                                        <option value="{{ $c->id }}">{{ $c->nombre }} ({{ $c->codigo }})</option>
                                    @endforeach
                                </select>
                                @error('carrera_id') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        @if($tipo === 'mantenimiento')
                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Mantenimientos Pendientes a Vincular (Opcional)</label>
                                <div class="max-h-32 overflow-y-auto border border-gray-300 rounded-md p-2 space-y-1 bg-purple-50/40">
                                    @forelse($this->mantenimientosCotizables() as $mant)
                                        <label class="flex items-center text-xs text-gray-800 hover:bg-white p-1 rounded cursor-pointer">
                                            <input type="checkbox" wire:model="mantenimientosSeleccionados" value="{{ $mant->id }}" class="rounded border-gray-300 text-red-600 shadow-sm mr-2">
                                            <span class="font-medium">#MANT-{{ $mant->id }} · {{ $mant->equipo?->nombre ?? 'Equipo' }}</span>
                                            <span class="text-gray-500 ml-1">({{ $mant->equipo?->codigo_barras ?? 'S/C' }})</span>
                                            <span class="ml-auto text-[10px] px-1.5 py-0.5 rounded bg-purple-100 text-purple-800 font-semibold">
                                                {{ Mantenimiento::SUBTIPOS[$mant->subtipo ?? 'REV-A']['nombre'] ?? ucfirst($mant->tipo) }}
                                            </span>
                                        </label>
                                    @empty
                                        <p class="text-xs text-gray-500 p-1">No hay mantenimientos programados o vencidos pendientes. Puede describir el servicio técnico abajo.</p>
                                    @endforelse
                                </div>
                                @error('mantenimientos_ids') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                            </div>
                        @endif

                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase">
                                {{ $tipo === 'mantenimiento' ? 'Detalle del Servicio Técnico Requerido *' : ($tipo === 'equipos' ? 'Detalle y Especificaciones de Equipos *' : 'Detalle y Requerimientos de Insumos *') }}
                            </label>
                            <textarea
                                wire:model="descripcion"
                                rows="3"
                                class="w-full border-gray-300 rounded-md shadow-sm text-sm"
                                placeholder="{{ $tipo === 'mantenimiento' ? 'Detalle el equipo, marca/modelo, falla detectada o calibración solicitada...' : 'Detalle los ítems, cantidades requeridas y especificaciones técnicas...' }}"
                            ></textarea>
                            @error('descripcion') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                                <label class="block text-xs font-semibold text-gray-700 uppercase">
                                    {{ $tipo === 'mantenimiento' ? 'Proveedores / Técnicos a Notificar (Despacho en Cola)' : 'Proveedores a Notificar (Despacho en Cola)' }}
                                </label>
                                <div class="flex items-center gap-2">
                                    @if($tipo === 'mantenimiento')
                                        <select wire:model.live="filtroAreaId" class="border-gray-300 rounded text-xs py-0.5">
                                            <option value="">Todas las especialidades</option>
                                            @foreach($this->areasProveedor() as $area)
                                                <option value="{{ $area->id }}">{{ $area->nombre }}</option>
                                            @endforeach
                                        </select>
                                    @endif
                                    <span class="text-[11px] text-gray-500 font-medium">
                                        {{ count($proveedoresSeleccionados) }} preseleccionado(s)
                                    </span>
                                </div>
                            </div>
                            <div class="max-h-48 overflow-y-auto border border-gray-300 rounded-md p-2 space-y-1 bg-gray-50">
                                @php
                                    $provsDisponibles = $this->consultarProveedoresDisponibles(
                                        $this->carrera_id,
                                        $this->tipo,
                                        $this->tipo === 'mantenimiento' ? $this->filtroAreaId : null
                                    );
                                @endphp
                                @forelse($provsDisponibles as $prov)
                                    <label class="flex items-center text-xs text-gray-800 hover:bg-white p-1 rounded transition cursor-pointer">
                                        <input type="checkbox" wire:model="proveedoresSeleccionados" value="{{ $prov->id }}" class="rounded border-gray-300 text-red-600 shadow-sm mr-2">
                                        <span class="font-medium">{{ $prov->razon_social }}</span>
                                        <span class="text-gray-400 text-[11px] ml-1">({{ $prov->correo }})</span>
                                        <span class="ml-auto flex items-center gap-1 shrink-0">
                                            @if($tipo === 'mantenimiento' && $prov->areas->isNotEmpty())
                                                <span class="px-1.5 py-0.5 rounded text-[10px] bg-purple-100 text-purple-800 font-semibold">
                                                    {{ $prov->areas->pluck('nombre')->take(2)->join(', ') }}
                                                </span>
                                            @endif
                                            @if($prov->tipo === 'ambos')
                                                <span class="px-1.5 py-0.5 rounded text-[10px] bg-teal-100 text-teal-800 font-semibold">
                                                    Todos los rubros
                                                </span>
                                            @endif
                                            @if($prov->carreras->isNotEmpty())
                                                <span class="px-1.5 py-0.5 rounded text-[10px] bg-red-100 text-red-700 font-semibold">
                                                    Carrera
                                                </span>
                                            @else
                                                <span class="px-1.5 py-0.5 rounded text-[10px] bg-gray-200 text-gray-700 font-semibold">
                                                    General
                                                </span>
                                            @endif
                                        </span>
                                    </label>
                                @empty
                                    <p class="text-xs text-amber-700 p-2">
                                        @if($tipo === 'mantenimiento')
                                            No hay proveedores activos de mantenimiento (o todos los rubros) asociados a esta carrera ni proveedores generales.
                                        @elseif($tipo === 'equipos')
                                            No hay proveedores activos de equipos (o todos los rubros) asociados a esta carrera ni proveedores generales.
                                        @else
                                            No hay proveedores activos de insumos (o todos los rubros) asociados a esta carrera ni proveedores generales.
                                        @endif
                                    </p>
                                @endforelse
                            </div>
                            @error('proveedores') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>

                        <div class="flex justify-end space-x-2 pt-4 border-t">
                            <button type="button" wire:click="$set('mostrarModalSolicitud', false)" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-md text-sm">Cancelar</button>
                            <button type="submit" class="px-4 py-2 bg-red-700 hover:bg-red-800 text-white rounded-md text-sm font-semibold">Crear y Despachar</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        <!-- Modal Despachar Solicitud en Borrador -->
        @if($mostrarModalDespachar)
            @php
                $solicitudDespacho = $this->solicitudIdParaDespachar
                    ? SolicitudCotizacion::with('carrera')->find($this->solicitudIdParaDespachar)
                    : null;
            @endphp
            @if($solicitudDespacho)
                <div class="fixed inset-0 z-50 overflow-y-auto bg-gray-900 bg-opacity-50 flex items-center justify-center p-4">
                    <div class="bg-white rounded-lg shadow-xl max-w-lg w-full p-6 space-y-4">
                        <div class="flex justify-between items-center border-b pb-2">
                            <h3 class="text-lg font-bold text-gray-800">Despachar Solicitud #{{ $solicitudDespacho->id }}</h3>
                            <button wire:click="$set('mostrarModalDespachar', false)" class="text-gray-400 hover:text-gray-600 text-xl font-bold">&times;</button>
                        </div>

                        <div class="text-xs bg-gray-50 border border-gray-200 rounded p-3 text-gray-700">
                            <div class="font-semibold text-gray-900">{{ $solicitudDespacho->carrera?->nombre }} · {{ SolicitudCotizacion::TIPOS[$solicitudDespacho->tipo ?? 'insumos'] ?? 'Insumos' }}</div>
                            <p class="mt-1 whitespace-pre-line">{{ $solicitudDespacho->descripcion }}</p>
                        </div>

                        <form wire:submit.prevent="confirmarDespachoBorrador" class="space-y-4">
                            <div>
                                <div class="flex items-center justify-between gap-2 mb-1">
                                    <label class="block text-xs font-semibold text-gray-700 uppercase">Proveedores / Técnicos a Notificar</label>
                                    @if($solicitudDespacho->esMantenimiento())
                                        <select wire:model.live="filtroAreaDespachoId" class="border-gray-300 rounded text-xs py-0.5">
                                            <option value="">Todas las especialidades</option>
                                            @foreach($this->areasProveedor() as $area)
                                                <option value="{{ $area->id }}">{{ $area->nombre }}</option>
                                            @endforeach
                                        </select>
                                    @endif
                                </div>
                                <div class="max-h-48 overflow-y-auto border border-gray-300 rounded-md p-2 space-y-1 bg-gray-50">
                                    @php
                                        $provsDespacho = $this->consultarProveedoresDisponibles(
                                            $solicitudDespacho->carrera_id,
                                            $solicitudDespacho->tipo,
                                            $solicitudDespacho->esMantenimiento() ? $this->filtroAreaDespachoId : null
                                        );
                                    @endphp
                                    @forelse($provsDespacho as $prov)
                                        <label class="flex items-center text-xs text-gray-800 hover:bg-white p-1 rounded cursor-pointer">
                                            <input type="checkbox" wire:model="proveedoresDespachoSeleccionados" value="{{ $prov->id }}" class="rounded border-gray-300 text-red-600 shadow-sm mr-2">
                                            <span class="font-medium">{{ $prov->razon_social }}</span>
                                            <span class="text-gray-400 text-[11px] ml-1">({{ $prov->correo }})</span>
                                        </label>
                                    @empty
                                        <p class="text-xs text-amber-700 p-2">No hay proveedores activos disponibles para este tipo y carrera.</p>
                                    @endforelse
                                </div>
                                @error('proveedores') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                            </div>

                            <div class="flex justify-end space-x-2 pt-4 border-t">
                                <button type="button" wire:click="$set('mostrarModalDespachar', false)" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-md text-sm">Cancelar</button>
                                <button type="submit" class="px-4 py-2 bg-red-700 hover:bg-red-800 text-white rounded-md text-sm font-semibold">Enviar Correos</button>
                            </div>
                        </form>
                    </div>
                </div>
            @endif
        @endif

        <!-- Modal Cargar Cotización Recibida -->
        @if($mostrarModalCargarCotizacion)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-gray-900 bg-opacity-50 flex items-center justify-center p-4">
                <div class="bg-white rounded-lg shadow-xl max-w-lg w-full p-6 space-y-4">
                    <div class="flex justify-between items-center border-b pb-2">
                        <h3 class="text-lg font-bold text-gray-800">Registrar Propuesta de Cotización Recibida</h3>
                        <button wire:click="$set('mostrarModalCargarCotizacion', false)" class="text-gray-400 hover:text-gray-600 text-xl font-bold">&times;</button>
                    </div>

                    <form wire:submit.prevent="guardarCotizacion" class="space-y-4">
                        @php
                            $solicitudActiva = $this->solicitudIdParaCotizacion
                                ? SolicitudCotizacion::with(['envios.proveedor', 'cotizaciones'])->find($this->solicitudIdParaCotizacion)
                                : null;
                            $rubrosPermitidos = $solicitudActiva ? $solicitudActiva->rubrosProveedorPermitidos() : array_keys(Proveedor::TIPOS);
                            $proveedoresNotificados = $solicitudActiva
                                ? $solicitudActiva->envios
                                    ->pluck('proveedor')
                                    ->filter(fn ($p) => $p && $p->activo && in_array($p->tipo, $rubrosPermitidos, true))
                                    ->unique('id')
                                    ->sortBy('razon_social')
                                    ->values()
                                : collect();
                            $proveedoresYaCotizaron = $solicitudActiva
                                ? $solicitudActiva->cotizaciones->pluck('proveedor_id')->all()
                                : [];
                        @endphp
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase">Proveedor / Técnico Oferente *</label>
                            <select wire:model="proveedorCotizacionId" class="w-full border-gray-300 rounded-md shadow-sm text-sm">
                                <option value="">Seleccione un proveedor...</option>
                                @foreach($proveedoresNotificados as $p)
                                    <option value="{{ $p->id }}">{{ $p->razon_social }} (RUT: {{ $p->rut }}){{ in_array($p->id, $proveedoresYaCotizaron, true) ? ' — (Ya cotizó)' : '' }}</option>
                                @endforeach
                            </select>
                            @if($proveedoresNotificados->isEmpty())
                                <p class="text-[11px] text-amber-700 mt-1">
                                    @if($solicitudActiva?->esMantenimiento())
                                        No hay proveedores de mantenimiento o habilitados para todos los rubros notificados para esta solicitud.
                                    @elseif($solicitudActiva?->esEquipos())
                                        No hay proveedores de equipos o habilitados para todos los rubros notificados para esta solicitud.
                                    @else
                                        No hay proveedores de insumos o habilitados para todos los rubros notificados para esta solicitud.
                                    @endif
                                </p>
                            @endif
                            @error('proveedorCotizacionId') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>

                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase">Monto Total Ofertado ($ CLP sin decimales) *</label>
                                <input
                                    type="number"
                                    step="1"
                                    min="0"
                                    onkeydown="if(event.key === '.' || event.key === ',' || event.key === 'e' || event.key === 'E' || event.key === '-') event.preventDefault();"
                                    oninput="this.value = this.value.replace(/[^0-9]/g, '')"
                                    wire:model="montoCotizacion"
                                    class="w-full border-gray-300 rounded-md shadow-sm text-sm"
                                    placeholder="Ej. 250000"
                                />
                                @error('montoCotizacion') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase">Fecha Recepción *</label>
                                <input type="date" wire:model="fechaRecepcion" class="w-full border-gray-300 rounded-md shadow-sm text-sm" />
                            </div>
                        </div>

                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase">Plazo Estimado (días)</label>
                                <input type="number" min="1" max="365" step="1" wire:model="plazoEntregaDias" class="w-full border-gray-300 rounded-md shadow-sm text-sm" placeholder="Ej. 5" />
                                @error('plazoEntregaDias') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase">Garantía (meses)</label>
                                <input type="number" min="0" max="120" step="1" wire:model="garantiaMeses" class="w-full border-gray-300 rounded-md shadow-sm text-sm" placeholder="Ej. 6" />
                                @error('garantiaMeses') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase">Observaciones / Alcance Técnico</label>
                            <textarea wire:model="observacionesCotizacion" rows="2" class="w-full border-gray-300 rounded-md shadow-sm text-sm" placeholder="Incluye retiro en sede, repuestos originales, certificado de calibración..."></textarea>
                            @error('observacionesCotizacion') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase">Documento de Cotización Adjunto (PDF / Imagen)</label>
                            <input type="file" wire:model="archivoCotizacion" accept=".pdf,.jpg,.jpeg,.png" class="w-full border border-gray-300 rounded-md text-xs p-1" />
                            <p class="mt-1 text-xs text-gray-500">Formatos permitidos: PDF, JPG/JPEG o PNG. Máximo 10 MB por archivo.</p>
                            <p wire:loading wire:target="archivoCotizacion" class="mt-1 text-xs text-gray-500">Cargando archivo...</p>
                            @error('archivoCotizacion') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            <p class="text-[10px] text-gray-400 mt-1">El archivo se conservará con cálculo de huella SHA-256 en la tabla de documentos.</p>
                        </div>

                        <div class="flex justify-end space-x-2 pt-4 border-t">
                            <button type="button" wire:click="$set('mostrarModalCargarCotizacion', false)" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-md text-sm">Cancelar</button>
                            <button type="submit" wire:loading.attr="disabled" wire:target="archivoCotizacion,guardarCotizacion" class="px-4 py-2 bg-red-700 hover:bg-red-800 text-white rounded-md text-sm font-semibold disabled:opacity-50">Guardar Cotización</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        <!-- Modal Adjudicación (KPI-08, CP-18) -->
        @if($mostrarModalAdjudicar)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-gray-900 bg-opacity-50 flex items-center justify-center p-4">
                <div class="bg-white rounded-lg shadow-xl max-w-lg w-full p-6 space-y-4">
                    <div class="flex justify-between items-center border-b pb-2">
                        <h3 class="text-lg font-bold text-gray-800">Confirmar Adjudicación de Compra</h3>
                        <button wire:click="$set('mostrarModalAdjudicar', false)" class="text-gray-400 hover:text-gray-600 text-xl font-bold">&times;</button>
                    </div>

                    @error('adjudicacion')
                        <div class="p-3 bg-red-50 border-l-4 border-red-500 text-red-700 text-xs rounded">
                            {{ $message }}
                        </div>
                    @enderror
                    @error('cotizacion')
                        <div class="p-3 bg-amber-50 border-l-4 border-amber-500 text-amber-800 text-xs rounded">
                            {{ $message }}
                        </div>
                    @enderror

                    <p class="text-sm text-gray-600">
                        La confirmación de la adjudicación comprobará la disponibilidad de presupuesto de la carrera antes de comprometer los fondos.
                    </p>

                    <div class="p-4 bg-gray-50 border rounded-lg space-y-3">
                        <label class="flex items-center cursor-pointer">
                            <input type="checkbox" wire:model.live="excepcionAutorizada" class="rounded border-gray-300 text-red-600 shadow-sm mr-2">
                            <span class="text-sm font-semibold text-gray-800">Adjudicar por Excepción Autorizada (&lt; 2 cotizaciones)</span>
                        </label>

                        <div>
                            <label for="justificacion-adjudicacion" class="block text-xs font-semibold text-gray-700 uppercase">Justificación de la Oferta Elegida *</label>
                            <textarea id="justificacion-adjudicacion" wire:model="justificacionAdjudicacion" rows="3" required class="w-full border-gray-300 rounded-md shadow-sm text-sm" placeholder="Explique por qué elige esta oferta: cumplimiento técnico, precio, garantía, plazo de entrega o soporte..."></textarea>
                            <p class="text-xs text-gray-500 mt-1">Obligatoria para cualquier oferta, incluso si es la de menor precio.</p>
                            @if($excepcionAutorizada)
                                <p class="text-xs text-gray-500 mt-1">Incluya también el motivo para adjudicar con menos de dos cotizaciones.</p>
                            @endif
                            @error('justificacion') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <div class="flex justify-end space-x-2 pt-4 border-t">
                        <button type="button" wire:click="$set('mostrarModalAdjudicar', false)" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-md text-sm">Cancelar</button>
                        <button type="button" wire:click="confirmarAdjudicacion" class="px-4 py-2 bg-red-700 hover:bg-red-800 text-white rounded-md text-sm font-semibold">
                            Confirmar Adjudicación
                        </button>
                    </div>
                </div>
            </div>
        @endif
    </div>
</div>
