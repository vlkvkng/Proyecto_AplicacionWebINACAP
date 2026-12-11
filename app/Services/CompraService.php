<?php

namespace App\Services;

use App\Exceptions\DocumentoDuplicadoException;
use App\Models\Adjudicacion;
use App\Models\Carrera;
use App\Models\Compra;
use App\Models\CompraDetalle;
use App\Models\Documento;
use App\Models\Insumo;
use App\Models\Proveedor;
use App\Models\RecepcionCompra;
use App\Models\User;
use App\Support\ArchivoSeguro;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CompraService
{
    public function __construct(
        protected PresupuestoService $presupuestoService,
        protected OcrService $ocrService,
        protected InventarioService $inventarioService
    ) {}

    /**
     * Calcula subtotal bruto, descuento por línea, neto e IVA aplicable a una línea de compra.
     *
     * @param  array{cantidad?: float|int|string, costo_unitario?: float|int|string, impuesto?: float|int|string, descuento_porcentaje?: float|int|string}  $linea
     * @return array{descuento_porcentaje: float, descuento_monto: float, subtotal_bruto: float, subtotal_neto: float, impuesto: float}
     */
    public static function calcularLinea(array $linea): array
    {
        $subtotalBruto = round((float) ($linea['cantidad'] ?? 0) * (float) ($linea['costo_unitario'] ?? 0), 2);
        $descuentoPorcentaje = (float) ($linea['descuento_porcentaje'] ?? 0);
        $descuentoMonto = round($subtotalBruto * $descuentoPorcentaje / 100, 2);
        $subtotalNeto = round($subtotalBruto - $descuentoMonto, 2);
        $impuesto = $descuentoPorcentaje > 0
            ? (float) round($subtotalNeto * 0.19)
            : (float) ($linea['impuesto'] ?? 0);

        return [
            'descuento_porcentaje' => $descuentoPorcentaje,
            'descuento_monto' => $descuentoMonto,
            'subtotal_bruto' => $subtotalBruto,
            'subtotal_neto' => $subtotalNeto,
            'impuesto' => $impuesto,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $detalles
     * @return array<int, array<string, mixed>>
     */
    protected function normalizarDescuentosLineas(array $detalles): array
    {
        foreach ($detalles as $indice => $linea) {
            $porcentaje = $linea['descuento_porcentaje'] ?? 0;
            if (! is_numeric($porcentaje) || (float) $porcentaje <= 0) {
                continue;
            }

            $detalles[$indice]['impuesto'] = self::calcularLinea($linea)['impuesto'];
        }

        return $detalles;
    }

    /**
     * Confirma una compra e ingresa sus ítems al inventario con descuento presupuestario atómico (CP-09, CP-15, PI-01, PI-04).
     *
     * @param array{
     *     proveedor_id: int,
     *     carrera_id: int,
     *     numero_documento: string,
     *     fecha: string,
     *     adjudicacion_id?: ?int,
     *     tipo_documento?: 'factura'|'orden_compra'
     * } $datosCompra
     * @param array<int, array{
     *     insumo_id?: ?int,
     *     descripcion: string,
     *     cantidad: float,
     *     costo_unitario: float,
     *     impuesto?: float,
     *     descuento_porcentaje?: float
     * }> $detalles
     */
    public function registrarCompraEIngreso(
        array $datosCompra,
        array $detalles,
        User $usuario,
        ?UploadedFile $archivoDocumento = null
    ): Compra {
        $detalles = $this->normalizarDescuentosLineas($detalles);
        $this->validarDatosCompra($datosCompra, $detalles);

        $hashSha256 = null;
        if ($archivoDocumento) {
            ArchivoSeguro::validar(
                $archivoDocumento,
                ['pdf', 'jpg', 'jpeg', 'png', 'txt', 'json'],
                ArchivoSeguro::LIMITE_DOCUMENTOS_KB,
                'archivoDocumento'
            );

            $hashSha256 = $this->ocrService->calcularHash($archivoDocumento);
            // CP-10: Detección preventiva de duplicidad de documentos
            $this->ocrService->validarNoDuplicado(
                $hashSha256,
                $datosCompra['proveedor_id'],
                $datosCompra['numero_documento']
            );
        } else {
            // Verificar también por combinación de proveedor y número de documento
            $this->ocrService->validarNoDuplicado(
                hash('sha256', "prov:{$datosCompra['proveedor_id']}-doc:{$datosCompra['numero_documento']}"),
                $datosCompra['proveedor_id'],
                $datosCompra['numero_documento']
            );
        }

        /** @var Carrera $carrera */
        $carrera = Carrera::findOrFail($datosCompra['carrera_id']);

        $totalesLineas = array_map(fn ($linea) => self::calcularLinea($linea), $detalles);
        $montoNetoLineas = array_sum(array_column($totalesLineas, 'subtotal_neto'));
        $montoIva = array_sum(array_column($totalesLineas, 'impuesto'));
        $descuento = 0;
        $montoNeto = $montoNetoLineas;
        $montoTotal = $montoNeto + $montoIva;
        if ($montoNeto < 0 || $montoTotal <= 0) {
            throw ValidationException::withMessages(['monto_total_documento' => 'El importe final de la compra debe ser positivo.']);
        }
        if (isset($datosCompra['monto_total_documento']) && abs((float) $datosCompra['monto_total_documento'] - $montoTotal) > 0.01) {
            throw ValidationException::withMessages(['monto_total_documento' => 'El importe de las líneas, los descuentos por línea y el IVA no coincide con el total del documento.']);
        }

        // Ejecución transaccional atómica obligatoria (PI-01 y Regla GEMINI)
        $rutaAlmacenada = null;
        $claveDocumento = $hashSha256 ?? hash('sha256', implode('|', [
            $datosCompra['proveedor_id'] ?? '',
            $datosCompra['numero_documento'] ?? '',
            $datosCompra['fecha'] ?? '',
        ]));
        $claveBloqueo = 'compra-documento:'.$claveDocumento;
        try {
            return Cache::lock($claveBloqueo, 60)->block(10, function () use ($datosCompra, $detalles, $totalesLineas, $usuario, $archivoDocumento, $hashSha256, $carrera, $montoTotal, $montoNeto, $montoIva, $descuento, &$rutaAlmacenada) {
                return DB::transaction(function () use ($datosCompra, $detalles, $totalesLineas, $usuario, $archivoDocumento, $hashSha256, $carrera, $montoTotal, $montoNeto, $montoIva, $descuento, &$rutaAlmacenada) {
                    if (! empty($datosCompra['adjudicacion_id'])) {
                        $adjudicacionId = (int) $datosCompra['adjudicacion_id'];
                        Adjudicacion::whereKey($adjudicacionId)->lockForUpdate()->firstOrFail();

                        if (Compra::where('adjudicacion_id', $adjudicacionId)->where('estado', '!=', 'anulada')->exists()) {
                            throw ValidationException::withMessages([
                                'adjudicacion_id' => 'Esta adjudicación ya cuenta con una factura o compra activa registrada.',
                            ]);
                        }
                    }

                    // Paso 1: Descuento presupuestario atómico con bloqueo pesimista lockForUpdate() (CP-15, PI-04)
                    $anio = (int) date('Y', strtotime($datosCompra['fecha']));
                    $movimientoPresupuesto = $this->presupuestoService->descontarPresupuesto(
                        $carrera,
                        $montoTotal,
                        $usuario,
                        null,
                        $anio
                    );

                    // Paso 2: Creación de la cabecera de Compra
                    /** @var Compra $compra */
                    $compra = Compra::create([
                        'adjudicacion_id' => $datosCompra['adjudicacion_id'] ?? null,
                        'proveedor_id' => $datosCompra['proveedor_id'],
                        'carrera_id' => $carrera->id,
                        'numero_documento' => trim($datosCompra['numero_documento']),
                        'fecha' => $datosCompra['fecha'],
                        'monto_total' => $montoTotal,
                        'monto_neto' => $montoNeto, 'monto_iva' => $montoIva, 'descuento' => $descuento,
                        'estado' => 'pendiente_recepcion',
                    ]);

                    // Vincular el movimiento presupuestario a la compra registrada
                    $movimientoPresupuesto->update(['compra_id' => $compra->id]);

                    // Paso 3: Guardar líneas de detalle y actualizar existencias en inventario (CP-09, PI-01)
                    $recepciones = [];
                    $insumos = Insumo::whereIn('id', collect($detalles)->pluck('insumo_id')->filter())
                        ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    foreach ($detalles as $indice => $linea) {
                        $insumoId = $linea['insumo_id'] ?? null;
                        $tipo = $linea['tipo_item'] ?? ($insumoId ? 'insumo' : 'otro');
                        if ($tipo === 'equipo') {
                            $recibida = count($linea['unidades'] ?? []);
                            if (isset($linea['cantidad_recibida']) && (float) $linea['cantidad_recibida'] !== (float) $recibida) {
                                throw ValidationException::withMessages(["items.{$indice}.cantidad_recibida" => 'Complete la serie y ubicación de cada unidad que desea recibir.']);
                            }
                        } else {
                            $recibida = $tipo === 'otro' ? (float) $linea['cantidad'] : (float) ($linea['cantidad_recibida'] ?? $linea['cantidad']);
                        }
                        if ($recibida < 0 || $recibida > (float) $linea['cantidad']) {
                            throw ValidationException::withMessages(["items.{$indice}.cantidad_recibida" => 'La cantidad recibida debe estar entre cero y la cantidad facturada.']);
                        }
                        $cantidad = (float) $linea['cantidad'];
                        if ($tipo === 'insumo') {
                            app(CatalogoService::class)->validarCantidad($insumos->get($insumoId)->unidad, $cantidad, "items.{$indice}.cantidad");
                        }
                        $costoUnitario = (float) $linea['costo_unitario'];
                        $totalLinea = $totalesLineas[$indice];

                        $detalle = CompraDetalle::create([
                            'compra_id' => $compra->id,
                            'insumo_id' => $tipo === 'insumo' ? $insumoId : null,
                            'unidad' => $tipo === 'insumo' ? $insumos->get($insumoId)->unidad : null,
                            'tipo_item' => $tipo, 'cantidad_recibida' => $tipo === 'otro' ? $cantidad : 0,
                            'codigo_proveedor' => trim($linea['codigo_proveedor'] ?? '') ?: null,
                            'ficha_equipo' => $tipo === 'equipo' ? ($linea['ficha_equipo'] ?? []) : null,
                            'descripcion' => trim($linea['descripcion']),
                            'cantidad' => $cantidad,
                            'costo_unitario' => $costoUnitario,
                            'impuesto' => $totalLinea['impuesto'],
                            'descuento_porcentaje' => $totalLinea['descuento_porcentaje'],
                            'descuento_monto' => $totalLinea['descuento_monto'],
                        ]);

                        if ($tipo !== 'otro' && $recibida > 0) {
                            $recepciones[] = ['detalle_id' => $detalle->id, 'cantidad' => $recibida, 'ficha_equipo' => $tipo === 'equipo' ? ($linea['ficha_equipo'] ?? []) : [], 'unidades' => $tipo === 'equipo' ? ($linea['unidades'] ?? []) : []];
                        }
                    }
                    if ($recepciones !== []) {
                        app(RecepcionCompraService::class)->registrar($compra, $recepciones, $usuario, $datosCompra['clave_recepcion'] ?? (string) Str::uuid());
                    } elseif (! $compra->detalles()->where('tipo_item', '!=', 'otro')->exists()) {
                        $compra->update(['estado' => 'ingresada_inventario']);
                    }

                    // Paso 4: Almacenar respaldo digital del documento con su hash SHA-256 (CP-10)
                    if ($archivoDocumento && $hashSha256) {
                        $tipoDoc = $datosCompra['tipo_documento'] ?? 'factura';
                        $rutaAlmacenada = $archivoDocumento->store('documentos/compras', 'local');
                        if (! $rutaAlmacenada) {
                            throw new \RuntimeException('No se pudo guardar el respaldo de la factura.');
                        }

                        Documento::create([
                            'tipo' => $tipoDoc,
                            'ruta' => $rutaAlmacenada,
                            'nombre_original' => ArchivoSeguro::nombreSeguro($archivoDocumento->getClientOriginalName()),
                            'hash_sha256' => $hashSha256,
                            'documentable_type' => Compra::class,
                            'documentable_id' => $compra->id,
                            'subido_por' => $usuario->id,
                            'creado_en' => now(),
                        ]);
                    }

                    return $compra->refresh()->load([
                        'proveedor',
                        'carrera',
                        'detalles.insumo',
                        'movimientosPresupuesto',
                        'movimientosInventario',
                        'documentos',
                        'detalles.equipos', 'recepciones.usuario',
                    ]);
                });
            });
        } catch (Throwable $e) {
            if ($rutaAlmacenada) {
                Storage::disk('local')->delete($rutaAlmacenada);
            }
            if ($e instanceof QueryException) {
                $mensaje = $e->getMessage();
                if (str_contains($mensaje, 'equipos_serie_normalizada_unique')) {
                    throw ValidationException::withMessages(['recepcion' => 'Una de las series ya fue registrada en otra recepción.']);
                }
                if (str_contains($mensaje, 'documentos_hash_sha256_unique') || str_contains($mensaje, 'documentos_compra_hash_unique') || str_contains($mensaje, 'documentos.hash_sha256') || str_contains($mensaje, 'compras_proveedor_id_numero_documento_unique') || str_contains($mensaje, 'compras_folio_normalizado_unique') || str_contains($mensaje, 'compras.proveedor_id, compras.numero_documento')) {
                    throw new DocumentoDuplicadoException('La factura ya fue registrada. Revise el historial antes de volver a ingresar el documento.');
                }
            }
            throw $e;
        }
    }

    public function recibirPendientes(Compra $compra, array $lineas, User $usuario, string $clave): RecepcionCompra
    {
        Gate::forUser($usuario)->authorize('update', $compra);

        return app(RecepcionCompraService::class)->registrar($compra, $lineas, $usuario, $clave);
    }

    /**
     * Lista compras registradas con filtros.
     */
    public function listarCompras(?int $carreraId = null): Collection
    {
        $query = Compra::with(['proveedor', 'carrera', 'detalles.insumo', 'detalles.equipos', 'documentos'])
            ->latest('fecha')
            ->orderByDesc('id');

        if ($carreraId) {
            $query->where('carrera_id', $carreraId);
        }

        return $query->get();
    }

    /**
     * Valida los datos requeridos para la cabecera e ítems de compra.
     *
     * @param  array<string, mixed>  $datosCompra
     * @param  array<int, mixed>  $detalles
     */
    protected function validarDatosCompra(array $datosCompra, array $detalles): void
    {
        Validator::make($datosCompra, ['fecha' => 'required|date_format:Y-m-d', 'numero_documento' => 'required|string|max:255', 'monto_total_documento' => 'nullable|integer|min:0', 'tipo_documento' => 'sometimes|in:factura,orden_compra'])->validate();
        Validator::make(['items' => $detalles], [
            'items' => 'required|array|min:1|max:100', 'items.*.descripcion' => 'required|string|max:255',
            'items.*.cantidad' => 'required|numeric|min:0.01|max:99999999.99', 'items.*.costo_unitario' => 'required|numeric|min:0|max:999999999999',
            'items.*.impuesto' => 'sometimes|numeric|min:0|max:999999999999', 'items.*.descuento_porcentaje' => 'sometimes|numeric|min:0|max:100', 'items.*.tipo_item' => 'sometimes|in:insumo,equipo,otro',
            'items.*.cantidad_recibida' => 'nullable|numeric|min:0', 'items.*.unidades' => 'sometimes|array|max:500',
        ])->validate();
        $errores = [];

        if (! empty($datosCompra['adjudicacion_id'])) {
            $adjudicacionId = (int) $datosCompra['adjudicacion_id'];
            if (! Adjudicacion::whereKey($adjudicacionId)->exists()) {
                $errores['adjudicacion_id'] = 'La adjudicación referenciada no existe.';
            } elseif (Compra::where('adjudicacion_id', $adjudicacionId)->where('estado', '!=', 'anulada')->exists()) {
                $errores['adjudicacion_id'] = 'Esta adjudicación ya cuenta con una factura o compra activa registrada.';
            }
        }

        if (empty($datosCompra['proveedor_id']) || ! Proveedor::where('id', $datosCompra['proveedor_id'])->exists()) {
            $errores['proveedor_id'] = 'El proveedor es obligatorio y debe existir registrado en el sistema.';
        }

        if (empty($datosCompra['carrera_id']) || ! Carrera::where('id', $datosCompra['carrera_id'])->exists()) {
            $errores['carrera_id'] = 'La carrera asignada es obligatoria y debe existir.';
        }

        if (empty($datosCompra['numero_documento']) || trim($datosCompra['numero_documento']) === '') {
            $errores['numero_documento'] = 'El número o folio del documento de compra es obligatorio.';
        }

        if (empty($datosCompra['fecha'])) {
            $errores['fecha'] = 'La fecha de la compra es obligatoria.';
        }

        if (empty($detalles)) {
            $errores['detalles'] = 'La compra debe contener al menos una línea de ítem o insumo recibido.';
        }

        foreach ($detalles as $i => $item) {
            foreach (['costo_unitario', 'impuesto'] as $campoMonto) {
                $valor = (float) ($item[$campoMonto] ?? 0);
                if ($valor !== round($valor)) {
                    $errores["items.{$i}.{$campoMonto}"] = 'Los montos CLP deben ingresarse sin decimales.';
                }
            }
            $tipo = $item['tipo_item'] ?? (! empty($item['insumo_id']) ? 'insumo' : 'otro');
            if ($tipo === 'insumo' && (empty($item['insumo_id']) || ! Insumo::whereKey($item['insumo_id'])->exists())) {
                $errores["items.{$i}.insumo_id"] = 'Seleccione un insumo existente para esta línea.';
            }
            if ($tipo === 'equipo' && floor((float) $item['cantidad']) !== (float) $item['cantidad']) {
                $errores["items.{$i}.cantidad"] = 'La cantidad facturada de equipos debe ser un número entero.';
            }
            if (empty($item['descripcion']) || trim($item['descripcion']) === '') {
                $errores["detalles.{$i}.descripcion"] = 'La descripción del ítem en la fila '.($i + 1).' es obligatoria.';
            }

            if (! isset($item['cantidad']) || (float) $item['cantidad'] <= 0) {
                $errores["detalles.{$i}.cantidad"] = 'La cantidad de la fila '.($i + 1).' debe ser superior a cero.';
            }

            if (! isset($item['costo_unitario']) || (float) $item['costo_unitario'] < 0) {
                $errores["detalles.{$i}.costo_unitario"] = 'El costo unitario de la fila '.($i + 1).' no puede ser negativo.';
            }
        }

        if (! empty($errores)) {
            throw ValidationException::withMessages($errores);
        }
    }
}
