<?php

namespace App\Services;

use App\Models\AreaProveedor;
use App\Models\Equipo;
use App\Models\Insumo;
use App\Models\Marca;
use App\Models\ModeloEquipo;
use App\Models\Subcategoria;
use App\Models\UnidadMedida;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CatalogoService
{
    public const TIPOS = ['marcas' => Marca::class, 'modelos' => ModeloEquipo::class, 'unidades' => UnidadMedida::class, 'areas' => AreaProveedor::class];

    public function clase(string $tipo): string
    {
        abort_unless(isset(self::TIPOS[$tipo]), 404);

        return self::TIPOS[$tipo];
    }

    public function guardar(string $tipo, array $datos, ?int $id = null): Model
    {
        $clase = $this->clase($tipo);
        $registro = $id ? $clase::findOrFail($id) : null;
        Gate::authorize($id ? 'update' : 'create', $registro ?? $clase);
        $datos['nombre'] = trim((string) ($datos['nombre'] ?? ''));
        $datos['clave'] = mb_strtolower($datos['nombre']);
        $unique = Rule::unique((new $clase)->getTable(), 'clave')->ignore($id);
        if ($tipo === 'modelos') {
            $unique->where('marca_id', $datos['marca_id'] ?? null);
        }
        $reglas = ['nombre' => 'required|string|max:255', 'clave' => ['required', $unique]];
        if ($tipo === 'modelos') {
            $reglas['marca_id'] = ['required', Rule::exists('marcas', 'id')->where('activo', true)];
            $reglas['categoria_id'] = ['required', Rule::exists('categorias', 'id')->where('activo', true)];
            $reglas['subcategoria_id'] = ['nullable', Rule::exists('subcategorias', 'id')
                ->where('activo', true)
                ->where('categoria_id', $datos['categoria_id'] ?? null)];
        }
        if ($tipo === 'unidades') {
            $reglas['abreviatura'] = 'required|string|max:20';
            $reglas['permite_decimales'] = 'required|boolean';
        }
        $validado = Validator::make($datos, $reglas, [
            'clave.unique' => 'Este valor ya está registrado en el catálogo.',
            'subcategoria_id.exists' => 'La subcategoría indicada no pertenece a la categoría seleccionada o está inactiva.',
        ])->validate();

        return DB::transaction(function () use ($tipo, $clase, $registro, $validado) {
            if ($registro) {
                if ($tipo === 'modelos') {
                    $registro = ModeloEquipo::whereKey($registro->id)->lockForUpdate()->firstOrFail();
                } elseif ($tipo === 'marcas') {
                    ModeloEquipo::where('marca_id', $registro->id)->orderBy('id')->lockForUpdate()->get();
                }
                if ($tipo === 'marcas') {
                    Equipo::whereRaw('LOWER(TRIM(marca)) = ?', [$registro->clave])->update(['marca' => $validado['nombre']]);
                } elseif ($tipo === 'modelos') {
                    $marcaAnterior = $registro->marca;
                    $marcaNueva = Marca::findOrFail($validado['marca_id']);
                    Equipo::whereRaw('LOWER(TRIM(marca)) = ?', [$marcaAnterior->clave])
                        ->whereRaw('LOWER(TRIM(modelo)) = ?', [$registro->clave])
                        ->update(['marca' => $marcaNueva->nombre, 'modelo' => $validado['nombre']]);
                } elseif ($tipo === 'unidades') {
                    if ($registro->permite_decimales !== (bool) $validado['permite_decimales'] && Insumo::whereRaw('LOWER(TRIM(unidad)) = ?', [$registro->clave])->exists()) {
                        throw ValidationException::withMessages(['permite_decimales' => 'No se puede cambiar la precisión de una unidad que ya está en uso.']);
                    }
                    Insumo::whereRaw('LOWER(TRIM(unidad)) = ?', [$registro->clave])->update(['unidad' => $validado['nombre']]);
                }
                $registro->update($validado);

                return $registro->fresh();
            }

            return $clase::create($validado);
        });
    }

    public function alternarActivo(string $tipo, int $id): void
    {
        $clase = $this->clase($tipo);
        $registro = $clase::findOrFail($id);
        Gate::authorize('update', $registro);
        $registro->update(['activo' => ! $registro->activo]);
    }

    public function eliminar(string $tipo, int $id): void
    {
        $clase = $this->clase($tipo);

        DB::transaction(function () use ($tipo, $clase, $id): void {
            $registro = $clase::whereKey($id)->lockForUpdate()->firstOrFail();
            Gate::authorize('delete', $registro);

            $motivo = $this->motivoBloqueo($tipo, $registro);
            if ($motivo !== null) {
                throw ValidationException::withMessages(['registro' => $motivo]);
            }

            $registro->delete();
        });
    }

    protected function motivoBloqueo(string $tipo, Model $registro): ?string
    {
        if ($tipo === 'areas') {
            return $registro->proveedores()->exists()
                ? 'No se puede eliminar el área porque ya tiene proveedores asociados.'
                : null;
        }

        if ($tipo === 'unidades') {
            return Insumo::whereRaw('LOWER(TRIM(unidad)) = ?', [$registro->clave])->exists()
                ? 'No se puede eliminar la unidad porque ya está en uso en el inventario.'
                : null;
        }

        if ($tipo === 'marcas') {
            $enModelos = ModeloEquipo::where('marca_id', $registro->id)->exists();
            $enEquipos = Equipo::whereRaw('LOWER(TRIM(marca)) = ?', [$registro->clave])->exists();

            return $enModelos || $enEquipos
                ? 'No se puede eliminar la marca porque ya tiene modelos o equipos asociados.'
                : null;
        }

        if ($tipo === 'modelos') {
            $enCompras = DB::table('compra_detalles')->where('modelo_equipo_id', $registro->id)->exists();
            $claveMarca = mb_strtolower((string) ($registro->marca?->clave ?? ''));
            $enEquipos = false;
            if ($claveMarca !== '') {
                $enEquipos = Equipo::whereRaw('LOWER(TRIM(marca)) = ?', [$claveMarca])
                    ->whereRaw('LOWER(TRIM(modelo)) = ?', [$registro->clave])
                    ->exists();
            }

            return $enCompras || $enEquipos
                ? 'No se puede eliminar el modelo porque ya tiene compras o equipos asociados.'
                : null;
        }

        return null;
    }

    public function asegurarModelo(string $marca, string $modelo, ?int $categoriaId = null, ?int $subcategoriaId = null): ModeloEquipo
    {
        $registroMarca = Marca::firstOrCreate(['clave' => mb_strtolower(trim($marca))], ['nombre' => trim($marca)]);
        $datosModelo = ['nombre' => trim($modelo)];
        if ($subcategoriaId !== null) {
            $subcategoria = Subcategoria::whereKey($subcategoriaId)->where('activo', true)->first();
            if (! $subcategoria) {
                throw ValidationException::withMessages(['subcategoria_id' => 'La subcategoría indicada no existe o está inactiva.']);
            }
            $categoriaId ??= (int) $subcategoria->categoria_id;
            if ((int) $subcategoria->categoria_id !== $categoriaId) {
                throw ValidationException::withMessages(['subcategoria_id' => 'La subcategoría indicada no pertenece a la categoría seleccionada.']);
            }
            $datosModelo['subcategoria_id'] = $subcategoriaId;
        }
        if ($categoriaId !== null) {
            Validator::make(['categoria_id' => $categoriaId], ['categoria_id' => ['required', Rule::exists('categorias', 'id')->where('activo', true)]])->validate();
            $datosModelo['categoria_id'] = $categoriaId;
        }
        $registroModelo = ModeloEquipo::firstOrCreate(['marca_id' => $registroMarca->id, 'clave' => mb_strtolower(trim($modelo))], $datosModelo);
        if ($categoriaId !== null && (int) $registroModelo->categoria_id !== $categoriaId) {
            $registroModelo->update(['categoria_id' => $categoriaId]);
        }
        if ($subcategoriaId !== null && (int) $registroModelo->subcategoria_id !== $subcategoriaId) {
            $registroModelo->update(['subcategoria_id' => $subcategoriaId]);
        }

        if (! $registroMarca->activo || ! $registroModelo->activo) {
            throw ValidationException::withMessages(['modelo' => 'La marca o el modelo seleccionado está inactivo.']);
        }

        return $registroModelo;
    }

    public function validarCantidad(string $unidad, float $cantidad, string $campo): void
    {
        $registro = UnidadMedida::where('clave', mb_strtolower(trim($unidad)))->first();
        if (! is_finite($cantidad) || $cantidad < 0 || $cantidad > 99999999.99 || abs($cantidad - round($cantidad, 2)) > 0.000001) {
            throw ValidationException::withMessages([$campo => 'Ingrese una cantidad no negativa con hasta dos decimales.']);
        }
        if ($registro && ! $registro->permite_decimales && floor($cantidad) !== $cantidad) {
            throw ValidationException::withMessages([$campo => "La unidad {$registro->nombre} solo admite cantidades enteras."]);
        }
    }
}
