<?php

namespace Tests\Unit;

use App\Models\SolicitudCotizacion;
use PHPUnit\Framework\TestCase;

class SolicitudCotizacionRubrosTest extends TestCase
{
    public function test_rubros_proveedor_permitidos_segun_tipo_de_solicitud(): void
    {
        $casos = [
            'insumos' => ['insumos', 'ambos'],
            'equipos' => ['equipos', 'ambos'],
            'mantenimiento' => ['mantenimiento', 'ambos'],
        ];

        foreach ($casos as $tipo => $esperados) {
            $solicitud = new SolicitudCotizacion(['tipo' => $tipo]);

            $this->assertSame($esperados, $solicitud->rubrosProveedorPermitidos(), "Rubros incorrectos para el tipo {$tipo}");
        }
    }

    public function test_identifica_solicitudes_de_equipos_y_mantenimiento(): void
    {
        $equipos = new SolicitudCotizacion(['tipo' => 'equipos']);
        $mantenimiento = new SolicitudCotizacion(['tipo' => 'mantenimiento']);

        $this->assertTrue($equipos->esEquipos());
        $this->assertFalse($equipos->esMantenimiento());
        $this->assertTrue($mantenimiento->esMantenimiento());
        $this->assertFalse($mantenimiento->esEquipos());
    }
}
