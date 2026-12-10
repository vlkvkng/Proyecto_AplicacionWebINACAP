<?php

namespace App\Http\Controllers;

use App\Models\Equipo;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EquipoFotografiaController extends Controller
{
    /**
     * Entrega la fotografía de referencia del equipo desde el disco privado tras verificar permisos.
     */
    public function __invoke(Equipo $equipo): StreamedResponse
    {
        Gate::authorize('view', $equipo);
        abort_unless($equipo->tieneFotografia(), 404);

        $ruta = trim((string) $equipo->fotografia);
        $extension = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));

        abort_if(
            $ruta === ''
            || str_starts_with($ruta, '/')
            || str_contains($ruta, '..')
            || str_contains($ruta, '\\')
            || ! in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true),
            404
        );

        abort_unless(Storage::disk(Equipo::DISCO_FOTOGRAFIAS)->exists($ruta), 404);

        return Storage::disk(Equipo::DISCO_FOTOGRAFIAS)->response($ruta, basename($ruta), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
