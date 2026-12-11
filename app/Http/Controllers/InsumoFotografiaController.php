<?php

namespace App\Http\Controllers;

use App\Models\Insumo;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InsumoFotografiaController extends Controller
{
    public function __invoke(Insumo $insumo): StreamedResponse
    {
        Gate::authorize('view', $insumo);
        $ruta = trim((string) $insumo->fotografia);
        abort_unless(
            str_starts_with($ruta, Insumo::CARPETA_FOTOGRAFIAS.'/')
            && ! str_contains($ruta, '..')
            && ! str_contains($ruta, '\\')
            && in_array(strtolower(pathinfo($ruta, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true),
            404
        );
        abort_unless(Storage::disk(Insumo::DISCO_FOTOGRAFIAS)->exists($ruta), 404);

        return Storage::disk(Insumo::DISCO_FOTOGRAFIAS)->response($ruta, basename($ruta), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
