<?php

use App\Exceptions\DocumentoDuplicadoException;
use App\Exceptions\SaldoInsuficienteException;
use App\Models\Adjudicacion;
use App\Models\Carrera;
use App\Models\Compra;
use App\Models\Insumo;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\Categoria;
use App\Models\Subcategoria;
use App\Models\ModeloEquipo;
use App\Models\Ubicacion;
use App\Models\UnidadMedida;
use App\Services\CompraService;
use App\Services\FormatoHelper;
use App\Services\OcrService;
use App\Services\PresupuestoService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.app')] class extends Component
{
    use WithFileUploads;

    // Filtros
    public ?int $filtroCarreraId = null;

    // Estado del asistente de Recepción e Ingreso Documental (Proceso 2)
    public bool $mostrarModalIngreso = false;
    public int $pasoActual = 1; // 1: Carga y OCR, 2: Revisión Humana y Asociación, 3: Confirmación

    // Modal Ver Detalle de Factura / Compra e Ítems Ingresados
    public bool $mostrarModalDetalle = false;
    public ?int $compraDetalleId = null;

    // Archivo y Extracción
    public $archivoDocumento = null;
    public bool $procesandoOcr = false;
    public ?string $ocrMensaje = null;
    public ?float $ocrConfianza = null;
    public array $ocrAdvertencias = [];
    public array $proveedorDetectado = [];
    public ?string $monto_total_documento = null;
    #[Locked]
    public ?int $adjudicacion_id = null;
    #[Locked]
    public ?string $claveIngreso = null;
    public bool $mostrarModalRecepcion = false;
    #[Locked]
    public ?int $compraRecepcionId = null;
    #[Locked]
    public ?string $claveRecepcion = null;
    public array $recepcionLineas = [];

    // Datos del formulario de revisión (CP-08 y CP-09)
    public ?int $proveedor_id = null;
    public ?int $carrera_id = null;
    public string $numero_documento = '';
    public string $fecha = '';
    public string $tipo_documento = 'factura';

    // Líneas de ítems extraídas o digitadas manualmente (CP-08 / CP-09)
    public array $items = [];

    public function mount(?int $adjudicacion_id = null): void
    {
        Gate::authorize('viewAny', Compra::class);
        $this->fecha = date('Y-m-d');
        $primeraCarrera = Carrera::where('activa', true)->first();
        if ($primeraCarrera) {
            $this->carrera_id = $primeraCarrera->id;
        }

        $adjudicacionParam = $adjudicacion_id ?? request()->query('adjudicacion_id');
        if ($adjudicacionParam) {
            $adjudicacion = Adjudicacion::with([
                'cotizacion.solicitudCotizacion.mantenimientos.equipo',
                'cotizacion.proveedor',
                'compra',
            ])->find($adjudicacionParam);

            if ($adjudicacion && (! $adjudicacion->compra || $adjudicacion->compra->estado === 'anulada')) {
                $cotizacion = $adjudicacion->cotizacion;
                $solicitud = $cotizacion->solicitudCotizacion;
                $this->adjudicacion_id = $adjudicacion->id;
                $this->proveedor_id = $cotizacion->proveedor_id;
                $this->carrera_id = $solicitud->carrera_id;
                $this->claveIngreso = (string) Str::uuid();
                $this->pasoActual = 2;
                $this->mostrarModalIngreso = true;

                $tipoItem = $solicitud->esMantenimiento()
                    ? 'otro'
                    : ($solicitud->tipo === 'equipos' ? 'equipo' : 'insumo');

                $descripcionItem = $solicitud->esMantenimiento()
                    ? 'Servicio de mantenimiento técnico (Solicitud #'.$solicitud->id.')'
                    : \Illuminate\Support\Str::limit($solicitud->descripcion, 120);

                $this->items = [array_merge($this->nuevaLinea(), [
                    'tipo_item' => $tipoItem,
                    'descripcion' => $descripcionItem,
                    'cantidad' => 1,
                    'costo_unitario' => (int) round((float) $cotizacion->monto_total),
                    'impuesto' => 0,
                ])];
            }
        }
    }

    public function compras(CompraService $service)
    {
        return $service->listarCompras($this->filtroCarreraId);
    }

    public function verDetalle(int $compraId): void
    {
        $compra = Compra::findOrFail($compraId);
        Gate::authorize('view', $compra);

        $this->compraDetalleId = $compraId;
        $this->mostrarModalDetalle = true;
    }

    public function cerrarModalDetalle(): void
    {
        $this->mostrarModalDetalle = false;
        $this->compraDetalleId = null;
    }

    public function abrirModalIngreso(): void
    {
        Gate::authorize('create', Compra::class);
        $this->reset(['archivoDocumento', 'ocrMensaje', 'ocrConfianza', 'numero_documento', 'items', 'ocrAdvertencias', 'proveedorDetectado', 'monto_total_documento', 'proveedor_id', 'adjudicacion_id']);
        $this->resetValidation();
        $this->claveIngreso = (string) Str::uuid();
        $this->pasoActual = 1;
        $this->fecha = date('Y-m-d');
        $this->items = [$this->nuevaLinea()];
        $this->mostrarModalIngreso = true;
    }

    /**
     * Procesa la extracción OCR del documento cargado sin modificar existencias ni presupuesto (CP-08).
     */
    public function procesarOcr(OcrService $ocrService): void
    {
        Gate::authorize('create', Compra::class);

        $this->validate([
            'archivoDocumento' => 'required|file|mimes:pdf,jpg,jpeg,png,txt|max:10240',
        ], [
            'archivoDocumento.required' => 'Seleccione un archivo de factura u orden de compra.',
            'archivoDocumento.file' => 'El elemento cargado debe ser un archivo válido.',
            'archivoDocumento.mimes' => 'El archivo debe tener formato PDF, JPG, PNG o TXT.',
            'archivoDocumento.max' => 'El archivo no debe exceder 10 MB de tamaño.',
        ]);

        $this->procesandoOcr = true;

        try {
            // Verificar duplicidad previa por hash SHA-256 (CP-10)
            $hash = $ocrService->calcularHash($this->archivoDocumento);
            $ocrService->validarNoDuplicado($hash);

            $resultado = $ocrService->extraerDatos($this->archivoDocumento);
            $this->ocrAdvertencias = $resultado['advertencias'] ?? [];
            $this->proveedorDetectado = ['nombre' => $resultado['proveedor_nombre'] ?? '', 'rut' => $resultado['proveedor_rut'] ?? ''];

            if ($resultado['ocr_exitoso']) {
                $this->ocrConfianza = $resultado['confianza'];
                $this->numero_documento = $resultado['numero_documento'] ?? '';
                $this->fecha = $resultado['fecha'] ?? date('Y-m-d');
                $this->monto_total_documento = $resultado['monto_total'] !== null ? (string) (int) round($resultado['monto_total']) : null;

                // Si detectó RUT de proveedor, intentar mapear al proveedor existente
                if (! empty($resultado['proveedor_rut'])) {
                    $rut = \App\Services\FormatoHelper::limpiarRut($resultado['proveedor_rut']);
                    $prov = Proveedor::where('activo', true)->get()->first(fn ($p) => \App\Services\FormatoHelper::limpiarRut($p->rut) === $rut);
                    if ($prov) {
                        $this->proveedor_id = $prov->id;
                    }
                }

                // Cargar ítems sugeridos por OCR para revisión humana
                if (! empty($resultado['items'])) {
                    $this->items = [];
                    foreach ($resultado['items'] as $item) {
                        // Buscar si existe un insumo con nombre similar para sugerir vinculación
                        $insumoSugerido = Insumo::where('nombre', 'LIKE', '%' . trim($item['descripcion']) . '%')->first();

                        $tipo = preg_match('/notebook|tablet|computador|osciloscopio|mult[ií]metro|router|switch|impresora/iu', $item['descripcion']) ? 'equipo' : 'insumo';
                        $this->items[] = array_merge($this->nuevaLinea(), [
                            'insumo_id' => $insumoSugerido?->id,
                            'tipo_item' => $tipo,
                            'codigo_proveedor' => $item['codigo_proveedor'] ?? '',
                            'ficha_equipo' => ['nombre' => $item['descripcion'], 'marca_id' => null, 'modelo_equipo_id' => null, 'categoria_id' => null, 'subcategoria_id' => null],
                            'descripcion' => $item['descripcion'],
                            'cantidad' => $item['cantidad'],
                            'costo_unitario' => $item['costo_unitario'],
                            'impuesto' => $item['impuesto'],
                        ]);
                    }
                }

                $this->ocrMensaje = 'Datos sugeridos extraídos del documento. Revise emisor, folio, precios, IVA y productos antes de confirmar.';
                if (! $this->proveedor_id) {
                    $this->ocrAdvertencias[] = 'El proveedor detectado no está seleccionado. Verifique su RUT y regístrelo en Proveedores si aún no existe.';
                }
            } else {
                $this->ocrMensaje = $resultado['error'] ?? 'El documento no pudo ser procesado automáticamente. Digite los campos manualmente.';
            }

            // Avanza a la pantalla obligatoria de revisión del pañolero (CP-08, CP-09)
            $this->pasoActual = 2;
        } catch (DocumentoDuplicadoException $e) {
            $this->addError('archivoDocumento', $e->getMessage());
        } finally {
            $this->procesandoOcr = false;
        }
    }

    public function agregarLinea(): void
    {
        $this->items[] = $this->nuevaLinea();
    }

    public function updatedArchivoDocumento(): void
    {
        $this->reset(['ocrMensaje', 'ocrConfianza', 'ocrAdvertencias', 'proveedorDetectado', 'monto_total_documento', 'proveedor_id', 'numero_documento']);
        $this->items = [$this->nuevaLinea()];
        $this->fecha = now()->toDateString();
        $this->pasoActual = 1;
        $this->resetValidation();
    }

    protected function nuevaLinea(): array
    {
        return [
            'insumo_id' => null,
            'tipo_item' => 'insumo', 'cantidad_recibida' => 0, 'unidades' => [],
            'ficha_equipo' => ['nombre' => '', 'marca_id' => null, 'modelo_equipo_id' => null, 'categoria_id' => null, 'subcategoria_id' => null],
            'ubicacion_id' => Ubicacion::orderBy('id')->value('id'),
            'descripcion' => '',
            'cantidad' => 1,
            'costo_unitario' => 0,
            'descuento_porcentaje' => 0,
            'impuesto' => 0,
        ];
    }

    public function catalogosRecepcion(): array
    {
        $modelos = ModeloEquipo::with('marca')
            ->where('activo', true)
            ->whereHas('marca', fn ($q) => $q->where('activo', true))
            ->orderBy('nombre')
            ->get();
        $marcas = Marca::where('activo', true)
            ->whereHas('modelos', fn ($q) => $q->where('activo', true))
            ->orderBy('nombre')
            ->get();

        return ['modelos' => $modelos, 'marcas' => $marcas, 'categorias' => Categoria::where('activo', true)->orderBy('orden')->get(), 'subcategorias' => Subcategoria::where('activo', true)->orderBy('orden')->get(), 'ubicaciones' => Ubicacion::orderBy('nombre')->get()];
    }

    private function sincronizarFicha(array &$lineas, $valor, string $clave): void
    {
        if (! preg_match('/^(\d+)\.ficha_equipo\.(categoria_id|subcategoria_id|marca_id|modelo_equipo_id)$/', (string) $clave, $m)) {
            return;
        }
        $indice = (int) $m[1];
        if (! isset($lineas[$indice]['ficha_equipo'])) {
            return;
        }
        if ($m[2] === 'categoria_id') {
            $lineas[$indice]['ficha_equipo']['subcategoria_id'] = null;
            $lineas[$indice]['ficha_equipo']['marca_id'] = null;
        }
        if ($m[2] === 'subcategoria_id') {
            $lineas[$indice]['ficha_equipo']['marca_id'] = null;
        }
        if ($m[2] === 'modelo_equipo_id') {
            $modelo = ModeloEquipo::find($valor);
            if ($modelo) {
                if (! empty($modelo->marca_id)) {
                    $lineas[$indice]['ficha_equipo']['marca_id'] = (int) $modelo->marca_id;
                }
                if (! empty($modelo->categoria_id)) {
                    $lineas[$indice]['ficha_equipo']['categoria_id'] = (int) $modelo->categoria_id;
                }
                if (! empty($modelo->subcategoria_id)) {
                    $lineas[$indice]['ficha_equipo']['subcategoria_id'] = (int) $modelo->subcategoria_id;
                }
            }

            return;
        }
        $lineas[$indice]['ficha_equipo']['modelo_equipo_id'] = null;
    }

    public function updatedItems($valor, $clave): void
    {
        $this->sincronizarFicha($this->items, $valor, (string) $clave);
        $this->recalcularIvaPorDescuento((string) $clave);
    }

    private function recalcularIvaPorDescuento(string $clave): void
    {
        if (! preg_match('/^(\d+)\.(cantidad|costo_unitario|descuento_porcentaje)$/', $clave, $coincidencias)) {
            return;
        }

        $indice = (int) $coincidencias[1];
        if (! isset($this->items[$indice])) {
            return;
        }

        $linea = $this->items[$indice];
        if ((float) ($linea['descuento_porcentaje'] ?? 0) <= 0) {
            return;
        }

        $this->items[$indice]['impuesto'] = CompraService::calcularLinea($linea)['impuesto'];
    }

    public function updatedRecepcionLineas($valor, $clave): void
    {
        $this->sincronizarFicha($this->recepcionLineas, $valor, (string) $clave);
    }

    public function prepararUnidades(int $indice, bool $pendientes = false): void
    {
        Gate::authorize('create', Compra::class);
        $campo = $pendientes ? 'recepcionLineas' : 'items';
        abort_unless(isset($this->{$campo}[$indice]), 404);
        $this->validate([$campo.'.'.$indice.'.cantidad_recibida' => 'required|integer|min:0|max:500']);
        $linea = $this->{$campo}[$indice];
        if (empty($linea['ficha_equipo']['nombre'])) {
            $this->{$campo}[$indice]['ficha_equipo']['nombre'] = $linea['descripcion'] ?? '';
        }
        if ((int) $linea['cantidad_recibida'] > (float) ($linea['pendiente'] ?? $linea['cantidad'])) {
            $this->addError('recepcion', 'La cantidad recibida no puede superar lo facturado o pendiente.');
            return;
        }
        $unidades = array_slice($linea['unidades'] ?? [], 0, (int) $linea['cantidad_recibida']);
        while (count($unidades) < (int) $linea['cantidad_recibida']) {
            $unidades[] = ['numero_serie' => '', 'ubicacion_id' => $linea['ubicacion_id'] ?? null, 'reservado_clases' => false];
        }
        $this->{$campo}[$indice]['unidades'] = $unidades;
    }

    public function abrirRecepcion(int $id): void
    {
        $compra = Compra::with('detalles')->findOrFail($id);
        Gate::authorize('update', $compra);
        $this->resetValidation();
        $this->compraRecepcionId = $id;
        $this->claveRecepcion = (string) Str::uuid();
        $this->recepcionLineas = [];
        foreach ($compra->detalles as $detalle) {
            $pendiente = round((float) $detalle->cantidad - (float) $detalle->cantidad_recibida, 2);
            if ($detalle->tipo_item === 'otro' || $pendiente <= 0) {
                continue;
            }
            $ficha = $detalle->ficha_equipo ?? ['nombre' => $detalle->descripcion, 'marca_id' => null, 'modelo_equipo_id' => null, 'categoria_id' => null, 'subcategoria_id' => null];
            if (! empty($ficha['modelo_equipo_id'])) {
                $modelo = ModeloEquipo::find($ficha['modelo_equipo_id']);
                if ($modelo) {
                    $ficha['marca_id'] ??= $modelo->marca_id;
                    $ficha['categoria_id'] ??= $modelo->categoria_id;
                    $ficha['subcategoria_id'] ??= $modelo->subcategoria_id;
                }
            }
            $this->recepcionLineas[] = [
                'detalle_id' => $detalle->id, 'descripcion' => $detalle->descripcion, 'tipo_item' => $detalle->tipo_item,
                'cantidad' => (float) $detalle->cantidad, 'pendiente' => $pendiente, 'cantidad_recibida' => 0,
                'ficha_equipo' => $ficha,
                'ficha_bloqueada' => (float) $detalle->cantidad_recibida > 0, 'unidades' => [], 'ubicacion_id' => Ubicacion::orderBy('id')->value('id'),
            ];
        }
        $this->mostrarModalDetalle = false;
        $this->mostrarModalRecepcion = true;
    }

    public function cerrarRecepcion(): void
    {
        $this->reset(['mostrarModalRecepcion', 'compraRecepcionId', 'claveRecepcion', 'recepcionLineas']);
        $this->resetValidation();
    }

    public function confirmarRecepcion(CompraService $service): void
    {
        $compra = Compra::findOrFail($this->compraRecepcionId);
        Gate::authorize('update', $compra);
        $lineas = [];
        foreach ($this->recepcionLineas as $linea) {
            if ((float) ($linea['cantidad_recibida'] ?? 0) > 0) {
                $lineas[] = ['detalle_id' => $linea['detalle_id'], 'cantidad' => $linea['cantidad_recibida'], 'ficha_equipo' => $linea['ficha_equipo'] ?? [], 'unidades' => $linea['unidades'] ?? []];
            }
        }
        try {
            $service->recibirPendientes($compra, $lineas, Auth::user(), $this->claveRecepcion ?? '');
            $this->cerrarRecepcion();
            session()->flash('mensaje', 'Recepción registrada. Solo se incorporaron las unidades recibidas; el presupuesto no volvió a descontarse.');
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());
        }
    }

    public function eliminarLinea(int $index): void
    {
        unset($this->items[$index]);
        $this->items = array_values($this->items);
    }

    public function calcularTotalPropuesto(): float
    {
        $total = 0.0;
        foreach ($this->items as $item) {
            $totalesLinea = CompraService::calcularLinea($item);
            $total += $totalesLinea['subtotal_neto'] + $totalesLinea['impuesto'];
        }

        return $total;
    }

    /**
     * Confirma la compra tras revisión y corrección humana, ejecutando la transacción atómica (CP-09, CP-15, PI-01).
     */
    public function confirmarIngresoInventario(CompraService $compraService): void
    {
        Gate::authorize('create', Compra::class);

        $this->validate([
            'archivoDocumento' => 'nullable|file|mimes:pdf,jpg,jpeg,png,txt|max:10240',
            'monto_total_documento' => 'nullable|integer|min:0',
            'proveedor_id' => 'required|exists:proveedores,id',
            'carrera_id' => 'required|exists:carreras,id',
            'numero_documento' => 'required|string|max:100',
            'fecha' => 'required|date',
            'items' => 'required|array|min:1',
            'items.*.descripcion' => 'required|string|min:2',
            'items.*.cantidad' => 'required|numeric|min:0.01',
            'items.*.costo_unitario' => 'required|numeric|min:0',
            'items.*.descuento_porcentaje' => 'sometimes|numeric|min:0|max:100',
        ], [
            'proveedor_id.required' => 'Debe seleccionar un proveedor.',
            'proveedor_id.exists' => 'El proveedor seleccionado no es válido.',
            'carrera_id.required' => 'Debe seleccionar una carrera.',
            'carrera_id.exists' => 'La carrera seleccionada no es válida.',
            'numero_documento.required' => 'El número de documento o folio es obligatorio.',
            'fecha.required' => 'La fecha de compra es obligatoria.',
            'items.required' => 'Debe ingresar al menos una línea de compra.',
            'items.min' => 'Debe ingresar al menos una línea de compra.',
            'items.*.descripcion.required' => 'La descripción del ítem es obligatoria.',
            'items.*.descripcion.min' => 'La descripción debe tener al menos 2 caracteres.',
            'items.*.cantidad.required' => 'La cantidad es obligatoria.',
            'items.*.cantidad.min' => 'La cantidad debe ser mayor a 0.',
            'items.*.costo_unitario.required' => 'El costo unitario es obligatorio.',
            'items.*.costo_unitario.min' => 'El costo unitario no puede ser negativo.',
            'items.*.descuento_porcentaje.numeric' => 'El descuento por línea debe ser un porcentaje.',
            'items.*.descuento_porcentaje.min' => 'El descuento por línea no puede ser negativo.',
            'items.*.descuento_porcentaje.max' => 'El descuento por línea no puede superar el 100 %.',
        ]);

        try {
            $itemsNormalizados = [];
            foreach ($this->items as $item) {
                $itemsNormalizados[] = array_merge($item, [
                    'costo_unitario' => (float) \App\Services\FormatoHelper::sanitizarMontoEntero($item['costo_unitario'] ?? 0),
                    'descuento_porcentaje' => (float) ($item['descuento_porcentaje'] ?? 0),
                ]);
            }

            $compra = $compraService->registrarCompraEIngreso(
                [
                    'adjudicacion_id' => $this->adjudicacion_id,
                    'proveedor_id' => (int) $this->proveedor_id,
                    'carrera_id' => (int) $this->carrera_id,
                    'numero_documento' => trim($this->numero_documento),
                    'fecha' => $this->fecha,
                    'tipo_documento' => $this->tipo_documento,
                    'monto_total_documento' => $this->monto_total_documento,
                    'clave_recepcion' => $this->claveIngreso,
                ],
                $itemsNormalizados,
                Auth::user(),
                $this->archivoDocumento
            );

            $this->reset(['mostrarModalIngreso', 'archivoDocumento', 'items', 'numero_documento', 'ocrMensaje', 'ocrConfianza', 'adjudicacion_id']);
            session()->flash('mensaje', $compra->estado === 'pendiente_recepcion' ? 'Factura registrada y presupuesto debitado una sola vez. Las unidades que aún no llegaron quedan pendientes de recepción.' : 'Compra confirmada, presupuesto debitado e inventario actualizado exitosamente.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $campo => $mensajes) {
                $this->addError($campo, $mensajes[0]);
            }
        } catch (SaldoInsuficienteException $e) {
            $this->addError('presupuesto', $e->getMessage());
        } catch (DocumentoDuplicadoException $e) {
            $this->addError('duplicidad', $e->getMessage());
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
                    <h2 class="text-xl font-bold text-gray-800">Ingreso por Factura</h2>
                    <p class="text-sm text-gray-500">Registro de compras, facturas e ingreso de insumos al inventario.</p>
                </div>
                <button
                    wire:click="abrirModalIngreso"
                    class="px-4 py-2 bg-red-700 hover:bg-red-800 text-white font-medium text-sm rounded-md shadow transition"
                >
                    + Registrar
                </button>
            </div>

            <!-- Tabla de Compras Registradas -->
            <div class="overflow-x-auto border border-gray-200 rounded-lg">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-gray-700 uppercase text-xs">
                        <tr>
                            <th class="px-4 py-3 text-left">Folio / N° Documento</th>
                            <th class="px-4 py-3 text-left">Proveedor</th>
                            <th class="px-4 py-3 text-left">Carrera</th>
                            <th class="px-4 py-3 text-left">Fecha</th>
                            <th class="px-4 py-3 text-right">Monto Total</th>
                            <th class="px-4 py-3 text-center">Recepción</th>
                            <th class="px-4 py-3 text-center">Ítems Ingresados</th>
                            <th class="px-4 py-3 text-center">Respaldo Digital</th>
                            <th class="px-4 py-3 text-center">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 bg-white">
                        @forelse($this->compras(app(\App\Services\CompraService::class)) as $c)
                            <tr class="hover:bg-gray-50 transition">
                                <td class="px-4 py-3 font-bold text-gray-900">{{ $c->numero_documento }}</td>
                                <td class="px-4 py-3 text-gray-700">{{ $c->proveedor->razon_social ?? 'Proveedor' }}</td>
                                <td class="px-4 py-3 text-gray-700">{{ $c->carrera->nombre ?? 'Carrera' }}</td>
                                <td class="px-4 py-3 text-gray-600">{{ $c->fecha->format('d/m/Y') }}</td>
                                <td class="px-4 py-3 text-right font-bold text-gray-900">${{ number_format($c->monto_total, 0, ',', '.') }}</td>
                                <td class="px-4 py-3 text-center"><span class="inline-flex px-2 py-1 rounded-full text-xs font-semibold {{ $c->estado === 'pendiente_recepcion' ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700' }}">{{ ['pendiente_recepcion' => 'Con pendientes', 'ingresada_inventario' => 'Completa', 'registrada' => 'Registrada', 'recibida_con_diferencias' => 'Con diferencias', 'anulada' => 'Anulada'][$c->estado] ?? $c->estado }}</span></td>
                                <td class="px-4 py-3 text-center">
                                    <button
                                        type="button"
                                        wire:click="verDetalle({{ $c->id }})"
                                        class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-blue-50 hover:bg-blue-100 text-blue-700 rounded-md text-xs font-semibold border border-blue-200 transition cursor-pointer shadow-xs hover:shadow"
                                        title="Ver ítems ingresados de esta factura"
                                    >
                                        <svg class="w-3.5 h-3.5 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                        </svg>
                                        <span>{{ $c->detalles->count() }} ítem(s)</span>
                                    </button>
                                    @if($c->detalles->isNotEmpty())
                                        <div class="text-[11px] text-gray-500 max-w-[200px] mx-auto truncate mt-1" title="{{ $c->detalles->pluck('descripcion')->join(', ') }}">
                                            {{ $c->detalles->pluck('descripcion')->join(', ') }}
                                        </div>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-center">
                                    @if($c->documentos->isNotEmpty())
                                        <span class="text-xs text-green-700 font-medium" title="Hash: {{ $c->documentos->first()->hash_sha256 }}">
                                            ✓ SHA-256 Verificado
                                        </span>
                                    @else
                                        <span class="text-xs text-gray-400">Sin archivo</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-center whitespace-nowrap">
                                    <div class="flex flex-col items-center gap-2">
                                    <button
                                        type="button"
                                        wire:click="verDetalle({{ $c->id }})"
                                        class="px-2.5 py-1 text-xs font-semibold text-red-700 hover:text-red-900 hover:bg-red-50 rounded border border-red-200 transition inline-flex items-center gap-1 cursor-pointer"
                                        title="Ver detalle completo e ítems"
                                    >
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                        </svg>
                                        Ver ítems
                                    </button>
                                    @if(in_array($c->estado, ['pendiente_recepcion', 'recibida_con_diferencias'], true))
                                        @can('update', $c)<button type="button" wire:click="abrirRecepcion({{ $c->id }})" class="px-2.5 py-1 text-xs font-semibold text-red-700 border border-red-200 rounded">Recibir pendientes</button>@endcan
                                    @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-4 py-8 text-center text-gray-400">No hay compras ingresadas en el inventario.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Modal Ingreso Documental y Revisión Humana (CP-08, CP-09, CP-10) -->
        @if($mostrarModalIngreso)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-gray-900 bg-opacity-50 flex items-center justify-center p-4">
                <div class="bg-white rounded-lg shadow-xl max-w-4xl w-full p-6 space-y-5 max-h-[90vh] overflow-y-auto">
                    <div class="flex justify-between items-center border-b pb-3">
                        <div>
                            <h3 class="text-lg font-bold text-gray-800">
                                @if($pasoActual === 1) Cargar Factura
                                @else Llenado Manual
                                @endif
                            </h3>
                        </div>
                        <button wire:click="$set('mostrarModalIngreso', false)" class="text-gray-400 hover:text-gray-600 text-2xl font-bold">&times;</button>
                    </div>

                    @if ($errors->any())
                        <div class="p-3 bg-red-50 border-l-4 border-red-600 text-red-800 text-xs rounded space-y-1">
                            <div class="font-bold">Por favor corrija los siguientes campos:</div>
                            <ul class="list-disc list-inside">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @error('duplicidad')
                        <div class="p-3 bg-red-100 border-l-4 border-red-600 text-red-800 text-xs rounded">
                            {{ $message }}
                        </div>
                    @enderror
                    @error('presupuesto')
                        <div class="p-3 bg-red-100 border-l-4 border-red-600 text-red-800 text-xs rounded">
                            {{ $message }}
                        </div>
                    @enderror

                    @if($pasoActual === 1)
                        <!-- Paso 1: Carga del Archivo -->
                        <div class="space-y-4">
                            <div class="border-2 border-dashed border-gray-300 rounded-lg p-6 text-center">
                                <label class="cursor-pointer block">
                                    <span class="text-sm font-semibold text-red-700 hover:text-red-800">Seleccionar Factura u Orden de Compra (PDF, PNG, JPG, TXT)</span>
                                    <input type="file" wire:model="archivoDocumento" accept=".pdf,.png,.jpg,.jpeg,.txt" class="hidden" />
                                </label>
                                @if($archivoDocumento)
                                    <p class="text-xs text-green-700 mt-2 font-semibold">Archivo seleccionado: {{ $archivoDocumento->getClientOriginalName() }}</p>
                                @endif
                                <p class="text-[11px] text-gray-400 mt-1">El sistema verifica la huella del documento para prevenir el registro de duplicados.</p>
                                @error('archivoDocumento') <span class="block text-xs text-red-600 mt-1">{{ $message }}</span> @enderror
                            </div>

                            <div class="flex justify-between items-center pt-2">
                                <button
                                    type="button"
                                    wire:click="$set('pasoActual', 2)"
                                    class="text-xs text-gray-600 underline hover:text-gray-900"
                                >
                                    Saltar y digitar manualmente
                                </button>
                                <button
                                    type="button"
                                    wire:click="procesarOcr"
                                    wire:loading.attr="disabled"
                                    class="px-5 py-2 bg-red-700 hover:bg-red-800 disabled:opacity-50 text-white rounded-md text-sm font-semibold transition"
                                >
                                    <span wire:loading.remove wire:target="procesarOcr">Enviar</span>
                                    <span wire:loading wire:target="procesarOcr">Procesando...</span>
                                </button>
                            </div>
                        </div>
                    @else
                        <!-- Paso 2: Llenado Manual y Revisión -->
                        <form wire:submit="confirmarIngresoInventario" class="space-y-4">
                            @if($adjudicacion_id)
                                <div class="p-3 bg-purple-50 border border-purple-200 text-purple-900 text-xs rounded">
                                    <strong>Adjudicación #{{ $adjudicacion_id }} vinculada:</strong> Proveedor, carrera y monto referencial precargados. Puede ajustar el desglose neto/IVA o volver al paso anterior para adjuntar y leer la factura con OCR.
                                </div>
                            @endif
                            @if($ocrMensaje)
                                <div class="p-3 bg-blue-50 border border-blue-200 text-blue-800 text-xs rounded">
                                    <strong>Lectura del documento:</strong> {{ $ocrMensaje }}
                                </div>
                            @endif
                            @foreach($ocrAdvertencias as $advertencia)<p class="p-3 bg-amber-50 border border-amber-200 rounded text-xs text-amber-900">{{ $advertencia }}</p>@endforeach
                            @if(!empty($proveedorDetectado['rut']))<p class="text-sm text-slate-600">Emisor detectado: <strong>{{ $proveedorDetectado['nombre'] }}</strong> · RUT {{ $proveedorDetectado['rut'] }}</p>@endif

                            <div class="grid grid-cols-1 sm:grid-cols-4 gap-3 bg-gray-50 p-3 rounded-lg border">
                                <div>
                                    <label class="block text-[11px] font-bold text-gray-700 uppercase">Proveedor *</label>
                                    <select wire:model="proveedor_id" class="w-full border-gray-300 rounded text-xs p-1.5">
                                        <option value="">Seleccione proveedor...</option>
                                        @foreach(Proveedor::where('activo', true)->orderBy('razon_social')->get() as $p)
                                            <option value="{{ $p->id }}">{{ $p->razon_social }}</option>
                                        @endforeach
                                    </select>
                                    <div class="flex flex-wrap gap-2 mt-1 text-[10px]"><a href="{{ route('admin.proveedores') }}" target="_blank" rel="noopener" class="text-red-700 underline">Registrar proveedor</a><button type="button" wire:click="$refresh" class="text-slate-600 underline">Actualizar lista</button></div>
                                    @error('proveedor_id') <span class="text-[10px] text-red-600">{{ $message }}</span> @enderror
                                </div>
                                <div>
                                    <label class="block text-[11px] font-bold text-gray-700 uppercase">Carrera *</label>
                                    <select wire:model.live="carrera_id" class="w-full border-gray-300 rounded text-xs p-1.5">
                                        @foreach(Carrera::where('activa', true)->get() as $c)
                                            <option value="{{ $c->id }}">{{ $c->nombre }}</option>
                                        @endforeach
                                    </select>
                                    @php
                                        $carreraSeleccionada = $carrera_id ? Carrera::find($carrera_id) : null;
                                        $saldoCarrera = $carreraSeleccionada ? app(\App\Services\PresupuestoService::class)->consultarSaldo($carreraSeleccionada, (int) date('Y', strtotime($fecha ?: 'now'))) : null;
                                    @endphp
                                    @if($saldoCarrera !== null)
                                        <span class="text-[10px] text-emerald-700 font-bold block mt-0.5">
                                            Saldo disponible: ${{ number_format($saldoCarrera, 0, ',', '.') }}
                                        </span>
                                    @endif
                                    @error('carrera_id') <span class="text-[10px] text-red-600">{{ $message }}</span> @enderror
                                </div>
                                <div>
                                    <label class="block text-[11px] font-bold text-gray-700 uppercase">N° Documento / Folio *</label>
                                    <input type="text" wire:model="numero_documento" class="w-full border-gray-300 rounded text-xs p-1.5" placeholder="Ej. F-12894" />
                                    @error('numero_documento') <span class="text-[10px] text-red-600">{{ $message }}</span> @enderror
                                </div>
                                <div>
                                    <label class="block text-[11px] font-bold text-gray-700 uppercase">Fecha Documento *</label>
                                    <input type="date" wire:model="fecha" class="w-full border-gray-300 rounded text-xs p-1.5" />
                                    @error('fecha') <span class="text-[10px] text-red-600">{{ $message }}</span> @enderror
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <label class="text-xs font-semibold text-gray-700">Tipo de documento<select wire:model="tipo_documento" class="block mt-1 w-full text-sm rounded-md border-gray-300"><option value="factura">Factura</option><option value="orden_compra">Orden de compra</option></select></label>
                                <label class="text-xs font-semibold text-gray-700">Total según documento (opcional, CLP)<input wire:model="monto_total_documento" type="number" min="0" step="1" class="block mt-1 w-full text-sm rounded-md border-gray-300"></label>
                            </div>
                            <p class="text-xs text-slate-600">El total según documento es solo una validación: debe coincidir con la suma de líneas, descuentos e IVA. El presupuesto se descontará por el total calculado una sola vez. Indique lo recibido ahora; las unidades restantes quedarán pendientes.</p>
                            @php $catalogos = $this->catalogosRecepcion(); $insumosIngreso = Insumo::orderBy('nombre')->get(); @endphp

                            <!-- Tabla de Líneas de Ítems (CP-09) -->
                            <div class="border rounded-lg overflow-hidden">
                                <div class="bg-gray-100 px-3 py-2 flex justify-between items-center text-xs font-bold text-gray-700 uppercase">
                                    <span>Líneas de Compra / Insumos a Ingresar</span>
                                    <button type="button" wire:click="agregarLinea" class="text-red-700 hover:text-red-900 font-semibold text-xs">+ Agregar Ítem</button>
                                </div>
                                <div class="p-3 space-y-4">
                                    @foreach($items as $i => $item)
                                        @php
                                            $tipoLinea = $item['tipo_item'] ?? (!empty($item['insumo_id']) ? 'insumo' : 'otro');
                                            $porcentajeLinea = (float) ($item['descuento_porcentaje'] ?? 0);
                                            $totalesLinea = CompraService::calcularLinea($item);
                                        @endphp
                                        <div wire:key="compra-item-{{ $i }}" class="space-y-3 border border-slate-200 rounded-lg p-3 bg-slate-50">
                                            <div class="flex justify-between items-center gap-3"><strong class="text-sm">Línea {{ $i + 1 }}{{ !empty($item['codigo_proveedor']) ? ' · Ref. proveedor: '.$item['codigo_proveedor'] : '' }}</strong><button type="button" wire:click="eliminarLinea({{ $i }})" class="text-xs text-red-700 underline">Quitar línea</button></div>
                                            <label class="block text-xs font-semibold">Descripción en factura *<input type="text" wire:model="items.{{ $i }}.descripcion" maxlength="255" class="block mt-1 w-full text-sm border-slate-300 rounded-md"></label>
                                            <div class="grid grid-cols-1 sm:grid-cols-5 gap-3">
                                                <label class="text-xs font-semibold">Tipo de artículo<select wire:model.live="items.{{ $i }}.tipo_item" class="block mt-1 w-full text-sm border-slate-300 rounded-md"><option value="insumo">Insumo</option><option value="equipo">Equipo</option><option value="otro">Otro / sin ingreso de stock</option></select></label>
                                                <label class="text-xs font-semibold">Cantidad facturada *<input type="number" min="{{ $tipoLinea === 'equipo' ? '1' : '0.01' }}" step="{{ $tipoLinea === 'equipo' ? '1' : '0.01' }}" wire:model.live="items.{{ $i }}.cantidad" class="block mt-1 w-full text-sm border-slate-300 rounded-md"></label>
                                                <label class="text-xs font-semibold">Precio unitario (CLP) *<input type="number" min="0" step="1" wire:model.live="items.{{ $i }}.costo_unitario" class="block mt-1 w-full text-sm border-slate-300 rounded-md"></label>
                                                <label class="text-xs font-semibold">Desc. línea %<input type="number" min="0" max="100" step="0.01" wire:model.live="items.{{ $i }}.descuento_porcentaje" class="block mt-1 w-full text-sm border-slate-300 rounded-md"></label>
                                                <label class="text-xs font-semibold">IVA de la línea (CLP)<input type="number" min="0" step="1" wire:model.live="items.{{ $i }}.impuesto" class="block mt-1 w-full text-sm border-slate-300 rounded-md {{ $porcentajeLinea > 0 ? 'bg-slate-100' : '' }}" @if($porcentajeLinea > 0) readonly @endif></label>
                                            </div>
                                            <p class="text-[11px] text-slate-500">Precio neto línea: ${{ number_format($totalesLinea['subtotal_neto'], 0, ',', '.') }} · Descuento línea: ${{ number_format($totalesLinea['descuento_monto'], 0, ',', '.') }} · IVA línea: ${{ number_format($totalesLinea['impuesto'], 0, ',', '.') }} @if($porcentajeLinea > 0)(recalculado al 19%)@else(para cuadrar el IVA del documento)@endif</p>
                                            @if($tipoLinea === 'insumo')
                                                <label class="block text-xs font-semibold">Insumo de inventario<select wire:model="items.{{ $i }}.insumo_id" class="block mt-1 w-full text-sm border-slate-300 rounded-md"><option value="">Seleccionar insumo</option>@foreach($insumosIngreso as $ins)<option value="{{ $ins->id }}">{{ $ins->nombre }} ({{ FormatoHelper::formatearCantidad($ins->stock_actual, UnidadMedida::permiteDecimalesPara($ins->unidad)) }} {{ $ins->unidad }})</option>@endforeach</select></label>
                                            @endif
                                            <x-compra-recepcion-linea :prefijo="'items.'.$i" :linea="$item" :indice="$i" :catalogos="$catalogos" />
                                            @error("items.{$i}.descripcion") <span class="text-[10px] text-red-600 block pl-1">{{ $message }}</span> @enderror
                                            @error("items.{$i}.cantidad") <span class="text-[10px] text-red-600 block pl-1">{{ $message }}</span> @enderror
                                            @error("items.{$i}.costo_unitario") <span class="text-[10px] text-red-600 block pl-1">{{ $message }}</span> @enderror
                                            @error("items.{$i}.descuento_porcentaje") <span class="text-[10px] text-red-600 block pl-1">{{ $message }}</span> @enderror
                                            @error("items.{$i}.impuesto") <span class="text-[10px] text-red-600 block pl-1">{{ $message }}</span> @enderror
                                        </div>
                                    @endforeach
                                </div>
                                <div class="bg-gray-100 px-4 py-2 flex justify-between items-center text-xs font-bold text-gray-800">
                                    <span>Importe Total:</span>
                                    <span class="text-sm text-red-700">${{ number_format($this->calcularTotalPropuesto(), 0, ',', '.') }}</span>
                                </div>
                            </div>

                            <div class="flex justify-between items-center pt-3 border-t">
                                <button type="button" wire:click="$set('pasoActual', 1)" class="px-3 py-1.5 bg-gray-200 hover:bg-gray-300 text-gray-700 text-xs rounded transition">← Volver</button>
                                <button 
                                    type="submit" 
                                    wire:loading.attr="disabled"
                                    class="px-5 py-2 bg-red-700 hover:bg-red-800 disabled:opacity-50 text-white rounded text-sm font-semibold transition"
                                >
                                    <span wire:loading.remove wire:target="confirmarIngresoInventario">Confirmar</span>
                                    <span wire:loading wire:target="confirmarIngresoInventario">Procesando...</span>
                                </button>
                            </div>
                        </form>
                    @endif
                </div>
            </div>
        @endif

        @if($mostrarModalRecepcion)
            @php $catalogos = $this->catalogosRecepcion(); @endphp
            <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4">
                <form wire:submit="confirmarRecepcion" role="dialog" aria-modal="true" aria-labelledby="titulo-recepcion-compra" class="bg-white max-w-4xl w-full p-6 rounded-xl shadow-xl max-h-[90vh] overflow-y-auto space-y-4">
                    <div class="flex justify-between items-center gap-3 border-b pb-3"><h2 id="titulo-recepcion-compra" class="text-lg font-bold">Recibir pendientes de la compra #{{ $compraRecepcionId }}</h2><button type="button" wire:click="cerrarRecepcion" aria-label="Cerrar recepción" class="text-2xl text-slate-500">&times;</button></div>
                    <p class="text-sm text-slate-600">Registre solo los artículos que llegaron en esta entrega. Esta operación no vuelve a descontar presupuesto.</p>
                    @if($errors->any())<ul class="p-3 bg-red-50 text-red-800 rounded-lg text-sm list-disc list-inside">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
                    @forelse($recepcionLineas as $i => $linea)
                        <div wire:key="recepcion-pendiente-{{ $linea['detalle_id'] }}" class="space-y-2 border border-slate-200 rounded-lg p-3"><h3 class="font-semibold">{{ $linea['descripcion'] }}</h3><p class="text-xs text-slate-500">Facturado: {{ (float)$linea['cantidad'] }} · Pendiente: {{ (float)$linea['pendiente'] }}</p><x-compra-recepcion-linea :prefijo="'recepcionLineas.'.$i" :linea="$linea" :indice="$i" :catalogos="$catalogos" :pendientes="true" /></div>
                    @empty<p class="text-sm text-slate-500">No quedan artículos pendientes en esta compra.</p>@endforelse
                    <div class="flex justify-end gap-3 border-t pt-4"><button type="button" wire:click="cerrarRecepcion" class="px-4 py-2 text-sm text-slate-700">Cancelar</button><button type="submit" wire:loading.attr="disabled" class="px-4 py-2 text-sm font-semibold bg-red-700 text-white rounded-md disabled:opacity-50">Confirmar recepción</button></div>
                </form>
            </div>
        @endif

        <!-- Modal Ver Detalle de Factura / Compra e Ítems Ingresados -->
        @if($mostrarModalDetalle && $compraDetalleId)
            @php
                $compraModal = \App\Models\Compra::with(['proveedor', 'carrera', 'detalles.insumo', 'detalles.equipos', 'documentos', 'recepciones.usuario', 'recepciones.detalles.detalleCompra'])->find($compraDetalleId);
            @endphp
            @if($compraModal)
                <div class="fixed inset-0 z-50 overflow-y-auto bg-gray-900 bg-opacity-50 flex items-center justify-center p-4">
                    <div class="bg-white rounded-xl shadow-2xl max-w-4xl w-full overflow-hidden border border-gray-100">
                        <!-- Header -->
                        <div class="bg-gradient-to-r from-gray-800 to-gray-900 px-6 py-4 flex justify-between items-center text-white">
                            <div>
                                <div class="flex items-center gap-3">
                                    <h3 class="text-lg font-bold">Detalle de Factura / Compra</h3>
                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-red-600 text-white">
                                        N° {{ $compraModal->numero_documento }}
                                    </span>
                                </div>
                                <p class="text-xs text-gray-300 mt-0.5">
                                    Registrada el {{ $compraModal->fecha ? $compraModal->fecha->format('d/m/Y') : '-' }} para {{ $compraModal->carrera->nombre ?? 'Carrera' }}
                                </p>
                            </div>
                            <button
                                type="button"
                                wire:click="cerrarModalDetalle"
                                class="text-gray-400 hover:text-white transition p-1 rounded-lg hover:bg-gray-700/50"
                                title="Cerrar modal"
                            >
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>

                        <div class="p-6 space-y-6 max-h-[80vh] overflow-y-auto">
                            <!-- Ficha Informativa de la Factura -->
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 bg-gray-50 p-4 rounded-lg border border-gray-200 text-xs">
                                <div>
                                    <span class="text-gray-500 font-medium block">Proveedor</span>
                                    <span class="text-gray-900 font-bold text-sm block">{{ $compraModal->proveedor->razon_social ?? 'No especificado' }}</span>
                                    <span class="text-gray-500 font-mono text-[11px]">RUT: {{ $compraModal->proveedor->rut ?? 'S/R' }}</span>
                                </div>
                                <div>
                                    <span class="text-gray-500 font-medium block">Carrera / Presupuesto</span>
                                    <span class="text-gray-900 font-bold text-sm block">{{ $compraModal->carrera->nombre ?? 'General' }}</span>
                                    <span class="text-gray-500 text-[11px]">Código: {{ $compraModal->carrera->codigo ?? '-' }}</span>
                                </div>
                                <div>
                                    <span class="text-gray-500 font-medium block">Tipo de Ingreso & Respaldo</span>
                                    @if($compraModal->documentos->isNotEmpty())
                                        <div class="mt-1">
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-xs font-semibold bg-emerald-100 text-emerald-800">
                                                ✓ Respaldo Digital (OCR)
                                            </span>
                                            <span class="block text-[10px] text-gray-500 font-mono truncate mt-0.5" title="{{ $compraModal->documentos->first()->hash_sha256 }}">
                                                Hash: {{ Str::limit($compraModal->documentos->first()->hash_sha256, 18) }}
                                            </span>
                                        </div>
                                    @else
                                        <div class="mt-1">
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-xs font-semibold bg-amber-100 text-amber-800">
                                                Ingreso Manual
                                            </span>
                                            <span class="block text-[11px] text-gray-500 mt-0.5">
                                                Sin archivo digital adjunto
                                            </span>
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <!-- Tabla de Ítems Ingresados -->
                            <div>
                                <div class="flex justify-between items-center mb-2">
                                    <h4 class="text-sm font-bold text-gray-800 flex items-center gap-2">
                                        <span>Ítems Ingresados al Inventario</span>
                                        <span class="px-2 py-0.5 bg-blue-100 text-blue-800 rounded-full text-xs font-semibold">
                                            {{ $compraModal->detalles->count() }} ítem(s)
                                        </span>
                                    </h4>
                                </div>

                                <div class="border border-gray-200 rounded-lg overflow-hidden shadow-xs">
                                    <table class="min-w-full divide-y divide-gray-200 text-xs">
                                        <thead class="bg-gray-100 text-gray-700 font-bold uppercase">
                                            <tr>
                                                <th class="px-3 py-2 text-center w-10">#</th>
                                                <th class="px-3 py-2 text-left">Descripción en Factura</th>
                                                <th class="px-3 py-2 text-left">Insumo en Inventario</th>
                                                <th class="px-3 py-2 text-right">Cantidad</th>
                                                <th class="px-3 py-2 text-right">Costo Unitario</th>
                                                <th class="px-3 py-2 text-right">Subtotal</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-200 bg-white">
                                            @forelse($compraModal->detalles as $index => $det)
                                                @php
                                                    $totalesDetalle = CompraService::calcularLinea([
                                                        'cantidad' => $det->cantidad,
                                                        'costo_unitario' => $det->costo_unitario,
                                                        'impuesto' => $det->impuesto,
                                                        'descuento_porcentaje' => $det->descuento_porcentaje,
                                                    ]);
                                                    $subtotalLinea = $totalesDetalle['subtotal_neto'] + $totalesDetalle['impuesto'];
                                                @endphp
                                                <tr class="hover:bg-gray-50">
                                                    <td class="px-3 py-2.5 text-center text-gray-400 font-medium">{{ $index + 1 }}</td>
                                                    <td class="px-3 py-2.5 text-gray-900 font-medium">
                                                        {{ $det->descripcion }}
                                                        <span class="block mt-1 text-xs text-slate-500">{{ ucfirst($det->tipo_item) }} · Recibido: {{ FormatoHelper::formatearCantidad($det->cantidad_recibida, UnidadMedida::permiteDecimalesPara($det->insumo?->unidad)) }} / {{ FormatoHelper::formatearCantidad($det->cantidad, UnidadMedida::permiteDecimalesPara($det->insumo?->unidad)) }}</span>
                                                    </td>
                                                    <td class="px-3 py-2.5">
                                                        @if($det->insumo)
                                                            <div class="font-semibold text-gray-800">{{ $det->insumo->nombre }}</div>
                                                            <div class="text-[11px] text-gray-500">
                                                                Cód: <span class="font-mono">{{ $det->insumo->codigo_barras ?? 'S/C' }}</span> &bull; Stock: {{ FormatoHelper::formatearCantidad($det->insumo->stock_actual, UnidadMedida::permiteDecimalesPara($det->insumo->unidad)) }} {{ $det->insumo->unidad }}
                                                            </div>
                                                        @elseif($det->tipo_item === 'equipo')
                                                            <div class="space-y-1 text-xs">@forelse($det->equipos as $equipo)<p><span class="font-mono">{{ $equipo->codigo_barras }}</span> · S/N {{ $equipo->numero_serie }}</p>@empty<span class="text-slate-500">Equipos pendientes de recepción</span>@endforelse</div>
                                                        @else
                                                            <span class="text-gray-400 italic">Sin asociar a catálogo</span>
                                                        @endif
                                                    </td>
                                                    <td class="px-3 py-2.5 text-right font-semibold text-gray-800">
                                                        {{ (float)$det->cantidad }} {{ $det->insumo?->unidad ?? 'unid.' }}
                                                    </td>
                                                    <td class="px-3 py-2.5 text-right text-gray-700">
                                                        ${{ number_format($det->costo_unitario, 0, ',', '.') }}
                                                    </td>
                                                    <td class="px-3 py-2.5 text-right font-bold text-gray-900">
                                                        ${{ number_format($subtotalLinea, 0, ',', '.') }}
                                                        @if((float) $det->descuento_porcentaje > 0)
                                                            <span class="block mt-1 text-[11px] font-normal text-red-700">Desc. {{ (float) $det->descuento_porcentaje }}%: -${{ number_format($det->descuento_monto, 0, ',', '.') }}</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="6" class="px-4 py-4 text-center text-gray-400">
                                                        Esta factura no tiene líneas de ítems registradas.
                                                    </td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                        <tfoot class="bg-gray-50 font-bold border-t border-gray-200 text-gray-800">
                                            <tr>
                                                <td colspan="5" class="px-3 py-2.5 text-right uppercase text-[11px] text-gray-600">
                                                    Total Factura:
                                                </td>
                                                <td class="px-3 py-2.5 text-right text-sm text-red-700">
                                                    ${{ number_format($compraModal->monto_total, 0, ',', '.') }}
                                                </td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div class="px-6 pb-4 space-y-2 text-xs">
                            @foreach($compraModal->recepciones as $recepcion)
                                <div class="p-3 bg-slate-50 border border-slate-200 rounded-lg">Recepción #{{ $recepcion->id }} · {{ $recepcion->fecha->format('d/m/Y H:i') }} · {{ $recepcion->usuario?->nombre }}@foreach($recepcion->detalles as $recibido)<p>{{ $recibido->detalleCompra?->descripcion }}: {{ (float)$recibido->cantidad }}</p>@endforeach</div>
                            @endforeach
                            @foreach($compraModal->documentos as $documento)<a href="{{ $documento->url() }}" target="_blank" rel="noopener" class="inline-flex text-red-700 underline">Ver respaldo: {{ $documento->nombre_original }}</a>@endforeach
                        </div>
                        <!-- Footer -->
                        <div class="bg-gray-50 px-6 py-3 border-t flex justify-end">
                            <button
                                type="button"
                                wire:click="cerrarModalDetalle"
                                class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-md text-xs font-semibold transition cursor-pointer"
                            >
                                Cerrar
                            </button>
                        </div>
                    </div>
                </div>
            @endif
        @endif
    </div>
</div>
