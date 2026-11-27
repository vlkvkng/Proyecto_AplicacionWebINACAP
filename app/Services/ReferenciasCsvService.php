<?php

namespace App\Services;

use App\Models\Carrera;
use App\Models\Ubicacion;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ReferenciasCsvService
{
    private ?Collection $ubicaciones = null;

    public function reiniciar(): void
    {
        $this->ubicaciones = null;
    }

    public function carrera(string $codigo): Carrera
    {
        $carreras = Carrera::whereRaw('LOWER(TRIM(codigo)) = ?', [mb_strtolower(trim($codigo))])->get();
        if ($carreras->count() !== 1) {
            throw ValidationException::withMessages(['carrera_codigo' => 'La carrera no existe o su código es ambiguo. Importe primero las carreras.']);
        }

        return $carreras->first();
    }

    public function ruta(Ubicacion $ubicacion): string
    {
        $ubicaciones = $this->todas();
        $nombres = [];
        $visitadas = [];
        $actual = $ubicacion;
        while ($actual) {
            if (isset($visitadas[$actual->id])) {
                throw ValidationException::withMessages(['ubicacion_ruta' => 'La jerarquía de ubicaciones contiene un ciclo.']);
            }
            $visitadas[$actual->id] = true;
            array_unshift($nombres, $actual->nombre);
            $actual = $actual->padre_id ? $ubicaciones->get($actual->padre_id) : null;
        }

        return implode(' > ', $nombres);
    }

    public function normalizarRuta(string $ruta): string
    {
        return implode(' > ', array_map('trim', explode('>', trim($ruta))));
    }

    public function ubicacion(string $carreraCodigo, string $ruta, bool $obligatoria = true): ?Ubicacion
    {
        $carrera = $this->carrera($carreraCodigo);
        $ruta = mb_strtolower($this->normalizarRuta($ruta));
        $coinciden = $this->todas()->filter(fn (Ubicacion $ubicacion) => $ubicacion->carrera_id === $carrera->id && mb_strtolower($this->ruta($ubicacion)) === $ruta);
        if ($coinciden->count() > 1 || ($obligatoria && $coinciden->isEmpty())) {
            throw ValidationException::withMessages(['ubicacion_ruta' => 'La ubicación no existe o su ruta es ambigua. Use la ruta completa dentro de la carrera e importe primero las ubicaciones superiores.']);
        }

        return $coinciden->first();
    }

    public function actualizar(Ubicacion $ubicacion): void
    {
        $this->todas()->put($ubicacion->id, $ubicacion->load('carrera'));
    }

    private function todas(): Collection
    {
        return $this->ubicaciones ??= Ubicacion::with('carrera')->get()->keyBy('id');
    }
}
