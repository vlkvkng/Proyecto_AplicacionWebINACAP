<?php

namespace App\Http\Controllers;

use App\Models\Compra;
use App\Models\Documento;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompraDocumentoController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Compra $compra, Documento $documento): StreamedResponse
    {
        Gate::authorize('view', $compra);
        $documento = $compra->documentos()->whereKey($documento->id)->firstOrFail();
        abort_unless(Storage::disk('local')->exists($documento->ruta), 404);
        abort_unless($documento->verificarIntegridad(), 409, 'Integridad del documento no verificada.');

        return Storage::disk('local')->response($documento->ruta, $documento->nombreDescarga());
    }
}
