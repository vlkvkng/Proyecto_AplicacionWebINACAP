<?php

namespace App\Services;

use App\Models\Proveedor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProveedorService
{
    /**
     * Registra un nuevo proveedor en el directorio categorizado (CP-16).
     *
     * @param array{
     *     razon_social: string,
     *     rut: string,
     *     correo: string,
     *     telefono?: ?string,
     *     tipo: 'insumos'|'equipos'|'mantenimiento'|'ambos',
     *     activo?: bool
     * } $datos
     */
    public function registrarProveedor(array $datos): Proveedor
    {
        $this->validarLongitudRut($datos);

        $datosNormalizados = $datos;
        if (! empty($datos['rut'])) {
            $datosNormalizados['rut'] = FormatoHelper::formatearRut($datos['rut']) ?? trim($datos['rut']);
        }
        if (! empty($datos['telefono'])) {
            $datosNormalizados['telefono'] = FormatoHelper::formatearTelefono($datos['telefono']) ?? trim($datos['telefono']);
        }

        $this->validarDatosProveedor($datosNormalizados);

        return DB::transaction(function () use ($datos, $datosNormalizados) {
            $proveedor = Proveedor::create([
                'razon_social' => trim($datosNormalizados['razon_social']),
                'rut' => trim($datosNormalizados['rut']),
                'correo' => strtolower(trim($datosNormalizados['correo'])),
                'telefono' => isset($datosNormalizados['telefono']) ? trim($datosNormalizados['telefono']) : null,
                'tipo' => $datosNormalizados['tipo'],
                'activo' => (bool) ($datosNormalizados['activo'] ?? true),
            ]);

            if (isset($datos['carreras_ids']) && is_array($datos['carreras_ids'])) {
                $proveedor->carreras()->sync($datos['carreras_ids']);
            }

            if (array_key_exists('areas_ids', $datos)) {
                $proveedor->areas()->sync($datos['areas_ids']);
            }

            return $proveedor;
        });
    }

    /**
     * Actualiza la información de un proveedor existente.
     *
     * @param  array<string, mixed>  $datos
     */
    public function actualizarProveedor(Proveedor $proveedor, array $datos): Proveedor
    {
        $this->validarLongitudRut($datos);

        $datosNormalizados = $datos;
        if (isset($datos['rut'])) {
            $datosNormalizados['rut'] = FormatoHelper::formatearRut($datos['rut']) ?? trim($datos['rut']);
        }
        if (! empty($datos['telefono'])) {
            $datosNormalizados['telefono'] = FormatoHelper::formatearTelefono($datos['telefono']) ?? trim($datos['telefono']);
        }

        $this->validarDatosProveedor($datosNormalizados, $proveedor->id);

        return DB::transaction(function () use ($proveedor, $datos, $datosNormalizados) {
            $proveedor->update([
                'razon_social' => isset($datosNormalizados['razon_social']) ? trim($datosNormalizados['razon_social']) : $proveedor->razon_social,
                'rut' => isset($datosNormalizados['rut']) ? trim($datosNormalizados['rut']) : $proveedor->rut,
                'correo' => isset($datosNormalizados['correo']) ? strtolower(trim($datosNormalizados['correo'])) : $proveedor->correo,
                'telefono' => array_key_exists('telefono', $datosNormalizados) ? ($datosNormalizados['telefono'] ? trim($datosNormalizados['telefono']) : null) : $proveedor->telefono,
                'tipo' => $datosNormalizados['tipo'] ?? $proveedor->tipo,
                'activo' => isset($datosNormalizados['activo']) ? (bool) $datosNormalizados['activo'] : $proveedor->activo,
            ]);

            if (array_key_exists('carreras_ids', $datos) && is_array($datos['carreras_ids'])) {
                $proveedor->carreras()->sync($datos['carreras_ids']);
            }

            if (array_key_exists('areas_ids', $datos)) {
                $proveedor->areas()->sync($datos['areas_ids']);
            }

            return $proveedor->fresh();
        });
    }

    /**
     * Lista proveedores con filtros opcionales de rubro comercial y estado activo (CP-16).
     *
     * @param  'insumos'|'equipos'|'mantenimiento'|'ambos'|null  $tipo
     */
    public function listarProveedores(?string $tipo = null, ?bool $soloActivos = true): Collection
    {
        $query = Proveedor::query();

        if ($tipo !== null && $tipo !== '') {
            if ($tipo === 'insumos') {
                $query->whereIn('tipo', ['insumos', 'ambos']);
            } elseif ($tipo === 'equipos') {
                $query->whereIn('tipo', ['equipos', 'ambos']);
            } elseif ($tipo === 'mantenimiento') {
                $query->whereIn('tipo', ['mantenimiento', 'ambos']);
            } else {
                $query->where('tipo', $tipo);
            }
        }

        if ($soloActivos) {
            $query->where('activo', true);
        }

        return $query->orderBy('razon_social')->get();
    }

    /**
     * Cambia el estado activo/inactivo de un proveedor.
     */
    public function toggleActivo(Proveedor $proveedor): Proveedor
    {
        $proveedor->activo = ! $proveedor->activo;
        $proveedor->save();

        return $proveedor;
    }

    protected function validarLongitudRut(array $datos): void
    {
        if (! array_key_exists('rut', $datos)) {
            return;
        }

        $valor = trim((string) $datos['rut']);
        if ($valor === '') {
            return;
        }

        $limpio = FormatoHelper::limpiarRut($valor);
        $longitud = $limpio !== null ? strlen($limpio) : 0;

        if ($longitud < 8 || $longitud > 9) {
            throw ValidationException::withMessages([
                'rut' => 'El RUT debe tener entre 8 y 9 caracteres.',
            ]);
        }
    }

    /**
     * Valida los datos requeridos para registrar o actualizar un proveedor.
     *
     * @param  array<string, mixed>  $datos
     */
    protected function validarDatosProveedor(array $datos, ?int $excluirId = null): void
    {
        $errores = [];

        Validator::make($datos, [
            'areas_ids' => 'sometimes|array',
            'areas_ids.*' => ['integer', 'distinct', Rule::exists('areas_proveedor', 'id')->where(fn ($query) => $query->where('activo', true)->orWhereIn('id', DB::table('area_proveedor')->where('proveedor_id', $excluirId ?? 0)->pluck('area_id')))],
            'carreras_ids' => 'sometimes|array',
            'carreras_ids.*' => ['integer', 'distinct', Rule::exists('carreras', 'id')],
        ])->validate();

        if (empty($datos['razon_social']) || trim($datos['razon_social']) === '') {
            $errores['razon_social'] = 'La razón social del proveedor es obligatoria.';
        }

        if (empty($datos['rut']) || trim($datos['rut']) === '') {
            $errores['rut'] = 'El RUT del proveedor es obligatorio.';
        } else {
            $rut = FormatoHelper::formatearRut($datos['rut']) ?? trim($datos['rut']);
            $existeRut = Proveedor::where('rut', $rut)
                ->when($excluirId, fn ($q) => $q->where('id', '!=', $excluirId))
                ->exists();

            if ($existeRut) {
                $errores['rut'] = 'El RUT ya se encuentra registrado para otro proveedor.';
            }
        }

        if (! empty($datos['telefono'])) {
            $digitosTel = preg_replace('/\D/', '', (string) $datos['telefono']);
            if (str_starts_with($digitosTel, '56')) {
                $digitosTel = substr($digitosTel, 2);
            }
            if (strlen($digitosTel) !== 9) {
                $errores['telefono'] = 'El teléfono debe contener exactamente 9 dígitos después del prefijo (+56).';
            }
        }

        if (empty($datos['correo']) || trim($datos['correo']) === '') {
            $errores['correo'] = 'El correo electrónico es obligatorio para el despacho de cotizaciones.';
        } elseif (! filter_var($datos['correo'], FILTER_VALIDATE_EMAIL)) {
            $errores['correo'] = 'El formato del correo electrónico no es válido.';
        }

        $tiposValidos = array_keys(Proveedor::TIPOS);
        if (empty($datos['tipo']) || ! in_array($datos['tipo'], $tiposValidos, true)) {
            $errores['tipo'] = 'La clasificación del proveedor debe ser "insumos", "equipos", "mantenimiento" o "ambos".';
        }

        if (! empty($errores)) {
            throw ValidationException::withMessages($errores);
        }
    }
}
