<?php

namespace App\Policies;

use App\Models\Falla;
use App\Models\User;
use App\Support\CarreraScope;

class FallaPolicy
{
    /**
     * Todos los usuarios activos pueden ver el listado de fallas.
     */
    public function viewAny(User $user): bool
    {
        return $user->activo;
    }

    /**
     * Ver detalle de falla: Administrador, Pañolero o Docente de la carrera.
     */
    public function view(User $user, Falla $falla): bool
    {
        if (! $user->activo) {
            return false;
        }

        return CarreraScope::puedeVerFalla($user, $falla);
    }

    /**
     * Cualquier usuario activo puede reportar una avería o falla.
     */
    public function create(User $user): bool
    {
        return $user->activo;
    }

    /**
     * Actualizar estado o diagnosticar falla: solo Administrador y Pañolero.
     */
    public function update(User $user, Falla $falla): bool
    {
        return $user->activo && ($user->isAdmin() || $user->isPanolero());
    }

    /**
     * Eliminar registro de falla (solo Administrador).
     */
    public function delete(User $user, Falla $falla): bool
    {
        return $user->activo && $user->isAdmin();
    }
}
