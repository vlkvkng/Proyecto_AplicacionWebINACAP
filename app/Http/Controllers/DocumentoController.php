<?php

namespace App\Http\Controllers;

use App\Models\Documento;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentoController extends Controller
{
    public function __invoke(Documento $documento): StreamedResponse
    {
        $documentable = $documento->documentable;

        abort_unless($documentable && method_exists($documentable, 'documentos'), 404);

        $documento = $documentable->documentos()->whereKey($documento->id)->firstOrFail();

        Gate::authorize('view', $documentable);

        abort_unless(Storage::disk('local')->exists($documento->ruta), 404);
        abort_unless($documento->verificarIntegridad(), 409, 'Integridad del documento no verificada.');

        return Storage::disk('local')->response($documento->ruta, $documento->nombreDescarga());
    }
}
