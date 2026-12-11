<?php

namespace Tests\Feature\Insumos;

use App\Models\Carrera;
use App\Models\Insumo;
use App\Models\SolicitudMaterial;
use App\Models\Ubicacion;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\InventarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

class EditarInsumoTest extends TestCase
{
    use RefreshDatabase;

    public function test_editar_ficha_cambia_metadatos_sin_alterar_stock_ni_unidad(): void
    {
        UnidadMedida::firstOrCreate(['clave' => 'unidad'], ['nombre' => 'unidad', 'abreviatura' => 'u', 'permite_decimales' => false, 'activo' => true]);
        $insumo = $this->insumo();
        $nuevaUbicacion = $this->ubicacion('Pañol Secundario');

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalEditar', $insumo->id)
            ->assertSet('nombre', 'Insumo original')
            ->assertSee('Editar Insumo / Material')
            ->assertSee('Las existencias, la unidad, el mínimo y la reserva se modifican desde Ajuste.')
            ->set('nombre', 'Insumo renombrado')
            ->set('ubicacion_id', $nuevaUbicacion->id)
            ->set('stock_actual', 999)
            ->call('guardarInsumo')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalCrear', false);

        $insumo->refresh();
        $this->assertSame('Insumo renombrado', $insumo->nombre);
        $this->assertSame($nuevaUbicacion->id, $insumo->ubicacion_id);
        $this->assertSame(25.0, (float) $insumo->stock_actual);
        $this->assertSame('unidad', $insumo->unidad);
        $this->assertSame(5.0, (float) $insumo->stock_minimo);
        $this->assertDatabaseEmpty('movimientos_inventario');
        $this->assertDatabaseEmpty('cambios_unidad_insumo');
    }

    public function test_nombre_vacio_o_ubicacion_inexistente_rechazan_la_edicion(): void
    {
        $insumo = $this->insumo();

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalEditar', $insumo->id)
            ->set('nombre', '   ')
            ->call('guardarInsumo')
            ->assertHasErrors(['nombre']);

        $this->assertSame('Insumo original', $insumo->fresh()->nombre);

        try {
            app(InventarioService::class)->actualizarFicha($insumo, ['ubicacion_id' => 999999]);
            $this->fail('La ubicación debe existir.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ubicacion_id', $e->errors());
        }
        $this->assertSame($insumo->ubicacion_id, $insumo->fresh()->ubicacion_id);
    }

    public function test_no_se_puede_cambiar_retornable_con_prestamos_pendientes(): void
    {
        $insumo = $this->insumo();
        $solicitud = SolicitudMaterial::create([
            'solicitante_id' => User::factory()->docente()->create()->id,
            'ubicacion_destino_id' => $insumo->ubicacion_id,
            'fecha_solicitud' => now(), 'fecha_requerida' => now()->toDateString(),
            'estado' => 'entregada_abierta',
        ]);
        $solicitud->detalles()->create([
            'insumo_id' => $insumo->id, 'cantidad_solicitada' => 2,
            'cantidad_entregada' => 2, 'cantidad_devuelta' => 0, 'estado_devolucion' => 'pendiente',
        ]);

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalEditar', $insumo->id)
            ->set('es_retornable', true)
            ->call('guardarInsumo')
            ->assertHasErrors(['es_retornable']);

        $this->assertFalse($insumo->fresh()->es_retornable);
    }

    public function test_docente_no_puede_editar_ni_guardar_directamente(): void
    {
        $insumo = $this->insumo();

        Volt::actingAs(User::factory()->docente()->create())->test('pages.inventario.index')
            ->call('abrirModalEditar', $insumo->id)->assertForbidden();

        Volt::actingAs(User::factory()->docente()->create())->test('pages.inventario.index')
            ->call('guardarInsumo')->assertForbidden();
    }

    private function ubicacion(string $nombre = 'Pañol Edición'): Ubicacion
    {
        $carrera = Carrera::firstOrCreate(['codigo' => 'EDICION'], ['nombre' => 'Edición de insumos', 'activa' => true]);

        return Ubicacion::firstOrCreate(['carrera_id' => $carrera->id, 'nombre' => $nombre], ['tipo' => 'panol']);
    }

    private function insumo(): Insumo
    {
        return Insumo::create([
            'codigo_barras' => 'INS-EDITAR', 'nombre' => 'Insumo original', 'unidad' => 'unidad',
            'stock_actual' => 25, 'stock_minimo' => 5, 'ubicacion_id' => $this->ubicacion()->id,
        ]);
    }
}
