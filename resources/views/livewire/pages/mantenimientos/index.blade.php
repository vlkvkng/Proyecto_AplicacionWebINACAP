<?php

use App\Models\BajaReemplazo;
use App\Models\Carrera;
use App\Models\Cotizacion;
use App\Models\Documento;
use App\Models\Equipo;
use App\Models\Falla;
use App\Models\Mantenimiento;
use App\Models\Proveedor;
use App\Services\BajaReemplazoService;
use App\Services\CotizacionService;
use App\Services\FallaService;
use App\Services\MantenimientoService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new #[Layout('layouts.app')] class extends Component
{
    use WithFileUploads, WithPagination;

    // Pestaña activa: 'preventivo', 'fallas'
    public string $pestanaActiva = 'preventivo';

    // Subfiltros internos
    public string $subfiltroPreventivo = 'activos'; // 'activos', 'completados'
    public string $subfiltroFallas = 'pendientes';   // 'pendientes', 'resueltas'

    // Modal Programar (existente extendido)
    public bool $mostrarModalProgramar = false;
    public string $selectorEquipo = 'otro'; // 'falla_X' o 'otro'
    public ?int $falla_id = null;
    public ?int $equipo_id = null;
    public string $codigo_equipo_otro = '';
    public ?Equipo $equipoOtroEncontrado = null;
    public ?int $proveedor_id = null;
    public string $tipo = 'preventivo';
    public string $subtipo = 'REV-A';
    public string $frecuencia = 'semestral';
    public string $fecha_programada = '';
    public string $observaciones = '';

    // Modal Ejecutar / Veredicto técnico
    public bool $mostrarModalEjecutar = false;
    public ?int $mantenimientoId = null;
    public string $fecha_realizada = '';
    public string $observaciones_ejecucion = '';
    public $informe_tecnico = null;
    public string $veredicto = 'conforme';
    public string $falla_descripcion = '';
    public string $baja_tipo = 'baja';
    public string $baja_motivo = '';

    // Modal In-Situ Solicitar Baja
    public bool $mostrarModalBaja = false;
    public ?int $bajaEquipoId = null;
    public ?string $bajaEquipoNombre = null;
    public string $bajaTipo = 'baja';
    public string $bajaMotivo = '';

    // Modal In-Situ Atender Falla
    public bool $mostrarModalAtender = false;
    public ?int $fallaAtenderId = null;
    public ?string $fallaRecursoNombre = null;
    public string $fallaNuevoEstado = 'resuelta';
    public string $fallaObservaciones = '';

    public bool $mostrarModalDetalleFalla = false;
    public ?int $fallaDetalleId = null;

    // Modal Solicitar Cotización de Mantenimiento (Pañol -> Administración)
    public bool $mostrarModalSolicitarCotizacion = false;
    public ?int $cotizacionMantenimientoId = null;
    public ?int $cotizacionCarreraId = null;
    public string $cotizacionDescripcion = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Mantenimiento::class);
        $primerEquipo = Equipo::where('estado', '!=', 'dado_de_baja')->first();
        if ($primerEquipo) {
            $this->equipo_id = $primerEquipo->id;
            if ($primerEquipo->requiere_calibracion) {
                $this->subtipo = 'REV-C';
            }
        }
        $this->fecha_programada = now()->addMonths(6)->toDateString();
        $this->fecha_realizada = now()->toDateString();

        if ($this->pestanaActiva === 'fallas') {
            session(['mantenimientos_ultima_falla_vista_id' => Falla::max('id') ?? 0]);
        }
    }

    public function updatedEquipoId($valor): void
    {
        if ($valor) {
            $equipo = Equipo::find($valor);
            if ($equipo) {
                $this->equipoOtroEncontrado = $equipo;
                $this->codigo_equipo_otro = $equipo->codigo_barras ?? '';
                if ($equipo->requiere_calibracion && $this->tipo === 'preventivo') {
                    $this->subtipo = 'REV-C';
                }
            }
        }
    }

    public function updatedSelectorEquipo($valor): void
    {
        $this->resetErrorBag();

        if (str_starts_with($valor, 'falla_')) {
            $fallaId = (int) str_replace('falla_', '', $valor);
            $falla = Falla::with('equipo')->find($fallaId);
            if ($falla && $falla->equipo) {
                $this->falla_id = $falla->id;
                $this->equipo_id = $falla->equipo_id;
                $this->equipoOtroEncontrado = null;
                $this->codigo_equipo_otro = '';
                $this->tipo = 'correctivo';
                $this->subtipo = 'MC-PLAN';
                $this->frecuencia = 'no_aplica';
            }
        } elseif ($valor === 'otro') {
            $this->falla_id = null;
            $this->tipo = 'preventivo';
            $this->subtipo = 'REV-A';
            $this->frecuencia = 'semestral';

            if ($this->codigo_equipo_otro) {
                $this->buscarEquipoOtro($this->codigo_equipo_otro);
            } else {
                $this->equipo_id = null;
                $this->equipoOtroEncontrado = null;
            }
        }
    }

    public function updatedCodigoEquipoOtro($valor): void
    {
        $this->buscarEquipoOtro((string) $valor);
    }

    public function buscarEquipoOtro(string $codigo): void
    {
        $codigoLimpio = trim($codigo);
        if ($codigoLimpio === '') {
            $this->equipo_id = null;
            $this->equipoOtroEncontrado = null;
            return;
        }

        $equipo = Equipo::where('codigo_barras', $codigoLimpio)
            ->where('estado', '!=', 'dado_de_baja')
            ->first();

        if ($equipo) {
            $this->equipo_id = $equipo->id;
            $this->equipoOtroEncontrado = $equipo;

            $fallaActiva = $equipo->fallas()
                ->whereIn('estado', ['reportada', 'en_revision', 'en_reparacion'])
                ->latest('id')
                ->first();

            if ($fallaActiva) {
                $this->falla_id = $fallaActiva->id;
                $this->tipo = 'correctivo';
                $this->subtipo = 'MC-PLAN';
                $this->frecuencia = 'no_aplica';
            } else {
                $this->falla_id = null;
                if ($this->tipo === 'preventivo' && $equipo->requiere_calibracion) {
                    $this->subtipo = 'REV-C';
                }
            }
        } else {
            $this->equipo_id = null;
            $this->equipoOtroEncontrado = null;
        }
    }

    public function updatedSubtipo($valor): void
    {
        if (isset(Mantenimiento::SUBTIPOS[$valor])) {
            $this->tipo = Mantenimiento::SUBTIPOS[$valor]['tipo_base'];
            if ($this->tipo === 'correctivo') {
                $this->frecuencia = 'no_aplica';
            } elseif ($this->frecuencia === 'no_aplica') {
                $this->frecuencia = 'semestral';
            }
        }
    }

    public function equipoSeleccionadoRequiereCalibracion(): bool
    {
        if (! $this->equipo_id) {
            return false;
        }

        return (bool) Equipo::where('id', $this->equipo_id)->value('requiere_calibracion');
    }

    public function cambiarPestana(string $pestana): void
    {
        if ($pestana === 'historial') {
            $this->pestanaActiva = 'preventivo';
            $this->subfiltroPreventivo = 'completados';
            $this->resetPage('realizados_page');
            return;
        }

        if (in_array($pestana, ['preventivo', 'fallas'], true)) {
            $this->pestanaActiva = $pestana;
            if ($pestana === 'fallas') {
                session(['mantenimientos_ultima_falla_vista_id' => Falla::max('id') ?? 0]);
            }
            $this->resetPage();
        }
    }

    public function tieneNuevasFallas(): bool
    {
        if ($this->pestanaActiva === 'fallas') {
            return false;
        }

        $ultimaFalla = Falla::where(function ($q) {
                $q->whereNotNull('equipo_id')->orWhereNotNull('insumo_id');
            })
            ->whereIn('estado', ['reportada', 'en_revision', 'en_reparacion'])
            ->latest('id')
            ->first();

        if (! $ultimaFalla) {
            return false;
        }

        $ultimoIdVisto = (int) session('mantenimientos_ultima_falla_vista_id', 0);

        return $ultimaFalla->id > $ultimoIdVisto;
    }

    public function cambiarSubfiltroPreventivo(string $subfiltro): void
    {
        if (in_array($subfiltro, ['activos', 'completados'], true)) {
            $this->subfiltroPreventivo = $subfiltro;
            $this->resetPage('programados_page');
            $this->resetPage('realizados_page');
        }
    }

    public function cambiarSubfiltroFallas(string $subfiltro): void
    {
        if (in_array($subfiltro, ['pendientes', 'resueltas'], true)) {
            $this->subfiltroFallas = $subfiltro;
            $this->resetPage('fallas_page');
        }
    }

    public function conteoPreventivoActivos(): int
    {
        return Mantenimiento::whereIn('estado', ['programado', 'vencido', 'en_proceso'])->count();
    }

    public function conteoPreventivoCompletados(): int
    {
        return Mantenimiento::where('estado', 'realizado')->count();
    }

    public function conteoFallasPendientes(): int
    {
        return Falla::whereIn('estado', ['reportada', 'en_revision', 'en_reparacion'])->count();
    }

    public function conteoFallasResueltas(): int
    {
        return Falla::whereIn('estado', ['resuelta', 'derivada_a_baja'])->count();
    }

    // Compatibilidad retroactiva para tests existentes
    public function mantenimientos()
    {
        return Mantenimiento::with(['equipo.ubicacion', 'proveedor', 'documentos'])
            ->latest('fecha_programada')
            ->get();
    }

    public function mantenimientosProgramados()
    {
        return Mantenimiento::whereIn('estado', ['programado', 'vencido', 'en_proceso'])
            ->with(['equipo.ubicacion', 'proveedor', 'documentos', 'solicitudesCotizacion.cotizaciones.adjudicacion'])
            ->latest('fecha_programada')
            ->paginate(15, ['*'], 'programados_page');
    }

    public function mantenimientosRealizados()
    {
        return Mantenimiento::where('estado', 'realizado')
            ->with(['equipo.ubicacion', 'proveedor', 'documentos', 'solicitudesCotizacion.cotizaciones.adjudicacion'])
            ->latest('fecha_realizada')
            ->paginate(15, ['*'], 'realizados_page');
    }

    public function fallasReportadas()
    {
        $query = Falla::with(['equipo.ubicacion', 'insumo.ubicacion', 'ubicacion', 'reportador', 'documentos'])
            ->latest('id');

        if ($this->subfiltroFallas === 'pendientes') {
            $query->whereIn('estado', ['reportada', 'en_revision', 'en_reparacion']);
        } else {
            $query->whereIn('estado', ['resuelta', 'derivada_a_baja']);
        }

        return $query->paginate(15, ['*'], 'fallas_page');
    }

    public function alertas(MantenimientoService $servicio)
    {
        return $servicio->evaluarAlertasMantenimiento();
    }

    public function fallasPendientesParaProgramar()
    {
        return Falla::whereNotNull('equipo_id')
            ->whereIn('estado', ['reportada', 'en_revision', 'en_reparacion'])
            ->with(['equipo.ubicacion'])
            ->latest('id')
            ->get();
    }

    public function equiposDisponibles()
    {
        return Equipo::where('estado', '!=', 'dado_de_baja')->orderBy('nombre')->get();
    }

    public function proveedores()
    {
        return Proveedor::paraMantenimiento()->orderBy('razon_social')->get();
    }

    public function abrirModalProgramar(): void
    {
        $this->resetErrorBag();
        $this->proveedor_id = null;
        $this->fecha_programada = now()->addMonths(6)->toDateString();
        $this->observaciones = '';

        $fallas = $this->fallasPendientesParaProgramar();

        if ($fallas->isNotEmpty()) {
            $primeraFalla = $fallas->first();
            $this->selectorEquipo = 'falla_' . $primeraFalla->id;
            $this->falla_id = $primeraFalla->id;
            $this->equipo_id = $primeraFalla->equipo_id;
            $this->codigo_equipo_otro = '';
            $this->equipoOtroEncontrado = null;
            $this->tipo = 'correctivo';
            $this->subtipo = 'MC-PLAN';
            $this->frecuencia = 'no_aplica';
        } else {
            $this->selectorEquipo = 'otro';
            $this->falla_id = null;
            $this->tipo = 'preventivo';
            $this->subtipo = 'REV-A';
            $this->frecuencia = 'semestral';

            $equipoInicial = $this->equipo_id ? Equipo::find($this->equipo_id) : Equipo::where('estado', '!=', 'dado_de_baja')->first();
            if ($equipoInicial) {
                $this->equipo_id = $equipoInicial->id;
                $this->codigo_equipo_otro = $equipoInicial->codigo_barras ?? '';
                $this->equipoOtroEncontrado = $equipoInicial;
                if ($equipoInicial->requiere_calibracion) {
                    $this->subtipo = 'REV-C';
                }
            } else {
                $this->equipo_id = null;
                $this->codigo_equipo_otro = '';
                $this->equipoOtroEncontrado = null;
            }
        }

        $this->mostrarModalProgramar = true;
    }

    public function guardarMantenimiento(MantenimientoService $servicio): void
    {
        Gate::authorize('create', Mantenimiento::class);

        if ($this->selectorEquipo === 'otro') {
            if (! $this->equipo_id) {
                $this->addError('codigo_equipo_otro', 'Debe ingresar un código de barras válido de un equipo activo.');
                return;
            }
        }

        $reglas = [
            'equipo_id' => 'required|exists:equipos,id',
            'subtipo' => 'required|string|in:' . implode(',', array_keys(Mantenimiento::SUBTIPOS)),
            'fecha_programada' => 'required|date',
        ];

        if ($this->proveedor_id) {
            $reglas['proveedor_id'] = [
                'nullable',
                Rule::exists('proveedores', 'id')
                    ->where(fn ($q) => $q->where('activo', true)->whereIn('tipo', ['mantenimiento', 'ambos'])),
            ];
        }

        if ($this->tipo === 'preventivo') {
            $reglas['frecuencia'] = 'required|in:semestral,anual';
        }

        $this->validate($reglas, [
            'proveedor_id.exists' => 'El proveedor seleccionado debe estar habilitado para servicios de mantenimiento.',
            'frecuencia.required' => 'Los mantenimientos preventivos requieren periodicidad semestral o anual.',
        ]);

        $equipo = Equipo::findOrFail($this->equipo_id);

        try {
            $servicio->programarMantenimiento(
                $equipo,
                $this->tipo,
                $this->tipo === 'preventivo' ? $this->frecuencia : 'no_aplica',
                $this->fecha_programada,
                $this->proveedor_id ? (int) $this->proveedor_id : null,
                $this->observaciones,
                $this->subtipo,
                $this->falla_id
            );

            $this->mostrarModalProgramar = false;
            session()->flash('mensaje', $this->tipo === 'correctivo'
                ? 'Mantenimiento correctivo programado con éxito vinculado a la incidencia técnica.'
                : 'Mantenimiento preventivo programado con éxito.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $campo => $mensajes) {
                $this->addError($campo, $mensajes[0]);
            }
        }
    }

    public function iniciarMantenimiento(int $id, MantenimientoService $servicio): void
    {
        $mant = Mantenimiento::findOrFail($id);
        Gate::authorize('update', $mant);

        try {
            $servicio->iniciarMantenimiento($mant);
            session()->flash('mensaje', "Mantenimiento iniciado. El equipo {$mant->equipo?->codigo_barras} ha pasado a taller y se encuentra bloqueado para préstamos.");
        } catch (ValidationException $e) {
            foreach ($e->errors() as $campo => $mensajes) {
                $this->addError($campo, $mensajes[0]);
            }
        }
    }

    public function abrirModalEjecutar(int $id): void
    {
        $this->resetErrorBag();
        $this->mantenimientoId = $id;
        $this->fecha_realizada = now()->toDateString();
        $this->observaciones_ejecucion = '';
        $this->informe_tecnico = null;
        $this->veredicto = 'conforme';
        $this->falla_descripcion = '';
        $this->baja_tipo = 'baja';
        $this->baja_motivo = '';
        $this->mostrarModalEjecutar = true;
    }

    public function registrarEjecucion(MantenimientoService $servicio): void
    {
        $reglas = [
            'fecha_realizada' => 'required|date',
            'veredicto' => 'required|in:conforme,falla,baja',
            'informe_tecnico' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ];

        $mensajes = [
            'informe_tecnico.mimes' => 'El informe técnico debe estar en formato PDF, JPG o PNG.',
            'informe_tecnico.max' => 'El archivo no debe exceder los 10 MB.',
        ];

        if ($this->veredicto === 'falla') {
            $reglas['falla_descripcion'] = 'required|string|min:10';
            $mensajes['falla_descripcion.required'] = 'Debe detallar el desperfecto detectado en las pruebas.';
            $mensajes['falla_descripcion.min'] = 'La descripción de la falla debe tener al menos 10 caracteres.';
        } elseif ($this->veredicto === 'baja') {
            $reglas['baja_tipo'] = 'required|in:baja,reemplazo';
            $reglas['baja_motivo'] = 'required|string|min:15';
            $mensajes['baja_motivo.required'] = 'Debe ingresar la justificación técnica de la baja o reemplazo.';
            $mensajes['baja_motivo.min'] = 'La justificación técnica debe contener al menos 15 caracteres.';
        }

        $this->validate($reglas, $mensajes);

        $mant = Mantenimiento::findOrFail($this->mantenimientoId);
        Gate::authorize('update', $mant);

        $servicio->registrarEjecucion(
            $mant,
            $this->fecha_realizada,
            $this->observaciones_ejecucion,
            $this->informe_tecnico,
            Auth::user(),
            $this->veredicto,
            [
                'descripcion_falla' => $this->falla_descripcion,
                'baja_tipo' => $this->baja_tipo,
                'baja_motivo' => $this->baja_motivo,
            ]
        );

        $this->mostrarModalEjecutar = false;

        $msg = match ($this->veredicto) {
            'conforme' => 'Mantenimiento registrado como realizado y activo reintegrado a disponible.',
            'falla' => 'Mantenimiento concluido con novedad técnica registrada. El activo continúa fuera de servicio en taller.',
            'baja' => 'Mantenimiento concluido e informe derivado a propuesta de baja para revisión del Administrador.',
        };

        session()->flash('mensaje', $msg);
    }

    public function abrirModalSolicitarBaja(int $equipoId): void
    {
        $equipo = Equipo::findOrFail($equipoId);
        $this->resetErrorBag();
        $this->bajaEquipoId = $equipo->id;
        $this->bajaEquipoNombre = $equipo->nombre . ' (' . ($equipo->codigo_barras ?? 'S/C') . ')';
        $this->bajaTipo = 'baja';
        $this->bajaMotivo = '';
        $this->mostrarModalBaja = true;
    }

    public function confirmarSolicitudBaja(BajaReemplazoService $servicio): void
    {
        $this->validate([
            'bajaEquipoId' => 'required|exists:equipos,id',
            'bajaTipo' => 'required|in:baja,reemplazo',
            'bajaMotivo' => 'required|string|min:15',
        ], [
            'bajaMotivo.required' => 'Debe ingresar la justificación técnica de la propuesta.',
            'bajaMotivo.min' => 'La justificación técnica debe contener al menos 15 caracteres.',
        ]);

        $equipo = Equipo::findOrFail($this->bajaEquipoId);
        $servicio->proponerBajaOReemplazo(
            $equipo,
            Auth::user(),
            $this->bajaTipo,
            $this->bajaMotivo
        );

        $this->mostrarModalBaja = false;
        session()->flash('mensaje', 'Propuesta de ' . $this->bajaTipo . ' enviada exitosamente para revisión administrativa.');
    }

    public function recepcionarFalla(int $id, FallaService $servicio): void
    {
        $falla = Falla::findOrFail($id);
        Gate::authorize('update', $falla);

        $servicio->atenderFalla(
            $falla,
            Auth::user(),
            'en_revision',
            'Recepción e inicio de diagnóstico técnico en pañol.'
        );

        session()->flash('mensaje', 'Incidencia #INC-' . str_pad($falla->id, 5, '0', STR_PAD_LEFT) . ' recepcionada en pañol. Equipo en diagnóstico.');
    }

    public function abrirModalAtenderFalla(int $fallaId): void
    {
        $falla = Falla::with(['equipo', 'insumo'])->findOrFail($fallaId);
        $this->resetErrorBag();
        $this->fallaAtenderId = $falla->id;
        $this->fallaRecursoNombre = $falla->equipo?->nombre ?? $falla->insumo?->nombre ?? 'Recurso';
        $this->fallaNuevoEstado = 'resuelta';
        $this->fallaObservaciones = '';
        $this->mostrarModalAtender = true;
    }

    public function confirmarAtencionFalla(FallaService $servicio): void
    {
        $this->validate([
            'fallaAtenderId' => 'required|exists:fallas,id',
            'fallaNuevoEstado' => 'required|in:en_revision,en_reparacion,resuelta,derivada_a_baja',
            'fallaObservaciones' => 'required|string|min:10',
        ], [
            'fallaObservaciones.required' => 'Debe ingresar las observaciones técnicas o diagnóstico.',
            'fallaObservaciones.min' => 'Las observaciones técnicas deben tener al menos 10 caracteres.',
        ]);

        $falla = Falla::findOrFail($this->fallaAtenderId);
        Gate::authorize('update', $falla);
        $servicio->atenderFalla(
            $falla,
            Auth::user(),
            $this->fallaNuevoEstado,
            $this->fallaObservaciones
        );

        $this->mostrarModalAtender = false;
        $msg = match ($this->fallaNuevoEstado) {
            'resuelta' => 'Incidencia resuelta exitosamente. Equipo reintegrado a disponible.',
            'derivada_a_baja' => 'Incidencia derivada a propuesta de baja para revisión del Administrador.',
            'en_reparacion' => 'Equipo registrado en reparación / servicio técnico externo.',
            default => 'Atención técnica de la falla actualizada.',
        };
        session()->flash('mensaje', $msg);
    }

    public function verDetalleFalla(int $id): void
    {
        $falla = Falla::findOrFail($id);
        Gate::authorize('view', $falla);

        $this->fallaDetalleId = $falla->id;
        $this->mostrarModalDetalleFalla = true;
    }

    public function cerrarDetalleFalla(): void
    {
        $this->reset(['mostrarModalDetalleFalla', 'fallaDetalleId']);
    }

    public function fallaDetalle(): ?Falla
    {
        if (! $this->fallaDetalleId) {
            return null;
        }

        return Falla::with([
            'equipo.ubicacion',
            'insumo.ubicacion',
            'ubicacion',
            'reportador',
            'atendedor',
            'bajasReemplazos',
            'documentos',
            'mantenimientos' => fn ($q) => $q->latest('fecha_realizada'),
        ])->find($this->fallaDetalleId);
    }

    public function abrirModalSolicitarCotizacion(int $mantenimientoId): void
    {
        Gate::authorize('solicitarMantenimiento', Cotizacion::class);

        $mant = Mantenimiento::with(['equipo.ubicacion', 'falla'])->findOrFail($mantenimientoId);
        $this->resetErrorBag();
        $this->cotizacionMantenimientoId = $mant->id;
        $this->cotizacionCarreraId = $mant->equipo?->ubicacion?->carrera_id ?? Carrera::where('activa', true)->value('id');

        $subNombre = Mantenimiento::SUBTIPOS[$mant->subtipo ?? 'REV-A']['nombre'] ?? ucfirst($mant->tipo);
        $equipo = $mant->equipo;
        $descEquipo = $equipo
            ? "{$equipo->nombre} ({$equipo->marca} {$equipo->modelo}, Serie: ".($equipo->numero_serie ?? 'S/N').', Código: '.($equipo->codigo_barras ?? 'S/C').')'
            : 'Equipo';
        $partes = ["Cotización de mantenimiento ({$subNombre}) para {$descEquipo}."];
        if ($mant->falla) {
            $partes[] = 'Incidencia reportada: '.$mant->falla->descripcion;
        }
        if ($mant->observaciones) {
            $partes[] = 'Plan / observaciones: '.$mant->observaciones;
        }

        $this->cotizacionDescripcion = implode("\n", $partes);
        $this->mostrarModalSolicitarCotizacion = true;
    }

    public function enviarSolicitudCotizacionMantenimiento(CotizacionService $service): void
    {
        Gate::authorize('solicitarMantenimiento', Cotizacion::class);

        $this->validate([
            'cotizacionMantenimientoId' => 'required|exists:mantenimientos,id',
            'cotizacionCarreraId' => 'required|exists:carreras,id',
            'cotizacionDescripcion' => 'required|string|min:10',
        ], [
            'cotizacionCarreraId.required' => 'Seleccione la carrera a la que corresponde imputar el servicio.',
            'cotizacionDescripcion.required' => 'Ingrese el detalle del servicio técnico a cotizar.',
            'cotizacionDescripcion.min' => 'El detalle del servicio debe tener al menos 10 caracteres.',
        ]);

        try {
            $service->crearSolicitudCotizacion([
                'carrera_id' => (int) $this->cotizacionCarreraId,
                'tipo' => 'mantenimiento',
                'descripcion' => $this->cotizacionDescripcion,
                'mantenimientos_ids' => [(int) $this->cotizacionMantenimientoId],
            ], Auth::user());

            $this->reset(['mostrarModalSolicitarCotizacion', 'cotizacionMantenimientoId', 'cotizacionDescripcion']);
            session()->flash('mensaje', 'Solicitud de cotización enviada en borrador a Administración para despacho y adjudicación.');
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());
        }
    }

    public function descargarDocumento(int $documentoId)
    {
        $documento = Documento::findOrFail($documentoId);
        abort_unless($documento->documentable, 404);
        Gate::authorize('view', $documento->documentable);

        if (! Storage::disk($documento->disco())->exists($documento->ruta)) {
            session()->flash('error', 'El archivo no se encuentra disponible en el almacenamiento.');
            return null;
        }

        abort_unless($documento->verificarIntegridad(), 409, 'Integridad del documento no verificada.');

        return Storage::disk($documento->disco())->download($documento->ruta, $documento->nombreDescarga());
    }
}; ?>

<div class="py-6">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
        <!-- Encabezado simple -->
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 bg-white p-6 rounded-lg shadow-sm border border-gray-100">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Mantenimientos</h1>
            </div>
            @if(Auth::user()->rol !== 'docente')
                <button wire:click="abrirModalProgramar" class="inline-flex items-center px-4 py-2 bg-red-700 hover:bg-red-800 text-white font-medium text-sm rounded-md shadow-sm transition">
                    <svg class="w-5 h-5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                    Programar Mantenimiento
                </button>
            @endif
        </div>

        @if(session()->has('mensaje'))
            <div class="p-4 bg-green-50 border-l-4 border-green-600 text-green-800 text-sm rounded-r-md">
                {{ session('mensaje') }}
            </div>
        @endif

        @if(session()->has('error'))
            <div class="p-4 bg-red-50 border-l-4 border-red-600 text-red-800 text-sm rounded-r-md">
                {{ session('error') }}
            </div>
        @endif

        <!-- Barra de Pestañas Superiores (2 Pestañas Maestras) -->
        <div class="flex border-b border-gray-200 gap-2 bg-white px-4 pt-3 rounded-t-lg shadow-sm">
            <button 
                type="button" 
                wire:click="cambiarPestana('preventivo')" 
                class="pb-3 px-3 text-sm font-semibold transition border-b-2 flex items-center gap-2 {{ $pestanaActiva === 'preventivo' ? 'border-red-600 text-red-600' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300' }}"
            >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                <span>Mantenimiento Preventivo</span>
            </button>
            <button 
                type="button" 
                wire:click="cambiarPestana('fallas')" 
                class="pb-3 px-3 text-sm font-semibold transition border-b-2 flex items-center gap-2 {{ $pestanaActiva === 'fallas' ? 'border-red-600 text-red-600' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300' }}"
            >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                <span>Equipos reportados con fallas</span>
                @if($this->tieneNuevasFallas())
                    <span class="relative flex h-2 w-2" title="Hay nuevos equipos reportados con fallas pendientes de revisión" data-testid="indicador-nuevas-fallas">
                        <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                        <span class="relative inline-flex rounded-full h-2 w-2 bg-red-600"></span>
                    </span>
                @endif
            </button>
        </div>

        {{-- ========================================================================= --}}
        {{-- PESTAÑA 1: MANTENIMIENTO PREVENTIVO                                      --}}
        {{-- ========================================================================= --}}
        @if($pestanaActiva === 'preventivo')
            <!-- Subfiltros Preventivo -->
            <div class="flex items-center gap-2">
                <button 
                    type="button" 
                    wire:click="cambiarSubfiltroPreventivo('activos')" 
                    class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full text-xs font-semibold transition {{ $subfiltroPreventivo === 'activos' ? 'bg-red-700 text-white shadow-sm' : 'bg-white text-gray-600 hover:bg-gray-100 border border-gray-200' }}"
                >
                    <span>Activos / En Taller</span>
                    <span class="inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-[10px] {{ $subfiltroPreventivo === 'activos' ? 'bg-red-900 text-white' : 'bg-gray-100 text-gray-700' }}">
                        {{ $this->conteoPreventivoActivos() }}
                    </span>
                </button>
                <button 
                    type="button" 
                    wire:click="cambiarSubfiltroPreventivo('completados')" 
                    class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full text-xs font-semibold transition {{ $subfiltroPreventivo === 'completados' ? 'bg-red-700 text-white shadow-sm' : 'bg-white text-gray-600 hover:bg-gray-100 border border-gray-200' }}"
                >
                    <span>Completados / Historial</span>
                    <span class="inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-[10px] {{ $subfiltroPreventivo === 'completados' ? 'bg-red-900 text-white' : 'bg-gray-100 text-gray-700' }}">
                        {{ $this->conteoPreventivoCompletados() }}
                    </span>
                </button>
            </div>

            @if($subfiltroPreventivo === 'activos')
                <!-- Panel de Alertas Preventivas y Vencidas (CP-05) -->
                @php $alertasActivas = $this->alertas(app(\App\Services\MantenimientoService::class)); @endphp
                @if(!empty($alertasActivas))
                    <div class="bg-white rounded-lg shadow-sm border border-orange-200 p-5 space-y-3">
                        <div class="flex items-center gap-2 text-orange-900 font-bold text-base">
                            <svg class="w-5 h-5 text-orange-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                            Alertas del Planificador de Tareas (Scheduler de Laravel)
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                            @foreach($alertasActivas as $alerta)
                                <div class="p-3 rounded-md border text-xs {{ $alerta['tipo_alerta'] === 'vencida' ? 'bg-red-50 border-red-200 text-red-900' : 'bg-yellow-50 border-yellow-200 text-yellow-900' }}">
                                    <div class="flex justify-between items-center mb-1">
                                        <span class="font-bold uppercase tracking-wider text-[10px] px-1.5 py-0.5 rounded {{ $alerta['tipo_alerta'] === 'vencida' ? 'bg-red-200 text-red-800' : 'bg-yellow-200 text-yellow-800' }}">
                                            {{ $alerta['tipo_alerta'] === 'vencida' ? 'Vencido' : 'Alerta Preventiva' }}
                                        </span>
                                        <span class="font-semibold text-gray-500">Criticidad {{ ucfirst($alerta['criticidad']) }}</span>
                                    </div>
                                    <div class="font-semibold text-sm line-clamp-1">{{ $alerta['equipo_nombre'] }}</div>
                                    <div class="mt-1 text-gray-600">Fecha objetivo: <span class="font-mono">{{ \Carbon\Carbon::parse($alerta['fecha_programada'])->format('d-m-y') }}</span></div>
                                    <div class="font-medium mt-0.5 {{ $alerta['dias_restantes'] < 0 ? 'text-red-700 font-bold' : 'text-gray-700' }}">
                                        {{ $alerta['dias_restantes'] < 0 ? 'Atrasado por ' . abs($alerta['dias_restantes']) . ' día(s)' : 'Vence en ' . $alerta['dias_restantes'] . ' día(s)' }}
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                <!-- Tabla de Mantenimientos Activos / En Taller -->
                @php $programados = $this->mantenimientosProgramados(); @endphp
                <div class="bg-white rounded-lg shadow-sm border border-gray-100 overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-gray-600 text-xs uppercase font-semibold">
                                <tr>
                                    <th class="px-6 py-3 text-left">Equipo</th>
                                    <th class="px-6 py-3 text-left">Tipo / Frecuencia</th>
                                    <th class="px-6 py-3 text-left">Proveedor / Técnico</th>
                                    <th class="px-6 py-3 text-left">Criticidad</th>
                                    <th class="px-6 py-3 text-left">Fecha Programada</th>
                                    <th class="px-6 py-3 text-left">Estado</th>
                                    <th class="px-6 py-3 text-right">Acciones</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200">
                                @forelse($programados as $m)
                                    <tr class="hover:bg-gray-50 transition">
                                        <td class="px-6 py-4 font-medium text-gray-900">
                                            {{ $m->equipo?->nombre }}
                                            <div class="text-xs text-gray-500 font-mono">{{ $m->equipo?->codigo_barras }} · {{ $m->equipo?->ubicacion?->nombre }}</div>
                                        </td>
                                        <td class="px-6 py-4">
                                            @php
                                                $subData = \App\Models\Mantenimiento::SUBTIPOS[$m->subtipo ?? 'REV-A'] ?? [
                                                    'codigo' => $m->subtipo ?? 'REV-A',
                                                    'nombre' => ucfirst($m->tipo),
                                                    'badge_color' => 'bg-gray-100 text-gray-800 border-gray-200',
                                                    'descripcion' => 'Mantenimiento registrado según protocolo institucional.',
                                                ];
                                            @endphp
                                            <div class="flex items-center gap-1.5 flex-wrap">
                                                <span class="text-xs font-semibold text-gray-900">
                                                    {{ $subData['nombre'] }}
                                                </span>
                                                <!-- Burbuja de Ayuda Contextual (?) -->
                                                <div class="relative inline-flex items-center" x-data="{ open: false }">
                                                    <button 
                                                        type="button" 
                                                        @mouseenter="open = true" 
                                                        @mouseleave="open = false" 
                                                        @click="open = !open"
                                                        class="text-blue-600 hover:text-blue-800 focus:outline-none transition-transform hover:scale-110"
                                                        title="Ayuda contextual: {{ $subData['nombre'] }}"
                                                    >
                                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                        </svg>
                                                    </button>
                                                    <div 
                                                        x-show="open" 
                                                        x-cloak 
                                                        @click.outside="open = false"
                                                        x-transition:enter="transition ease-out duration-150"
                                                        x-transition:enter-start="opacity-0 transform scale-95"
                                                        x-transition:enter-end="opacity-100 transform scale-100"
                                                        x-transition:leave="transition ease-in duration-100"
                                                        x-transition:leave-start="opacity-100 transform scale-100"
                                                        x-transition:leave-end="opacity-0 transform scale-95"
                                                        class="absolute bottom-full left-1/2 -translate-x-1/2 mb-2 w-64 p-3 bg-slate-900 text-white text-xs rounded-lg shadow-xl z-50 pointer-events-none"
                                                    >
                                                        <div class="font-bold text-amber-300 mb-1">
                                                            {{ $subData['nombre'] }}
                                                        </div>
                                                        <p class="text-slate-200 text-[11px] leading-relaxed">{{ $subData['descripcion'] }}</p>
                                                        <div class="absolute top-full left-1/2 -translate-x-1/2 border-4 border-transparent border-t-slate-900"></div>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="text-[11px] text-gray-500 capitalize mt-0.5">
                                                {{ $m->tipo }} · {{ $m->frecuencia ? ucfirst($m->frecuencia) : 'N/A' }}
                                            </div>
                                        </td>
                                        <td class="px-6 py-4">
                                            @php
                                                $solicitudReciente = $m->solicitudesCotizacion->sortByDesc('id')->first();
                                            @endphp
                                            <div class="text-xs font-medium text-gray-900">
                                                {{ $m->proveedor?->razon_social ?? 'Mantenimiento Interno' }}
                                            </div>
                                            @if($solicitudReciente)
                                                @php
                                                    $badgeCotizacion = match ($solicitudReciente->estado) {
                                                        'borrador' => ['Cotización solicitada', 'bg-slate-100 text-slate-700'],
                                                        'enviada' => ['En cotización', 'bg-amber-100 text-amber-800'],
                                                        'en_evaluacion' => ['En evaluación', 'bg-blue-100 text-blue-800'],
                                                        'adjudicada' => ['Adjudicada', 'bg-emerald-100 text-emerald-800'],
                                                        default => ['Cancelada', 'bg-gray-100 text-gray-600'],
                                                    };
                                                @endphp
                                                <span class="inline-flex mt-1 px-2 py-0.5 rounded text-[10px] font-semibold {{ $badgeCotizacion[1] }}">
                                                    {{ $badgeCotizacion[0] }} (#{{ $solicitudReciente->id }})
                                                </span>
                                            @endif
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            @php $c = $m->equipo?->criticidad; @endphp
                                            <span class="inline-flex px-2 py-0.5 text-xs font-semibold rounded-full {{ $c === 'alta' ? 'bg-red-100 text-red-800' : ($c === 'media' ? 'bg-yellow-100 text-yellow-800' : 'bg-blue-100 text-blue-800') }}">
                                                {{ ucfirst($c ?? 'media') }}
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap font-mono text-gray-800">
                                            {{ $m->fecha_programada?->format('d-m-y') }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            @if($m->estado === 'vencido')
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-red-100 text-red-800">Vencido</span>
                                            @elseif($m->estado === 'en_proceso')
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-blue-100 text-blue-800">
                                                    <span class="w-1.5 h-1.5 mr-1.5 bg-blue-600 rounded-full animate-pulse"></span>
                                                    En Proceso
                                                </span>
                                            @else
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-yellow-100 text-yellow-800">Programado</span>
                                            @endif
                                        </td>
                                        <td class="px-6 py-4 text-right whitespace-nowrap space-x-1.5">
                                            @if(Auth::user()->rol !== 'docente')
                                                @if($m->estado === 'en_proceso')
                                                    <button wire:click="abrirModalEjecutar({{ $m->id }})" class="text-xs font-medium text-white bg-green-700 hover:bg-green-800 px-3 py-1.5 rounded shadow-sm transition">
                                                        Finalizar Mantenimiento
                                                    </button>
                                                @else
                                                    @php
                                                        $tieneCotizacionActiva = $m->solicitudesCotizacion->whereIn('estado', ['borrador', 'enviada', 'en_evaluacion', 'adjudicada'])->isNotEmpty();
                                                    @endphp
                                                    @if(! $tieneCotizacionActiva)
                                                        @if(Auth::user()->isAdmin())
                                                            <a href="{{ route('admin.cotizaciones', ['mantenimiento_id' => $m->id]) }}" wire:navigate class="inline-flex items-center text-xs font-medium text-purple-700 hover:text-purple-900 bg-purple-50 hover:bg-purple-100 px-2.5 py-1.5 rounded border border-purple-200 transition">
                                                                Cotizar
                                                            </a>
                                                        @else
                                                            <button wire:click="abrirModalSolicitarCotizacion({{ $m->id }})" class="text-xs font-medium text-purple-700 hover:text-purple-900 bg-purple-50 hover:bg-purple-100 px-2.5 py-1.5 rounded border border-purple-200 transition">
                                                                Solicitar Cotización
                                                            </button>
                                                        @endif
                                                    @endif
                                                    <button wire:click="iniciarMantenimiento({{ $m->id }})" class="text-xs font-medium text-blue-700 hover:text-blue-900 bg-blue-50 hover:bg-blue-100 px-3 py-1.5 rounded border border-blue-200 transition">
                                                        Iniciar Mantenimiento
                                                    </button>
                                                @endif
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="px-6 py-8 text-center text-gray-500">No hay mantenimientos activos o pendientes en este momento.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if($programados->hasPages())
                        <div class="px-6 py-3 border-t bg-gray-50">
                            {{ $programados->links() }}
                        </div>
                    @endif
                </div>
            @else
                <!-- Tabla de Mantenimientos Realizados (Historial) -->
                @php $realizados = $this->mantenimientosRealizados(); @endphp
                <div class="bg-white rounded-lg shadow-sm border border-gray-100 overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-gray-600 text-xs uppercase font-semibold">
                                <tr>
                                    <th class="px-6 py-3 text-left">Equipo</th>
                                    <th class="px-6 py-3 text-left">Tipo / Frecuencia</th>
                                    <th class="px-6 py-3 text-left">Proveedor / Técnico</th>
                                    <th class="px-6 py-3 text-left">Criticidad</th>
                                    <th class="px-6 py-3 text-left">Fecha Programada</th>
                                    <th class="px-6 py-3 text-left">Fecha Realizada</th>
                                    <th class="px-6 py-3 text-left">Estado</th>
                                    <th class="px-6 py-3 text-right">Acciones</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200">
                                @forelse($realizados as $m)
                                    <tr class="hover:bg-gray-50 transition">
                                        <td class="px-6 py-4 font-medium text-gray-900">
                                            {{ $m->equipo?->nombre }}
                                            <div class="text-xs text-gray-500 font-mono">{{ $m->equipo?->codigo_barras }} · {{ $m->equipo?->ubicacion?->nombre }}</div>
                                        </td>
                                        <td class="px-6 py-4">
                                            @php
                                                $subData = \App\Models\Mantenimiento::SUBTIPOS[$m->subtipo ?? 'REV-A'] ?? [
                                                    'codigo' => $m->subtipo ?? 'REV-A',
                                                    'nombre' => ucfirst($m->tipo),
                                                    'badge_color' => 'bg-gray-100 text-gray-800 border-gray-200',
                                                    'descripcion' => 'Mantenimiento registrado según protocolo institucional.',
                                                ];
                                            @endphp
                                            <div class="flex items-center gap-1.5 flex-wrap">
                                                <span class="text-xs font-semibold text-gray-900">
                                                    {{ $subData['nombre'] }}
                                                </span>
                                                <!-- Burbuja de Ayuda Contextual (?) -->
                                                <div class="relative inline-flex items-center" x-data="{ open: false }">
                                                    <button 
                                                        type="button" 
                                                        @mouseenter="open = true" 
                                                        @mouseleave="open = false" 
                                                        @click="open = !open"
                                                        class="text-blue-600 hover:text-blue-800 focus:outline-none transition-transform hover:scale-110"
                                                        title="Ayuda contextual: {{ $subData['nombre'] }}"
                                                    >
                                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                        </svg>
                                                    </button>
                                                    <div 
                                                        x-show="open" 
                                                        x-cloak 
                                                        @click.outside="open = false"
                                                        x-transition:enter="transition ease-out duration-150"
                                                        x-transition:enter-start="opacity-0 transform scale-95"
                                                        x-transition:enter-end="opacity-100 transform scale-100"
                                                        x-transition:leave="transition ease-in duration-100"
                                                        x-transition:leave-start="opacity-100 transform scale-100"
                                                        x-transition:leave-end="opacity-0 transform scale-95"
                                                        class="absolute bottom-full left-1/2 -translate-x-1/2 mb-2 w-64 p-3 bg-slate-900 text-white text-xs rounded-lg shadow-xl z-50 pointer-events-none"
                                                    >
                                                        <div class="font-bold text-amber-300 mb-1">
                                                            {{ $subData['nombre'] }}
                                                        </div>
                                                        <p class="text-slate-200 text-[11px] leading-relaxed">{{ $subData['descripcion'] }}</p>
                                                        <div class="absolute top-full left-1/2 -translate-x-1/2 border-4 border-transparent border-t-slate-900"></div>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="text-[11px] text-gray-500 capitalize mt-0.5">
                                                {{ $m->tipo }} · {{ $m->frecuencia ? ucfirst($m->frecuencia) : 'N/A' }}
                                            </div>
                                        </td>
                                        <td class="px-6 py-4">
                                            @php
                                                $solicitudReciente = $m->solicitudesCotizacion->sortByDesc('id')->first();
                                            @endphp
                                            <div class="text-xs font-medium text-gray-900">
                                                {{ $m->proveedor?->razon_social ?? 'Mantenimiento Interno' }}
                                            </div>
                                            @if($solicitudReciente)
                                                @php
                                                    $badgeCotizacion = match ($solicitudReciente->estado) {
                                                        'borrador' => ['Cotización solicitada', 'bg-slate-100 text-slate-700'],
                                                        'enviada' => ['En cotización', 'bg-amber-100 text-amber-800'],
                                                        'en_evaluacion' => ['En evaluación', 'bg-blue-100 text-blue-800'],
                                                        'adjudicada' => ['Adjudicada', 'bg-emerald-100 text-emerald-800'],
                                                        default => ['Cancelada', 'bg-gray-100 text-gray-600'],
                                                    };
                                                @endphp
                                                <span class="inline-flex mt-1 px-2 py-0.5 rounded text-[10px] font-semibold {{ $badgeCotizacion[1] }}">
                                                    {{ $badgeCotizacion[0] }} (#{{ $solicitudReciente->id }})
                                                </span>
                                            @endif
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            @php $c = $m->equipo?->criticidad; @endphp
                                            <span class="inline-flex px-2 py-0.5 text-xs font-semibold rounded-full {{ $c === 'alta' ? 'bg-red-100 text-red-800' : ($c === 'media' ? 'bg-yellow-100 text-yellow-800' : 'bg-blue-100 text-blue-800') }}">
                                                {{ ucfirst($c ?? 'media') }}
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap font-mono text-gray-800">
                                            {{ $m->fecha_programada?->format('d-m-y') }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap font-mono text-gray-600">
                                            {{ $m->fecha_realizada ? $m->fecha_realizada->format('d-m-y') : '-' }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-green-100 text-green-800">Realizado</span>
                                        </td>
                                        <td class="px-6 py-4 text-right whitespace-nowrap space-x-2">
                                            @php $docMant = $m->documentos->first(); @endphp
                                            @if($docMant)
                                                <a href="{{ $docMant->url() }}" target="_blank" class="inline-flex items-center gap-1 text-xs text-blue-700 bg-blue-50 hover:bg-blue-100 font-medium px-2 py-1 rounded border border-blue-200 transition" title="Ver / Descargar Informe Adjunto">
                                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                                                    Informe adjunto
                                                </a>
                                            @else
                                                <span class="text-xs text-gray-400">Sin adjunto</span>
                                            @endif

                                            @if(Auth::user()->rol !== 'docente' && $m->equipo_id)
                                                <button wire:click="abrirModalSolicitarBaja({{ $m->equipo_id }})" class="inline-flex items-center px-2.5 py-1 text-xs font-medium text-amber-800 bg-amber-50 hover:bg-amber-100 rounded border border-amber-300 transition" title="Solicitar baja o reemplazo de este equipo">
                                                    Solicitar Baja
                                                </button>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="8" class="px-6 py-8 text-center text-gray-500">No hay registros de mantenimientos realizados en el historial.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if($realizados->hasPages())
                        <div class="px-6 py-3 border-t bg-gray-50">
                            {{ $realizados->links() }}
                        </div>
                    @endif
                </div>
            @endif
        @endif

        {{-- ========================================================================= --}}
        {{-- PESTAÑA 2: EQUIPOS REPORTADOS CON FALLAS (CP-28)                         --}}
        {{-- ========================================================================= --}}
        @if($pestanaActiva === 'fallas')
            <!-- Subfiltros Fallas -->
            <div class="flex items-center gap-2">
                <button 
                    type="button" 
                    wire:click="cambiarSubfiltroFallas('pendientes')" 
                    class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full text-xs font-semibold transition {{ $subfiltroFallas === 'pendientes' ? 'bg-red-700 text-white shadow-sm' : 'bg-white text-gray-600 hover:bg-gray-100 border border-gray-200' }}"
                >
                    <span>Pendientes / En Taller</span>
                    <span class="inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-[10px] {{ $subfiltroFallas === 'pendientes' ? 'bg-red-900 text-white' : 'bg-gray-100 text-gray-700' }}">
                        {{ $this->conteoFallasPendientes() }}
                    </span>
                </button>
                <button 
                    type="button" 
                    wire:click="cambiarSubfiltroFallas('resueltas')" 
                    class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full text-xs font-semibold transition {{ $subfiltroFallas === 'resueltas' ? 'bg-red-700 text-white shadow-sm' : 'bg-white text-gray-600 hover:bg-gray-100 border border-gray-200' }}"
                >
                    <span>Resueltas / Historial</span>
                    <span class="inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-[10px] {{ $subfiltroFallas === 'resueltas' ? 'bg-red-900 text-white' : 'bg-gray-100 text-gray-700' }}">
                        {{ $this->conteoFallasResueltas() }}
                    </span>
                </button>
            </div>

            @php $fallas = $this->fallasReportadas(); @endphp
            <div class="bg-white rounded-lg shadow-sm border border-gray-100 overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-gray-600 text-xs uppercase font-semibold">
                            <tr>
                                <th class="px-6 py-3 text-left">Folio / Recurso</th>
                                <th class="px-6 py-3 text-left">Ubicación</th>
                                <th class="px-6 py-3 text-left">Reportado Por</th>
                                <th class="px-6 py-3 text-left">Descripción de la Novedad</th>
                                <th class="px-6 py-3 text-left">Estado</th>
                                <th class="px-6 py-3 text-right">Acciones</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @forelse($fallas as $f)
                                <tr class="hover:bg-gray-50 transition">
                                    <td class="px-6 py-4 font-medium text-gray-900">
                                        <div class="font-bold text-xs text-slate-500 font-mono">#{{ $f->folio() }}</div>
                                        <div>{{ $f->equipo?->nombre ?? $f->insumo?->nombre ?? 'Recurso no identificado' }}</div>
                                        <div class="text-xs text-gray-500 font-mono">{{ $f->equipo?->codigo_barras ?? $f->insumo?->codigo_barras ?? 'Sin código' }}</div>
                                    </td>
                                    <td class="px-6 py-4 text-gray-700 whitespace-nowrap">
                                        {{ $f->ubicacionLegible() }}
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-gray-700">
                                        <div class="font-medium text-gray-900">{{ $f->reportador?->nombre ?? 'Docente' }}</div>
                                        <div class="text-xs text-gray-500 font-mono">{{ $f->fecha_reporte?->format('d-m-y') }}</div>
                                    </td>
                                    <td class="px-6 py-4 text-gray-600 max-w-xs">
                                        <p class="line-clamp-2 text-xs" title="{{ $f->descripcion }}">{{ $f->descripcion }}</p>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        @php
                                            $estadoClases = [
                                                'reportada' => 'bg-amber-100 text-amber-800',
                                                'en_revision' => 'bg-blue-100 text-blue-800',
                                                'en_reparacion' => 'bg-purple-100 text-purple-800',
                                                'resuelta' => 'bg-emerald-100 text-emerald-800',
                                                'derivada_a_baja' => 'bg-red-100 text-red-800',
                                            ];
                                        @endphp
                                        <span class="inline-flex px-2 py-0.5 text-xs font-semibold rounded-full {{ $estadoClases[$f->estado] ?? 'bg-gray-100 text-gray-800' }}">
                                            {{ ucfirst(str_replace('_', ' ', $f->estado)) }}
                                        </span>
                                        <div class="mt-1">
                                            <span class="inline-flex px-2 py-0.5 text-[10px] font-bold uppercase rounded border {{ in_array($f->severidadNormalizada(), ['critica', 'alta'], true) ? 'bg-red-50 text-red-700 border-red-200' : ($f->severidadNormalizada() === 'media' ? 'bg-amber-50 text-amber-800 border-amber-200' : 'bg-slate-100 text-slate-700 border-slate-200') }}">
                                                {{ $f->etiquetaSeveridad() }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 text-right whitespace-nowrap space-x-2">
                                        @php $docIncidencia = $f->documentos->first(); @endphp
                                        @if($docIncidencia)
                                            @php
                                                $esPdf = str_ends_with(strtolower($docIncidencia->nombre_original ?? $docIncidencia->ruta), '.pdf');
                                            @endphp
                                            <a href="{{ $docIncidencia->url() }}" target="_blank" class="inline-flex items-center gap-1 text-xs {{ $esPdf ? 'text-red-600 hover:text-red-800 bg-red-50 border-red-200 hover:bg-red-100' : 'text-blue-700 hover:text-blue-900 bg-blue-50 border-blue-200 hover:bg-blue-100' }} font-medium px-2 py-1 rounded border transition" title="Ver / Descargar {{ $esPdf ? 'Informe PDF' : 'Archivo Adjunto' }}">
                                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                                                {{ $esPdf ? 'Ver PDF' : 'Ver Adjunto' }}
                                            </a>
                                        @endif
                                        @if(in_array($f->estado, ['resuelta', 'derivada_a_baja'], true))
                                            @can('view', $f)
                                                <button wire:click="verDetalleFalla({{ $f->id }})" class="inline-flex items-center text-xs font-medium text-slate-700 hover:text-slate-900 bg-slate-100 hover:bg-slate-200 px-2.5 py-1 rounded border border-slate-200 transition" title="Ver ficha histórica de la incidencia">
                                                    Ver detalle
                                                </button>
                                            @endcan
                                        @endif
                                        @if(Auth::user()->rol !== 'docente')
                                            @if($f->equipo_id && in_array($f->estado, ['reportada', 'en_revision', 'en_reparacion'], true) && Auth::user()->isAdmin())
                                                <a href="{{ route('admin.cotizaciones', ['falla_id' => $f->id]) }}" wire:navigate class="inline-flex items-center text-xs font-medium text-purple-700 hover:text-purple-900 bg-purple-50 hover:bg-purple-100 px-2.5 py-1 rounded border border-purple-200 transition">
                                                    Cotizar
                                                </a>
                                            @endif
                                            @if($f->estado === 'reportada')
                                                <button wire:click="recepcionarFalla({{ $f->id }})" class="inline-flex items-center text-xs font-medium text-blue-700 hover:text-blue-900 bg-blue-50 hover:bg-blue-100 px-2.5 py-1 rounded border border-blue-200 transition" title="Recepcionar recurso en pañol e iniciar diagnóstico">
                                                    Recepcionar en Pañol
                                                </button>
                                            @elseif(in_array($f->estado, ['en_revision', 'en_reparacion']))
                                                <button wire:click="abrirModalAtenderFalla({{ $f->id }})" class="inline-flex items-center text-xs font-medium text-white bg-green-700 hover:bg-green-800 px-2.5 py-1 rounded shadow-sm transition" title="Registrar resolución técnica de la incidencia">
                                                    Resolver Incidencia
                                                </button>
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-6 py-8 text-center text-gray-500">No se registran incidencias técnicas o fallas en este subfiltro.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if($fallas->hasPages())
                    <div class="px-6 py-3 border-t bg-gray-50">
                        {{ $fallas->links() }}
                    </div>
                @endif
            </div>
        @endif
    </div>

    <!-- Modal Programar Mantenimiento -->
    @if($mostrarModalProgramar)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <div class="bg-white rounded-lg shadow-xl max-w-lg w-full p-6 space-y-4">
                <div class="flex justify-between items-center border-b pb-3">
                    <h3 class="text-lg font-bold text-gray-900">Programar Mantenimiento</h3>
                    <button wire:click="$set('mostrarModalProgramar', false)" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>

                <div class="space-y-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Equipo a Intervenir</label>
                        @php
                            $fallasPendientesModal = $this->fallasPendientesParaProgramar();
                        @endphp
                        <select wire:model.live="selectorEquipo" class="w-full text-sm rounded-md border-gray-300">
                            @if($fallasPendientesModal->isNotEmpty())
                                <optgroup label="⚠️ Equipos con Falla Reportada (Mantenimiento Correctivo)">
                                    @foreach($fallasPendientesModal as $f)
                                        <option value="falla_{{ $f->id }}">
                                            [{{ $f->equipo?->codigo_barras ?? 'S/C' }}] {{ $f->equipo?->nombre }} — Falla #INC-{{ str_pad($f->id, 5, '0', STR_PAD_LEFT) }} ({{ \Illuminate\Support\Str::limit($f->descripcion, 35) }})
                                        </option>
                                    @endforeach
                                </optgroup>
                            @endif
                            <option value="otro">➕ Otro equipo (Escanear o ingresar código de barras)...</option>
                        </select>
                        @error('equipo_id') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                    </div>

                    {{-- Casilla para Otro Equipo --}}
                    @if($selectorEquipo === 'otro')
                        <div class="p-3 bg-slate-50 border border-slate-200 rounded-md space-y-2">
                            <label class="block text-xs font-semibold text-gray-700 uppercase">
                                Código de Barras del Equipo
                                <span class="text-slate-500 font-normal normal-case">(Lector USB o ingreso manual)</span>
                            </label>
                            <div class="relative">
                                <input 
                                    type="text" 
                                    wire:model.live.debounce.300ms="codigo_equipo_otro" 
                                    class="w-full text-sm rounded-md border-gray-300 font-mono focus:ring-red-500 focus:border-red-500 pr-10" 
                                    placeholder="Ej: EQ-OSC-TEK-1052-01 o dispare con el lector..."
                                >
                                <div class="absolute inset-y-0 right-0 pr-3 flex items-center pointer-events-none text-gray-400">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z"/></svg>
                                </div>
                            </div>
                            @error('codigo_equipo_otro') <span class="text-xs text-red-600 font-medium block">{{ $message }}</span> @enderror

                            @if($equipoOtroEncontrado)
                                <div class="p-2.5 bg-emerald-50 border border-emerald-200 rounded-md text-xs text-emerald-900 space-y-1">
                                    <div class="flex items-center justify-between font-bold">
                                        <span>[{{ $equipoOtroEncontrado->codigo_barras ?? 'S/C' }}] {{ $equipoOtroEncontrado->nombre }}</span>
                                        <span class="px-1.5 py-0.5 rounded text-[10px] uppercase {{ $equipoOtroEncontrado->estado === 'disponible' ? 'bg-emerald-200 text-emerald-800' : 'bg-amber-200 text-amber-800' }}">
                                            {{ ucfirst(str_replace('_', ' ', $equipoOtroEncontrado->estado)) }}
                                        </span>
                                    </div>
                                    <div class="text-[11px] text-emerald-800 flex gap-4">
                                        <span>Marca: <strong>{{ $equipoOtroEncontrado->marca }}</strong></span>
                                        <span>Modelo: <strong>{{ $equipoOtroEncontrado->modelo }}</strong></span>
                                        <span>Ubicación: <strong>{{ $equipoOtroEncontrado->ubicacion?->nombre ?? 'Pañol' }}</strong></span>
                                    </div>
                                    @if($falla_id)
                                        <div class="mt-1 pt-1 border-t border-emerald-200 text-[11px] text-amber-800 font-semibold flex items-center gap-1">
                                            <svg class="w-3.5 h-3.5 text-amber-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                                            <span>Equipo con incidencia activa (#INC-{{ str_pad($falla_id, 5, '0', STR_PAD_LEFT) }}). Se programará como Mantenimiento Correctivo.</span>
                                        </div>
                                    @endif
                                </div>
                            @elseif(trim($codigo_equipo_otro) !== '')
                                <div class="p-2 bg-red-50 border border-red-200 rounded-md text-xs text-red-700">
                                    No se encontró ningún equipo activo registrado con el código ingresado.
                                </div>
                            @endif
                        </div>
                    @endif

                    @if($this->equipoSeleccionadoRequiereCalibracion())
                        <div class="mt-2 flex items-center gap-2 text-xs text-purple-900 bg-purple-50 p-2.5 rounded-md border border-purple-200">
                            <svg class="w-4 h-4 text-purple-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <span><strong>Estándar Académico INACAP:</strong> Este equipo requiere calibración y ajuste periódico según la matriz institucional (Sugerido: <strong>Calibración y Ajuste</strong>).</span>
                        </div>
                    @endif

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block text-xs font-semibold text-gray-700 uppercase">Tipo / Actividad</label>
                                <!-- Burbuja de Ayuda Contextual (?) -->
                                @php
                                    $infoActual = \App\Models\Mantenimiento::SUBTIPOS[$subtipo] ?? \App\Models\Mantenimiento::SUBTIPOS['REV-A'];
                                @endphp
                                <div class="relative inline-flex items-center" x-data="{ open: false }">
                                    <button 
                                        type="button" 
                                        @mouseenter="open = true" 
                                        @mouseleave="open = false" 
                                        @click="open = !open"
                                        class="text-blue-600 hover:text-blue-800 focus:outline-none flex items-center gap-0.5 text-[11px] font-semibold"
                                        title="Ayuda contextual: ¿Qué hace este tipo?"
                                    >
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                        <span>¿Qué hace?</span>
                                    </button>
                                    <div 
                                        x-show="open" 
                                        x-cloak 
                                        @click.outside="open = false"
                                        x-transition:enter="transition ease-out duration-150"
                                        x-transition:enter-start="opacity-0 transform scale-95"
                                        x-transition:enter-end="opacity-100 transform scale-100"
                                        x-transition:leave="transition ease-in duration-100"
                                        x-transition:leave-start="opacity-100 transform scale-100"
                                        x-transition:leave-end="opacity-0 transform scale-95"
                                        class="absolute bottom-full right-0 mb-2 w-72 p-3 bg-slate-900 text-white text-xs rounded-lg shadow-2xl z-50 pointer-events-none"
                                    >
                                        <div class="font-bold text-amber-300 flex items-center justify-between border-b border-slate-700 pb-1 mb-1.5">
                                            <span>{{ $infoActual['nombre'] }}</span>
                                            <span class="text-[10px] uppercase font-mono px-1 py-0.5 rounded bg-slate-800 text-slate-300">{{ $infoActual['tipo_base'] }}</span>
                                        </div>
                                        <p class="text-slate-200 text-xs leading-relaxed">{{ $infoActual['descripcion'] }}</p>
                                        <div class="absolute top-full right-4 border-4 border-transparent border-t-slate-900"></div>
                                    </div>
                                </div>
                            </div>
                            <select wire:model.live="subtipo" class="w-full text-sm rounded-md border-gray-300">
                                @if($falla_id)
                                    <optgroup label="Mantenimiento Correctivo (Equipo con Falla)">
                                        <option value="MC-PLAN">Correctivo Programado</option>
                                        <option value="MC-URG">Correctivo Emergencia</option>
                                    </optgroup>
                                @else
                                    <optgroup label="Mantenimiento Preventivo">
                                        <option value="REV-A">Revisión General</option>
                                        <option value="REV-B">Mecánica y Eléctrica</option>
                                        <option value="REV-C">Calibración y Ajuste</option>
                                        <option value="PFG">Prueba Funcional</option>
                                    </optgroup>
                                    <optgroup label="Mantenimiento Correctivo">
                                        <option value="MC-PLAN">Correctivo Programado</option>
                                        <option value="MC-URG">Correctivo Emergencia</option>
                                    </optgroup>
                                @endif
                            </select>
                            @if($falla_id)
                                <p class="mt-1 text-[11px] text-amber-700 font-medium">Equipo con falla reportada: solo permite intervenciones correctivas.</p>
                            @endif
                            @error('subtipo') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Periodicidad</label>
                            @if($tipo === 'preventivo')
                                <select wire:model="frecuencia" class="w-full text-sm rounded-md border-gray-300">
                                    <option value="semestral">Semestral (6 meses)</option>
                                    <option value="anual">Anual (12 meses)</option>
                                </select>
                                @error('frecuencia') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                            @else
                                <div class="px-3 py-2 bg-gray-100 border border-gray-200 rounded-md text-xs text-gray-600 flex items-center justify-between">
                                    <span>Puntual / Por evento</span>
                                    <span class="text-[10px] uppercase px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 font-bold">No Aplica</span>
                                </div>
                            @endif
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Fecha Programada</label>
                            <input wire:model="fecha_programada" type="date" class="w-full text-sm rounded-md border-gray-300">
                            @error('fecha_programada') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Proveedor Externo (Opcional)</label>
                            <select wire:model="proveedor_id" class="w-full text-sm rounded-md border-gray-300">
                                <option value="">Mantenimiento Interno</option>
                                @foreach($this->proveedores() as $prov)
                                    <option value="{{ $prov->id }}">{{ $prov->razon_social }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Observaciones / Plan de Trabajo</label>
                        <textarea wire:model="observaciones" rows="2" class="w-full text-sm rounded-md border-gray-300" placeholder="Puntos a revisar o calibrar..."></textarea>
                    </div>
                </div>

                <div class="flex justify-end gap-3 border-t pt-4">
                    <button wire:click="$set('mostrarModalProgramar', false)" type="button" class="px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 rounded-md">Cancelar</button>
                    <button wire:click="guardarMantenimiento" type="button" class="px-4 py-2 text-sm bg-red-700 hover:bg-red-800 text-white font-medium rounded-md">Guardar Programación</button>
                </div>
            </div>
        </div>
    @endif

    <!-- Modal Finalizar Mantenimiento / Registrar Ejecución -->
    @if($mostrarModalEjecutar)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <div class="bg-white rounded-lg shadow-xl max-w-lg w-full p-6 space-y-4">
                <div class="flex justify-between items-center border-b pb-3">
                    <h3 class="text-lg font-bold text-gray-900">Finalizar Mantenimiento Técnico</h3>
                    <button wire:click="$set('mostrarModalEjecutar', false)" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>

                <div class="space-y-4">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Fecha de Ejecución</label>
                            <input wire:model="fecha_realizada" type="date" class="w-full text-sm rounded-md border-gray-300">
                            @error('fecha_realizada') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Veredicto Operativo</label>
                            <select wire:model.live="veredicto" class="w-full text-sm rounded-md border-gray-300 font-medium">
                                <option value="conforme">🟢 Operativo / Conforme</option>
                                <option value="falla">🟡 Falla Detectada / Mantener en Taller</option>
                                <option value="baja">🔴 Daño Irreparable / Proponer Baja</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Detalle de Trabajos Realizados</label>
                        <textarea wire:model="observaciones_ejecucion" rows="2" class="w-full text-sm rounded-md border-gray-300" placeholder="Limpieza, calibración, lubricación, ajuste de componentes..."></textarea>
                    </div>

                    @if($veredicto === 'falla')
                        <div class="p-3 bg-amber-50 border border-amber-200 rounded-md space-y-2">
                            <label class="block text-xs font-bold text-amber-900 uppercase">Detalle del Desperfecto / Falla Detectada</label>
                            <textarea wire:model="falla_descripcion" rows="2" class="w-full text-sm rounded-md border-amber-300 bg-white" placeholder="Describa la falla técnica detectada que impide reintegrar el equipo..."></textarea>
                            @error('falla_descripcion') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                            <p class="text-[11px] text-amber-700">El equipo permanecerá en <strong>en_mantenimiento</strong> y se generará una incidencia técnica en la pestaña de fallas.</p>
                        </div>
                    @endif

                    @if($veredicto === 'baja')
                        <div class="p-3 bg-red-50 border border-red-200 rounded-md space-y-3">
                            <div>
                                <label class="block text-xs font-bold text-red-900 uppercase mb-1">Tipo de Solicitud</label>
                                <select wire:model="baja_tipo" class="w-full text-sm rounded-md border-red-300">
                                    <option value="baja">Baja Definitiva</option>
                                    <option value="reemplazo">Baja con Reemplazo</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-red-900 uppercase mb-1">Sustento Técnico / Motivo de Baja</label>
                                <textarea wire:model="baja_motivo" rows="2" class="w-full text-sm rounded-md border-red-300 bg-white" placeholder="Justifique por qué la reparación es inviable técnica o económicamente..."></textarea>
                                @error('baja_motivo') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                            </div>
                            <p class="text-[11px] text-red-700">El equipo pasará a <strong>pendiente_resolucion</strong> y se enviará la propuesta al Administrador.</p>
                        </div>
                    @endif

                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Adjuntar Informe Técnico (PDF o Imagen)</label>
                        <input wire:model="informe_tecnico" type="file" class="w-full text-sm text-gray-500">
                        @error('informe_tecnico') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                    </div>
                </div>

                <div class="flex justify-end gap-3 border-t pt-4">
                    <button wire:click="$set('mostrarModalEjecutar', false)" type="button" class="px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 rounded-md">Cancelar</button>
                    @if($veredicto === 'conforme')
                        <button wire:click="registrarEjecucion" type="button" class="px-4 py-2 text-sm bg-green-700 hover:bg-green-800 text-white font-medium rounded-md shadow-sm">
                            Confirmar y Reintegrar Equipo
                        </button>
                    @elseif($veredicto === 'falla')
                        <button wire:click="registrarEjecucion" type="button" class="px-4 py-2 text-sm bg-amber-600 hover:bg-amber-700 text-white font-medium rounded-md shadow-sm">
                            Registrar Falla y Dejar en Taller
                        </button>
                    @elseif($veredicto === 'baja')
                        <button wire:click="registrarEjecucion" type="button" class="px-4 py-2 text-sm bg-red-700 hover:bg-red-800 text-white font-medium rounded-md shadow-sm">
                            Derivar a Propuesta de Baja
                        </button>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- Modal In-Situ Solicitar Baja / Reemplazo -->
    @if($mostrarModalBaja)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <div class="bg-white rounded-lg shadow-xl max-w-md w-full p-6 space-y-4">
                <div class="flex justify-between items-center border-b pb-3">
                    <h3 class="text-lg font-bold text-gray-900">Solicitar Baja o Reemplazo</h3>
                    <button wire:click="$set('mostrarModalBaja', false)" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>

                <div class="space-y-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Equipo Seleccionado</label>
                        <input type="text" value="{{ $bajaEquipoNombre }}" readonly class="w-full text-sm bg-gray-100 rounded-md border-gray-300 text-gray-800 cursor-not-allowed">
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Tipo de Propuesta</label>
                        <select wire:model="bajaTipo" class="w-full text-sm rounded-md border-gray-300">
                            <option value="baja">Baja Definitiva (Obsolescencia / Desecho)</option>
                            <option value="reemplazo">Propuesta de Reemplazo</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Justificación Técnica / Económica</label>
                        <textarea wire:model="bajaMotivo" rows="4" class="w-full text-sm rounded-md border-gray-300" placeholder="Detalle técnico que sustenta el costo de reparación vs reposición (mínimo 15 caracteres)..."></textarea>
                        @error('bajaMotivo') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                    </div>
                </div>

                <div class="flex justify-end gap-3 border-t pt-4">
                    <button wire:click="$set('mostrarModalBaja', false)" type="button" class="px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 rounded-md">Cancelar</button>
                    <button wire:click="confirmarSolicitudBaja" type="button" class="px-4 py-2 text-sm bg-amber-700 hover:bg-amber-800 text-white font-medium rounded-md">Enviar Propuesta de Baja</button>
                </div>
            </div>
        </div>
    @endif

    <!-- Modal In-Situ Resolución / Atención de Falla -->
    @if($mostrarModalAtender)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <div class="bg-white rounded-lg shadow-xl max-w-md w-full p-6 space-y-4">
                <div class="flex justify-between items-center border-b pb-3">
                    <h3 class="text-lg font-bold text-gray-900">Resolución de Incidencia Técnica</h3>
                    <button wire:click="$set('mostrarModalAtender', false)" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>

                <div class="space-y-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Recurso Afectado</label>
                        <input type="text" value="{{ $fallaRecursoNombre }}" readonly class="w-full text-sm bg-gray-100 rounded-md border-gray-300 text-gray-800 cursor-not-allowed">
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Veredicto Operativo / Estado</label>
                        <select wire:model.live="fallaNuevoEstado" class="w-full text-sm rounded-md border-gray-300 font-medium">
                            <option value="resuelta">🟢 Falla Resuelta (Reintegrar a disponible)</option>
                            <option value="en_reparacion">🟡 En Reparación Externa / Espera de Repuesto</option>
                            <option value="derivada_a_baja">🔴 Daño Irreparable (Derivar a propuesta de baja)</option>
                            <option value="en_revision">🔵 Mantener en Diagnóstico Técnico</option>
                        </select>
                    </div>

                    @if($fallaNuevoEstado === 'resuelta')
                        <div class="p-2.5 bg-emerald-50 border border-emerald-200 rounded text-xs text-emerald-800">
                            El activo será marcado como operativo y volverá a estado <strong>disponible</strong> para préstamos docentes y estudiantiles.
                        </div>
                    @elseif($fallaNuevoEstado === 'derivada_a_baja')
                        <div class="p-2.5 bg-red-50 border border-red-200 rounded text-xs text-red-800">
                            El activo pasará a <strong>pendiente_resolucion</strong> y se generará una propuesta de baja automática para revisión del Administrador.
                        </div>
                    @elseif($fallaNuevoEstado === 'en_reparacion')
                        <div class="p-2.5 bg-purple-50 border border-purple-200 rounded text-xs text-purple-800">
                            El activo permanecerá en <strong>en_mantenimiento</strong> fuera de pañol o a la espera de repuestos técnicos.
                        </div>
                    @endif

                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Observaciones Técnicas / Diagnóstico</label>
                        <textarea wire:model="fallaObservaciones" rows="3" class="w-full text-sm rounded-md border-gray-300" placeholder="Detalle del diagnóstico o intervención realizada (mínimo 10 caracteres)..."></textarea>
                        @error('fallaObservaciones') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                    </div>
                </div>

                <div class="flex justify-end gap-3 border-t pt-4">
                    <button wire:click="$set('mostrarModalAtender', false)" type="button" class="px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 rounded-md">Cancelar</button>
                    @if($fallaNuevoEstado === 'resuelta')
                        <button wire:click="confirmarAtencionFalla" type="button" class="px-4 py-2 text-sm bg-emerald-700 hover:bg-emerald-800 text-white font-medium rounded-md shadow-sm">
                            Confirmar Resolución y Reintegrar
                        </button>
                    @elseif($fallaNuevoEstado === 'derivada_a_baja')
                        <button wire:click="confirmarAtencionFalla" type="button" class="px-4 py-2 text-sm bg-red-700 hover:bg-red-800 text-white font-medium rounded-md shadow-sm">
                            Derivar a Propuesta de Baja
                        </button>
                    @elseif($fallaNuevoEstado === 'en_reparacion')
                        <button wire:click="confirmarAtencionFalla" type="button" class="px-4 py-2 text-sm bg-purple-700 hover:bg-purple-800 text-white font-medium rounded-md shadow-sm">
                            Guardar en Reparación
                        </button>
                    @else
                        <button wire:click="confirmarAtencionFalla" type="button" class="px-4 py-2 text-sm bg-slate-800 hover:bg-slate-900 text-white font-medium rounded-md shadow-sm">
                            Actualizar Diagnóstico
                        </button>
                    @endif
                </div>
            </div>
        </div>
    @endif

    @if($mostrarModalDetalleFalla)
        @php($detalle = $this->fallaDetalle())
        @if($detalle)
            <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4 overflow-y-auto">
                <div class="bg-white rounded-lg shadow-xl max-w-2xl w-full p-6 space-y-4 max-h-[90vh] overflow-y-auto">
                    <div class="flex justify-between items-start border-b pb-3 gap-4">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">Detalle de incidencia #{{ $detalle->folio() }}</h3>
                            <p class="text-xs text-gray-500 mt-1">Reportada el {{ $detalle->fecha_reporte?->format('d/m/Y H:i') }} · Severidad: {{ $detalle->etiquetaSeveridad() }}</p>
                        </div>
                        <button wire:click="cerrarDetalleFalla" class="text-gray-400 hover:text-gray-600 text-2xl leading-none" aria-label="Cerrar detalle">&times;</button>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                        <div class="bg-gray-50 rounded-md border border-gray-200 p-3">
                            <p class="text-xs font-semibold text-gray-500 uppercase">Estado actual</p>
                            <p class="font-medium text-gray-900 mt-1">{{ str_replace('_', ' ', ucfirst($detalle->estado)) }}</p>
                        </div>
                        <div class="bg-gray-50 rounded-md border border-gray-200 p-3">
                            <p class="text-xs font-semibold text-gray-500 uppercase">Recurso afectado</p>
                            <p class="font-medium text-gray-900 mt-1">{{ $detalle->equipo?->nombre ?? $detalle->insumo?->nombre ?? 'No registrado' }}</p>
                        </div>
                        <div class="bg-gray-50 rounded-md border border-gray-200 p-3">
                            <p class="text-xs font-semibold text-gray-500 uppercase">Ubicación</p>
                            <p class="font-medium text-gray-900 mt-1">{{ $detalle->ubicacionLegible() }}</p>
                        </div>
                        <div class="bg-gray-50 rounded-md border border-gray-200 p-3">
                            <p class="text-xs font-semibold text-gray-500 uppercase">Reportada por</p>
                            <p class="font-medium text-gray-900 mt-1">{{ $detalle->reportador?->name ?? 'No registrado' }}</p>
                        </div>
                        <div class="bg-gray-50 rounded-md border border-gray-200 p-3">
                            <p class="text-xs font-semibold text-gray-500 uppercase">Atendida por</p>
                            <p class="font-medium text-gray-900 mt-1">{{ $detalle->atendedor?->name ?? 'Sin atención registrada' }}</p>
                        </div>
                        <div class="bg-gray-50 rounded-md border border-gray-200 p-3">
                            <p class="text-xs font-semibold text-gray-500 uppercase">Destino informado</p>
                            <p class="font-medium text-gray-900 mt-1">{{ trim(($detalle->edificio_destino ?? '') . ' ' . ($detalle->espacio_destino ?? '')) ?: 'No registrado' }}</p>
                        </div>
                    </div>

                    <div>
                        <p class="text-xs font-semibold text-gray-700 uppercase mb-1">Descripción de la falla</p>
                        <p class="text-sm text-gray-800 whitespace-pre-line bg-white border border-gray-200 rounded-md p-3">{{ $detalle->descripcion }}</p>
                    </div>

                    @if($detalle->mantenimientos->isNotEmpty())
                        <div>
                            <p class="text-xs font-semibold text-gray-700 uppercase mb-2">Intervenciones técnicas</p>
                            <div class="space-y-2">
                                @foreach($detalle->mantenimientos as $mantenimiento)
                                    <div class="border border-gray-200 rounded-md p-3">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <p class="text-sm font-medium text-gray-900">{{ $mantenimiento->subtipo }} · {{ str_replace('_', ' ', ucfirst($mantenimiento->estado)) }}</p>
                                            <p class="text-xs text-gray-500">{{ $mantenimiento->fecha_realizada?->format('d/m/Y') ?? $mantenimiento->fecha_programada?->format('d/m/Y') }}</p>
                                        </div>
                                        @if($mantenimiento->observaciones)
                                            <p class="text-sm text-gray-700 mt-2 whitespace-pre-line">{{ $mantenimiento->observaciones }}</p>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if($detalle->bajasReemplazos->isNotEmpty())
                        <div>
                            <p class="text-xs font-semibold text-gray-700 uppercase mb-2">Propuestas de baja / reemplazo</p>
                            <div class="space-y-2">
                                @foreach($detalle->bajasReemplazos as $baja)
                                    <div class="border border-gray-200 rounded-md p-3">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <p class="text-sm font-medium text-gray-900">{{ str_replace('_', ' ', ucfirst($baja->tipo)) }} · {{ str_replace('_', ' ', ucfirst($baja->estado)) }}</p>
                                            <p class="text-xs text-gray-500">{{ $baja->fecha?->format('d/m/Y') }}</p>
                                        </div>
                                        @if($baja->motivo)
                                            <p class="text-sm text-gray-700 mt-2">{{ $baja->motivo }}</p>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <div>
                        <p class="text-xs font-semibold text-gray-700 uppercase mb-2">Documentos adjuntos</p>
                        @if($detalle->documentos->isNotEmpty())
                            <ul class="space-y-2">
                                @foreach($detalle->documentos as $documento)
                                    <li class="flex items-center justify-between gap-3 border border-gray-200 rounded-md p-3">
                                        <div>
                                            <p class="text-sm font-medium text-gray-900">{{ $documento->nombreDescarga() }}</p>
                                            <p class="text-xs text-gray-500">{{ str_replace('_', ' ', ucfirst($documento->tipo)) }}</p>
                                        </div>
                                        <a href="{{ $documento->url() }}" target="_blank" rel="noopener" class="text-xs font-medium text-blue-700 hover:text-blue-900">Abrir</a>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="text-sm text-gray-500 border border-dashed border-gray-300 rounded-md p-3">No hay documentos adjuntos para esta incidencia.</p>
                        @endif
                    </div>

                    <div class="flex justify-end border-t pt-4">
                        <button wire:click="cerrarDetalleFalla" type="button" class="px-4 py-2 text-sm bg-slate-800 hover:bg-slate-900 text-white font-medium rounded-md">Cerrar</button>
                    </div>
                </div>
            </div>
        @endif
    @endif

    <!-- Modal Solicitar Cotización de Mantenimiento (Pañol -> Administración) -->
    @if($mostrarModalSolicitarCotizacion)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <div class="bg-white rounded-lg shadow-xl max-w-lg w-full p-6 space-y-4">
                <div class="flex justify-between items-center border-b pb-3">
                    <h3 class="text-lg font-bold text-gray-900">Solicitar Cotización de Mantenimiento</h3>
                    <button wire:click="$set('mostrarModalSolicitarCotizacion', false)" class="text-gray-400 hover:text-gray-600 text-xl font-bold">&times;</button>
                </div>

                <p class="text-xs text-gray-600">
                    Esta solicitud llegará en estado borrador al módulo de Adquisiciones para que Administración seleccione proveedores técnicos, despache correos y adjudique el servicio.
                </p>

                <form wire:submit.prevent="enviarSolicitudCotizacionMantenimiento" class="space-y-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Carrera Solicitante *</label>
                        <select wire:model="cotizacionCarreraId" class="w-full text-sm rounded-md border-gray-300">
                            @foreach(Carrera::where('activa', true)->orderBy('nombre')->get() as $c)
                                <option value="{{ $c->id }}">{{ $c->nombre }} ({{ $c->codigo }})</option>
                            @endforeach
                        </select>
                        @error('cotizacionCarreraId') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Detalle del Servicio Técnico *</label>
                        <textarea wire:model="cotizacionDescripcion" rows="4" class="w-full text-sm rounded-md border-gray-300"></textarea>
                        @error('cotizacionDescripcion') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                    </div>

                    <div class="flex justify-end gap-3 border-t pt-4">
                        <button type="button" wire:click="$set('mostrarModalSolicitarCotizacion', false)" class="px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 rounded-md">Cancelar</button>
                        <button type="submit" class="px-4 py-2 text-sm bg-red-700 hover:bg-red-800 text-white font-medium rounded-md shadow-sm">Enviar a Administración</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
