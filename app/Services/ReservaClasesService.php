<?php

namespace App\Services;

use App\Exceptions\StockReservadoClasesException;
use App\Models\Equipo;
use App\Models\ModeloEquipo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class ReservaClasesService
{
    public function modelo(Equipo $equipo): ?ModeloEquipo
    {
        return ModeloEquipo::where('clave', mb_strtolower(trim($equipo->modelo)))
            ->whereHas('marca', fn (Builder $query) => $query->where('clave', mb_strtolower(trim($equipo->marca))))
            ->first();
    }

    public function familia(Equipo $equipo): Builder
    {
        return Equipo::whereRaw('LOWER(TRIM(marca)) = ?', [mb_strtolower(trim($equipo->marca))])
            ->whereRaw('LOWER(TRIM(modelo)) = ?', [mb_strtolower(trim($equipo->modelo))]);
    }

    public function bloquearEquipos(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $equipos = Equipo::whereIn('id', $ids)->get()->unique(fn (Equipo $equipo) => mb_strtolower(trim($equipo->marca)).'|'.mb_strtolower(trim($equipo->modelo)));
        if ($equipos->isEmpty()) {
            return;
        }
        $modelos = $equipos->map(fn (Equipo $equipo) => $this->modelo($equipo) ?? app(CatalogoService::class)->asegurarModelo($equipo->marca, $equipo->modelo));
        ModeloEquipo::whereIn('id', $modelos->pluck('id'))->orderBy('id')->lockForUpdate()->get();
        Equipo::where(function (Builder $query) use ($equipos) {
            foreach ($equipos as $equipo) {
                $query->orWhere(fn (Builder $familia) => $familia
                    ->whereRaw('LOWER(TRIM(marca)) = ?', [mb_strtolower(trim($equipo->marca))])
                    ->whereRaw('LOWER(TRIM(modelo)) = ?', [mb_strtolower(trim($equipo->modelo))]));
            }
        })->orderBy('id')->lockForUpdate()->get();
    }

    public function validarEquipo(Equipo $equipo): void
    {
        if ($equipo->reservado_clases) {
            throw new StockReservadoClasesException("El equipo '{$equipo->nombre}' (código: {$equipo->codigo_barras}) está marcado como reservado exclusivamente para clases docentes.");
        }
        $reserva = $this->modelo($equipo)?->reserva_clases ?? 0;
        $disponibles = $this->familia($equipo)->where('estado', 'disponible')->count();
        if ($disponibles - 1 < $reserva) {
            throw new StockReservadoClasesException("Stock reservado para clases: Quedan {$disponibles} unidad(es) de {$equipo->marca} {$equipo->modelo}; la reserva de este producto es {$reserva}.");
        }
    }

    public function configurar(Equipo $equipo, int $reserva, bool $exclusivo): void
    {
        Gate::authorize('update', $equipo);
        Validator::make(['reserva' => $reserva], ['reserva' => 'required|integer|min:0|max:1000000'])->validate();
        DB::transaction(function () use ($equipo, $reserva, $exclusivo) {
            $this->bloquearEquipos([$equipo->id]);
            $this->modelo($equipo)->update(['reserva_clases' => $reserva]);
            $equipo->update(['reservado_clases' => $exclusivo]);
        });
    }

    public function estados(Collection $equipos): array
    {
        if ($equipos->isEmpty()) {
            return [];
        }
        $clave = fn ($marca, $modelo) => mb_strtolower(trim($marca)).'|'.mb_strtolower(trim($modelo));
        $marcas = $equipos->pluck('marca')->map(fn ($marca) => mb_strtolower(trim($marca)))->unique();
        $disponibles = Equipo::where('estado', 'disponible')->whereIn(DB::raw('LOWER(TRIM(marca))'), $marcas)
            ->get(['marca', 'modelo'])->countBy(fn ($equipo) => $clave($equipo->marca, $equipo->modelo));
        $modelos = ModeloEquipo::with('marca')->whereHas('marca', fn ($query) => $query->whereIn('clave', $marcas))->get()
            ->keyBy(fn ($modelo) => $clave($modelo->marca->nombre, $modelo->nombre));

        return $equipos->mapWithKeys(function ($equipo) use ($clave, $disponibles, $modelos) {
            $familia = $clave($equipo->marca, $equipo->modelo);
            $reserva = $modelos->get($familia)?->reserva_clases ?? 0;
            $cantidad = $disponibles->get($familia, 0);
            $bloqueado = $equipo->reservado_clases || $cantidad - 1 < $reserva;

            return [$equipo->id => ['bloqueado' => $bloqueado, 'motivo' => $equipo->reservado_clases ? 'Exclusivo Docencia' : ($bloqueado ? "Reserva clases ({$cantidad}/{$reserva})" : null)]];
        })->all();
    }
}
