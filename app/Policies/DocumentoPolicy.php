<?php

namespace App\Policies;

use App\Models\Documento;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class DocumentoPolicy
{
    public function view(User $user, Documento $documento): bool
    {
        if (! $user->activo || ! $documento->esPrivado()) {
            return false;
        }

        $documentable = $documento->documentable;

        if (! $documentable) {
            return false;
        }

        return Gate::forUser($user)->allows('view', $documentable);
    }
}
