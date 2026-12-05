<?php

use App\Models\Equipo;
use App\Models\Falla;
use App\Models\Insumo;
use App\Models\Ubicacion;
use App\Services\FallaService;
use App\Support\CarreraScope;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component {
    public bool $mostrarModalReporte = false;
    public string $tipoItem = 'equipo';
    public string $codigoBarrasEquipo = '';
    public ?int $equipoId = null;
    public ?Equipo $equipoSeleccionado = null;
    public ?string $errorEquipo = null;
    public ?int $insumoId = null;
    public ?int $ubicacionId = null;
    public string $tipo_destino = 'laboratorio'; // 'sala' | 'laboratorio'
    public string $edificio_destino = 'Edificio A'; // 'Edificio A' | 'Edificio C'
    public string $sala_destino = 'A101';
    public string $descripcion = '';
    public string $severidad = 'media';
    public string $filtroEstado = 'todos';

    public array $salasEdificioA = [
        'A101', 'A102', 'A103', 'A104', 'A105', 'A106',
        'A201', 'A202', 'A203', 'A204', 'A205', 'A206', 'A207', 'A208',
        'A301', 'A302', 'A303', 'A304', 'A305', 'A306', 'A307', 'A308', 'A309', 'A310', 'A311', 'A312', 'A313', 'A314', 'A315', 'A316',
        'A401', 'A402', 'A403', 'A404', 'A405', 'A406', 'A407',
    ];

    public array $salasEdificioC = [
        'C101', 'C102',
        'C201', 'C202', 'C203', 'C204', 'C205', 'C206', 'C207', 'C208', 'C209', 'C210',
        'C301', 'C302', 'C303', 'C304', 'C305', 'C306', 'C307', 'C308', 'C309', 'C310', 'C311', 'C312', 'C313', 'C314',
        'C401', 'C407',
    ];

    public function mount(): void
    {
        $this->inicializarFormulario();
    }

    public function inicializarFormulario(): void
    {
        $this->tipoItem = 'equipo';
        $this->codigoBarrasEquipo = '';
        $this->equipoId = null;
        $this->equipoSeleccionado = null;
        $this->errorEquipo = null;
        $this->insumoId = null;
        $this->tipo_destino = 'laboratorio';
        $this->edificio_destino = 'Edificio A';
        $this->sala_destino = 'A101';
        $primerLab = Ubicacion::where('tipo', 'laboratorio')->first() ?? Ubicacion::first();
        $this->ubicacionId = $primerLab?->id;
        $this->descripcion = '';
        $this->severidad = 'media';
    }

    public function updatedCodigoBarrasEquipo(): void
    {
        $this->buscarEquipo();
    }

    public function buscarEquipo(): void
    {
        $this->errorEquipo = null;
        $this->equipoSeleccionado = null;
        $this->equipoId = null;

        $codigo = trim($this->codigoBarrasEquipo);
        if ($codigo === '') {
            return;
        }

        $equipo = Equipo::with('ubicacion')->where('codigo_barras', $codigo)->first();

        if (! $equipo) {
            $this->errorEquipo = "El código '{$codigo}' no está registrado en el catálogo de equipos.";
            return;
        }

        if ($equipo->estado === 'dado_de_baja') {
            $this->errorEquipo = "El equipo '{$equipo->nombre}' ({$codigo}) ya fue dado de baja formalmente.";
            return;
        }

        $this->equipoSeleccionado = $equipo;
        $this->equipoId = $equipo->id;
    }

    public function seleccionarTipoDestino(string $tipo): void
    {
        $this->tipo_destino = $tipo;
        if ($tipo === 'sala') {
            $this->edificio_destino = 'Edificio A';
            $this->sala_destino = 'A101';
        } else {
            $primerLab = Ubicacion::where('tipo', 'laboratorio')->first() ?? Ubicacion::first();
            $this->ubicacionId = $primerLab?->id;
        }
    }

    public function updatedEdificioDestino(string $valor): void
    {
        if ($valor === 'Edificio A') {
            $this->sala_destino = 'A101';
        } else {
            $this->sala_destino = 'C101';
        }
    }

    public function abrirModalReporte(): void
    {
        $this->resetValidation();
        $this->inicializarFormulario();
        $this->mostrarModalReporte = true;
    }

    public function cerrarModalReporte(): void
    {
        $this->mostrarModalReporte = false;
        $this->resetValidation();
    }

    public function registrarNovedad(FallaService $fallaService): void
    {
        $reglas = [
            'tipoItem' => 'required|in:equipo,otro',
            'descripcion' => 'required|string|min:10',
            'tipo_destino' => 'required|in:sala,laboratorio',
            'severidad' => 'required|in:baja,media,alta,critica',
        ];

        $mensajes = [
            'descripcion.required' => 'Debe ingresar una descripción detallada de la novedad o desperfecto técnico.',
            'descripcion.min' => 'La descripción debe tener al menos 10 caracteres.',
            'tipo_destino.required' => 'Debe indicar si la novedad se detectó en SALA o LABORATORIO.',
        ];

        if ($this->tipoItem === 'equipo') {
            $this->buscarEquipo();
            if ($this->errorEquipo || ! $this->equipoId) {
                $this->addError('codigoBarrasEquipo', $this->errorEquipo ?? 'Debe ingresar o escanear un código de equipo válido.');
                return;
            }
            $reglas['equipoId'] = 'required|exists:equipos,id';
            $mensajes['equipoId.required'] = 'Debe seleccionar o escanear un equipo válido.';
        }

        if ($this->tipo_destino === 'sala') {
            $reglas['edificio_destino'] = 'required|in:Edificio A,Edificio C';
            $reglas['sala_destino'] = 'required|string';
            $mensajes['edificio_destino.required'] = 'Debe seleccionar un edificio para la sala.';
            $mensajes['sala_destino.required'] = 'Debe seleccionar la sala donde se detectó la novedad.';
        } else {
            $reglas['ubicacionId'] = 'required|exists:ubicaciones,id';
            $mensajes['ubicacionId.required'] = 'Debe indicar el laboratorio o sala donde se detectó la novedad.';
        }

        $this->validate($reglas, $mensajes);

        $espacioDestino = null;
        $ubicacionFinalId = null;

        if ($this->tipo_destino === 'sala') {
            $espacioDestino = "{$this->edificio_destino} - {$this->sala_destino}";
            $ubicacionFinalId = null;
        } else {
            $lab = Ubicacion::find($this->ubicacionId);
            $ubicacionFinalId = $lab?->id;
            $espacioDestino = $lab ? $lab->nombre : 'Laboratorio';
        }

        try {
            $falla = $fallaService->reportarIncidencia(Auth::user(), [
                'tipo_item' => $this->tipoItem,
                'equipo_id' => $this->tipoItem === 'equipo' ? $this->equipoId : null,
                'insumo_id' => null,
                'ubicacion_id' => $ubicacionFinalId,
                'tipo_destino' => $this->tipo_destino,
                'edificio_destino' => $this->tipo_destino === 'sala' ? $this->edificio_destino : null,
                'espacio_destino' => $espacioDestino,
                'descripcion' => $this->descripcion,
                'severidad' => $this->severidad,
            ]);

            $this->mostrarModalReporte = false;
            session()->flash('mensaje', "¡Novedad #{$falla->folio()} reportada exitosamente! Se ha generado el informe formal en PDF y se notificó por correo a Pañol y Administración.");
            session()->flash('pdf_url', route('incidencias.pdf', $falla->id));
        } catch (\Exception $e) {
            $this->addError('novedad', $e->getMessage());
        }
    }

    public function misNovedades()
    {
        $query = CarreraScope::filtrarFallas(
            Falla::with(['equipo', 'insumo', 'ubicacion', 'reportador'])
                ->orderByDesc('id'),
            Auth::user()
        );

        if ($this->filtroEstado !== 'todos') {
            $query->where('estado', $this->filtroEstado);
        }

        return $query->get();
    }

    public function laboratoriosDisponibles()
    {
        return Ubicacion::where('tipo', 'laboratorio')->orderBy('nombre')->get();
    }

    public function equiposDisponibles()
    {
        return Equipo::orderBy('nombre')->get();
    }

    public function insumosDisponibles()
    {
        return Insumo::orderBy('nombre')->get();
    }
}; ?>

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
    <!-- Encabezado del Módulo -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 flex items-center gap-2">
                <svg class="w-7 h-7 text-amber-600 inline-block" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                </svg>
                Informe de Novedades
            </h1>
        </div>
        <div>
            <button
                wire:click="abrirModalReporte"
                class="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2.5 min-h-[44px] bg-amber-600 hover:bg-amber-700 text-white font-semibold text-sm rounded-lg shadow-sm hover:shadow transition active:scale-95"
            >
                <svg class="w-5 h-5 me-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                <span>Reportar novedad</span>
            </button>
        </div>
    </div>

    <!-- Alertas Flash -->
    @if(session()->has('mensaje'))
        <div class="mb-6 p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-xs">
            <div class="flex items-center gap-2.5">
                <svg class="w-5 h-5 text-emerald-600 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
                </svg>
                <span class="text-sm font-medium">{{ session('mensaje') }}</span>
            </div>
            @if(session()->has('pdf_url'))
                <a
                    href="{{ session('pdf_url') }}"
                    target="_blank"
                    class="inline-flex items-center justify-center gap-1.5 px-3.5 py-1.5 bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold rounded-lg shadow-xs transition shrink-0"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                    Descargar Informe PDF
                </a>
            @endif
        </div>
    @endif

    @php
        $novedades = $this->misNovedades();
        $totalNovedades = $novedades->count();
        $totalPendientes = $novedades->whereIn('estado', ['reportada', 'en_revision', 'en_reparacion'])->count();
        $totalResueltas = $novedades->where('estado', 'resuelta')->count();
    @endphp

    <!-- Panel de Métricas Rápidas -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-6">
        <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center shrink-0">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                </svg>
            </div>
            <div>
                <div class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Total Reportadas</div>
                <div class="text-2xl font-extrabold text-slate-900 mt-0.5">{{ $totalNovedades }}</div>
            </div>
        </div>

        <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-orange-50 text-orange-700 flex items-center justify-center shrink-0">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <div>
                <div class="text-xs font-semibold text-slate-500 uppercase tracking-wider">En Atención / Diagnóstico</div>
                <div class="text-2xl font-extrabold text-orange-700 mt-0.5">{{ $totalPendientes }}</div>
            </div>
        </div>

        <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center shrink-0">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <div>
                <div class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Novedades Resueltas</div>
                <div class="text-2xl font-extrabold text-emerald-700 mt-0.5">{{ $totalResueltas }}</div>
            </div>
        </div>
    </div>

    <!-- Contenedor Principal: Historial de Novedades -->
    <div class="bg-white rounded-2xl shadow-sm border border-slate-200/80 p-5 sm:p-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-5 border-b border-slate-100 pb-4">
            <div>
                <h2 class="text-base font-bold text-slate-900">Historial de Novedades e Incidencias Técnicas</h2>
                <p class="text-xs text-slate-500 mt-0.5">Seguimiento formal de reportes enviados con respaldo institucional en PDF.</p>
            </div>
            <!-- Filtro de Estado -->
            <div class="flex items-center gap-2">
                <label class="text-xs text-slate-500 font-medium">Filtrar por estado:</label>
                <select
                    wire:model.live="filtroEstado"
                    class="text-xs border-slate-300 rounded-lg focus:ring-amber-500 focus:border-amber-500 py-1.5"
                >
                    <option value="todos">Todas</option>
                    <option value="reportada">Reportada</option>
                    <option value="en_revision">En Diagnóstico</option>
                    <option value="en_reparacion">En Reparación</option>
                    <option value="resuelta">Resuelta</option>
                </select>
            </div>
        </div>

        @if($novedades->isEmpty())
            <div class="text-center py-16">
                <div class="w-16 h-16 bg-slate-100 rounded-full flex items-center justify-center mx-auto mb-4 text-slate-400">
                    <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                </div>
                <h3 class="text-sm font-semibold text-slate-800">No registra novedades técnicas</h3>
                <p class="text-xs text-slate-500 mt-1 max-w-sm mx-auto">
                    Si detecta algún desperfecto, rotura o anomalía en equipos o insumos de taller, presione el botón superior "Reportar novedad".
                </p>
                <button
                    wire:click="abrirModalReporte"
                    class="mt-4 inline-flex items-center gap-2 px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold rounded-lg shadow-sm transition"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                    </svg>
                    Reportar novedad ahora
                </button>
            </div>
        @else
            <div class="space-y-4">
                @foreach($novedades as $inc)
                    <div class="p-4 sm:p-5 rounded-xl border border-slate-200/80 hover:border-slate-300 transition bg-white shadow-2xs">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 border-b border-slate-100 pb-3">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono font-bold text-xs text-slate-800 bg-slate-100 px-2 py-0.5 rounded">#{{ $inc->folio() }}</span>
                                <x-status-badge :estado="$inc->estado" />
                                <span class="text-[10px] uppercase font-bold px-2 py-0.5 rounded {{ in_array($inc->severidadNormalizada(), ['critica', 'alta'], true) ? 'bg-red-100 text-red-700 border border-red-200' : ($inc->severidadNormalizada() === 'media' ? 'bg-amber-100 text-amber-800 border border-amber-200' : 'bg-slate-100 text-slate-700 border border-slate-200') }}">
                                    Severidad {{ $inc->etiquetaSeveridad() }}
                                </span>
                            </div>
                            <div class="flex items-center gap-2.5">
                                <span class="text-xs text-slate-400">
                                    {{ \Carbon\Carbon::parse($inc->fecha_reporte)->translatedFormat('d M Y, H:i') }}
                                </span>
                                <a
                                    href="{{ route('incidencias.pdf', $inc->id) }}"
                                    target="_blank"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-amber-50 hover:bg-amber-100 text-amber-800 text-xs font-semibold rounded-lg border border-amber-200 shadow-2xs transition"
                                >
                                    <svg class="w-4 h-4 text-amber-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                    </svg>
                                    <span>Ver PDF</span>
                                </a>
                            </div>
                        </div>

                        <div class="mt-3 text-xs sm:text-sm text-slate-700">
                            <div class="font-semibold text-slate-900 flex items-center gap-2">
                                @if($inc->equipo)
                                    <span class="px-2 py-0.5 text-[10px] bg-blue-50 text-blue-700 rounded font-bold uppercase border border-blue-200">Equipo</span>
                                    <span>{{ $inc->equipo->nombre }}</span>
                                    <span class="text-xs text-slate-500 font-normal">(Marca: {{ $inc->equipo->marca }} | Serie: {{ $inc->equipo->numero_serie }})</span>
                                @elseif($inc->insumo)
                                    <span class="px-2 py-0.5 text-[10px] bg-purple-50 text-purple-700 rounded font-bold uppercase border border-purple-200">Insumo</span>
                                    <span>{{ $inc->insumo->nombre }}</span>
                                    <span class="text-xs text-slate-500 font-normal">(Código: {{ $inc->insumo->codigo_barras }})</span>
                                @else
                                    <span class="px-2 py-0.5 text-[10px] bg-amber-50 text-amber-800 rounded font-bold uppercase border border-amber-200">Otro / Infraestructura</span>
                                    <span>Incidencia General de Espacio</span>
                                @endif
                            </div>

                            <p class="mt-2 text-xs sm:text-sm text-slate-600 bg-slate-50/80 p-3 rounded-lg border border-slate-100 italic">
                                "{{ $inc->descripcion }}"
                            </p>

                            <div class="mt-3 text-[11px] text-slate-400 flex flex-col sm:flex-row sm:items-center justify-between gap-1 border-t border-slate-50 pt-2">
                                <span>Laboratorio / Ubicación: <strong class="text-slate-700">{{ $inc->espacio_destino ?: ($inc->ubicacion?->nombre ?? 'Pañol Central') }}</strong></span>
                                <span>Reportado por: <strong class="text-slate-700">{{ $inc->reportador?->name }}</strong></span>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    <!-- MODAL: Reportar Novedad Técnica (CP-28) -->
    @if($mostrarModalReporte)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-black/50 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4">
            <div class="bg-white rounded-2xl shadow-xl w-full max-w-xl overflow-hidden animate-in fade-in zoom-in-95 duration-150 border border-slate-200">
                <div class="px-5 py-4 bg-amber-600 text-white flex items-center justify-between">
                    <h3 class="text-base font-bold flex items-center gap-2">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                        Reportar Novedad Técnica
                    </h3>
                    <button wire:click="cerrarModalReporte" class="text-white/80 hover:text-white transition">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="p-5 sm:p-6 space-y-4 max-h-[80vh] overflow-y-auto text-xs sm:text-sm">
                    <p class="text-xs text-slate-500">
                        Al enviar esta novedad, el sistema generará automáticamente un informe PDF formal con hash criptográfico y notificará de inmediato al personal de Pañol y Administración.
                    </p>

                    @error('novedad')
                        <div class="p-3 rounded-lg bg-red-50 text-red-700 text-xs font-semibold">
                            {{ $message }}
                        </div>
                    @enderror

                    <!-- Selección de Tipo: Equipo u Otro -->
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1.5">Tipo de Recurso Afectado *</label>
                        <div class="grid grid-cols-2 gap-3">
                            <label class="flex items-center gap-2 p-2.5 rounded-lg border cursor-pointer {{ $tipoItem === 'equipo' ? 'border-amber-500 bg-amber-50 text-amber-900 font-bold' : 'border-slate-200 text-slate-700' }}">
                                <input type="radio" wire:model.live="tipoItem" value="equipo" class="text-amber-600 focus:ring-amber-500">
                                <span>Equipo / Maquinaria</span>
                            </label>
                            <label class="flex items-center gap-2 p-2.5 rounded-lg border cursor-pointer {{ $tipoItem === 'otro' ? 'border-amber-500 bg-amber-50 text-amber-900 font-bold' : 'border-slate-200 text-slate-700' }}">
                                <input type="radio" wire:model.live="tipoItem" value="otro" class="text-amber-600 focus:ring-amber-500">
                                <span>Otro</span>
                            </label>
                        </div>
                    </div>

                    <!-- Si es Equipo: Cuadro de texto para escribir/escanear código con validación -->
                    @if($tipoItem === 'equipo')
                        <div>
                            <label class="block font-semibold text-slate-700 mb-1">Código del Equipo Afectado *</label>
                            <div class="relative">
                                <input
                                    wire:model.live.debounce.300ms="codigoBarrasEquipo"
                                    wire:keydown.enter.prevent="buscarEquipo"
                                    type="text"
                                    placeholder="Escanee con lector o escriba el código (ej. EQ-NB-LNV-T14-01)..."
                                    autofocus
                                    class="w-full text-xs sm:text-sm rounded-lg font-mono border-slate-300 focus:border-amber-500 focus:ring-amber-500 uppercase pr-10"
                                >
                                <div class="absolute inset-y-0 right-0 pr-3 flex items-center pointer-events-none text-slate-400">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m0 14v1m8-8h-1M5 12H4m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z" />
                                    </svg>
                                </div>
                            </div>

                            @if($errorEquipo)
                                <div class="mt-2 p-2.5 bg-red-50 border border-red-200 rounded-md flex items-start gap-2 text-xs text-red-700">
                                    <svg class="w-4 h-4 text-red-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                                    <span>{{ $errorEquipo }}</span>
                                </div>
                            @elseif($equipoSeleccionado)
                                <div class="mt-2 p-3 bg-emerald-50 border border-emerald-200 rounded-lg">
                                    <div class="flex items-center justify-between">
                                        <span class="text-xs font-bold text-emerald-900">{{ $equipoSeleccionado->nombre }}</span>
                                        <span class="px-2 py-0.5 text-[10px] font-semibold rounded uppercase bg-emerald-200 text-emerald-800">
                                            {{ $equipoSeleccionado->estado }}
                                        </span>
                                    </div>
                                    <div class="mt-1 text-xs text-emerald-800 space-y-0.5">
                                        <div><span class="font-semibold">Código:</span> <span class="font-mono">{{ $equipoSeleccionado->codigo_barras }}</span> &bull; <span class="font-semibold">Marca/Modelo:</span> {{ $equipoSeleccionado->marca }} {{ $equipoSeleccionado->modelo }}</div>
                                        @if($equipoSeleccionado->numero_serie)
                                            <div><span class="font-semibold">N° Serie:</span> {{ $equipoSeleccionado->numero_serie }}</div>
                                        @endif
                                        @if($equipoSeleccionado->ubicacion)
                                            <div><span class="font-semibold">Ubicación asignada:</span> {{ $equipoSeleccionado->ubicacion->nombre }}</div>
                                        @endif
                                    </div>
                                </div>
                            @endif
                            @error('codigoBarrasEquipo') <span class="text-[11px] text-red-600 font-semibold block mt-1">{{ $message }}</span> @enderror
                            @error('equipoId') <span class="text-[11px] text-red-600 font-semibold block mt-1">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    <!-- Selector Multinivel de Destino / Dónde se detectó la novedad (SALA vs LABORATORIO) -->
                    <div class="p-3 bg-gray-50/90 rounded-xl border border-gray-200 space-y-3">
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 mb-1.5">
                                Lugar <span class="text-amber-600">*</span>
                            </label>
                            <div class="grid grid-cols-2 gap-2">
                                <button
                                    type="button"
                                    wire:click="seleccionarTipoDestino('sala')"
                                    class="py-2 px-3 text-xs font-semibold rounded-lg border text-center transition {{ $tipo_destino === 'sala' ? 'bg-amber-600 text-white border-amber-600 shadow-xs hover:bg-amber-700' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100' }}"
                                >
                                    SALA
                                </button>
                                <button
                                    type="button"
                                    wire:click="seleccionarTipoDestino('laboratorio')"
                                    class="py-2 px-3 text-xs font-semibold rounded-lg border text-center transition {{ $tipo_destino === 'laboratorio' ? 'bg-amber-600 text-white border-amber-600 shadow-xs hover:bg-amber-700' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100' }}"
                                >
                                    LABORATORIO
                                </button>
                            </div>
                            @error('tipo_destino')
                                <p class="text-[11px] text-red-600 mt-1 font-semibold">{{ $message }}</p>
                            @enderror
                        </div>

                        @if($tipo_destino === 'sala')
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1 border-t border-gray-200/70">
                                <div>
                                    <label class="block text-[11px] font-semibold text-gray-600 mb-1">
                                        Edificio <span class="text-amber-600">*</span>
                                    </label>
                                    <select
                                        wire:model.live="edificio_destino"
                                        class="w-full text-xs border-gray-300 rounded-lg focus:ring-amber-500 focus:border-amber-500"
                                    >
                                        <option value="Edificio A">Edificio A</option>
                                        <option value="Edificio C">Edificio C</option>
                                    </select>
                                    @error('edificio_destino')
                                        <p class="text-[11px] text-red-600 mt-1 font-semibold">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div>
                                    <label class="block text-[11px] font-semibold text-gray-600 mb-1">
                                        Sala ({{ $edificio_destino }}) <span class="text-amber-600">*</span>
                                    </label>
                                    <select
                                        wire:model="sala_destino"
                                        class="w-full text-xs border-gray-300 rounded-lg focus:ring-amber-500 focus:border-amber-500"
                                    >
                                        @if($edificio_destino === 'Edificio A')
                                            @foreach($salasEdificioA as $sala)
                                                <option value="{{ $sala }}">{{ $sala }}</option>
                                            @endforeach
                                        @else
                                            @foreach($salasEdificioC as $sala)
                                                <option value="{{ $sala }}">{{ $sala }}</option>
                                            @endforeach
                                        @endif
                                    </select>
                                    @error('sala_destino')
                                        <p class="text-[11px] text-red-600 mt-1 font-semibold">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>
                        @else
                            <div class="pt-1 border-t border-gray-200/70">
                                <div class="flex items-center justify-between mb-1">
                                    <label class="text-[11px] font-semibold text-gray-600">
                                        Laboratorio / Taller <span class="text-amber-600">*</span>
                                    </label>
                                    <span class="text-[10px] text-gray-500 italic">(Sede INACAP Temuco)</span>
                                </div>
                                <select
                                    wire:model="ubicacionId"
                                    class="w-full text-xs border-gray-300 rounded-lg focus:ring-amber-500 focus:border-amber-500"
                                >
                                    @foreach($this->laboratoriosDisponibles() as $lab)
                                        <option value="{{ $lab->id }}">{{ $lab->nombre }}</option>
                                    @endforeach
                                </select>
                                @error('ubicacionId')
                                    <p class="text-[11px] text-red-600 mt-1 font-semibold">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif
                    </div>

                    <!-- Severidad -->
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Nivel de Severidad *</label>
                        <select wire:model="severidad" class="w-full text-xs sm:text-sm rounded-lg border-slate-300 focus:border-amber-500 focus:ring-amber-500">
                            <option value="baja">Baja (Anomalía estética o menor)</option>
                            <option value="media">Media (Falla parcial / funcional)</option>
                            <option value="alta">Alta (Equipo inoperativo / riesgo eléctrico)</option>
                            <option value="critica">Crítica (Riesgo grave / detención inmediata)</option>
                        </select>
                    </div>

                    <!-- Descripción del desperfecto -->
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Descripción del Desperfecto o Avería *</label>
                        <textarea wire:model="descripcion" rows="4" placeholder="Detalle los síntomas, componentes dañados o fallas detectadas..." class="w-full text-xs sm:text-sm rounded-lg border-slate-300 focus:border-amber-500 focus:ring-amber-500"></textarea>
                        @error('descripcion') <span class="text-[11px] text-red-600 font-semibold">{{ $message }}</span> @enderror
                    </div>
                </div>

                <div class="px-5 py-3.5 bg-slate-50 border-t border-slate-200 flex items-center justify-end gap-3">
                    <button wire:click="cerrarModalReporte" type="button" class="px-4 py-2 text-xs sm:text-sm font-semibold text-slate-600 hover:bg-slate-200 rounded-lg transition">
                        Cancelar
                    </button>
                    <button
                        wire:click="registrarNovedad"
                        type="button"
                        @disabled($tipoItem === 'equipo' && (! $equipoSeleccionado || $errorEquipo))
                        class="px-5 py-2 text-xs sm:text-sm font-bold text-white bg-amber-600 hover:bg-amber-700 disabled:opacity-50 disabled:cursor-not-allowed rounded-lg shadow-sm transition active:scale-95"
                    >
                        Registrar novedad
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
