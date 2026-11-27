<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\CompraDetalle;
use App\Models\Equipo;
use App\Models\ModeloEquipo;
use App\Models\RecepcionCompra;
use App\Models\RecepcionCompraDetalle;
use App\Models\Subcategoria;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecepcionCompraService
{
    public function registrar(Compra $compra, array $lineas, User $usuario, string $clave): RecepcionCompra
    {
        Validator::make(['clave' => $clave, 'lineas' => $lineas], [
            'clave' => 'required|uuid', 'lineas' => 'required|array|min:1', 'lineas.*.detalle_id' => 'required|integer|distinct',
            'lineas.*.cantidad' => 'required|numeric|min:0.01|max:99999999.99', 'lineas.*.unidades' => 'sometimes|array|max:500',
            'lineas.*.unidades.*.numero_serie' => 'required|string|max:255',
            'lineas.*.unidades.*.ubicacion_id' => 'required|integer|exists:ubicaciones,id',
            'lineas.*.unidades.*.reservado_clases' => 'sometimes|boolean',
        ], [
            'lineas.*.unidades.*.numero_serie.required' => 'Complete la serie de todas las unidades preparadas.',
            'lineas.*.unidades.*.ubicacion_id.required' => 'Seleccione la ubicación de cada unidad recibida.',
            'lineas.required' => 'Indique al menos un artículo recibido en esta entrega.',
        ])->validate();
        $hash = hash('sha256', json_encode($lineas, JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($compra, $lineas, $usuario, $clave, $hash) {
                $compra = Compra::whereKey($compra->id)->lockForUpdate()->firstOrFail();
                $anterior = RecepcionCompra::where('clave', $clave)->first();
                if ($anterior) {
                    if ($anterior->compra_id !== $compra->id || ! hash_equals($anterior->hash_solicitud, $hash)) {
                        throw ValidationException::withMessages(['recepcion' => 'La clave de recepción ya fue utilizada para otros datos.']);
                    }

                    return $anterior->load('detalles', 'equipos', 'usuario');
                }
                if (! in_array($compra->estado, ['registrada', 'pendiente_recepcion', 'recibida_con_diferencias'], true)) {
                    throw ValidationException::withMessages(['recepcion' => 'La compra ya fue recibida completamente o está anulada.']);
                }
                $preparadas = [];
                $series = [];
                foreach ($lineas as $i => $linea) {
                    $detalle = $compra->detalles()->whereKey($linea['detalle_id'])->lockForUpdate()->first();
                    if (! $detalle || $detalle->tipo_item === 'otro') {
                        throw ValidationException::withMessages(['recepcion' => 'La línea seleccionada no corresponde a un producto pendiente de esta compra.']);
                    }
                    $cantidad = (float) $linea['cantidad'];
                    $pendiente = round((float) $detalle->cantidad - (float) $detalle->cantidad_recibida, 2);
                    if ($cantidad > $pendiente || abs($cantidad - round($cantidad, 2)) > 0.000001) {
                        throw ValidationException::withMessages(['recepcion' => "La línea {$detalle->descripcion} solo tiene {$pendiente} pendiente(s)."]);
                    }
                    if ($detalle->tipo_item === 'equipo') {
                        $unidades = $linea['unidades'] ?? [];
                        if (floor($cantidad) !== $cantidad || count($unidades) !== (int) $cantidad) {
                            throw ValidationException::withMessages(['recepcion' => 'Cada equipo recibido requiere una unidad con serie y ubicación.']);
                        }
                        $ficha = $this->ficha($detalle, $linea['ficha_equipo'] ?? []);
                        foreach ($unidades as $unidad) {
                            $serie = mb_strtolower(trim($unidad['numero_serie']));
                            if ($serie === '' || isset($series[$serie]) || Equipo::whereRaw('LOWER(TRIM(numero_serie)) = ?', [$serie])->exists()) {
                                throw ValidationException::withMessages(['recepcion' => 'La serie '.$unidad['numero_serie'].' está vacía o ya fue registrada.']);
                            }
                            $series[$serie] = true;
                        }
                    } else {
                        if (! $detalle->insumo_id) {
                            throw ValidationException::withMessages(['recepcion' => 'Debe asociar un insumo antes de recibir esta línea.']);
                        }
                        app(CatalogoService::class)->validarCantidad($detalle->insumo->unidad, $cantidad, 'recepcion');
                        $ficha = null;
                    }
                    $preparadas[] = compact('detalle', 'cantidad', 'linea', 'ficha');
                }
                ModeloEquipo::whereIn('id', collect($preparadas)->pluck('ficha.modelo_equipo_id')->filter()->unique())->orderBy('id')->lockForUpdate()->get();
                $recepcion = RecepcionCompra::create(['compra_id' => $compra->id, 'recibida_por' => $usuario->id, 'clave' => $clave, 'hash_solicitud' => $hash, 'fecha' => now()]);
                foreach ($preparadas as $preparada) {
                    ['detalle' => $detalle, 'cantidad' => $cantidad, 'linea' => $linea, 'ficha' => $ficha] = $preparada;
                    if ($detalle->tipo_item === 'equipo') {
                        $modelo = ModeloEquipo::with('marca')->findOrFail($ficha['modelo_equipo_id']);
                        $equipoService = app(EquipoService::class);
                        foreach ($linea['unidades'] as $unidad) {
                            $equipoService->registrarEquipo([
                                'codigo_barras' => $equipoService->sugerirCodigoBarrasPorSubcategoria($ficha['subcategoria_id'], $modelo->marca->nombre, $modelo->nombre),
                                'nombre' => $ficha['nombre'], 'marca' => $modelo->marca->nombre, 'modelo' => $modelo->nombre,
                                'numero_serie' => trim($unidad['numero_serie']), 'ubicacion_id' => (int) $unidad['ubicacion_id'],
                                'categoria_id' => $ficha['categoria_id'], 'subcategoria_id' => $ficha['subcategoria_id'],
                                'reservado_clases' => (bool) ($unidad['reservado_clases'] ?? false), 'fecha_adquisicion' => $compra->fecha->toDateString(),
                                'compra_id' => $compra->id, 'compra_detalle_id' => $detalle->id, 'recepcion_compra_id' => $recepcion->id,
                            ], $usuario);
                        }
                        $detalle->modelo_equipo_id = $modelo->id;
                        $detalle->ficha_equipo = $ficha;
                    } else {
                        app(InventarioService::class)->registrarIngreso($detalle->insumo, $cantidad, $usuario, 'ingreso_compra', $compra->id, null, $recepcion->id);
                    }
                    RecepcionCompraDetalle::create(['recepcion_compra_id' => $recepcion->id, 'compra_detalle_id' => $detalle->id, 'cantidad' => $cantidad]);
                    $detalle->cantidad_recibida = round((float) $detalle->cantidad_recibida + $cantidad, 2);
                    $detalle->save();
                }
                $compra->update(['estado' => $compra->detalles()->where('tipo_item', '!=', 'otro')->whereColumn('cantidad_recibida', '<', 'cantidad')->exists() ? 'pendiente_recepcion' : 'ingresada_inventario']);

                return $recepcion->load('detalles.detalleCompra', 'equipos', 'usuario');
            });
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'equipos_serie_normalizada_unique')) {
                throw ValidationException::withMessages(['recepcion' => 'Una de las series ya fue registrada por otra recepción.']);
            }
            throw $e;
        }
    }

    private function ficha(CompraDetalle $detalle, array $entrada): array
    {
        $ficha = $detalle->ficha_equipo ?? [];
        if ((float) $detalle->cantidad_recibida > 0) {
            foreach (['nombre', 'modelo_equipo_id', 'categoria_id', 'subcategoria_id'] as $campo) {
                if (isset($entrada[$campo]) && (string) $entrada[$campo] !== (string) ($ficha[$campo] ?? '')) {
                    throw ValidationException::withMessages(['recepcion' => 'La ficha de esta línea ya tiene equipos recibidos. Debe continuar con la misma ficha base.']);
                }
            }
        } else {
            $ficha = array_merge($ficha, array_intersect_key($entrada, array_flip(['nombre', 'modelo_equipo_id', 'categoria_id', 'subcategoria_id'])));
        }
        $ficha = Validator::make($ficha, [
            'nombre' => 'required|string|max:255', 'modelo_equipo_id' => 'required|integer|exists:modelos_equipo,id',
            'categoria_id' => 'required|integer|exists:categorias,id', 'subcategoria_id' => 'nullable|integer|exists:subcategorias,id',
        ])->validate();
        $ficha['modelo_equipo_id'] = (int) $ficha['modelo_equipo_id'];
        $ficha['categoria_id'] = (int) $ficha['categoria_id'];
        $ficha['subcategoria_id'] = ! empty($ficha['subcategoria_id']) ? (int) $ficha['subcategoria_id'] : null;
        $modelo = ModeloEquipo::with('marca')->findOrFail($ficha['modelo_equipo_id']);
        if (! empty($entrada['marca_id']) && (int) $entrada['marca_id'] !== $modelo->marca_id) {
            throw ValidationException::withMessages(['recepcion' => 'La marca seleccionada no corresponde al modelo elegido.']);
        }
        if ($modelo->categoria_id && $ficha['categoria_id'] !== (int) $modelo->categoria_id) {
            throw ValidationException::withMessages(['recepcion' => 'El modelo seleccionado no pertenece a la categoría elegida.']);
        }
        if (empty($ficha['subcategoria_id']) && $modelo->subcategoria_id) {
            $ficha['subcategoria_id'] = (int) $modelo->subcategoria_id;
        }
        if (! empty($ficha['subcategoria_id'])) {
            $subcategoriaValida = Subcategoria::whereKey($ficha['subcategoria_id'])
                ->where('categoria_id', $ficha['categoria_id'])
                ->where('activo', true)
                ->exists();
            if (! $subcategoriaValida) {
                throw ValidationException::withMessages(['recepcion' => 'La subcategoría seleccionada no pertenece a la categoría elegida o está inactiva.']);
            }
        }
        if ($modelo->subcategoria_id && ! empty($ficha['subcategoria_id']) && (int) $ficha['subcategoria_id'] !== (int) $modelo->subcategoria_id) {
            throw ValidationException::withMessages(['recepcion' => 'La subcategoría seleccionada no corresponde al modelo elegido.']);
        }

        return $ficha;
    }
}
