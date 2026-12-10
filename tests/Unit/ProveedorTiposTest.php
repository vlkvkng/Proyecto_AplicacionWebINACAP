<?php

namespace Tests\Unit;

use App\Models\Proveedor;
use PHPUnit\Framework\TestCase;

class ProveedorTiposTest extends TestCase
{
    public function test_catalogo_de_tipos_incluye_equipos_y_ambos_como_todos_los_rubros(): void
    {
        $this->assertSame(
            ['insumos', 'equipos', 'mantenimiento', 'ambos'],
            array_keys(Proveedor::TIPOS)
        );

        $this->assertSame('Equipos y Hardware', Proveedor::TIPOS['equipos']);
        $this->assertSame('Todos los rubros', Proveedor::TIPOS['ambos']);
    }
}
