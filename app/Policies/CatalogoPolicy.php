<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CatalogoPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->activo && ($user->isAdmin() || $user->isPanolero());
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Model $registro): bool
    {
        return $user->activo && $user->isAdmin();
    }

    public function delete(User $user, Model $registro): bool
    {
        return $user->activo && $user->isAdmin();
    }
}
