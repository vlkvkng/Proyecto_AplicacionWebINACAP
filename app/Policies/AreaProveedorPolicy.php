<?php

namespace App\Policies;

use App\Models\User;

class AreaProveedorPolicy extends CatalogoPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->activo && $user->isAdmin();
    }
}
