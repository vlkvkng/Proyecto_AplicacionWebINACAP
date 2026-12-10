<?php

namespace Tests\Feature\Cotizaciones;

use App\Jobs\DespacharCotizacionJob;
use App\Mail\SolicitudCotizacionMailable;
use App\Models\AreaProveedor;
use App\Models\Carrera;
use App\Models\Cotizacion;
use App\Models\Equipo;
use App\Models\Falla;
use App\Models\Mantenimiento;
use App\Models\Proveedor;
use App\Models\SolicitudCotizacion;
use App\Models\Ubicacion;
use App\Models\User;
use App\Services\CompraService;
use App\Services\CotizacionService;
use App\Services\PresupuestoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

class CotizacionMantenimientoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $panolero;

    private User $docente;

    private Carrera $carrera;

    private Ubicacion $ubicacion;

    private Equipo $equipoA;

    private Equipo $equipoB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'rol' => 'administrador',
            'activo' => true,
        ]);

        $this->panolero = User::factory()->create([
            'rol' => 'encargado_panol',
            'activo' => true,
        ]);

        $this->docente = User::factory()->create([
            'rol' => 'docente',
            'activo' => true,
        ]);

        $this->carrera = Carrera::create([
            'codigo' => 'MEC-2026',
            'nombre' => 'Ingeniería en Automatización y Control',
            'activa' => true,
        ]);

        $this->ubicacion = Ubicacion::create([
            'carrera_id' => $this->carrera->id,
            'nombre' => 'Laboratorio Instrumentación L2',
            'codigo' => 'L2-INST',
            'tipo' => 'laboratorio',
        ]);

        $this->equipoA = Equipo::create([
            'codigo_barras' => 'EQ-OSC-9001',
            'nombre' => 'Osciloscopio Tektronix TBS1052B',
            'marca' => 'Tektronix',
            'modelo' => 'TBS1052B',
            'numero_serie' => 'SN-TEK-9001',
            'ubicacion_id' => $this->ubicacion->id,
            'estado' => 'disponible',
            'criticidad' => 'alta',
            'requiere_calibracion' => true,
        ]);

        $this->equipoB = Equipo::create([
            'codigo_barras' => 'EQ-FLK-9002',
            'nombre' => 'Multímetro Fluke 87V',
            'marca' => 'Fluke',
            'modelo' => '87V',
            'numero_serie' => 'SN-FLK-9002',
            'ubicacion_id' => $this->ubicacion->id,
            'estado' => 'disponible',
            'criticidad' => 'media',
            'requiere_calibracion' => true,
        ]);

        app(PresupuestoService::class)->obtenerOCrearPresupuesto($this->carrera, (int) date('Y'), 3000000);
    }

    public function test_solicitud_mantenimiento_filtra_proveedores_tecnicos_y_especialidad(): void
    {
        Queue::fake();

        $areaCalibracion = AreaProveedor::create(['nombre' => 'Calibración Instrumental', 'clave' => 'calibracion']);
        $areaMecanica = AreaProveedor::create(['nombre' => 'Mecánica Pesada', 'clave' => 'mecanica']);

        $provInsumos = Proveedor::create([
            'razon_social' => 'Insumos Generales SpA',
            'rut' => '76.111.222-3',
            'correo' => 'ventas@insumosgen.cl',
            'tipo' => 'insumos',
            'activo' => true,
        ]);

        $provCalibracion = Proveedor::create([
            'razon_social' => 'Metrología Austral Ltda.',
            'rut' => '76.222.333-4',
            'correo' => 'servicio@metrologia.cl',
            'tipo' => 'mantenimiento',
            'activo' => true,
        ]);
        $provCalibracion->areas()->sync([$areaCalibracion->id]);

        $provMecanico = Proveedor::create([
            'razon_social' => 'Taller Mecánico Sur SpA',
            'rut' => '76.333.444-5',
            'correo' => 'taller@mecanicosur.cl',
            'tipo' => 'ambos',
            'activo' => true,
        ]);
        $provMecanico->areas()->sync([$areaMecanica->id]);

        $mant = Mantenimiento::create([
            'equipo_id' => $this->equipoA->id,
            'tipo' => 'preventivo',
            'subtipo' => 'REV-C',
            'frecuencia' => 'anual',
            'fecha_programada' => now()->addDays(15)->toDateString(),
            'estado' => 'programado',
        ]);

        $this->actingAs($this->admin);

        $component = Volt::test('pages.cotizaciones.index')
            ->call('abrirModalSolicitud')
            ->set('carrera_id', $this->carrera->id)
            ->set('tipo', 'mantenimiento')
            ->assertSee('Metrología Austral Ltda.')
            ->assertSee('Taller Mecánico Sur SpA')
            ->assertDontSee('Insumos Generales SpA');

        $seleccionadosSinFiltro = $component->get('proveedoresSeleccionados');
        $this->assertContains((string) $provCalibracion->id, $seleccionadosSinFiltro);
        $this->assertContains((string) $provMecanico->id, $seleccionadosSinFiltro);
        $this->assertNotContains((string) $provInsumos->id, $seleccionadosSinFiltro);

        // Filtrar por especialidad de calibración
        $component->set('filtroAreaId', $areaCalibracion->id);
        $seleccionadosFiltrados = $component->get('proveedoresSeleccionados');
        $this->assertEquals([(string) $provCalibracion->id], $seleccionadosFiltrados);

        $component->set('mantenimientosSeleccionados', [(string) $mant->id])
            ->set('descripcion', 'Calibración anual certificada para osciloscopio de laboratorio.')
            ->call('guardarSolicitud')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('solicitudes_cotizacion', [
            'carrera_id' => $this->carrera->id,
            'tipo' => 'mantenimiento',
            'estado' => 'enviada',
        ]);

        $solicitud = SolicitudCotizacion::latest('id')->first();
        $this->assertDatabaseHas('mantenimiento_solicitud_cotizacion', [
            'solicitud_cotizacion_id' => $solicitud->id,
            'mantenimiento_id' => $mant->id,
        ]);

        Queue::assertPushed(DespacharCotizacionJob::class, 1);
    }

    public function test_backend_rechaza_proveedor_insumos_y_validaciones_en_cotizacion_mantenimiento(): void
    {
        Queue::fake();
        $service = app(CotizacionService::class);

        $provInsumos = Proveedor::create([
            'razon_social' => 'Solo Insumos SpA',
            'rut' => '76.444.555-6',
            'correo' => 'insumos@solo.cl',
            'tipo' => 'insumos',
            'activo' => true,
        ]);

        $provMant = Proveedor::create([
            'razon_social' => 'Servicio Técnico Autorizado Ltda.',
            'rut' => '76.555.666-7',
            'correo' => 'tecnico@autorizado.cl',
            'tipo' => 'mantenimiento',
            'activo' => true,
        ]);

        $solicitud = $service->crearSolicitudCotizacion([
            'carrera_id' => $this->carrera->id,
            'tipo' => 'mantenimiento',
            'descripcion' => 'Reparación de fuente de poder en osciloscopio.',
        ], $this->admin);

        // Rechaza despacho a proveedor de insumos
        try {
            $service->despacharSolicitudProveedores($solicitud, [$provInsumos->id]);
            $this->fail('Debió rechazar proveedor de insumos en solicitud de mantenimiento.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('proveedores', $e->errors());
        }

        $service->despacharSolicitudProveedores($solicitud, [$provMant->id]);

        // Rechaza registrar cotización de proveedor de insumos
        try {
            $service->registrarCotizacion($solicitud->fresh(), $provInsumos, 120000, now()->toDateString());
            $this->fail('Debió rechazar registro de proveedor de insumos en mantenimiento.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('proveedorCotizacionId', $e->errors());
        }

        // Rechaza plazo inválido
        try {
            $service->registrarCotizacion($solicitud->fresh(), $provMant, 120000, now()->toDateString(), null, $this->admin, 0);
            $this->fail('Debió rechazar plazo menor a 1 día.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('plazoEntregaDias', $e->errors());
        }
    }

    public function test_correo_cotizacion_mantenimiento_incluye_equipos_y_texto_tecnico(): void
    {
        $service = app(CotizacionService::class);
        $mant = Mantenimiento::create([
            'equipo_id' => $this->equipoA->id,
            'tipo' => 'correctivo',
            'subtipo' => 'MC-PLAN',
            'frecuencia' => 'no_aplica',
            'fecha_programada' => now()->addDays(3)->toDateString(),
            'estado' => 'programado',
        ]);

        $solicitud = $service->crearSolicitudCotizacion([
            'carrera_id' => $this->carrera->id,
            'tipo' => 'mantenimiento',
            'descripcion' => 'Revisión de canal de entrada y calibración.',
            'mantenimientos_ids' => [$mant->id],
        ], $this->admin);

        $proveedor = Proveedor::create([
            'razon_social' => 'Electrónica Temuco ST',
            'rut' => '76.666.777-8',
            'correo' => 'contacto@electronicast.cl',
            'tipo' => 'mantenimiento',
            'activo' => true,
        ]);

        $mailable = new SolicitudCotizacionMailable($solicitud, $proveedor);
        $mailable->assertHasSubject("Solicitud de Cotización de Mantenimiento #{$solicitud->id} - INACAP Sede Temuco");
        $mailable->assertSeeInHtml('servicio de mantenimiento técnico');
        $mailable->assertSeeInHtml($this->equipoA->nombre);
        $mailable->assertSeeInHtml($this->equipoA->numero_serie);
        $mailable->assertSeeInHtml('garantía aplicable');
    }

    public function test_flujo_completo_panolero_solicita_admin_despacha_adjudica_y_asigna_tecnico(): void
    {
        Queue::fake();

        $prov1 = Proveedor::create([
            'razon_social' => 'Técnicos del Sur SpA',
            'rut' => '77.101.202-1',
            'correo' => 'st1@sur.cl',
            'tipo' => 'mantenimiento',
            'activo' => true,
        ]);
        $prov2 = Proveedor::create([
            'razon_social' => 'Calibraciones Araucanía Ltda.',
            'rut' => '77.202.303-2',
            'correo' => 'st2@araucania.cl',
            'tipo' => 'ambos',
            'activo' => true,
        ]);

        $mant1 = Mantenimiento::create([
            'equipo_id' => $this->equipoA->id,
            'tipo' => 'preventivo',
            'subtipo' => 'REV-C',
            'frecuencia' => 'anual',
            'fecha_programada' => now()->addDays(20)->toDateString(),
            'estado' => 'programado',
            'observaciones' => 'Calibración trazable.',
        ]);

        $mant2 = Mantenimiento::create([
            'equipo_id' => $this->equipoB->id,
            'tipo' => 'preventivo',
            'subtipo' => 'REV-C',
            'frecuencia' => 'anual',
            'fecha_programada' => now()->addDays(20)->toDateString(),
            'estado' => 'programado',
        ]);

        // 1. Pañolero solicita cotización en borrador desde Mantenimientos y no accede a admin.cotizaciones
        $this->actingAs($this->panolero);
        $this->get(route('admin.cotizaciones'))->assertStatus(403);

        Volt::test('pages.mantenimientos.index')
            ->assertSee('Mantenimiento Interno')
            ->assertSee('Solicitar Cotización')
            ->call('abrirModalSolicitarCotizacion', $mant1->id)
            ->assertSet('mostrarModalSolicitarCotizacion', true)
            ->call('enviarSolicitudCotizacionMantenimiento')
            ->assertHasNoErrors()
            ->assertSee('Cotización solicitada');

        $solicitud = SolicitudCotizacion::latest('id')->first();
        $this->assertNotNull($solicitud);
        $this->assertEquals('mantenimiento', $solicitud->tipo);
        $this->assertEquals('borrador', $solicitud->estado);

        // Vincular también el segundo mantenimiento para validar asignación en lote
        $solicitud->mantenimientos()->syncWithoutDetaching([$mant2->id]);

        // 2. Administrador despacha la solicitud en borrador, registra 2 propuestas y adjudica la más rápida/económica
        $this->actingAs($this->admin);

        $adminVolt = Volt::test('pages.cotizaciones.index')
            ->assertSee('Despachar a Proveedores')
            ->call('abrirModalDespachar', $solicitud->id)
            ->assertSet('mostrarModalDespachar', true)
            ->call('confirmarDespachoBorrador')
            ->assertHasNoErrors();

        $this->assertEquals('enviada', $solicitud->fresh()->estado);
        Queue::assertPushed(DespacharCotizacionJob::class, 2);

        $adminVolt->call('abrirCargaCotizacion', $solicitud->id)
            ->set('proveedorCotizacionId', $prov1->id)
            ->set('montoCotizacion', 180000)
            ->set('plazoEntregaDias', 3)
            ->set('garantiaMeses', 6)
            ->set('observacionesCotizacion', 'Retiro en sede y certificado trazable.')
            ->call('guardarCotizacion')
            ->assertHasNoErrors();

        $adminVolt->call('abrirCargaCotizacion', $solicitud->id)
            ->set('proveedorCotizacionId', $prov2->id)
            ->set('montoCotizacion', 240000)
            ->set('plazoEntregaDias', 7)
            ->set('garantiaMeses', 12)
            ->set('observacionesCotizacion', 'Servicio en laboratorio externo.')
            ->call('guardarCotizacion')
            ->assertHasNoErrors()
            ->assertSee('Menor precio')
            ->assertSee('Menor plazo');

        $cotGanadora = Cotizacion::where('solicitud_cotizacion_id', $solicitud->id)
            ->where('proveedor_id', $prov1->id)
            ->firstOrFail();

        $adminVolt->call('abrirModalAdjudicar', $cotGanadora->id)
            ->set('justificacionAdjudicacion', 'Menor precio y plazo con calibración trazable y retiro en sede.')
            ->call('confirmarAdjudicacion')
            ->assertHasNoErrors()
            ->assertSee('Menor precio y plazo con calibración trazable y retiro en sede.')
            ->assertSee('Registrar Factura / Gasto');

        // 3. Verificación automática en Mantenimientos: proveedor ganador asignado a ambos mantenimientos
        $this->assertEquals('adjudicada', $solicitud->fresh()->estado);
        $this->assertEquals($prov1->id, $mant1->fresh()->proveedor_id);
        $this->assertEquals($prov1->id, $mant2->fresh()->proveedor_id);

        // Pañolero ahora ve el proveedor asignado en Mantenimientos
        $this->actingAs($this->panolero);
        Volt::test('pages.mantenimientos.index')
            ->assertSee('Técnicos del Sur SpA')
            ->assertSee('Adjudicada');
    }

    public function test_cierre_financiero_desde_adjudicacion_descuenta_presupuesto_sin_tocar_inventario(): void
    {
        $service = app(CotizacionService::class);
        $prov1 = Proveedor::create([
            'razon_social' => 'Servicio Técnico Integral',
            'rut' => '77.404.505-6',
            'correo' => 'st@integral.cl',
            'tipo' => 'mantenimiento',
            'activo' => true,
        ]);
        $prov2 = Proveedor::create([
            'razon_social' => 'Soporte Electrónico Ltda.',
            'rut' => '77.505.606-7',
            'correo' => 'soporte@electronico.cl',
            'tipo' => 'mantenimiento',
            'activo' => true,
        ]);

        $solicitud = $service->crearSolicitudCotizacion([
            'carrera_id' => $this->carrera->id,
            'tipo' => 'mantenimiento',
            'descripcion' => 'Mantención preventiva anual.',
        ], $this->admin);
        $service->despacharSolicitudProveedores($solicitud, [$prov1->id, $prov2->id]);

        $cot1 = $service->registrarCotizacion($solicitud->fresh(), $prov1, 350000, now()->toDateString(), null, $this->admin, 4, 6);
        $service->registrarCotizacion($solicitud->fresh(), $prov2, 420000, now()->toDateString(), null, $this->admin, 6, 6);
        $adjudicacion = $service->adjudicarCotizacion($cot1, $this->admin, justificacion: 'Servicio de menor precio con plazo y garantía adecuados.');

        $this->actingAs($this->admin);

        Volt::test('pages.compras.index', ['adjudicacion_id' => $adjudicacion->id])
            ->assertSet('mostrarModalIngreso', true)
            ->assertSet('pasoActual', 2)
            ->assertSet('adjudicacion_id', $adjudicacion->id)
            ->assertSet('proveedor_id', $prov1->id)
            ->assertSet('carrera_id', $this->carrera->id)
            ->set('numero_documento', 'FAC-MANT-2026-01')
            ->call('confirmarIngresoInventario')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('compras', [
            'adjudicacion_id' => $adjudicacion->id,
            'proveedor_id' => $prov1->id,
            'numero_documento' => 'FAC-MANT-2026-01',
            'monto_total' => 350000,
            'estado' => 'ingresada_inventario',
        ]);
        $this->assertDatabaseCount('movimientos_inventario', 0);

        $saldoRestante = app(PresupuestoService::class)->consultarSaldo($this->carrera, (int) date('Y'));
        $this->assertEquals(2650000.0, $saldoRestante);

        // Impide facturar dos veces la misma adjudicación
        $this->expectException(ValidationException::class);
        app(CompraService::class)->registrarCompraEIngreso([
            'adjudicacion_id' => $adjudicacion->id,
            'proveedor_id' => $prov1->id,
            'carrera_id' => $this->carrera->id,
            'numero_documento' => 'FAC-MANT-2026-02',
            'fecha' => now()->toDateString(),
        ], [[
            'tipo_item' => 'otro',
            'descripcion' => 'Servicio duplicado',
            'cantidad' => 1,
            'costo_unitario' => 350000,
            'impuesto' => 0,
        ]], $this->admin);
    }

    public function test_autorizacion_y_validaciones_borde_para_cotizaciones_mantenimiento(): void
    {
        $mantRealizado = Mantenimiento::create([
            'equipo_id' => $this->equipoA->id,
            'tipo' => 'preventivo',
            'subtipo' => 'REV-A',
            'frecuencia' => 'semestral',
            'fecha_programada' => now()->subDays(5)->toDateString(),
            'fecha_realizada' => now()->subDays(2)->toDateString(),
            'estado' => 'realizado',
        ]);

        // Docente no puede acceder al módulo ni solicitar cotizaciones de mantenimiento
        $this->actingAs($this->docente);
        Volt::test('pages.mantenimientos.index')->assertForbidden();
        $this->assertTrue(Gate::forUser($this->docente)->denies('solicitarMantenimiento', Cotizacion::class));
        $this->assertTrue(Gate::forUser($this->panolero)->allows('solicitarMantenimiento', Cotizacion::class));

        // No permite vincular un mantenimiento ya realizado
        $service = app(CotizacionService::class);
        try {
            $service->crearSolicitudCotizacion([
                'carrera_id' => $this->carrera->id,
                'tipo' => 'mantenimiento',
                'descripcion' => 'Intento sobre mantenimiento cerrado',
                'mantenimientos_ids' => [$mantRealizado->id],
            ], $this->admin);
            $this->fail('Debió rechazar vincular un mantenimiento realizado.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('mantenimientos_ids', $e->errors());
        }

        // Precarga desde ?falla_id=... en admin.cotizaciones
        $falla = Falla::create([
            'equipo_id' => $this->equipoA->id,
            'ubicacion_id' => $this->ubicacion->id,
            'reportada_por' => $this->docente->id,
            'descripcion' => 'Pantalla sin trazo vertical en canal B.',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);

        $this->actingAs($this->admin);
        $component = Volt::test('pages.cotizaciones.index', ['falla_id' => $falla->id])
            ->assertSet('mostrarModalSolicitud', true)
            ->assertSet('tipo', 'mantenimiento')
            ->assertSet('carrera_id', $this->carrera->id);

        $this->assertStringContainsString('Pantalla sin trazo vertical en canal B.', $component->get('descripcion'));
    }
}
