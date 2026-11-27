<?php

namespace App\Policies;

use App\Models\User;
use App\Services\EsquemaCsv;

class IntercambioDatosPolicy
{
    public function exportar(User $user, string $modulo): bool
    {
        if (! $user->activo || ! isset(EsquemaCsv::MODULOS[$modulo])) {
            return false;
        }

        return $user->isAdmin() || ($user->isPanolero() && ! in_array($modulo, ['carreras', 'areas', 'proveedores', 'metricas'], true));
    }

    public function importar(User $user, string $modulo): bool
    {
        return isset(EsquemaCsv::MODELOS[$modulo]) && $this->exportar($user, $modulo)
            && ($modulo !== 'ubicaciones' || $user->isAdmin());
    }
}
