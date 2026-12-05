<?php

namespace App\Services;

use App\Models\Falla;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;
use Throwable;

class PdfService
{
    public function __construct(private BarcodeService $barcodeService) {}

    /**
     * Genera el comprobante oficial en PDF para una incidencia técnica.
     */
    public function generarReporteIncidencia(Falla $falla): string
    {
        $falla->loadMissing([
            'equipo.ubicacion.carrera',
            'insumo.ubicacion.carrera',
            'ubicacion.carrera',
            'reportador',
            'atendedor',
            'mantenimientos.proveedor',
        ]);

        $codigoBarras = $falla->equipo?->codigo_barras ?? $falla->insumo?->codigo_barras;

        return $this->renderizarVista('pdf.incidencia', [
            'falla' => $falla,
            'logoDataUri' => $this->logoInstitucionalDataUri(),
            'barcodeDataUri' => $this->codigoBarrasDataUri($codigoBarras),
        ]);
    }

    /**
     * Genera el reporte ejecutivo consolidado de métricas operativas en PDF.
     *
     * @param  array<string, mixed>  $datosMetricas
     */
    public function generarReporteMetricas(array $datosMetricas, string $periodo, User $emisor): string
    {
        return $this->renderizarVista('pdf.metricas', [
            ...$datosMetricas,
            'periodo' => $periodo,
            'emisor' => $emisor,
            'logoDataUri' => $this->logoInstitucionalDataUri(),
        ]);
    }

    /**
     * Renderiza una vista Blade a binario PDF con paginación institucional en el pie.
     *
     * @param  array<string, mixed>  $datos
     */
    protected function renderizarVista(string $vista, array $datos): string
    {
        File::ensureDirectoryExists(storage_path('framework/dompdf'));

        $pdf = Pdf::loadView($vista, $datos)->setPaper('letter', 'portrait');
        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $ancho = $canvas->get_width();
        $alto = $canvas->get_height();

        // Posicionar "Página X de Y" alineado al margen derecho dentro del pie institucional
        $canvas->page_text(
            $ancho - 102,
            $alto - 38,
            'Página {PAGE_NUM} de {PAGE_COUNT}',
            $font,
            7.2,
            [0.392, 0.455, 0.545] // #64748B
        );

        return $pdf->output();
    }

    protected function logoInstitucionalDataUri(): ?string
    {
        $rutaLogo = public_path('images/logo-inacap.svg');
        if (! is_file($rutaLogo)) {
            return null;
        }

        $contenido = file_get_contents($rutaLogo);

        return $contenido !== false
            ? 'data:image/svg+xml;base64,'.base64_encode($contenido)
            : null;
    }

    protected function codigoBarrasDataUri(?string $codigo): ?string
    {
        $limpio = trim((string) $codigo);
        if ($limpio === '') {
            return null;
        }

        try {
            $svg = $this->barcodeService->generarSvg($limpio, 40, 2, false);

            return 'data:image/svg+xml;base64,'.base64_encode($svg);
        } catch (Throwable) {
            return null;
        }
    }
}
