<?php

namespace Tests\Unit;

use App\Models\SolicitudCotizacion;
use App\Services\CotizacionService;
use App\Services\PresupuestoService;
use PHPUnit\Framework\TestCase;

class CotizacionServiceRubrosTest extends TestCase
{
    public function test_mensaje_de_rubro_proveedor_corresponde_al_tipo_de_solicitud(): void
    {
        $service = new class(new PresupuestoService) extends CotizacionService
        {
            public function descripcion(SolicitudCotizacion $solicitud): string
            {
                return $this->descripcionRubroProveedor($solicitud);
            }
        };

        $this->assertSame(
            'de rubro Insumos o habilitados para todos los rubros',
            $service->descripcion(new SolicitudCotizacion(['tipo' => 'insumos']))
        );
        $this->assertSame(
            'de rubro Equipos o habilitados para todos los rubros',
            $service->descripcion(new SolicitudCotizacion(['tipo' => 'equipos']))
        );
        $this->assertSame(
            'de rubro Mantenimiento o habilitados para todos los rubros',
            $service->descripcion(new SolicitudCotizacion(['tipo' => 'mantenimiento']))
        );
    }
}
