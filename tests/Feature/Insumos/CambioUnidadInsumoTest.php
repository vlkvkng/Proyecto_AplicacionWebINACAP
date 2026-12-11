<?php

namespace Tests\Feature\Insumos;

use App\Models\Carrera;
use App\Models\Compra;
use App\Models\CompraDetalle;
use App\Models\Insumo;
use App\Models\MovimientoInventario;
use App\Models\Proveedor;
use App\Models\SolicitudMaterial;
use App\Models\Ubicacion;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\DashboardMetricasService;
use App\Services\InventarioService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CambioUnidadInsumoTest extends TestCase
{
    use RefreshDatabase;

    public function test_cambio_manual_guarda_stock_umbrales_y_auditoria_sin_reinterpretar_historial(): void
    {
        $this->freezeTime();
        $insumo = $this->insumo();
        $admin = User::factory()->admin()->create();
        $historica = $this->solicitud($insumo, 'cerrada');
        $detalle = $historica->detalles()->create([
            'insumo_id' => $insumo->id, 'cantidad_solicitada' => 1.5, 'cantidad_entregada' => 1.5,
            'cantidad_devuelta' => 0, 'estado_devolucion' => 'no_aplica',
        ]);
        $movimiento = MovimientoInventario::create([
            'insumo_id' => $insumo->id, 'usuario_id' => $admin->id,
            'tipo' => 'salida_consumo', 'cantidad' => 1.5, 'fecha' => now(),
        ]);
        $detalleCompra = $this->compra($insumo, 2.5);
        $fechaHistorica = $detalle->updated_at->format('Y-m-d H:i:s');
        $this->travel(1)->hours();

        $cambio = app(InventarioService::class)->cambiarUnidadConStock($insumo, 'unidad', 250, $admin, 'Conteo físico de unidades individuales.', [
            'stock_minimo' => 10, 'stock_minimo_clases' => 5,
        ]);

        $this->assertSame('unidad', $insumo->fresh()->unidad);
        $this->assertSame(250.0, (float) $insumo->fresh()->stock_actual);
        $this->assertSame(10.0, (float) $insumo->fresh()->stock_minimo);
        $this->assertSame(5.0, (float) $insumo->fresh()->stock_minimo_clases);
        $this->assertSame($admin->id, $cambio->usuario_id);
        $this->assertSame('bobina', $cambio->unidad_anterior);
        $this->assertSame('unidad', $cambio->unidad_nueva);
        $this->assertSame(2.5, (float) $cambio->stock_anterior);
        $this->assertSame('Conteo físico de unidades individuales.', $cambio->justificacion);
        $this->assertSame('bobina', $detalle->fresh()->unidadMedida());
        $this->assertSame($fechaHistorica, $detalle->fresh()->updated_at->format('Y-m-d H:i:s'));
        $this->assertSame('bobina', $detalleCompra->fresh()->unidadMedida());
        $this->assertSame('bobina', $movimiento->fresh()->unidad);
        $this->assertSame(1.5, (float) $movimiento->fresh()->cantidad);
        $this->assertDatabaseCount('movimientos_inventario', 1);

        $this->actingAs($admin);
        Volt::test('pages.solicitudes.index')->assertSee('1,5 bobina');
        Volt::test('pages.compras.index')->call('verDetalle', $detalleCompra->compra_id)->assertSee('2,5 bobina');
        Volt::test('pages.inventario.index')->call('abrirModalMovimiento', $insumo->id, 'ajuste')
            ->assertSee('Último cambio de unidad')->assertSee('2,5 bobina')->assertSee('250 unidad');

        $nuevoMovimiento = app(InventarioService::class)->registrarIngreso($insumo->fresh(), 2, $admin);
        $this->assertSame('unidad', $nuevoMovimiento->unidad);
        $this->assertSame(252.0, (float) $insumo->fresh()->stock_actual);
        $top = app(DashboardMetricasService::class)->obtenerTopMateriales(5, 'historico');
        $this->assertSame('bobina', $top['insumos']->first()->unidad);
        $this->assertSame(1.5, (float) $top['insumos']->first()->total_entregado);
    }

    public static function fraccionesNoPermitidas(): array
    {
        return [
            'stock fraccionario' => [1.5, 1, 0, 'cantidadMovimiento'],
            'mínimo fraccionario' => [10, 0.5, 0, 'stock_minimo'],
            'reserva fraccionaria' => [10, 1, 0.5, 'stock_minimo_clases'],
        ];
    }

    #[DataProvider('fraccionesNoPermitidas')]
    public function test_unidad_indivisible_rechaza_decimales_en_cualquier_cantidad(float $stock, float $minimo, float $reserva, string $campo): void
    {
        $insumo = $this->insumo();
        $admin = User::factory()->admin()->create();

        try {
            app(InventarioService::class)->cambiarUnidadConStock($insumo, 'unidad', $stock, $admin, 'Nuevo conteo', [
                'stock_minimo' => $minimo, 'stock_minimo_clases' => $reserva,
            ]);
            $this->fail('No se deben redondear automáticamente las cantidades fraccionarias.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('solo admite cantidades enteras', $e->errors()[$campo][0]);
        }

        $this->assertSame('bobina', $insumo->fresh()->unidad);
        $this->assertSame(2.5, (float) $insumo->fresh()->stock_actual);
        $this->assertDatabaseEmpty('cambios_unidad_insumo');
    }

    public static function cantidadesObligatorias(): array
    {
        return [
            'sin conteo' => [null, ['stock_minimo' => 1, 'stock_minimo_clases' => 0], 'Motivo', 'cantidadMovimiento'],
            'sin mínimo' => [10, ['stock_minimo_clases' => 0], 'Motivo', 'stock_minimo'],
            'sin reserva' => [10, ['stock_minimo' => 1], 'Motivo', 'stock_minimo_clases'],
            'sin justificación' => [10, ['stock_minimo' => 1, 'stock_minimo_clases' => 0], '   ', 'justificacionAjuste'],
        ];
    }

    #[DataProvider('cantidadesObligatorias')]
    public function test_conversion_exige_conteo_umbrales_y_motivo(?float $stock, array $umbrales, string $justificacion, string $campo): void
    {
        $insumo = $this->insumo();
        try {
            app(InventarioService::class)->cambiarUnidadConStock($insumo, 'unidad', $stock, User::factory()->admin()->create(), $justificacion, $umbrales);
            $this->fail('El cambio de unidad requiere todos los valores nuevos y su justificación.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($campo, $e->errors());
        }
        $this->assertSame('bobina', $insumo->fresh()->unidad);
        $this->assertDatabaseEmpty('cambios_unidad_insumo');
    }

    public static function pendientes(): array
    {
        return [
            'solicitud pendiente' => ['pendiente', 0, 'no_aplica'],
            'solicitud aprobada' => ['aprobada', 0, 'no_aplica'],
            'préstamo abierto' => ['entregada_abierta', 1, 'pendiente'],
            'devolución aún pendiente' => ['cerrada', 1, 'pendiente'],
        ];
    }

    #[DataProvider('pendientes')]
    public function test_bloquea_conversion_con_solicitudes_o_devoluciones_pendientes(string $estado, float $entregada, string $devolucion): void
    {
        $insumo = $this->insumo();
        $solicitud = $this->solicitud($insumo, $estado);
        $solicitud->detalles()->create([
            'insumo_id' => $insumo->id, 'cantidad_solicitada' => 1,
            'cantidad_entregada' => $entregada, 'cantidad_devuelta' => 0, 'estado_devolucion' => $devolucion,
        ]);

        $this->assertConversionBloqueada($insumo);
    }

    public function test_compra_por_recibir_bloquea_conversion(): void
    {
        $insumo = $this->insumo();
        $this->compra($insumo, 1);

        $this->assertConversionBloqueada($insumo);
    }

    public function test_docente_no_puede_convertir_unidades(): void
    {
        $insumo = $this->insumo();
        try {
            app(InventarioService::class)->cambiarUnidadConStock($insumo, 'unidad', 250, User::factory()->docente()->create(), 'Conteo', ['stock_minimo' => 1, 'stock_minimo_clases' => 0]);
            $this->fail('Un docente no puede cambiar las unidades del inventario.');
        } catch (AuthorizationException) {
            $this->assertSame('bobina', $insumo->fresh()->unidad);
        }
        $this->assertDatabaseEmpty('cambios_unidad_insumo');
    }

    public function test_cambiar_unidad_desde_actualizacion_generica_no_elude_validaciones(): void
    {
        $insumo = $this->insumo();
        try {
            app(InventarioService::class)->actualizarInsumo($insumo, ['unidad' => 'unidad', 'stock_actual' => 3]);
            $this->fail('La unidad solo se debe cambiar mediante el ajuste completo.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('unidad', $e->errors());
        }
        $this->assertSame('bobina', $insumo->fresh()->unidad);
    }

    public function test_formulario_limpia_cantidades_y_exige_enteros_para_la_unidad_seleccionada(): void
    {
        $insumo = $this->insumo();
        $component = Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalMovimiento', $insumo->id, 'ajuste')
            ->set('unidadAjuste', 'unidad')
            ->assertSet('cantidadMovimiento', null)->assertSet('minimoReposicion', '')->assertSet('reservaClases', '')
            ->call('procesarMovimiento')->assertHasErrors(['cantidadMovimiento'])
            ->set('cantidadMovimiento', 250)->set('minimoReposicion', '10')->set('reservaClases', '0')
            ->call('procesarMovimiento')->assertHasErrors(['justificacionAjuste'])
            ->set('justificacionAjuste', 'Conteo físico de unidades individuales')
            ->call('procesarMovimiento')->assertHasNoErrors()->assertSet('mostrarModalMovimiento', false);

        $this->assertSame('unidad', $insumo->fresh()->unidad);
        $this->assertSame(250.0, (float) $insumo->fresh()->stock_actual);
        $this->assertDatabaseCount('cambios_unidad_insumo', 1);
        $this->assertDatabaseEmpty('movimientos_inventario');
        $component->call('abrirModalMovimiento', $insumo->id, 'ajuste')->assertSee('Último cambio de unidad');
    }

    public function test_un_formulario_desactualizado_no_reinterpreta_el_stock_en_otra_unidad(): void
    {
        $insumo = $this->insumo();
        $panolero = User::factory()->panolero()->create();
        $component = Volt::actingAs($panolero)->test('pages.inventario.index')
            ->call('abrirModalMovimiento', $insumo->id, 'ajuste');
        app(InventarioService::class)->cambiarUnidadConStock($insumo, 'unidad', 250, $panolero, 'Otro operador contó unidades', ['stock_minimo' => 10, 'stock_minimo_clases' => 0]);

        $component->set('cantidadMovimiento', 3)->call('procesarMovimiento')->assertHasErrors(['unidadAjuste']);

        $this->assertSame(250.0, (float) $insumo->fresh()->stock_actual);
        $this->assertDatabaseCount('cambios_unidad_insumo', 1);
    }

    public function test_puede_cambiar_a_unidad_decimal_sin_redondear_el_conteo(): void
    {
        $insumo = $this->insumo();
        $insumo->update(['unidad' => 'unidad', 'stock_actual' => 25, 'stock_minimo' => 5, 'stock_minimo_clases' => 0]);

        app(InventarioService::class)->cambiarUnidadConStock($insumo, 'bobina', 2.5, User::factory()->panolero()->create(), 'Conteo de bobinas parciales', ['stock_minimo' => 0.5, 'stock_minimo_clases' => 0.25]);

        $this->assertSame('bobina', $insumo->fresh()->unidad);
        $this->assertSame(2.5, (float) $insumo->fresh()->stock_actual);
        $this->assertSame(0.25, (float) $insumo->fresh()->stock_minimo_clases);
    }

    public function test_unidad_inactiva_no_puede_seleccionarse_desde_el_backend(): void
    {
        $insumo = $this->insumo();
        UnidadMedida::where('clave', 'unidad')->update(['activo' => false]);

        try {
            app(InventarioService::class)->cambiarUnidadConStock($insumo, 'unidad', 250, User::factory()->admin()->create(), 'Conteo físico', ['stock_minimo' => 10, 'stock_minimo_clases' => 0]);
            $this->fail('La unidad seleccionada está inactiva.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('unidadAjuste', $e->errors());
        }
        $this->assertSame('bobina', $insumo->fresh()->unidad);
        $this->assertDatabaseEmpty('cambios_unidad_insumo');
    }

    public function test_actualizacion_generica_desactualizada_no_revierte_una_conversion(): void
    {
        $insumo = $this->insumo();
        $service = app(InventarioService::class);
        $service->cambiarUnidadConStock($insumo, 'unidad', 250, User::factory()->admin()->create(), 'Conteo físico', ['stock_minimo' => 10, 'stock_minimo_clases' => 0]);

        try {
            $service->actualizarInsumo($insumo, ['unidad' => 'bobina']);
            $this->fail('Un objeto viejo no debe cambiar la unidad sin un nuevo ajuste auditado.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('unidad', $e->errors());
        }
        $this->assertSame('unidad', $insumo->fresh()->unidad);
        $this->assertDatabaseCount('cambios_unidad_insumo', 1);
    }

    private function assertConversionBloqueada(Insumo $insumo): void
    {
        try {
            app(InventarioService::class)->cambiarUnidadConStock($insumo, 'unidad', 250, User::factory()->admin()->create(), 'Conteo físico', ['stock_minimo' => 10, 'stock_minimo_clases' => 0]);
            $this->fail('No debe convertir unidades con operaciones pendientes.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('pendientes', $e->errors()['unidadAjuste'][0]);
        }
        $this->assertSame('bobina', $insumo->fresh()->unidad);
        $this->assertSame(2.5, (float) $insumo->fresh()->stock_actual);
        $this->assertDatabaseEmpty('cambios_unidad_insumo');
    }

    private function insumo(): Insumo
    {
        UnidadMedida::firstOrCreate(['clave' => 'bobina'], ['nombre' => 'bobina', 'abreviatura' => 'bob', 'permite_decimales' => true, 'activo' => true]);
        $carrera = Carrera::create(['codigo' => 'UNIDADES', 'nombre' => 'Cambio de unidades', 'activa' => true]);
        $ubicacion = Ubicacion::create(['carrera_id' => $carrera->id, 'nombre' => 'Pañol Unidades', 'tipo' => 'panol']);

        return Insumo::create([
            'codigo_barras' => 'INS-UNIDADES', 'nombre' => 'Material con unidad ajustable', 'unidad' => 'bobina',
            'stock_actual' => 2.5, 'stock_minimo' => 1.5, 'stock_minimo_clases' => 0.5, 'ubicacion_id' => $ubicacion->id,
        ]);
    }

    private function solicitud(Insumo $insumo, string $estado): SolicitudMaterial
    {
        return SolicitudMaterial::create([
            'solicitante_id' => User::factory()->docente()->create()->id, 'ubicacion_destino_id' => $insumo->ubicacion_id,
            'fecha_solicitud' => now(), 'fecha_requerida' => now()->toDateString(), 'estado' => $estado,
        ]);
    }

    private function compra(Insumo $insumo, float $recibida): CompraDetalle
    {
        $proveedor = Proveedor::create(['razon_social' => 'Proveedor prueba', 'rut' => '76.123.456-7', 'correo' => 'unidad@example.com', 'tipo' => 'insumos', 'activo' => true]);
        $compra = Compra::create([
            'proveedor_id' => $proveedor->id, 'carrera_id' => $insumo->ubicacion->carrera_id,
            'numero_documento' => 'FACT-UNIDAD', 'fecha' => now()->toDateString(), 'monto_total' => 25,
            'estado' => $recibida < 2.5 ? 'pendiente_recepcion' : 'ingresada_inventario',
        ]);

        return $compra->detalles()->create([
            'insumo_id' => $insumo->id, 'tipo_item' => 'insumo', 'descripcion' => 'Compra histórica',
            'cantidad' => 2.5, 'cantidad_recibida' => $recibida, 'costo_unitario' => 10, 'impuesto' => 0,
        ]);
    }
}
