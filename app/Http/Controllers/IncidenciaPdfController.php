<?php

namespace App\Http\Controllers;

use App\Models\Falla;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IncidenciaPdfController extends Controller
{
    public function __invoke(Falla $falla): StreamedResponse
    {
        Gate::authorize('view', $falla);

        $documento = $falla->documentos()
            ->where('ruta', 'like', 'incidencias/%')
            ->latest('id')
            ->first();

        $ruta = $documento?->ruta ?? "incidencias/Reporte_Incidencia_{$falla->id}.pdf";
        abort_unless(Storage::disk('local')->exists($ruta), 404);
        abort_unless(! $documento || $documento->verificarIntegridad(), 409, 'Integridad del documento no verificada.');

        return Storage::disk('local')->response($ruta, $documento?->nombreDescarga() ?? "Reporte_Incidencia_{$falla->id}.pdf");
    }
}
