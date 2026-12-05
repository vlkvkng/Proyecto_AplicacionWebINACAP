<?php

use App\Models\Carrera;
use App\Models\Categoria;
use App\Models\Equipo;
use App\Models\Marca;
use App\Models\ModeloEquipo;
use App\Services\CatalogoService;
use App\Services\ReservaClasesService;
use App\Models\Mantenimiento;
use App\Models\Subcategoria;
use App\Models\Ubicacion;
use App\Services\BarcodeService;
use App\Services\EquipoService;
use App\Services\FallaService;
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
    public string $filtroCategoriaId = '';
    public string $filtroSubcategoriaId = '';
    public string $filtroEstado = '';
    public ?int $filtroUbicacionId = null;

    // Control de categorías expandidas en acordeón
    public array $categoriasAbiertas = [];

    // Formulario de registro de equipo
    public bool $mostrarModalCrear = false;
    #[Locked]
    public ?int $equipoEditarId = null;
    public string $tipoRegistro = 'igual';
    public string $codigo_barras = '';
    public string $nombre = '';
    public string $marca = '';
    public string $modelo = '';
    public string $nuevaMarca = '';
    public string $nuevoModelo = '';
    public bool $reservado_clases = false;
    public bool $mostrarModalReserva = false;
    public ?int $equipoReservaId = null;
    public string $reservaModelo = '0';
    public bool $exclusivoClases = false;
    public string $numero_serie = '';
    public ?int $categoria_id = null;
    public ?int $subcategoria_id = null;
    public string $familiaSeleccionada = '';
    public string $prefijoSubcategoria = '';
    public string $sufijoCodigoNuevo = '';
    public ?string $mensajeGuardadoModal = null;
    public ?int $ubicacion_id = null;
    public $fotografia = null;
    public bool $eliminarFotografia = false;
    public bool $heredarFotoReferencia = true;

    // Reporte de fallas
    public bool $mostrarModalFalla = false;
    public ?int $equipoFallaId = null;
    public string $descripcionFalla = '';

    // Hoja de Vida de Mantenimiento
    public bool $mostrarModalHojaVida = false;
    public ?int $equipoHojaVidaId = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', Equipo::class);

        if (Categoria::count() === 0 || Subcategoria::count() === 0) {
            (new \Database\Seeders\CategoriasEquiposSeeder())->run();
        }

        $primeraUbicacion = Ubicacion::first();
        if ($primeraUbicacion) {
            $this->ubicacion_id = $primeraUbicacion->id;
        }

        $primeraCategoria = Categoria::orderBy('orden')->first();
        if ($primeraCategoria) {
            $this->categoria_id = $primeraCategoria->id;
            $this->subcategoria_id = Subcategoria::where('categoria_id', $primeraCategoria->id)
                ->where('activo', true)
                ->orderBy('orden')
                ->value('id');
        }

        $catOsc = Categoria::where('slug', 'instrumentacion-electronica')->value('id');
        $catDef = Categoria::where('slug', 'computo-movil')->value('id') ?? Categoria::first()?->id;
        Equipo::whereNull('categoria_id')->each(function (Equipo $eq) use ($catOsc, $catDef) {
            if (stripos($eq->nombre, 'osciloscopio') !== false || stripos($eq->nombre, 'multímetro') !== false || stripos($eq->nombre, 'tektronix') !== false) {
                $eq->update(['categoria_id' => $catOsc ?? $catDef]);
            } else {
                $eq->update(['categoria_id' => $catDef]);
            }
        });
    }

    public function updatedFiltroCategoriaId(): void
    {
        $this->filtroSubcategoriaId = '';
    }

    public function updatedMarca(): void
    {
        $this->modelo = '';
    }

    public function marcasDisponibles()
    {
        return Marca::where('activo', true)->orderBy('nombre')->get();
    }

    public function modelosDisponibles()
    {
        return ModeloEquipo::where('activo', true)->whereHas('marca', fn ($q) => $q->where('activo', true)->where('clave', mb_strtolower(trim($this->marca))))->orderBy('nombre')->get();
    }

    public function agregarMarca(CatalogoService $service): void
    {
        $this->validate(['nuevaMarca' => 'required|string|max:255']);
        $registro = $service->guardar('marcas', ['nombre' => $this->nuevaMarca]);
        $this->marca = $registro->nombre;
        $this->modelo = '';
        $this->nuevaMarca = '';
    }

    public function agregarModelo(CatalogoService $service): void
    {
        $this->validate(['nuevoModelo' => 'required|string|max:255', 'marca' => 'required|string', 'categoria_id' => 'required|exists:categorias,id', 'subcategoria_id' => 'nullable|exists:subcategorias,id']);
        $marca = Marca::where('clave', mb_strtolower(trim($this->marca)))->firstOrFail();
        $registro = $service->guardar('modelos', ['nombre' => $this->nuevoModelo, 'marca_id' => $marca->id, 'categoria_id' => (int) $this->categoria_id, 'subcategoria_id' => $this->subcategoria_id ? (int) $this->subcategoria_id : null]);
        $this->modelo = $registro->nombre;
        $this->nuevoModelo = '';
    }

    public function equipoReserva(): ?Equipo
    {
        return $this->equipoReservaId ? Equipo::find($this->equipoReservaId) : null;
    }

    public function abrirReserva(int $id, ReservaClasesService $service): void
    {
        $equipo = Equipo::findOrFail($id);
        Gate::authorize('update', $equipo);
        $this->equipoReservaId = $id;
        $this->reservaModelo = (string) ($service->modelo($equipo)?->reserva_clases ?? 0);
        $this->exclusivoClases = $equipo->reservado_clases;
        $this->resetValidation();
        $this->mostrarModalReserva = true;
    }

    public function guardarReserva(ReservaClasesService $service): void
    {
        $this->validate(['reservaModelo' => 'required|integer|min:0|max:1000000']);
        $service->configurar(Equipo::findOrFail($this->equipoReservaId), (int) $this->reservaModelo, $this->exclusivoClases);
        $this->mostrarModalReserva = false;
        session()->flash('mensaje', 'Reserva del modelo y uso exclusivo del equipo actualizados. El bloqueo solo aplica a estudiantes.');
    }

    public function updatedCategoriaId($val): void
    {
        $this->subcategoria_id = $val
            ? Subcategoria::where('categoria_id', (int) $val)->where('activo', true)->orderBy('orden')->value('id')
            : null;

        $this->sincronizarCambioSubcategoria();
    }

    public function updatedSubcategoriaId($val): void
    {
        $this->sincronizarCambioSubcategoria();
    }

    public function updatedFamiliaSeleccionada($val): void
    {
        if ($this->equipoEditarId !== null) {
            return;
        }
        $this->resetErrorBag(['familiaSeleccionada', 'sufijoCodigoNuevo', 'codigo_barras', 'nombre', 'marca', 'modelo', 'numero_serie']);
        $this->mensajeGuardadoModal = null;
        $this->heredarFotoReferencia = true;

        if ($val === '' || $val === '__nuevo__') {
            $this->tipoRegistro = $val === '__nuevo__' ? 'diferente' : 'igual';
            $this->nombre = '';
            $this->marca = '';
            $this->modelo = '';
            $this->sufijoCodigoNuevo = '';
            $this->codigo_barras = '';

            return;
        }

        $familia = $this->familiasDisponibles()->firstWhere('clave', $val);
        if ($familia) {
            $this->tipoRegistro = 'igual';
            $this->nombre = $familia['nombre'];
            $this->marca = $familia['marca'];
            $this->modelo = $familia['modelo'];
            $this->codigo_barras = $familia['siguiente_codigo'];
            $this->sufijoCodigoNuevo = '';
        }
    }

    public function updatedFotografia(): void
    {
        $this->eliminarFotografia = false;
        $this->resetErrorBag('fotografia');
    }

    public function updatedSufijoCodigoNuevo(): void
    {
        $this->recalcularCodigoNuevoModelo();
    }

    protected function sincronizarCambioSubcategoria(): void
    {
        $this->prefijoSubcategoria = $this->subcategoria_id
            ? (Subcategoria::where('id', (int) $this->subcategoria_id)->value('codigo_prefijo') ?? 'EQ')
            : 'EQ';

        if ($this->equipoEditarId !== null) {
            return;
        }

        $eraFamiliaExistente = $this->familiaSeleccionada !== '' && $this->familiaSeleccionada !== '__nuevo__';
        $this->sufijoCodigoNuevo = '';
        $this->codigo_barras = '';
        $this->mensajeGuardadoModal = null;

        if ($eraFamiliaExistente) {
            $this->nombre = '';
            $this->marca = '';
            $this->modelo = '';
            $this->codigo_barras = '';
        }

        $familias = $this->familiasDisponibles();
        if ($familias->isEmpty()) {
            $this->tipoRegistro = 'diferente';
        }
        $this->familiaSeleccionada = $this->tipoRegistro === 'diferente' ? '__nuevo__' : '';
    }

    protected function recalcularCodigoNuevoModelo(): void
    {
        if (! $this->mostrarModalCrear || $this->equipoEditarId !== null || $this->familiaSeleccionada !== '__nuevo__') {
            return;
        }

        $equipoService = app(EquipoService::class);
        $this->prefijoSubcategoria = $this->subcategoria_id
            ? (Subcategoria::whereKey($this->subcategoria_id)->value('codigo_prefijo') ?? 'EQ')
            : 'EQ';
        $codigo = $equipoService->construirCodigoDesdePrefijo($this->prefijoSubcategoria, $this->sufijoCodigoNuevo);
        $this->codigo_barras = $codigo;
    }

    public function familiasDisponibles()
    {
        if (! $this->subcategoria_id) {
            return collect();
        }

        return app(EquipoService::class)->obtenerFamiliasPorSubcategoria((int) $this->subcategoria_id);
    }

    public function toggleCategoria(int $categoriaId): void
    {
        if (in_array($categoriaId, $this->categoriasAbiertas, true)) {
            $this->categoriasAbiertas = array_values(array_diff($this->categoriasAbiertas, [$categoriaId]));
        } else {
            $this->categoriasAbiertas[] = $categoriaId;
        }
    }

    public function expandirTodas(): void
    {
        $this->categoriasAbiertas = Categoria::pluck('id')->toArray();
    }

    public function colapsarTodas(): void
    {
        $this->categoriasAbiertas = [];
    }

    public function categorias()
    {
        return Categoria::where('activo', true)->orderBy('orden')->get();
    }

    public function subcategoriasFiltro()
    {
        return Subcategoria::where('activo', true)
            ->when($this->filtroCategoriaId !== '', fn ($q) => $q->where('categoria_id', (int) $this->filtroCategoriaId))
            ->orderBy('orden')
            ->get();
    }

    public function subcategoriasFormulario()
    {
        if (! $this->categoria_id) {
            return collect();
        }

        return Subcategoria::where('activo', true)
            ->where('categoria_id', (int) $this->categoria_id)
            ->orderBy('orden')
            ->get();
    }

    public function ubicaciones()
    {
        return Ubicacion::with('carrera')->orderBy('nombre')->get();
    }

    /**
     * Obtiene las categorías agrupadas con sus respectivos equipos aplicando filtros globales.
     */
    public function gruposCategorias()
    {
        $termino = trim($this->buscar);
        $todasCategorias = Categoria::where('activo', true)->orderBy('orden')->get();

        if ($todasCategorias->isEmpty()) {
            (new \Database\Seeders\CategoriasEquiposSeeder())->run();
            $todasCategorias = Categoria::where('activo', true)->orderBy('orden')->get();
        }

        $catOsc = Categoria::where('slug', 'instrumentacion-electronica')->value('id');
        $catDef = Categoria::where('slug', 'computo-movil')->value('id') ?? Categoria::first()?->id;
        Equipo::whereNull('categoria_id')->each(function (Equipo $eq) use ($catOsc, $catDef) {
            if (stripos($eq->nombre, 'osciloscopio') !== false || stripos($eq->nombre, 'multímetro') !== false || stripos($eq->nombre, 'tektronix') !== false) {
                $eq->update(['categoria_id' => $catOsc ?? $catDef]);
            } else {
                $eq->update(['categoria_id' => $catDef]);
            }
        });

        // Si se especificó un filtro directo de categoría, filtramos la lista
        if ($this->filtroCategoriaId !== '') {
            $todasCategorias = $todasCategorias->where('id', (int) $this->filtroCategoriaId);
        }

        $resultado = [];

        foreach ($todasCategorias as $cat) {
            $query = Equipo::with(['ubicacion.carrera', 'documentos', 'categoria', 'subcategoria'])
                ->where('categoria_id', $cat->id);

            if ($termino !== '') {
                $t = '%' . $termino . '%';
                $query->where(function ($q) use ($t) {
                    $q->where('nombre', 'LIKE', $t)
                      ->orWhere('codigo_barras', 'LIKE', $t)
                      ->orWhere('marca', 'LIKE', $t)
                      ->orWhere('modelo', 'LIKE', $t)
                      ->orWhere('numero_serie', 'LIKE', $t)
                      ->orWhereHas('subcategoria', fn ($sq) => $sq->where('nombre', 'LIKE', $t));
                });
            }

            if ($this->filtroSubcategoriaId !== '') {
                $query->where('subcategoria_id', (int) $this->filtroSubcategoriaId);
            }

            if ($this->filtroEstado !== '') {
                $query->where('estado', $this->filtroEstado);
            }

            if ($this->filtroUbicacionId) {
                $query->where('ubicacion_id', $this->filtroUbicacionId);
            }

            $equipos = $query->latest()->get();

            // Total general y disponibles para el contador de la categoría
            $totalCategoria = Equipo::where('categoria_id', $cat->id)->count();
            $disponiblesCategoria = Equipo::where('categoria_id', $cat->id)->where('estado', 'disponible')->count();

            // Si hay búsqueda y hay coincidencias, asegurar que el acordeón esté expandido
            if ($termino !== '' && $equipos->isNotEmpty() && !in_array($cat->id, $this->categoriasAbiertas, true)) {
                $this->categoriasAbiertas[] = $cat->id;
            }

            // Omitir categorías vacías si se está aplicando una búsqueda activa
            if ($termino !== '' && $equipos->isEmpty()) {
                continue;
            }

            $resultado[] = [
                'categoria' => $cat,
                'equipos' => $equipos,
                'disponibles' => $disponiblesCategoria,
                'total' => $totalCategoria,
            ];
        }

        return $resultado;
    }

    public function abrirModalCrear(EquipoService $equipoService): void
    {
        Gate::authorize('create', Equipo::class);
        $this->cerrarModalEquipo();
        if (!$this->categoria_id) {
            $this->categoria_id = Categoria::orderBy('orden')->value('id');
        }
        if ($this->categoria_id && (! $this->subcategoria_id || ! Subcategoria::where('id', $this->subcategoria_id)->where('categoria_id', $this->categoria_id)->exists())) {
            $this->subcategoria_id = Subcategoria::where('categoria_id', $this->categoria_id)
                ->where('activo', true)
                ->orderBy('orden')
                ->value('id');
        }
        $this->prefijoSubcategoria = $this->subcategoria_id
            ? (Subcategoria::where('id', $this->subcategoria_id)->value('codigo_prefijo') ?? 'EQ')
            : 'EQ';
        $this->familiaSeleccionada = $this->familiasDisponibles()->isEmpty() ? '__nuevo__' : '';
        $this->tipoRegistro = $this->familiaSeleccionada === '__nuevo__' ? 'diferente' : 'igual';
        $this->fotografia = null;
        $this->eliminarFotografia = false;
        $this->heredarFotoReferencia = true;
        $this->reservado_clases = false;
        $this->reset(['nuevaMarca', 'nuevoModelo']);
        $this->mostrarModalCrear = true;
    }

    public function seleccionarTipoRegistro(string $tipo): void
    {
        Gate::authorize('create', Equipo::class);
        abort_unless($this->equipoEditarId === null && in_array($tipo, ['igual', 'diferente'], true), 403);
        $this->tipoRegistro = $tipo;
        $this->familiaSeleccionada = $tipo === 'diferente' ? '__nuevo__' : '';
        $this->updatedFamiliaSeleccionada($this->familiaSeleccionada);
        $this->reset(['nuevaMarca', 'nuevoModelo']);
    }

    public function cerrarModalEquipo(): void
    {
        $this->reset(['mostrarModalCrear', 'equipoEditarId', 'tipoRegistro', 'codigo_barras', 'nombre', 'marca', 'modelo', 'numero_serie', 'familiaSeleccionada', 'sufijoCodigoNuevo', 'fotografia', 'eliminarFotografia', 'reservado_clases', 'mensajeGuardadoModal', 'nuevaMarca', 'nuevoModelo']);
        $this->heredarFotoReferencia = true;
        $this->resetValidation();
    }

    public function abrirModalEditar(int $id): void
    {
        $equipo = Equipo::findOrFail($id);
        Gate::authorize('update', $equipo);
        $this->cerrarModalEquipo();
        $this->equipoEditarId = $equipo->id;
        foreach (['codigo_barras', 'nombre', 'marca', 'modelo', 'numero_serie', 'categoria_id', 'subcategoria_id', 'ubicacion_id', 'reservado_clases'] as $campo) {
            $this->{$campo} = $equipo->{$campo};
        }
        $this->mostrarModalCrear = true;
    }

    public function equipoEditando(): ?Equipo
    {
        return $this->equipoEditarId ? Equipo::find($this->equipoEditarId) : null;
    }

    public function previewFotografiaUrl(): ?string
    {
        if (! $this->fotografia instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile) {
            return null;
        }

        if (
            ! $this->fotografia->isPreviewable()
            || ! in_array(strtolower((string) $this->fotografia->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'webp'], true)
        ) {
            return null;
        }

        try {
            return $this->fotografia->temporaryUrl();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function validarFormularioEquipo(): void
    {
        $this->validate([
            'categoria_id' => 'required|exists:categorias,id',
            'subcategoria_id' => 'nullable|exists:subcategorias,id',
            'fotografia' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
        ], [
            'categoria_id.required' => 'Debe seleccionar una categoría institucional.',
            'categoria_id.exists' => 'La categoría seleccionada no es válida.',
            'subcategoria_id.exists' => 'La subcategoría seleccionada no es válida.',
            'fotografia.mimes' => 'La fotografía debe tener formato JPG, PNG o WEBP.',
            'fotografia.max' => 'La fotografía no debe superar los 5 MB.',
        ]);
    }

    protected function datosFichaEquipo(): array
    {
        return [
            'nombre' => $this->nombre,
            'marca' => $this->marca,
            'modelo' => $this->modelo,
            'numero_serie' => $this->numero_serie,
            'categoria_id' => (int) $this->categoria_id,
            'subcategoria_id' => $this->subcategoria_id ? (int) $this->subcategoria_id : null,
            'ubicacion_id' => (int) $this->ubicacion_id,
            'fotografia' => $this->fotografia,
            'eliminar_fotografia' => $this->eliminarFotografia,
            'reservado_clases' => $this->reservado_clases,
        ];
    }

    public function guardarEquipo(EquipoService $equipoService, bool $agregarOtro = false): void
    {
        if ($this->equipoEditarId !== null) {
            $equipo = Equipo::findOrFail($this->equipoEditarId);
            Gate::authorize('update', $equipo);
            $this->validarFormularioEquipo();
            try {
                $equipoService->actualizarEquipo($equipo, $this->datosFichaEquipo(), Auth::user());
                $this->cerrarModalEquipo();
                session()->flash('mensaje', 'Ficha técnica del equipo actualizada correctamente.');
            } catch (ValidationException $e) {
                $this->setErrorBag($e->validator->getMessageBag());
            }

            return;
        }
        Gate::authorize('create', Equipo::class);

        $esEscenarioA = $this->familiaSeleccionada !== '' && $this->familiaSeleccionada !== '__nuevo__';

        if ($esEscenarioA) {
            $familia = $this->familiasDisponibles()->firstWhere('clave', $this->familiaSeleccionada);
            if (! $familia) {
                $this->addError('familiaSeleccionada', 'Seleccione un equipo existente de esta subcategoría.');
                return;
            }
            $this->nombre = $familia['nombre'];
            $this->marca = $familia['marca'];
            $this->modelo = $familia['modelo'];
            $this->codigo_barras = $equipoService->siguienteCorrelativoPorBase($familia['codigo_base']);
        } elseif ($this->familiaSeleccionada === '__nuevo__') {
            if (trim($this->sufijoCodigoNuevo) === '') {
                $this->addError('sufijoCodigoNuevo', 'Debe ingresar la sigla de marca/modelo para construir el código (ej. SAM-S9).');

                return;
            }
            $this->recalcularCodigoNuevoModelo();
        } else {
            $this->addError('familiaSeleccionada', 'Seleccione el equipo que quiere repetir o elija "Registrar un equipo diferente".');

            return;
        }

        $this->validarFormularioEquipo();

        try {
            $datosRegistro = ['codigo_barras' => $this->codigo_barras, ...$this->datosFichaEquipo()];
            if (
                $this->fotografia === null
                && $esEscenarioA
                && $this->heredarFotoReferencia
                && ! empty($familia['fotografia_referencia'])
            ) {
                $datosRegistro['fotografia'] = $familia['fotografia_referencia'];
            }
            $equipo = $equipoService->registrarEquipo($datosRegistro, Auth::user());

            if ($agregarOtro) {
                $codigoBase = preg_replace('/-\d+$/', '', $equipo->codigo_barras) ?: $equipo->codigo_barras;
                $referencia = $this->familiasDisponibles()->first(fn ($familia) => $familia['codigo_base'] === $codigoBase && $familia['nombre'] === $equipo->nombre && $familia['marca'] === $equipo->marca && $familia['modelo'] === $equipo->modelo);
                $this->tipoRegistro = $referencia ? 'igual' : 'diferente';
                $this->familiaSeleccionada = $referencia['clave'] ?? '__nuevo__';
                if ($referencia) {
                    $this->sufijoCodigoNuevo = '';
                }
                $this->codigo_barras = $equipoService->siguienteCorrelativoPorBase($codigoBase);
                $this->numero_serie = '';
                $this->fotografia = null;
                $this->heredarFotoReferencia = true;
                $this->resetErrorBag();
                $this->mensajeGuardadoModal = "Unidad {$equipo->codigo_barras} guardada. Escanee el N° de Serie para el siguiente ({$this->codigo_barras}).";

                return;
            }

            $this->cerrarModalEquipo();
            session()->flash('mensaje', 'Equipo registrado exitosamente con ficha técnica categorizada.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $campo => $mensajes) {
                $this->addError($campo, $mensajes[0]);
            }
        }
    }

    public function abrirModalFalla(int $equipoId): void
    {
        $this->resetErrorBag();
        $this->equipoFallaId = $equipoId;
        $this->descripcionFalla = '';
        $this->mostrarModalFalla = true;
    }

    public function registrarFalla(FallaService $fallaService): void
    {
        $this->validate([
            'descripcionFalla' => 'required|string|min:10',
        ], [
            'descripcionFalla.required' => 'Debe ingresar el detalle técnico del desperfecto.',
            'descripcionFalla.min' => 'La descripción debe tener al menos 10 caracteres.',
        ]);

        $equipo = Equipo::findOrFail($this->equipoFallaId);
        Gate::authorize('reportarFalla', $equipo);
        $fallaService->reportarFalla($equipo, Auth::user(), $this->descripcionFalla);

        $this->mostrarModalFalla = false;
        session()->flash('mensaje', 'Falla reportada con éxito. El equipo ha cambiado preventivamente a estado En Mantenimiento.');
    }

    public function abrirHojaVida(int $equipoId): void
    {
        $this->equipoHojaVidaId = $equipoId;
        $this->mostrarModalHojaVida = true;
    }

    public function equipoHojaVida(): ?Equipo
    {
        if (!$this->equipoHojaVidaId) {
            return null;
        }

        return Equipo::with([
            'ubicacion.carrera',
            'categoria',
            'documentos',
            'mantenimientos' => function ($q) {
                $q->with(['proveedor', 'documentos'])->orderByDesc('fecha_programada');
            },
        ])->find($this->equipoHojaVidaId);
    }
}; ?>

<div class="py-6">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
        <!-- Encabezado con Identidad INACAP -->
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 bg-white p-6 rounded-lg shadow-sm border border-gray-100">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Catálogo de Equipos y Fichas Técnicas</h1>
                <p class="text-sm text-gray-500 mt-1">Gestión de activos agrupados por categorías especializadas, ciclo de vida institucional y hoja de vida técnica.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <x-intercambio-botones modulo="equipos" :filtros="['q' => $buscar, 'categoria_id' => $filtroCategoriaId, 'subcategoria_id' => $filtroSubcategoriaId, 'estado' => $filtroEstado, 'ubicacion_id' => $filtroUbicacionId]" />
                @if(Auth::user()->rol !== 'docente')
                    <button wire:click="abrirModalCrear" class="inline-flex items-center px-4 py-2 bg-red-700 hover:bg-red-800 text-white font-medium text-sm rounded-md shadow-sm transition">
                        <svg class="w-5 h-5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                        Nuevo Equipo
                    </button>
                @endif
            </div>
        </div>

        @if(session()->has('mensaje'))
            <div class="p-4 bg-green-50 border-l-4 border-green-600 text-green-800 text-sm rounded-r-md">
                {{ session('mensaje') }}
            </div>
        @endif

        <!-- Filtros y Búsqueda Global -->
        <div class="bg-white p-4 rounded-lg shadow-sm border border-gray-100 space-y-4">
            <div class="grid grid-cols-1 md:grid-cols-5 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Buscar</label>
                    <input wire:model.live.debounce.300ms="buscar" type="text" placeholder="Buscar categoría, equipo o serie..." class="w-full text-sm rounded-md border-gray-300 shadow-sm focus:border-red-500 focus:ring-red-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Categoría</label>
                    <select wire:model.live="filtroCategoriaId" class="w-full text-sm rounded-md border-gray-300 shadow-sm focus:border-red-500 focus:ring-red-500">
                        <option value="">Todas las categorías</option>
                        @foreach($this->categorias() as $c)
                            <option value="{{ $c->id }}">{{ $c->nombre }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Subcategoría</label>
                    <select wire:model.live="filtroSubcategoriaId" class="w-full text-sm rounded-md border-gray-300 shadow-sm focus:border-red-500 focus:ring-red-500">
                        <option value="">Todas las subcategorías</option>
                        @foreach($this->subcategoriasFiltro() as $sub)
                            <option value="{{ $sub->id }}">{{ $sub->nombre }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Estado</label>
                    <select wire:model.live="filtroEstado" class="w-full text-sm rounded-md border-gray-300 shadow-sm focus:border-red-500 focus:ring-red-500">
                        <option value="">Todos los estados</option>
                        <option value="disponible">Disponible</option>
                        <option value="en_mantenimiento">En Mantenimiento</option>
                        <option value="prestado">Prestado</option>
                        <option value="no_disponible">No Disponible</option>
                        <option value="pendiente_resolucion">Pendiente Resolución</option>
                        <option value="dado_de_baja">Dado de Baja</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Laboratorio / Pañol</label>
                    <select wire:model.live="filtroUbicacionId" class="w-full text-sm rounded-md border-gray-300 shadow-sm focus:border-red-500 focus:ring-red-500">
                        <option value="">Todas las ubicaciones</option>
                        @foreach($this->ubicaciones() as $ub)
                            <option value="{{ $ub->id }}">{{ $ub->nombre }} ({{ $ub->carrera?->codigo }})</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <!-- Botones de Acción Rápida para Acordeones -->
            <div class="flex items-center justify-between pt-2 border-t border-gray-100 text-xs text-gray-500">
                <div>
                    Mostrando equipos clasificados en las 6 áreas tecnológicas de pañol.
                </div>
                <div class="flex items-center space-x-3">
                    <button wire:click="expandirTodas" class="text-red-700 hover:text-red-900 font-medium transition">
                        Expandir todas
                    </button>
                    <span>|</span>
                    <button wire:click="colapsarTodas" class="text-gray-600 hover:text-gray-900 font-medium transition">
                        Colapsar todas
                    </button>
                </div>
            </div>
        </div>

        <!-- Lista de Acordeones por Categoría -->
        <div class="space-y-4 max-h-[65vh] overflow-x-auto overflow-y-auto overscroll-contain p-1" tabindex="0" role="region" aria-label="Listado de equipos por categoría">
            @php $grupos = $this->gruposCategorias(); @endphp

            @forelse($grupos as $grupo)
                @php
                    $cat = $grupo['categoria'];
                    $equipos = $grupo['equipos'];
                    $abierto = in_array($cat->id, $this->categoriasAbiertas, true);
                @endphp

                <div wire:key="categoria-card-{{ $cat->id }}" class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden transition-all duration-200">
                    <!-- Cabecera de Acordeón -->
                    <button wire:click="toggleCategoria({{ $cat->id }})" type="button" aria-expanded="{{ $abierto ? 'true' : 'false' }}" class="w-full px-5 py-4 flex items-center justify-between bg-white hover:bg-gray-50/80 transition text-left focus:outline-none">
                        <div class="flex items-center space-x-3">
                            <!-- Indicador Chevron rotatorio -->
                            <svg class="w-5 h-5 text-gray-400 transform transition-transform duration-200 {{ $abierto ? 'rotate-90 text-red-700' : '' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                            </svg>

                            <!-- Icono descriptivo de la categoría -->
                            <div class="w-9 h-9 rounded-lg flex items-center justify-center {{ $abierto ? 'bg-red-50 text-red-700' : 'bg-gray-100 text-gray-600' }}">
                                @if($cat->slug === 'computo-movil')
                                    <!-- Laptop -->
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                                @elseif($cat->slug === 'redes-telecomunicaciones')
                                    <!-- Server / Network -->
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 12h14M5 12a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2M5 12a2 2 0 00-2 2v4a2 2 0 002 2h14a2 2 0 002-2v-4a2 2 0 00-2-2m-2-4h.01M17 16h.01"/></svg>
                                @elseif($cat->slug === 'instrumentacion-electronica')
                                    <!-- Activity / Oscilloscope -->
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                                @elseif($cat->slug === 'iot-robotica')
                                    <!-- Chip / Microcontroller -->
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 3v2m6-2v2M9 19v2m6-2v2M3 9h2m-2 6h2m14-6h2m-2 6h2M7 19h10a2 2 0 002-2V7a2 2 0 00-2-2H7a2 2 0 00-2 2v10a2 2 0 002 2zM9 9h6v6H9V9z"/></svg>
                                @elseif($cat->slug === 'impresion-captura')
                                    <!-- Printer / Barcode -->
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4H7v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                                @elseif($cat->slug === 'herramientas-taller')
                                    <!-- Wrench / Tools -->
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 4a2 2 0 114 0v1a1 1 0 001 1h3a1 1 0 011 1v3a1 1 0 01-1 1h-1a2 2 0 100 4h1a1 1 0 011 1v3a1 1 0 01-1 1h-3a1 1 0 01-1-1v-1a2 2 0 10-4 0v1a1 1 0 01-1 1H7a1 1 0 01-1-1v-3a1 1 0 00-1-1H4a2 2 0 110-4h1a1 1 0 001-1V7a1 1 0 011-1h3a1 1 0 001-1V4z"/></svg>
                                @else
                                    <!-- Video Camera / VR -->
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                                @endif
                            </div>

                            <div>
                                <h3 class="text-base font-semibold text-gray-900">{{ $cat->nombre }}</h3>
                                @if($cat->descripcion)
                                    <p class="text-xs text-gray-500">{{ $cat->descripcion }}</p>
                                @endif
                            </div>
                        </div>

                        <!-- Contador de Disponibilidad -->
                        <div class="flex items-center space-x-3">
                            <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-gray-100 text-gray-700 border border-gray-200">
                                <span class="text-green-700 font-bold mr-1">{{ $grupo['disponibles'] }} disponibles</span> / {{ $grupo['total'] }} total
                            </span>
                        </div>
                    </button>

                    <!-- Tabla de Equipos Expandible -->
                    <div class="border-t border-gray-200 max-h-[50vh] overflow-auto overscroll-contain {{ $abierto ? '' : 'hidden' }}" @if(!$abierto) hidden @endif>
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                                <thead class="sticky top-0 z-10 bg-gray-50 text-gray-600 text-xs uppercase font-semibold">
                                    <tr>
                                        <th class="px-6 py-3 text-left">Código / Barras</th>
                                        <th class="px-6 py-3 text-left">Nombre Estandarizado</th>
                                        <th class="px-6 py-3 text-left">Marca / Modelo</th>
                                        <th class="px-6 py-3 text-left">Estado</th>
                                        <th class="px-6 py-3 text-left">Ubicación</th>
                                        <th class="px-6 py-3 text-right">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200">
                                    @forelse($equipos as $eq)
                                        <tr class="hover:bg-gray-50/75 transition">
                                            <td class="px-6 py-4 whitespace-nowrap font-mono font-medium text-gray-900">
                                                {{ $eq->codigo_barras }}
                                            </td>
                                            <td class="px-6 py-4 font-medium text-gray-900">
                                                <div class="flex items-center gap-3">
                                                    <x-equipo-foto-miniatura :equipo="$eq" tamano="md" />
                                                    <div class="min-w-0">
                                                        <div>{{ $eq->nombre }}</div>
                                                        <div class="text-xs text-gray-500 font-normal">
                                                            S/N: {{ $eq->numero_serie }}
                                                            @if($eq->subcategoria)
                                                                <span class="ml-1.5 inline-flex items-center px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px] font-medium">{{ $eq->subcategoria->nombre }}</span>
                                                            @endif
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-6 py-4 text-gray-600">
                                                {{ $eq->marca }}
                                                <div class="text-xs text-gray-500">{{ $eq->modelo }}</div>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <x-status-badge :estado="$eq->estado" />
                                                @if($eq->reservado_clases)<span class="block mt-1 text-xs font-semibold text-red-700">Exclusivo para clases</span>@endif
                                            </td>
                                            <td class="px-6 py-4 text-gray-600 whitespace-nowrap">
                                                {{ $eq->ubicacion?->nombre }}
                                            </td>
                                            <td class="px-6 py-4 text-right whitespace-nowrap">
                                                <div class="flex flex-col items-end gap-2">
                                                    @can('update', $eq)
                                                        <button type="button" wire:click="abrirModalEditar({{ $eq->id }})" class="text-xs text-red-700 hover:text-red-900 font-medium inline-flex items-center gap-1">
                                                            <svg class="w-4 h-4" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 012.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897L16.862 4.487zM16.862 4.487l2.651 2.651M18 14.25V19.5a2.25 2.25 0 01-2.25 2.25H4.5a2.25 2.25 0 01-2.25-2.25V6.75A2.25 2.25 0 014.5 4.5h5.25"/></svg>
                                                            Editar
                                                        </button>
                                                    @endcan
                                                    @can('update', $eq)<button type="button" wire:click="abrirReserva({{ $eq->id }})" class="text-xs text-red-700 underline">Reserva y uso</button>@endcan
                                                    <button wire:click="abrirHojaVida({{ $eq->id }})" type="button" class="text-xs text-indigo-600 hover:text-indigo-900 font-medium inline-flex items-center">
                                                        <svg class="w-3.5 h-3.5 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                                        Hoja de Vida
                                                    </button>
                                                    @if($eq->estado !== 'dado_de_baja')
                                                        <button wire:click="abrirModalFalla({{ $eq->id }})" type="button" class="text-xs text-orange-600 hover:text-orange-900 font-medium inline-flex items-center">
                                                            <svg class="w-3.5 h-3.5 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                                                            Reportar Falla
                                                        </button>
                                                    @endif
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="6" class="px-6 py-6 text-center text-gray-500 text-sm">
                                                No hay equipos registrados bajo esta categoría que cumplan con los filtros actuales.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                    </div>
                </div>
            @empty
                <div class="bg-white p-8 rounded-lg shadow-sm border border-gray-100 text-center text-gray-500">
                    No se encontraron activos tecnológicos que coincidan con la búsqueda.
                </div>
            @endforelse
        </div>
    </div>

    @if($mostrarModalReserva)
        @php $equipoReserva = $this->equipoReserva(); @endphp
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <form wire:submit="guardarReserva" role="dialog" aria-modal="true" aria-labelledby="titulo-reserva-equipo" class="bg-white w-full max-w-lg p-6 rounded-xl space-y-4 max-h-[90vh] overflow-y-auto">
                <h2 id="titulo-reserva-equipo" class="font-bold text-lg">Reserva y uso — {{ $equipoReserva?->marca }} {{ $equipoReserva?->modelo }}</h2>
                <label class="block text-sm font-medium">Cantidad reservada para clases de este modelo<input wire:model="reservaModelo" type="number" min="0" step="1" class="block mt-1 w-full border-gray-300 rounded-md"></label>
                @error('reservaModelo')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="text-sm text-gray-600">Se aplica a todos los equipos de esta marca y modelo. 0 = sin reserva por cantidad. Los exclusivos disponibles cuentan dentro de la reserva.</p>
                <label class="flex gap-2 text-sm items-start"><input wire:model="exclusivoClases" type="checkbox" class="rounded text-red-700 mt-1"><span>Equipo {{ $equipoReserva?->codigo_barras }} exclusivo para clases<br><span class="text-gray-500">Bloquea préstamos de esta unidad a estudiantes; permite uso por docentes.</span></span></label>
                <div class="flex justify-end gap-3"><button type="button" wire:click="$set('mostrarModalReserva', false)" class="px-4 py-2 text-sm">Cancelar</button><button type="submit" wire:loading.attr="disabled" class="px-4 py-2 bg-red-700 text-white rounded-md text-sm">Guardar</button></div>
            </form>
        </div>
    @endif

    <!-- Modal Registro de Ficha Técnica de Equipo -->
    @if($mostrarModalCrear)
        @php
            $esEdicion = $equipoEditarId !== null;
            $esEscenarioA = !$esEdicion && $familiaSeleccionada !== '' && $familiaSeleccionada !== '__nuevo__';
            $familiasModal = $this->familiasDisponibles();
            $formularioListo = $esEdicion || $tipoRegistro === 'diferente' || $esEscenarioA;
        @endphp
        <div x-data x-trap.inert.noscroll="true" x-on:keydown.escape.window="$wire.cerrarModalEquipo()" class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <div role="dialog" aria-modal="true" aria-labelledby="titulo-ficha-equipo" class="bg-white rounded-lg shadow-xl max-w-2xl w-full p-6 space-y-4 max-h-[90vh] overflow-y-auto">
                <div class="flex justify-between items-center border-b pb-3">
                    <h3 id="titulo-ficha-equipo" class="text-lg font-bold text-gray-900">{{ $esEdicion ? 'Editar Ficha Técnica de Equipo' : 'Registrar Ficha Técnica de Equipo' }}</h3>
                    <button type="button" wire:click="cerrarModalEquipo" aria-label="Cerrar ficha técnica" class="text-gray-400 hover:text-gray-600 text-xl font-bold">&times;</button>
                </div>

                @if($mensajeGuardadoModal)
                    <div class="p-3 bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-medium rounded-md">
                        {{ $mensajeGuardadoModal }}
                    </div>
                @endif

                <div class="space-y-4">
                    @if(!$esEdicion)
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3" role="group" aria-label="Qué desea registrar">
                            <button type="button" wire:click="seleccionarTipoRegistro('igual')" @disabled($familiasModal->isEmpty()) aria-pressed="{{ $tipoRegistro === 'igual' ? 'true' : 'false' }}" class="p-3 rounded-lg border text-left disabled:opacity-50 {{ $tipoRegistro === 'igual' ? 'border-red-600 bg-red-50 text-red-900' : 'border-gray-200 text-gray-700 hover:bg-gray-50' }}">
                                <span class="block text-sm font-semibold">Agregar otro equipo igual</span>
                                <span class="block text-xs mt-1">Reutiliza nombre, marca y modelo de un equipo registrado.</span>
                            </button>
                            <button type="button" wire:click="seleccionarTipoRegistro('diferente')" aria-pressed="{{ $tipoRegistro === 'diferente' ? 'true' : 'false' }}" class="p-3 rounded-lg border text-left {{ $tipoRegistro === 'diferente' ? 'border-red-600 bg-red-50 text-red-900' : 'border-gray-200 text-gray-700 hover:bg-gray-50' }}">
                                <span class="block text-sm font-semibold">Registrar un equipo diferente</span>
                                <span class="block text-xs mt-1">Define su nombre, marca y modelo.</span>
                            </button>
                        </div>
                    @endif
                    <!-- Paso 1: Selección Jerárquica Categoría -> Subcategoría -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Categoría General</label>
                            <select wire:model.live="categoria_id" class="w-full text-sm rounded-md border-gray-300 focus:border-red-500 focus:ring-red-500">
                                @foreach($this->categorias() as $cat)
                                    <option value="{{ $cat->id }}">{{ $cat->nombre }}</option>
                                @endforeach
                            </select>
                            @error('categoria_id') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block text-xs font-semibold text-gray-700 uppercase">Subcategoría</label>
                                @if(!$esEdicion)
                                <span class="text-[11px] font-mono font-semibold text-red-700 bg-red-50 px-1.5 py-0.5 rounded">
                                    Prefijo: {{ $prefijoSubcategoria }}-
                                </span>
                                @endif
                            </div>
                            <select wire:model.live="subcategoria_id" class="w-full text-sm rounded-md border-gray-300 focus:border-red-500 focus:ring-red-500">
                                @foreach($this->subcategoriasFormulario() as $sub)
                                    <option value="{{ $sub->id }}">{{ $sub->nombre }} ({{ $sub->codigo_prefijo }}-)</option>
                                @endforeach
                            </select>
                            @error('subcategoria_id') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    @if(!$esEdicion && $tipoRegistro === 'igual')
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Equipo que quieres repetir</label>
                        <select wire:model.live="familiaSeleccionada" class="w-full text-sm rounded-md border-gray-300 focus:border-red-500 focus:ring-red-500">
                            <option value="">Seleccione un equipo existente</option>
                            @foreach($familiasModal as $fam)
                                <option value="{{ $fam['clave'] }}">{{ $fam['codigo_base'] }} — {{ $fam['nombre'] }} ({{ $fam['marca'] }} / {{ $fam['modelo'] }} · {{ $fam['total_unidades'] }} unid.)</option>
                            @endforeach
                        </select>
                        @error('familiaSeleccionada') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                    </div>
                    @endif

                    <!-- Paso 3: Código de Barras (Escenario A automático vs Escenario B constructor) -->
                    @if($esEdicion)
                        <div class="p-3 bg-slate-50 border border-slate-200 rounded-md">
                            <span class="block text-xs font-semibold text-slate-500">Código de barras de esta unidad</span>
                            <span class="font-mono font-bold text-slate-900">{{ $codigo_barras }}</span>
                            <p class="text-xs text-slate-500 mt-1">El código se conserva al editar la ficha técnica.</p>
                        </div>
                    @elseif($esEscenarioA)
                        <div class="p-3 bg-slate-50 border border-slate-200 rounded-md flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                            <div>
                                <span class="text-[11px] font-semibold uppercase text-slate-500 block">Código de Barras Asignado (Correlativo Automático)</span>
                                <span class="text-sm font-mono font-bold text-slate-900">{{ $codigo_barras }}</span>
                            </div>
                            <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-semibold bg-slate-200 text-slate-700">
                                Datos del equipo seleccionado
                            </span>
                        </div>
                        @error('codigo_barras') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                    @elseif($familiaSeleccionada === '__nuevo__')
                        <div class="p-3 bg-amber-50/60 border border-amber-200 rounded-md space-y-2">
                            <label class="block text-xs font-semibold text-gray-700 uppercase">Código del nuevo tipo de equipo</label>
                            <div class="flex items-center gap-1.5">
                                <span class="px-2.5 py-2 bg-gray-200 border border-gray-300 rounded-l-md text-sm font-mono font-bold text-gray-700 select-none">
                                    {{ $prefijoSubcategoria }}-
                                </span>
                                <input wire:model.live.debounce.250ms="sufijoCodigoNuevo" type="text" placeholder="Ej: SAM-S9" class="flex-1 text-sm rounded-none border-gray-300 font-mono uppercase focus:border-red-500 focus:ring-red-500">
                                <span class="px-2.5 py-2 bg-gray-100 border border-gray-300 rounded-r-md text-sm font-mono font-semibold text-gray-600 select-none">
                                    -{{ str_contains($codigo_barras, '-') ? substr($codigo_barras, strrpos($codigo_barras, '-') + 1) : '01' }}
                                </span>
                            </div>
                            <div class="text-xs text-gray-600">
                                Código final: <span class="font-mono font-bold text-gray-900">{{ $codigo_barras ?: ($prefijoSubcategoria . '-____-01') }}</span>
                            </div>
                            @error('sufijoCodigoNuevo') <span class="text-xs text-red-600 font-medium block">{{ $message }}</span> @enderror
                            @error('codigo_barras') <span class="text-xs text-red-600 font-medium block">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    @if($esEscenarioA)
                        <dl class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-4 bg-gray-50 rounded-lg border border-gray-200 text-sm">
                            <div class="sm:col-span-2"><dt class="text-xs font-semibold text-gray-500 uppercase">Nombre</dt><dd class="font-medium text-gray-900">{{ $nombre }}</dd></div>
                            <div><dt class="text-xs font-semibold text-gray-500 uppercase">Marca</dt><dd>{{ $marca }}</dd></div>
                            <div><dt class="text-xs font-semibold text-gray-500 uppercase">Modelo</dt><dd>{{ $modelo }}</dd></div>
                        </dl>
                        @foreach(['nombre', 'marca', 'modelo'] as $campoBase) @error($campoBase)<p class="text-xs text-red-700">{{ $message }}</p>@enderror @endforeach
                    @elseif($esEdicion || $tipoRegistro === 'diferente')
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Nombre Estandarizado</label>
                        <input wire:model="nombre" type="text" placeholder="Ej: Tablet Samsung Galaxy Tab S9" class="w-full text-sm rounded-md border-gray-300 focus:border-red-500 focus:ring-red-500">
                        <p class="text-xs text-gray-500 mt-1">Debe ser descriptivo. Prohibidas siglas como PC-01, SW-L2.</p>
                        @error('nombre') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Marca</label>
                            @php $marcasFormulario = $this->marcasDisponibles(); @endphp
                            <select wire:model.live="marca" class="w-full text-sm rounded-md border-gray-300">
                                <option value="">Seleccione una marca</option>
                                @if($esEdicion && $marca !== '' && !$marcasFormulario->contains('nombre', $marca))<option value="{{ $marca }}">{{ $marca }} (actual)</option>@endif
                                @foreach($marcasFormulario as $opcionMarca)<option value="{{ $opcionMarca->nombre }}">{{ $opcionMarca->nombre }}</option>@endforeach
                            </select>
                            @if(!$esEscenarioA)
                                <div class="flex gap-2 mt-2"><input wire:model="nuevaMarca" aria-label="Nueva marca" placeholder="Nueva marca" class="min-w-0 w-full text-sm rounded-md border-gray-300"><button type="button" wire:click="agregarMarca" class="text-xs text-red-700">Agregar</button></div>
                                @error('nuevaMarca') <p class="text-xs text-red-700">{{ $message }}</p> @enderror
                            @endif
                            @error('marca') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Modelo</label>
                            @php $modelosFormulario = $this->modelosDisponibles(); @endphp
                            <select wire:model="modelo" @disabled($marca === '') class="w-full text-sm rounded-md border-gray-300">
                                <option value="">Seleccione un modelo</option>
                                @if($esEdicion && $modelo !== '' && !$modelosFormulario->contains('nombre', $modelo))<option value="{{ $modelo }}">{{ $modelo }} (actual)</option>@endif
                                @foreach($modelosFormulario as $opcionModelo)<option value="{{ $opcionModelo->nombre }}">{{ $opcionModelo->nombre }}</option>@endforeach
                            </select>
                            @if(!$esEscenarioA)
                                <div class="flex gap-2 mt-2"><input wire:model="nuevoModelo" aria-label="Nuevo modelo" placeholder="Nuevo modelo" class="min-w-0 w-full text-sm rounded-md border-gray-300"><button type="button" wire:click="agregarModelo" class="text-xs text-red-700">Agregar</button></div>
                                @error('nuevoModelo') <p class="text-xs text-red-700">{{ $message }}</p> @enderror
                            @endif
                            @error('modelo') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                    </div>
                    @else
                        <p class="text-sm text-gray-500 p-3 bg-gray-50 rounded-md">Selecciona el equipo que quieres repetir para cargar sus datos y registrar la nueva unidad.</p>
                    @endif

                    @if($formularioListo)
                    @error('clave') <p class="text-xs text-red-700">{{ $message }}</p> @enderror
                    <label class="flex items-center gap-2 text-sm"><input wire:model="reservado_clases" type="checkbox" class="rounded border-gray-300 text-red-700">Esta unidad es exclusiva para clases (no prestar a estudiantes)</label>

                    <!-- Datos Individuales de la Unidad Física -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Número de Serie (S/N)</label>
                            <input wire:model="numero_serie" type="text" placeholder="Escanee o escriba S/N único..." class="w-full text-sm rounded-md border-gray-300 font-mono focus:border-red-500 focus:ring-red-500">
                            @error('numero_serie') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Ubicación / Laboratorio</label>
                            <select wire:model="ubicacion_id" class="w-full text-sm rounded-md border-gray-300 focus:border-red-500 focus:ring-red-500">
                                @foreach($this->ubicaciones() as $ub)
                                    <option value="{{ $ub->id }}">{{ $ub->nombre }} ({{ $ub->carrera?->codigo }})</option>
                                @endforeach
                            </select>
                            @error('ubicacion_id') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <div class="space-y-2">
                        <label class="block text-xs font-semibold text-gray-700 uppercase">Fotografía de Referencia del Equipo</label>
                        @php
                            $previewNueva = $this->previewFotografiaUrl();
                            $equipoActual = $esEdicion ? $this->equipoEditando() : null;
                            $familiaActual = $esEscenarioA ? $familiasModal->firstWhere('clave', $this->familiaSeleccionada) : null;
                        @endphp

                        @if($previewNueva)
                            <div class="flex items-center justify-between gap-3 p-3 bg-emerald-50/60 border border-emerald-200 rounded-lg">
                                <div class="flex items-center gap-3 min-w-0">
                                    <img src="{{ $previewNueva }}" alt="Vista previa de fotografía" class="w-16 h-16 rounded-lg object-cover border border-emerald-300 bg-white shrink-0">
                                    <div class="min-w-0">
                                        <p class="text-xs font-semibold text-emerald-900">Vista previa de la nueva fotografía</p>
                                        <p class="text-[11px] text-emerald-700 truncate">{{ method_exists($fotografia, 'getClientOriginalName') ? $fotografia->getClientOriginalName() : 'Imagen seleccionada' }}</p>
                                    </div>
                                </div>
                                <button type="button" wire:click="$set('fotografia', null)" class="text-xs font-medium text-red-700 hover:text-red-900 shrink-0">
                                    Quitar selección
                                </button>
                            </div>
                        @elseif($esEdicion && $equipoActual?->tieneFotografia() && ! $eliminarFotografia)
                            <div class="flex items-center justify-between gap-3 p-3 bg-slate-50 border border-slate-200 rounded-lg">
                                <div class="flex items-center gap-3 min-w-0">
                                    <x-equipo-foto-miniatura :equipo="$equipoActual" tamano="lg" />
                                    <div class="min-w-0">
                                        <p class="text-xs font-semibold text-gray-800">Fotografía actual registrada</p>
                                        <p class="text-[11px] text-gray-500">Haz clic en la miniatura para ampliarla o selecciona un nuevo archivo para reemplazarla.</p>
                                    </div>
                                </div>
                                <button type="button" wire:click="$set('eliminarFotografia', true)" class="text-xs font-medium text-red-700 hover:text-red-900 shrink-0">
                                    Quitar fotografía
                                </button>
                            </div>
                        @elseif($esEdicion && $equipoActual?->tieneFotografia() && $eliminarFotografia)
                            <div class="flex items-center justify-between gap-3 p-3 bg-amber-50 border border-amber-200 rounded-lg text-xs">
                                <span class="text-amber-900 font-medium">La fotografía actual se quitará al guardar los cambios.</span>
                                <button type="button" wire:click="$set('eliminarFotografia', false)" class="font-semibold text-gray-700 hover:text-gray-900 shrink-0">
                                    Conservar actual
                                </button>
                            </div>
                        @elseif($esEscenarioA && ! empty($familiaActual['fotografia_referencia_url']))
                            @php
                                $detalleRef = [
                                    'url' => $familiaActual['fotografia_referencia_url'],
                                    'nombre' => $familiaActual['nombre'],
                                    'subtitulo' => trim(($familiaActual['marca'] ?? '').' '.($familiaActual['modelo'] ?? '')),
                                    'codigo' => $familiaActual['codigo_base'] ?? '',
                                    'serie' => '',
                                ];
                            @endphp
                            <div class="flex items-start gap-3 p-3 bg-slate-50 border border-slate-200 rounded-lg">
                                <button
                                    type="button"
                                    data-foto="{{ json_encode($detalleRef, JSON_THROW_ON_ERROR) }}"
                                    x-on:click.stop.prevent="$dispatch('abrir-visor-foto', JSON.parse($el.dataset.foto))"
                                    title="Ampliar fotografía de referencia del modelo"
                                    class="shrink-0 w-16 h-16 rounded-lg overflow-hidden border border-gray-200 bg-white hover:border-red-500 transition"
                                >
                                    <img src="{{ $familiaActual['fotografia_referencia_url'] }}" alt="Foto de referencia de {{ $familiaActual['nombre'] }}" class="w-full h-full object-cover">
                                </button>
                                <div class="space-y-1.5 min-w-0">
                                    <p class="text-xs font-semibold text-gray-800">Foto de referencia disponible para este modelo</p>
                                    <label class="flex items-center gap-2 text-xs text-gray-700 cursor-pointer">
                                        <input wire:model="heredarFotoReferencia" type="checkbox" class="rounded border-gray-300 text-red-700">
                                        <span>Usar esta fotografía de referencia si no subes otra</span>
                                    </label>
                                </div>
                            </div>
                        @endif

                        <input wire:model="fotografia" type="file" accept="image/jpeg,image/png,image/webp" class="w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-medium file:bg-gray-100 file:text-gray-700 hover:file:bg-gray-200">
                        <div wire:loading wire:target="fotografia" class="text-xs text-gray-500">Cargando vista previa...</div>
                        <p class="text-xs text-gray-500">Formatos permitidos: JPG, PNG o WEBP (máx. 5 MB).</p>
                        @error('fotografia') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                    </div>
                    @endif
                </div>

                <div class="flex flex-wrap justify-end gap-3 border-t pt-4">
                    <button wire:click="cerrarModalEquipo" type="button" class="px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 rounded-md">Cancelar</button>
                    @if($formularioListo && !$esEdicion)
                    <button wire:click="guardarEquipo(true)" wire:loading.attr="disabled" wire:target="guardarEquipo" type="button" class="px-4 py-2 text-sm bg-gray-800 hover:bg-gray-900 text-white font-medium rounded-md shadow-sm transition disabled:opacity-50">
                        Guardar y agregar otro igual
                    </button>
                    @endif
                    @if($formularioListo)
                        <button wire:click="guardarEquipo" wire:loading.attr="disabled" wire:target="guardarEquipo" type="button" class="px-4 py-2 text-sm bg-red-700 hover:bg-red-800 text-white font-medium rounded-md shadow-sm transition disabled:opacity-50">{{ $esEdicion ? 'Guardar cambios' : 'Guardar Equipo' }}</button>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- Modal Reporte de Falla -->
    @if($mostrarModalFalla)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <div class="bg-white rounded-lg shadow-xl max-w-lg w-full p-6 space-y-4">
                <div class="flex justify-between items-center border-b pb-3">
                    <h3 class="text-lg font-bold text-gray-900">Reportar Falla o Anomalía Técnica</h3>
                    <button wire:click="$set('mostrarModalFalla', false)" class="text-gray-400 hover:text-gray-600 text-xl font-bold">&times;</button>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Descripción del Desperfecto</label>
                    <textarea wire:model="descripcionFalla" rows="4" placeholder="Describa con precisión los síntomas, errores o daños observados..." class="w-full text-sm rounded-md border-gray-300 focus:border-red-500 focus:ring-red-500"></textarea>
                    @error('descripcionFalla') <span class="text-xs text-red-600 font-medium">{{ $message }}</span> @enderror
                </div>

                <div class="p-3 bg-yellow-50 rounded text-xs text-yellow-800">
                    Al confirmar, el activo pasará automáticamente a estado <strong>En Mantenimiento</strong> y no podrá ser despachado a nuevos préstamos hasta su revisión técnica.
                </div>

                <div class="flex justify-end gap-3 border-t pt-4">
                    <button wire:click="$set('mostrarModalFalla', false)" type="button" class="px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 rounded-md">Cancelar</button>
                    <button wire:click="registrarFalla" type="button" class="px-4 py-2 text-sm bg-orange-600 hover:bg-orange-700 text-white font-medium rounded-md shadow-sm transition">Confirmar Reporte</button>
                </div>
            </div>
        </div>
    @endif

    <!-- Modal Hoja de Vida de Mantenimiento (Coincidente con Mockup 3) -->
    @if($mostrarModalHojaVida)
        @php
            $eqHv = $this->equipoHojaVida();
            $mantenimientos = $eqHv?->mantenimientos ?? collect();
            $totalMants = $mantenimientos->count();
            $ultimoPrev = $mantenimientos->where('tipo', 'preventivo')->whereNotNull('fecha_realizada')->sortByDesc('fecha_realizada')->first();
            $proximoProg = $mantenimientos->where('estado', 'programado')->where('fecha_programada', '>=', now()->toDateString())->sortBy('fecha_programada')->first();
        @endphp

        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
            <div class="bg-white rounded-lg shadow-xl max-w-4xl w-full p-6 space-y-6 max-h-[90vh] overflow-y-auto">
                <!-- Cabecera de la Hoja de Vida -->
                <div class="flex justify-between items-start gap-4 border-b pb-4">
                    <div class="flex items-start gap-4 min-w-0">
                        @if($eqHv)
                            <div class="mt-1 shrink-0">
                                <x-equipo-foto-miniatura :equipo="$eqHv" tamano="lg" />
                            </div>
                        @endif
                        <div class="min-w-0">
                            <div class="text-xs uppercase font-semibold text-gray-500 tracking-wider">Hoja de Vida de Mantenimiento</div>
                            <h2 class="text-2xl font-bold text-gray-900 mt-0.5">{{ $eqHv?->nombre ?? 'Activo Tecnológico' }}</h2>
                            <div class="flex flex-wrap items-center gap-x-6 gap-y-2 mt-2 text-xs text-gray-600">
                                <div>
                                    <span class="font-semibold text-gray-500">Código:</span>
                                    <span class="font-mono font-medium text-gray-900 ml-1">{{ $eqHv?->codigo_barras }}</span>
                                </div>
                                <div>
                                    <span class="font-semibold text-gray-500">Serie:</span>
                                    <span class="text-gray-900 ml-1">{{ $eqHv?->numero_serie }}</span>
                                </div>
                                <div>
                                    <span class="font-semibold text-gray-500">Ubicación:</span>
                                    <span class="text-gray-900 ml-1">{{ $eqHv?->ubicacion?->nombre }}</span>
                                </div>
                                <div>
                                    <span class="font-semibold text-gray-500">Categoría:</span>
                                    <span class="text-gray-900 ml-1">{{ $eqHv?->categoria?->nombre ?? 'General' }}</span>
                                </div>
                                <div>
                                    <span class="font-semibold text-gray-500">Criticidad:</span>
                                    @if($eqHv?->criticidad === 'alta')
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-red-100 text-red-800 ml-1">Alta</span>
                                    @elseif($eqHv?->criticidad === 'media')
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-yellow-100 text-yellow-800 ml-1">Media</span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-blue-100 text-blue-800 ml-1">Baja</span>
                                    @endif
                                </div>
                                <div class="flex items-center">
                                    <span class="font-semibold text-gray-500 mr-1.5">Estado:</span>
                                    <x-status-badge :estado="$eqHv?->estado" />
                                </div>
                            </div>
                        </div>
                    </div>
                    <button wire:click="$set('mostrarModalHojaVida', false)" class="text-gray-400 hover:text-gray-600 text-2xl font-bold leading-none p-1">&times;</button>
                </div>

                <!-- Tarjetas KPI de Resumen -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="p-4 bg-gray-50 rounded-lg border border-gray-200">
                        <div class="text-xs font-semibold text-gray-500 uppercase">Total Mantenimientos</div>
                        <div class="text-3xl font-extrabold text-gray-900 mt-2">{{ $totalMants }}</div>
                        <div class="text-xs text-gray-500 mt-1">Intervenciones registradas</div>
                    </div>
                    <div class="p-4 bg-gray-50 rounded-lg border border-gray-200">
                        <div class="text-xs font-semibold text-gray-500 uppercase">Último Preventivo</div>
                        <div class="text-xl font-bold text-gray-900 mt-2">
                            {{ $ultimoPrev?->fecha_realizada ? $ultimoPrev->fecha_realizada->translatedFormat('d M Y') : 'Sin registros previos' }}
                        </div>
                        <div class="text-xs text-gray-500 mt-1">
                            {{ $ultimoPrev ? ($ultimoPrev->subtipo ?? 'Preventivo') : 'A la espera de plan' }}
                        </div>
                    </div>
                    <div class="p-4 bg-gray-50 rounded-lg border border-gray-200">
                        <div class="text-xs font-semibold text-gray-500 uppercase">Próximo Programado</div>
                        <div class="text-xl font-bold text-indigo-700 mt-2">
                            {{ $proximoProg?->fecha_programada ? $proximoProg->fecha_programada->translatedFormat('d M Y') : 'No programado' }}
                        </div>
                        <div class="text-xs text-gray-500 mt-1">
                            {{ $proximoProg ? 'Según matriz técnica semestral' : 'Sin fecha asignada' }}
                        </div>
                    </div>
                </div>

                <!-- Historial Cronológico de Intervenciones y Fallas -->
                <div class="space-y-3">
                    <h3 class="text-base font-bold text-gray-900">Historial de Intervenciones y Fallas</h3>
                    <div class="border border-gray-200 rounded-lg overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-sm">
                                <thead class="bg-gray-50 text-gray-600 text-xs uppercase font-semibold">
                                    <tr>
                                        <th class="px-5 py-3 text-left">Fecha</th>
                                        <th class="px-5 py-3 text-left">Tipo</th>
                                        <th class="px-5 py-3 text-left">Descripción del Trabajo</th>
                                        <th class="px-5 py-3 text-left">Técnico / Responsable</th>
                                        <th class="px-5 py-3 text-left">Estado Final</th>
                                        <th class="px-5 py-3 text-center">Evidencia / Acta</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 bg-white">
                                    @forelse($mantenimientos as $mant)
                                        <tr class="hover:bg-gray-50 transition">
                                            <td class="px-5 py-3.5 whitespace-nowrap text-gray-900 font-medium">
                                                {{ ($mant->fecha_realizada ?? $mant->fecha_programada)?->translatedFormat('d M Y') }}
                                            </td>
                                            <td class="px-5 py-3.5 whitespace-nowrap">
                                                @if($mant->tipo === 'preventivo')
                                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-blue-100 text-blue-800">
                                                        Preventivo
                                                    </span>
                                                @else
                                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-amber-100 text-amber-800">
                                                        Correctivo
                                                    </span>
                                                @endif
                                            </td>
                                            <td class="px-5 py-3.5 text-gray-800 max-w-xs">
                                                <div class="font-medium">
                                                    {{ App\Models\Mantenimiento::SUBTIPOS[$mant->subtipo]['nombre'] ?? ($mant->subtipo ?? 'Mantenimiento General') }}
                                                </div>
                                                @if($mant->observaciones)
                                                    <div class="text-xs text-gray-500 mt-0.5 line-clamp-2">{{ $mant->observaciones }}</div>
                                                @endif
                                            </td>
                                            <td class="px-5 py-3.5 whitespace-nowrap text-gray-600">
                                                {{ $mant->proveedor?->razon_social ?? 'Personal Técnico Pañol' }}
                                            </td>
                                            <td class="px-5 py-3.5 whitespace-nowrap">
                                                @if($mant->estado === 'realizado')
                                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-green-100 text-green-800">Exitoso</span>
                                                @elseif($mant->estado === 'programado')
                                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-blue-100 text-blue-800">Programado</span>
                                                @elseif($mant->estado === 'en_proceso')
                                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-yellow-100 text-yellow-800">En Proceso</span>
                                                @else
                                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-gray-100 text-gray-800">{{ ucfirst($mant->estado) }}</span>
                                                @endif
                                            </td>
                                            <td class="px-5 py-3.5 whitespace-nowrap text-center">
                                                @if($mant->documentos && $mant->documentos->isNotEmpty())
                                                    @php $doc = $mant->documentos->first(); @endphp
                                                    <a href="{{ $doc->url() }}" target="_blank" download class="inline-flex items-center p-1.5 text-gray-600 hover:text-red-700 rounded hover:bg-gray-100 transition" title="Descargar Acta">
                                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                                    </a>
                                                @else
                                                    <span class="text-xs text-gray-400" title="Sin acta digitalizada">-</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="6" class="px-5 py-6 text-center text-gray-500 text-xs">
                                                No existen registros de mantenimiento o fallas previas para este equipo.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="flex justify-end border-t pt-4">
                    <button wire:click="$set('mostrarModalHojaVida', false)" type="button" class="px-4 py-2 text-sm bg-gray-100 hover:bg-gray-200 text-gray-700 font-medium rounded-md transition">
                        Cerrar
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
