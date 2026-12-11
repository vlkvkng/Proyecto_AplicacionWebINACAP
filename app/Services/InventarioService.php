<?php

namespace App\Services;

use App\Models\CambioUnidadInsumo;
use App\Models\Compra;
use App\Models\CompraDetalle;
use App\Models\DetalleSolicitud;
use App\Models\Documento;
use App\Models\Insumo;
use App\Models\MovimientoInventario;
use App\Models\Ubicacion;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Support\ArchivoSeguro;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class InventarioService
{
    /**
     * Registra un nuevo insumo con su ubicación física detallada (CP-11).
     *
     * @param array{
     *     codigo_barras: string,
     *     nombre: string,
     *     unidad: string,
     *     es_retornable?: bool,
     *     stock_actual?: float|int,
     *     stock_minimo?: float|int,
     *     ubicacion_id: int
     * } $datos
     */
    public function registrarInsumo(array $datos): Insumo
    {
        $this->validarDatosInsumo($datos);
        foreach (['stock_actual', 'stock_minimo', 'stock_minimo_clases'] as $campo) {
            app(CatalogoService::class)->validarCantidad($datos['unidad'], (float) ($datos[$campo] ?? 0), $campo);
        }
        $unidad = UnidadMedida::where('clave', mb_strtolower(trim($datos['unidad'])))->first();
        if ($unidad && ! $unidad->activo) {
            throw ValidationException::withMessages(['unidad' => 'La unidad seleccionada está inactiva.']);
        }

        $fotografia = $this->validarFotografia($datos['fotografia'] ?? null);
        $rutaNueva = null;

        try {
            return DB::transaction(function () use ($datos, $fotografia, &$rutaNueva) {
                if ($fotografia) {
                    $rutaNueva = $fotografia->store(Insumo::CARPETA_FOTOGRAFIAS, Insumo::DISCO_FOTOGRAFIAS);
                    if (! $rutaNueva) {
                        throw ValidationException::withMessages(['fotografia' => 'No fue posible guardar la fotografía.']);
                    }
                }

                return Insumo::create([
                    'codigo_barras' => trim($datos['codigo_barras']),
                    'nombre' => trim($datos['nombre']),
                    'unidad' => trim($datos['unidad']),
                    'es_retornable' => (bool) ($datos['es_retornable'] ?? false),
                    'stock_actual' => max(0, (float) ($datos['stock_actual'] ?? 0)),
                    'stock_minimo' => max(0, (float) ($datos['stock_minimo'] ?? 0)),
                    'stock_minimo_clases' => (float) ($datos['stock_minimo_clases'] ?? 0),
                    'ubicacion_id' => $datos['ubicacion_id'],
                    'fotografia' => $rutaNueva,
                ]);
            });
        } catch (Throwable $e) {
            if ($rutaNueva) {
                Storage::disk(Insumo::DISCO_FOTOGRAFIAS)->delete($rutaNueva);
            }
            throw $e;
        }
    }

    public function actualizarFotografia(Insumo $insumo, ?UploadedFile $fotografia, bool $eliminar = false): Insumo
    {
        return $this->actualizarFicha($insumo, [], $fotografia, $eliminar);
    }

    public function actualizarFicha(Insumo $insumo, array $datos, ?UploadedFile $fotografia = null, bool $eliminar = false): Insumo
    {
        Gate::authorize('update', $insumo);
        $datos = Arr::only($datos, ['nombre', 'ubicacion_id', 'es_retornable']);
        if (isset($datos['nombre']) && is_string($datos['nombre'])) {
            $datos['nombre'] = trim($datos['nombre']);
        }
        $datos = Validator::make($datos, [
            'nombre' => 'sometimes|required|string|max:255',
            'ubicacion_id' => 'sometimes|required|integer|exists:ubicaciones,id',
            'es_retornable' => 'sometimes|boolean',
        ], [
            'nombre.required' => 'El nombre del insumo es obligatorio.',
            'nombre.max' => 'El nombre del insumo no debe superar los 255 caracteres.',
            'ubicacion_id.exists' => 'La ubicación seleccionada no existe.',
        ])->validate();
        $this->validarFotografia($fotografia);
        $rutaNueva = null;
        $rutaAnterior = null;

        try {
            $actualizado = DB::transaction(function () use ($insumo, $datos, $fotografia, $eliminar, &$rutaNueva, &$rutaAnterior) {
                $bloqueado = Insumo::whereKey($insumo->id)->lockForUpdate()->firstOrFail();
                if (array_key_exists('es_retornable', $datos)
                    && (bool) $datos['es_retornable'] !== $bloqueado->es_retornable
                    && $bloqueado->detallesSolicitud()->whereColumn('cantidad_entregada', '>', 'cantidad_devuelta')->where('estado_devolucion', '!=', 'no_aplica')->exists()) {
                    throw ValidationException::withMessages(['es_retornable' => 'No se puede cambiar el tipo retornable mientras existan préstamos pendientes de devolución.']);
                }
                if (! $fotografia && ! $eliminar && $datos === []) {
                    return $bloqueado;
                }
                if ($fotografia || $eliminar) {
                    $rutaAnterior = $bloqueado->fotografia;
                }
                if ($fotografia) {
                    $rutaNueva = $fotografia->store(Insumo::CARPETA_FOTOGRAFIAS, Insumo::DISCO_FOTOGRAFIAS);
                    if (! $rutaNueva) {
                        throw ValidationException::withMessages(['fotografia' => 'No fue posible guardar la fotografía.']);
                    }
                }
                if ($fotografia || $eliminar) {
                    $datos['fotografia'] = $rutaNueva;
                }
                $bloqueado->update($datos);

                return $bloqueado->fresh();
            });
        } catch (Throwable $e) {
            if ($rutaNueva) {
                Storage::disk(Insumo::DISCO_FOTOGRAFIAS)->delete($rutaNueva);
            }
            throw $e;
        }

        if (is_string($rutaAnterior)
            && str_starts_with($rutaAnterior, Insumo::CARPETA_FOTOGRAFIAS.'/')
            && ! str_contains($rutaAnterior, '..') && ! str_contains($rutaAnterior, '\\')
            && $rutaAnterior !== $actualizado->fotografia
            && ! Insumo::where('fotografia', $rutaAnterior)->whereKeyNot($insumo->id)->exists()
            && ! Documento::where('ruta', $rutaAnterior)->exists()) {
            Storage::disk(Insumo::DISCO_FOTOGRAFIAS)->delete($rutaAnterior);
        }

        return $actualizado;
    }

    protected function validarFotografia(mixed $fotografia): ?UploadedFile
    {
        if ($fotografia === null) {
            return null;
        }
        if (! $fotografia instanceof UploadedFile) {
            throw ValidationException::withMessages(['fotografia' => 'Debe seleccionar un archivo de imagen válido.']);
        }
        ArchivoSeguro::validar($fotografia, ['jpg', 'jpeg', 'png', 'webp'], ArchivoSeguro::LIMITE_FOTOS_KB, 'fotografia');

        return $fotografia;
    }

    /**
     * Modifica la información y/o ubicación física detallada de un insumo (CP-11).
     *
     * @param  array<string, mixed>  $datos
     */
    public function actualizarInsumo(Insumo $insumo, array $datos): Insumo
    {
        return DB::transaction(function () use ($insumo, $datos) {
            $insumo = Insumo::whereKey($insumo->id)->lockForUpdate()->firstOrFail();
            if (isset($datos['unidad']) && mb_strtolower(trim($datos['unidad'])) !== mb_strtolower(trim($insumo->unidad))) {
                throw ValidationException::withMessages(['unidad' => 'Cambie la unidad mediante el ajuste con conteo físico y justificación.']);
            }
            unset($datos['fotografia']);
            if (isset($datos['ubicacion_id']) && ! Ubicacion::where('id', $datos['ubicacion_id'])->exists()) {
                throw ValidationException::withMessages([
                    'ubicacion_id' => 'La ubicación especificada no existe.',
                ]);
            }

            if (isset($datos['stock_minimo']) && (float) $datos['stock_minimo'] < 0) {
                throw ValidationException::withMessages([
                    'stock_minimo' => 'El stock mínimo no puede ser negativo.',
                ]);
            }

            $insumo->update($datos);

            return $insumo->fresh(['ubicacion']);
        });
    }

    public function configurarUmbrales(Insumo $insumo, array $datos): Insumo
    {
        Gate::authorize('update', $insumo);
        $validado = Validator::make($datos, [
            'stock_minimo' => 'required|numeric|min:0|max:99999999.99',
            'stock_minimo_clases' => 'required|numeric|min:0|max:99999999.99',
        ])->validate();

        return DB::transaction(function () use ($insumo, $validado) {
            $bloqueado = Insumo::whereKey($insumo->id)->lockForUpdate()->firstOrFail();
            foreach ($validado as $campo => $valor) {
                app(CatalogoService::class)->validarCantidad($bloqueado->unidad, (float) $valor, $campo);
            }
            $bloqueado->update($validado);

            return $bloqueado->fresh();
        });
    }

    public function registrarAjusteConUmbrales(
        Insumo $insumo,
        ?float $nuevoStock,
        User $usuario,
        string $justificacion,
        array $umbrales,
        ?string $unidadEsperada = null
    ): ?MovimientoInventario {
        Gate::authorize('ajustarStock', $insumo);
        Gate::authorize('update', $insumo);

        $unidadEsperada ??= $insumo->unidad;

        return DB::transaction(function () use ($insumo, $nuevoStock, $usuario, $justificacion, $umbrales, $unidadEsperada) {
            $bloqueado = Insumo::whereKey($insumo->id)->lockForUpdate()->firstOrFail();
            if ($bloqueado->unidad !== $unidadEsperada) {
                throw ValidationException::withMessages(['unidadAjuste' => 'La unidad cambió desde que abrió el formulario. Vuelva a abrir el ajuste.']);
            }
            $this->configurarUmbrales($bloqueado, $umbrales);

            if ($nuevoStock === null || $nuevoStock === (float) $bloqueado->stock_actual) {
                return null;
            }

            return $this->registrarAjuste($bloqueado, $nuevoStock, $usuario, $justificacion);
        });
    }

    /**
     * Registra un ingreso de insumo al stock (por compra o ingreso manual) (CP-13).
     *
     * @param  'ingreso_compra'|'ingreso_manual'|'reingreso_devolucion'  $tipo
     */
    public function registrarIngreso(
        Insumo $insumo,
        float $cantidad,
        User $usuario,
        string $tipo = 'ingreso_manual',
        ?int $compraId = null,
        ?int $solicitudId = null,
        ?int $recepcionCompraId = null
    ): MovimientoInventario {
        $this->validarCantidadPositiva($cantidad);

        $tiposValidos = ['ingreso_compra', 'ingreso_manual', 'reingreso_devolucion'];
        if (! in_array($tipo, $tiposValidos, true)) {
            throw new InvalidArgumentException("Tipo de ingreso inválido: {$tipo}");
        }

        return DB::transaction(function () use ($insumo, $cantidad, $usuario, $tipo, $compraId, $solicitudId, $recepcionCompraId) {
            // Bloqueo pesimista para evitar condiciones de carrera (PI-02)
            /** @var Insumo $insumoBloqueado */
            $insumoBloqueado = Insumo::where('id', $insumo->id)->lockForUpdate()->firstOrFail();
            app(CatalogoService::class)->validarCantidad($insumoBloqueado->unidad, $cantidad, 'cantidadMovimiento');

            $insumoBloqueado->stock_actual = (float) $insumoBloqueado->stock_actual + $cantidad;
            $insumoBloqueado->save();

            $movimiento = MovimientoInventario::create([
                'insumo_id' => $insumoBloqueado->id,
                'unidad' => $insumoBloqueado->unidad,
                'usuario_id' => $usuario->id,
                'compra_id' => $compraId,
                'recepcion_compra_id' => $recepcionCompraId,
                'solicitud_id' => $solicitudId,
                'tipo' => $tipo,
                'cantidad' => $cantidad,
                'fecha' => now(),
            ]);

            return $movimiento->load('insumo', 'usuario');
        });
    }

    /**
     * Registra una salida de insumo del stock (consumo de taller, préstamo o merma) (CP-13).
     * Bloquea terminantemente cantidades negativas, cero o superiores al stock actual.
     *
     * @param  'salida_prestamo'|'salida_consumo'  $tipo
     */
    public function registrarSalida(
        Insumo $insumo,
        float $cantidad,
        User $usuario,
        string $tipo = 'salida_consumo',
        ?int $solicitudId = null
    ): MovimientoInventario {
        $this->validarCantidadPositiva($cantidad);

        $tiposValidos = ['salida_prestamo', 'salida_consumo'];
        if (! in_array($tipo, $tiposValidos, true)) {
            throw new InvalidArgumentException("Tipo de salida inválido: {$tipo}");
        }

        return DB::transaction(function () use ($insumo, $cantidad, $usuario, $tipo, $solicitudId) {
            // Bloqueo pesimista sobre el insumo
            /** @var Insumo $insumoBloqueado */
            $insumoBloqueado = Insumo::where('id', $insumo->id)->lockForUpdate()->firstOrFail();
            app(CatalogoService::class)->validarCantidad($insumoBloqueado->unidad, $cantidad, 'cantidadMovimiento');

            $stockActual = (float) $insumoBloqueado->stock_actual;

            if ($cantidad > $stockActual) {
                throw new InvalidArgumentException(
                    "Stock insuficiente. Existencias actuales: {$stockActual}, cantidad solicitada: {$cantidad}."
                );
            }

            $insumoBloqueado->stock_actual = $stockActual - $cantidad;
            $insumoBloqueado->save();

            $movimiento = MovimientoInventario::create([
                'insumo_id' => $insumoBloqueado->id,
                'unidad' => $insumoBloqueado->unidad,
                'usuario_id' => $usuario->id,
                'compra_id' => null,
                'solicitud_id' => $solicitudId,
                'tipo' => $tipo,
                'cantidad' => $cantidad,
                'fecha' => now(),
            ]);

            return $movimiento->load('insumo', 'usuario');
        });
    }

    /**
     * Registra un ajuste de inventario tras conteo físico o auditoría.
     */
    public function registrarAjuste(
        Insumo $insumo,
        float $nuevoStock,
        User $usuario,
        string $justificacion
    ): MovimientoInventario {
        if ($nuevoStock < 0) {
            throw new InvalidArgumentException('El stock resultante de un ajuste no puede ser negativo.');
        }

        if (trim($justificacion) === '') {
            throw new InvalidArgumentException('Debe ingresar una justificación para el ajuste de inventario.');
        }

        return DB::transaction(function () use ($insumo, $nuevoStock, $usuario) {
            /** @var Insumo $insumoBloqueado */
            $insumoBloqueado = Insumo::where('id', $insumo->id)->lockForUpdate()->firstOrFail();
            app(CatalogoService::class)->validarCantidad($insumoBloqueado->unidad, $nuevoStock, 'cantidadMovimiento');

            $diferencia = $nuevoStock - (float) $insumoBloqueado->stock_actual;

            $insumoBloqueado->stock_actual = $nuevoStock;
            $insumoBloqueado->save();

            // En el kardex registramos el valor absoluto movido con tipo ajuste
            return MovimientoInventario::create([
                'insumo_id' => $insumoBloqueado->id,
                'unidad' => $insumoBloqueado->unidad,
                'usuario_id' => $usuario->id,
                'compra_id' => null,
                'solicitud_id' => null,
                'tipo' => 'ajuste',
                'cantidad' => abs($diferencia),
                'fecha' => now(),
            ]);
        });
    }

    public function cambiarUnidadConStock(
        Insumo $insumo,
        string $nuevaUnidad,
        ?float $nuevoStock,
        User $usuario,
        string $justificacion,
        array $umbrales,
        ?string $unidadEsperada = null
    ): CambioUnidadInsumo {
        Gate::forUser($usuario)->authorize('ajustarStock', $insumo);
        Gate::forUser($usuario)->authorize('update', $insumo);
        $validado = Validator::make([
            'unidadAjuste' => $nuevaUnidad, 'cantidadMovimiento' => $nuevoStock,
            'stock_minimo' => $umbrales['stock_minimo'] ?? null,
            'stock_minimo_clases' => $umbrales['stock_minimo_clases'] ?? null,
            'justificacionAjuste' => trim($justificacion),
        ], [
            'unidadAjuste' => 'required|string|max:255',
            'cantidadMovimiento' => 'required|numeric|min:0|max:99999999.99',
            'stock_minimo' => 'required|numeric|min:0|max:99999999.99',
            'stock_minimo_clases' => 'required|numeric|min:0|max:99999999.99',
            'justificacionAjuste' => 'required|string|max:2000',
        ], [
            'cantidadMovimiento.required' => 'Ingrese el stock verificado en la nueva unidad.',
            'stock_minimo.required' => 'Ingrese el mínimo de reposición en la nueva unidad.',
            'stock_minimo_clases.required' => 'Ingrese la reserva para clases en la nueva unidad, o 0 si no aplica.',
            'justificacionAjuste.required' => 'Debe justificar el cambio de unidad y el nuevo conteo físico.',
        ])->validate();
        $unidadEsperada ??= $insumo->unidad;

        return DB::transaction(function () use ($insumo, $usuario, $validado, $unidadEsperada) {
            $unidad = UnidadMedida::where('nombre', $validado['unidadAjuste'])->where('activo', true)->lockForUpdate()->first();
            if (! $unidad) {
                throw ValidationException::withMessages(['unidadAjuste' => 'La nueva unidad debe existir y estar activa.']);
            }
            $bloqueado = Insumo::whereKey($insumo->id)->lockForUpdate()->firstOrFail();
            if ($bloqueado->unidad !== $unidadEsperada) {
                throw ValidationException::withMessages(['unidadAjuste' => 'La unidad cambió desde que abrió el formulario. Vuelva a abrir el ajuste.']);
            }
            if ($bloqueado->unidad === $unidad->nombre) {
                throw ValidationException::withMessages(['unidadAjuste' => 'Seleccione una unidad distinta para registrar el cambio.']);
            }
            foreach (['cantidadMovimiento', 'stock_minimo', 'stock_minimo_clases'] as $campo) {
                app(CatalogoService::class)->validarCantidad($unidad->nombre, (float) $validado[$campo], $campo);
            }

            $tieneSolicitudes = $bloqueado->detallesSolicitud()->where(function ($q) {
                $q->whereHas('solicitud', fn ($s) => $s->whereIn('estado', ['pendiente', 'aprobada', 'entregada_abierta']))
                    ->orWhere(fn ($d) => $d->where('estado_devolucion', '!=', 'no_aplica')->whereColumn('cantidad_entregada', '>', 'cantidad_devuelta'));
            })->exists();
            $tieneRecepciones = $bloqueado->compraDetalles()->whereHas('compra', fn ($c) => $c->where('estado', '!=', 'anulada'))
                ->whereColumn('cantidad_recibida', '<', 'cantidad')->exists();
            if ($tieneSolicitudes || $tieneRecepciones) {
                throw ValidationException::withMessages(['unidadAjuste' => 'No puede cambiar la unidad mientras existan solicitudes, devoluciones o compras pendientes de recepción.']);
            }

            foreach ([DetalleSolicitud::class, CompraDetalle::class, MovimientoInventario::class] as $clase) {
                $clase::where('insumo_id', $bloqueado->id)->whereNull('unidad')->toBase()->update(['unidad' => $bloqueado->unidad]);
            }
            $cambio = CambioUnidadInsumo::create([
                'insumo_id' => $bloqueado->id, 'usuario_id' => $usuario->id,
                'unidad_anterior' => $bloqueado->unidad, 'unidad_nueva' => $unidad->nombre,
                'stock_anterior' => $bloqueado->stock_actual, 'stock_nuevo' => $validado['cantidadMovimiento'],
                'minimo_anterior' => $bloqueado->stock_minimo, 'minimo_nuevo' => $validado['stock_minimo'],
                'reserva_anterior' => $bloqueado->stock_minimo_clases, 'reserva_nueva' => $validado['stock_minimo_clases'],
                'justificacion' => $validado['justificacionAjuste'], 'fecha' => now(),
            ]);
            $bloqueado->update([
                'unidad' => $unidad->nombre, 'stock_actual' => $validado['cantidadMovimiento'],
                'stock_minimo' => $validado['stock_minimo'], 'stock_minimo_clases' => $validado['stock_minimo_clases'],
            ]);

            return $cambio->load('usuario');
        });
    }

    /**
     * Determina de forma reactiva si un insumo se encuentra en nivel de stock crítico (KPI-04, CP-14).
     * Devuelve true cuando stock_actual <= stock_minimo.
     */
    public function esStockCritico(Insumo $insumo): bool
    {
        return (float) $insumo->stock_actual <= (float) $insumo->stock_minimo;
    }

    /**
     * Obtiene el listado de insumos en condición de stock crítico (KPI-04).
     */
    public function obtenerInsumosCriticos(?int $carreraId = null): Collection
    {
        $query = Insumo::with(['ubicacion.carrera'])
            ->whereRaw('stock_actual <= stock_minimo');

        if ($carreraId) {
            $query->whereHas('ubicacion', fn ($q) => $q->where('carrera_id', $carreraId));
        }

        return $query->get();
    }

    /**
     * Valida que la cantidad para un movimiento sea un número entero o decimal estrictamente positivo (> 0) (CP-13).
     */
    protected function validarCantidadPositiva(float $cantidad): void
    {
        if ($cantidad <= 0) {
            throw new InvalidArgumentException('La cantidad del movimiento debe ser un valor positivo mayor a cero (0).');
        }
    }

    /**
     * Valida los atributos de creación de un insumo.
     *
     * @param  array<string, mixed>  $datos
     */
    protected function validarDatosInsumo(array $datos): void
    {
        $errores = [];

        if (empty($datos['codigo_barras']) || trim($datos['codigo_barras']) === '') {
            $errores['codigo_barras'] = 'El código de barras es obligatorio.';
        } elseif (Insumo::where('codigo_barras', trim($datos['codigo_barras']))->exists()) {
            $errores['codigo_barras'] = 'El código de barras ya se encuentra registrado.';
        }

        if (empty($datos['nombre']) || trim($datos['nombre']) === '') {
            $errores['nombre'] = 'El nombre estandarizado del insumo es obligatorio.';
        }

        if (empty($datos['unidad']) || trim($datos['unidad']) === '') {
            $errores['unidad'] = 'La unidad de medida es obligatoria.';
        }

        if (empty($datos['ubicacion_id']) || ! Ubicacion::where('id', $datos['ubicacion_id'])->exists()) {
            $errores['ubicacion_id'] = 'La ubicación física detallada es obligatoria y debe existir.';
        }

        if (isset($datos['stock_minimo']) && (float) $datos['stock_minimo'] < 0) {
            $errores['stock_minimo'] = 'El stock mínimo no puede ser negativo.';
        }

        if (! empty($errores)) {
            throw ValidationException::withMessages($errores);
        }
    }
}
