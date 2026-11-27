<?php

namespace App\Http\Controllers;

use App\Services\ExportacionCsvService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CsvController extends Controller
{
    public function exportar(Request $request, string $modulo, ExportacionCsvService $service): StreamedResponse
    {
        return $service->descargar($modulo, $request->query());
    }

    public function plantilla(string $modulo, ExportacionCsvService $service): StreamedResponse
    {
        return $service->plantilla($modulo);
    }
}
