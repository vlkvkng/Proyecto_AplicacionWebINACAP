<?php

namespace App\Http\Controllers;

use App\Services\DashboardMetricasService;
use App\Services\PdfService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;

class MetricasPdfController extends Controller
{
    public function __invoke(
        Request $request,
        DashboardMetricasService $metricasService,
        PdfService $pdfService
    ): Response {
        $usuario = $request->user();
        abort_unless($usuario && $usuario->activo && $usuario->isAdmin(), 403);

        $validados = Validator::make($request->query(), [
            'periodo' => ['nullable', Rule::in(['30_dias', 'semestre', 'anio', 'historico'])],
        ])->validate();

        $periodo = (string) ($validados['periodo'] ?? '30_dias');

        $datos = [
            'puntualidad' => $metricasService->obtenerMetricasPuntualidadEstudiantes($periodo),
            'resumenGeneral' => $metricasService->obtenerResumenGeneral($periodo),
            'distribucionHoraria' => $metricasService->obtenerDistribucionHoraria($periodo),
            'topMateriales' => $metricasService->obtenerTopMateriales(5, $periodo),
            'topFallas' => $metricasService->obtenerTopEquiposConFallas(8, $periodo),
            'resumenMantenimientos' => $metricasService->obtenerResumenMantenimientosYBajas($periodo),
            'resumenPresupuesto' => $metricasService->obtenerMetricasPresupuestosYCompras($periodo),
        ];

        $pdfContenido = $pdfService->generarReporteMetricas($datos, $periodo, $usuario);
        $nombreArchivo = 'Reporte_Metricas_INACAP_'.$periodo.'_'.now()->format('Y-m-d').'.pdf';

        return response($pdfContenido, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $nombreArchivo),
            'Content-Length' => (string) strlen($pdfContenido),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
