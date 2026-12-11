<?php

namespace Tests\Unit\Models;

use App\Models\Documento;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DocumentoTest extends TestCase
{
    public static function rutasDeRespaldos(): array
    {
        return [
            'fotografía de equipo' => ['equipos/fotografias/referencia.png', true, true, 'local'],
            'fotografía de insumo' => ['insumos/fotografias/referencia.png', true, false, 'local'],
            'baja técnica' => ['bajas/documentos/informe.pdf', true, false, 'local'],
            'oferta de cotización' => ['cotizaciones/oferta.pdf', true, false, 'local'],
            'reporte de incidencia' => ['incidencias/reporte.pdf', true, false, 'local'],
            'informe de mantenimiento' => ['mantenimientos/informes/informe.pdf', true, false, 'local'],
            'documento de compra' => ['documentos/compras/factura.pdf', true, false, 'local'],
            'imagen pública' => ['catalogo/imagen.png', false, false, 'public'],
            'prefijo parecido a cotizaciones' => ['cotizaciones-publicas/oferta.pdf', false, false, 'public'],
            'prefijo parecido a fotografías' => ['equipos/fotografias_publicas/referencia.png', false, false, 'public'],
            'sin ruta' => [null, false, false, 'public'],
        ];
    }

    #[DataProvider('rutasDeRespaldos')]
    public function test_clasifica_respaldos_y_fotografias_en_el_disco_correspondiente(?string $ruta, bool $privado, bool $fotografia, string $disco): void
    {
        $documento = new Documento(['ruta' => $ruta]);

        $this->assertSame($privado, $documento->esPrivado());
        $this->assertSame($fotografia, $documento->esFotografiaEquipo());
        $this->assertSame($disco, $documento->disco());
    }

    public static function nombresDeRespaldos(): array
    {
        return [
            'conserva caracteres españoles' => ['Informe técnico Ñ.pdf', 'Informe técnico Ñ.pdf'],
            'ruta relativa' => ['../../Informe Final.pdf', 'Informe Final.pdf'],
            'separadores de Windows' => ['..\\..\\Respaldo.pdf', 'Respaldo.pdf'],
            'saltos de línea' => ["cotizacion\r\n2026.pdf", 'cotizacion_2026.pdf'],
            'caracteres HTML' => ['<informe>.pdf', '_informe_.pdf'],
            'nombre vacío' => ['', 'documento'],
            'nombre nulo' => [null, 'documento'],
            'solo puntos y espacios' => [' . .. ', 'documento'],
        ];
    }

    #[DataProvider('nombresDeRespaldos')]
    public function test_nombre_de_descarga_es_seguro_y_tiene_un_valor_de_respaldo(?string $original, string $esperado): void
    {
        $documento = new Documento(['nombre_original' => $original]);

        $this->assertSame($esperado, $documento->nombreDescarga());
    }
}
