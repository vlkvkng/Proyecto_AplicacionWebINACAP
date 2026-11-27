<?php

namespace App\Support;

use App\Models\Falla;
use App\Models\SolicitudMaterial;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class CarreraScope
{
    public static function esGlobal(User $user): bool
    {
        return $user->isAdmin() || $user->isPanolero();
    }

    public static function idsDocente(User $user): array
    {
        if (! $user->activo || ! $user->isDocente()) {
            return [];
        }

        return $user->carreras()
            ->pluck('carreras.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public static function carreraDeSolicitud(SolicitudMaterial $solicitud): ?int
    {
        $carreraId = $solicitud->asignatura?->carrera_id ?? $solicitud->ubicacionDestino?->carrera_id;

        return $carreraId ? (int) $carreraId : null;
    }

    public static function carreraDeFalla(Falla $falla): ?int
    {
        $carreraId = $falla->equipo?->ubicacion?->carrera_id
            ?? $falla->insumo?->ubicacion?->carrera_id
            ?? $falla->ubicacion?->carrera_id;

        return $carreraId ? (int) $carreraId : null;
    }

    public static function puedeVerSolicitud(User $user, SolicitudMaterial $solicitud): bool
    {
        if (self::esGlobal($user)) {
            return true;
        }

        if ((int) $solicitud->solicitante_id === (int) $user->id) {
            return true;
        }

        $carreraId = self::carreraDeSolicitud($solicitud);

        return $carreraId !== null && in_array($carreraId, self::idsDocente($user), true);
    }

    public static function puedeVerFalla(User $user, Falla $falla): bool
    {
        if (self::esGlobal($user)) {
            return true;
        }

        if ((int) $falla->reportada_por === (int) $user->id) {
            return true;
        }

        $carreraId = self::carreraDeFalla($falla);

        return $carreraId !== null && in_array($carreraId, self::idsDocente($user), true);
    }

    public static function filtrarSolicitudes(Builder $query, User $user): Builder
    {
        if (self::esGlobal($user)) {
            return $query;
        }

        $ids = self::idsDocente($user);
        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $consulta) use ($ids, $user): void {
            $consulta->where('solicitante_id', $user->id)
                ->orWhereHas('asignatura', fn (Builder $q) => $q->whereIn('carrera_id', $ids))
                ->orWhereHas('ubicacionDestino', fn (Builder $q) => $q->whereIn('carrera_id', $ids));
        });
    }

    public static function filtrarFallas(Builder $query, User $user): Builder
    {
        if (self::esGlobal($user)) {
            return $query;
        }

        $ids = self::idsDocente($user);
        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $consulta) use ($ids, $user): void {
            $consulta->where('reportada_por', $user->id)
                ->orWhereHas('equipo.ubicacion', fn (Builder $q) => $q->whereIn('carrera_id', $ids))
                ->orWhereHas('insumo.ubicacion', fn (Builder $q) => $q->whereIn('carrera_id', $ids))
                ->orWhereHas('ubicacion', fn (Builder $q) => $q->whereIn('carrera_id', $ids));
        });
    }
}
