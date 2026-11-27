<?php

namespace Tests\Feature\Panol;

use App\Models\Carrera;
use App\Models\Equipo;
use App\Models\Falla;
use App\Models\Mantenimiento;
use App\Models\Proveedor;
use App\Models\Ubicacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PanoleroMantenimientosFlujoTest extends TestCase
{
    use RefreshDatabase;

    private User $panolero;

    private Carrera $carrera;

    private Ubicacion $ubicacion;

    private Equipo $equipo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->panolero = User::factory()->create([
            'rol' => 'encargado_panol',
            'activo' => true,
        ]);

        $this->carrera = Carrera::create([
            'codigo' => 'INF-ING',
            'nombre' => 'Ingeniería en Informática',
            'activa' => true,
        ]);

        $this->ubicacion = Ubicacion::create([
            'carrera_id' => $this->carrera->id,
            'nombre' => 'Laboratorio L1 - Redes',
            'codigo' => 'L1-RED',
            'tipo' => 'laboratorio',
        ]);

        $this->equipo = Equipo::create([
            'nombre' => 'Notebook Lenovo ThinkPad T14',
            'marca' => 'Lenovo',
            'modelo' => 'ThinkPad T14 Gen 2',
            'numero_serie' => 'SN-LNV-999',
            'codigo_barras' => 'EQ-LNV-T14-99',
            'ubicacion_id' => $this->ubicacion->id,
            'estado' => 'disponible',
            'criticidad' => 'alta',
        ]);
    }

    public function test_panolero_puede_conmutar_entre_pestanas(): void
    {
        $this->actingAs($this->panolero);

        Volt::test('pages.mantenimientos.index')
            ->assertSee('Mantenimientos')
            ->assertSee('Mantenimiento Preventivo')
            ->assertSee('Equipos reportados con fallas')
            ->assertSet('pestanaActiva', 'preventivo')
            ->assertSet('subfiltroPreventivo', 'activos')
            ->call('cambiarSubfiltroPreventivo', 'completados')
            ->assertSet('subfiltroPreventivo', 'completados')
            ->call('cambiarPestana', 'fallas')
            ->assertSet('pestanaActiva', 'fallas')
            ->assertSet('subfiltroFallas', 'pendientes')
            ->assertSee('Folio / Recurso')
            ->call('cambiarSubfiltroFallas', 'resueltas')
            ->assertSet('subfiltroFallas', 'resueltas')
            ->call('cambiarPestana', 'historial')
            ->assertSet('pestanaActiva', 'preventivo')
            ->assertSet('subfiltroPreventivo', 'completados');
    }

    public function test_fechas_se_formatean_en_dd_mm_yy(): void
    {
        $this->actingAs($this->panolero);

        Mantenimiento::create([
            'equipo_id' => $this->equipo->id,
            'tipo' => 'preventivo',
            'frecuencia' => 'semestral',
            'fecha_programada' => '2027-04-29',
            'estado' => 'programado',
            'observaciones' => 'Revisión semestral',
        ]);

        Volt::test('pages.mantenimientos.index')
            ->assertSet('pestanaActiva', 'preventivo')
            ->assertSee('29-04-27');
    }

    public function test_solicitar_baja_in_situ_desde_historial(): void
    {
        $this->actingAs($this->panolero);

        $mantenimiento = Mantenimiento::create([
            'equipo_id' => $this->equipo->id,
            'tipo' => 'correctivo',
            'frecuencia' => 'no_aplica',
            'fecha_programada' => '2026-10-28',
            'fecha_realizada' => '2026-10-29',
            'estado' => 'realizado',
            'observaciones' => 'Falla reiterada en placa madre',
        ]);

        Volt::test('pages.mantenimientos.index')
            ->call('cambiarPestana', 'historial')
            ->assertSee('Solicitar Baja')
            ->call('abrirModalSolicitarBaja', $this->equipo->id)
            ->assertSet('mostrarModalBaja', true)
            ->assertSet('bajaEquipoId', $this->equipo->id)
            ->set('bajaTipo', 'baja')
            ->set('bajaMotivo', 'Equipo con daño irreversible en placa madre cuyo costo de reparación supera el 70% del valor de reposición.')
            ->call('confirmarSolicitudBaja')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalBaja', false)
            ->assertSee('Propuesta de baja enviada exitosamente');

        $this->assertDatabaseHas('bajas_reemplazos', [
            'equipo_id' => $this->equipo->id,
            'tipo' => 'baja',
            'estado' => 'propuesta',
        ]);

        $this->assertEquals('pendiente_resolucion', $this->equipo->fresh()->estado);
    }

    public function test_recepcionar_falla_reportada_inicia_diagnostico_directamente(): void
    {
        $this->actingAs($this->panolero);

        $docente = User::factory()->create([
            'rol' => 'docente',
            'activo' => true,
        ]);

        $falla = Falla::create([
            'equipo_id' => $this->equipo->id,
            'ubicacion_id' => $this->ubicacion->id,
            'reportada_por' => $docente->id,
            'descripcion' => 'Pantalla azul recurrente al encender en el laboratorio.',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);

        Volt::test('pages.mantenimientos.index')
            ->call('cambiarPestana', 'fallas')
            ->assertSee('#INC-00001')
            ->assertSee('Recepcionar en Pañol')
            ->call('recepcionarFalla', $falla->id)
            ->assertHasNoErrors()
            ->assertSee('recepcionada en pañol');

        $this->assertEquals('en_revision', $falla->fresh()->estado);
        $this->assertEquals($this->panolero->id, $falla->fresh()->atendida_por);
    }

    public function test_resolver_incidencia_tecnica_reintegra_a_disponible(): void
    {
        $this->actingAs($this->panolero);

        $falla = Falla::create([
            'equipo_id' => $this->equipo->id,
            'ubicacion_id' => $this->ubicacion->id,
            'reportada_por' => $this->panolero->id,
            'atendida_por' => $this->panolero->id,
            'descripcion' => 'Equipo en taller por fallas de ventilación.',
            'fecha_reporte' => now(),
            'estado' => 'en_revision',
        ]);

        $this->equipo->update(['estado' => 'en_mantenimiento']);

        Volt::test('pages.mantenimientos.index')
            ->call('cambiarPestana', 'fallas')
            ->assertSee('Resolver Incidencia')
            ->call('abrirModalAtenderFalla', $falla->id)
            ->assertSet('mostrarModalAtender', true)
            ->assertSet('fallaNuevoEstado', 'resuelta')
            ->set('fallaObservaciones', 'Se limpiaron ventiladores y se sustituyó pasta térmica. Temperatura óptima.')
            ->call('confirmarAtencionFalla')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalAtender', false)
            ->assertSee('Incidencia resuelta exitosamente');

        $this->assertEquals('resuelta', $falla->fresh()->estado);
        $this->assertEquals('disponible', $this->equipo->fresh()->estado);
    }

    public function test_resolver_incidencia_con_derivacion_a_baja_genera_propuesta(): void
    {
        $this->actingAs($this->panolero);

        $falla = Falla::create([
            'equipo_id' => $this->equipo->id,
            'ubicacion_id' => $this->ubicacion->id,
            'reportada_por' => $this->panolero->id,
            'atendida_por' => $this->panolero->id,
            'descripcion' => 'Cortocircuito en conector principal.',
            'fecha_reporte' => now(),
            'estado' => 'en_revision',
        ]);

        $this->equipo->update(['estado' => 'en_mantenimiento']);

        Volt::test('pages.mantenimientos.index')
            ->call('cambiarPestana', 'fallas')
            ->call('abrirModalAtenderFalla', $falla->id)
            ->set('fallaNuevoEstado', 'derivada_a_baja')
            ->set('fallaObservaciones', 'Daño severo e irreparable en chipset y placa principal.')
            ->call('confirmarAtencionFalla')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalAtender', false)
            ->assertSee('Incidencia derivada a propuesta de baja');

        $this->assertEquals('derivada_a_baja', $falla->fresh()->estado);
        $this->assertEquals('pendiente_resolucion', $this->equipo->fresh()->estado);

        $this->assertDatabaseHas('bajas_reemplazos', [
            'equipo_id' => $this->equipo->id,
            'falla_id' => $falla->id,
            'tipo' => 'baja',
            'estado' => 'propuesta',
        ]);
    }

    public function test_fallas_resueltas_en_subfiltro_historial_no_muestran_botones_de_gestion(): void
    {
        $this->actingAs($this->panolero);

        $falla = Falla::create([
            'equipo_id' => $this->equipo->id,
            'ubicacion_id' => $this->ubicacion->id,
            'reportada_por' => $this->panolero->id,
            'atendida_por' => $this->panolero->id,
            'descripcion' => 'Problema en sistema operativo.',
            'fecha_reporte' => now(),
            'estado' => 'resuelta',
        ]);

        Volt::test('pages.mantenimientos.index')
            ->call('cambiarPestana', 'fallas')
            ->call('cambiarSubfiltroFallas', 'resueltas')
            ->assertSee('Resuelta')
            ->assertDontSee('Recepcionar en Pañol')
            ->assertDontSee('Resolver Incidencia')
            ->assertDontSee('Gestionar Falla');
    }

    public function test_falla_resuelta_permite_abrir_detalle_historico(): void
    {
        $this->actingAs($this->panolero);

        $falla = Falla::create([
            'equipo_id' => $this->equipo->id,
            'ubicacion_id' => $this->ubicacion->id,
            'reportada_por' => $this->panolero->id,
            'atendida_por' => $this->panolero->id,
            'descripcion' => 'Equipo revisado y reintegrado correctamente.',
            'fecha_reporte' => now(),
            'estado' => 'resuelta',
        ]);

        Volt::test('pages.mantenimientos.index')
            ->call('cambiarPestana', 'fallas')
            ->call('cambiarSubfiltroFallas', 'resueltas')
            ->assertSee('Ver detalle')
            ->call('verDetalleFalla', $falla->id)
            ->assertSet('mostrarModalDetalleFalla', true)
            ->assertSet('fallaDetalleId', $falla->id)
            ->assertSee('Detalle de incidencia #INC-'.str_pad((string) $falla->id, 5, '0', STR_PAD_LEFT))
            ->assertSee('Equipo revisado y reintegrado correctamente.')
            ->call('cerrarDetalleFalla')
            ->assertSet('mostrarModalDetalleFalla', false)
            ->assertSet('fallaDetalleId', null);
    }

    public function test_menu_activos_muestra_titulos_simplificados(): void
    {
        $this->actingAs($this->panolero);

        $response = $this->get(route('panol.mantenimientos'));
        $response->assertStatus(200);
        $response->assertSee('Equipos');
        $response->assertSee('Mantenimientos');
        $response->assertSee('Bajas');
        $response->assertDontSee('Catálogo físico e individualizado');
        $response->assertDontSee('Preventivos y reportes docentes');
        $response->assertDontSee('Resolución y desechos de activos');
    }

    public function test_programar_mantenimiento_preventivo_exhibe_codigo_institucional(): void
    {
        $this->actingAs($this->panolero);

        Volt::test('pages.mantenimientos.index')
            ->call('abrirModalProgramar')
            ->assertSet('mostrarModalProgramar', true)
            ->assertSee("[{$this->equipo->codigo_barras}] {$this->equipo->nombre}")
            ->set('equipo_id', $this->equipo->id)
            ->set('frecuencia', 'semestral')
            ->set('fecha_programada', now()->addMonths(6)->toDateString())
            ->set('observaciones', 'Calibración periódica semestral')
            ->call('guardarMantenimiento')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalProgramar', false)
            ->assertSee('Mantenimiento preventivo programado con éxito');

        $this->assertDatabaseHas('mantenimientos', [
            'equipo_id' => $this->equipo->id,
            'tipo' => 'preventivo',
            'frecuencia' => 'semestral',
            'estado' => 'programado',
        ]);
    }

    public function test_iniciar_mantenimiento_pasa_a_en_proceso_y_bloquea_equipo_en_mantenimiento(): void
    {
        $this->actingAs($this->panolero);

        $mantenimiento = Mantenimiento::create([
            'equipo_id' => $this->equipo->id,
            'tipo' => 'preventivo',
            'frecuencia' => 'semestral',
            'fecha_programada' => now()->toDateString(),
            'estado' => 'programado',
        ]);

        $this->assertEquals('disponible', $this->equipo->fresh()->estado);

        Volt::test('pages.mantenimientos.index')
            ->assertSee('Iniciar Mantenimiento')
            ->call('iniciarMantenimiento', $mantenimiento->id)
            ->assertHasNoErrors()
            ->assertSee('En Proceso')
            ->assertSee('Finalizar Mantenimiento');

        $this->assertEquals('en_proceso', $mantenimiento->fresh()->estado);
        $this->assertEquals('en_mantenimiento', $this->equipo->fresh()->estado);
    }

    public function test_finalizar_mantenimiento_con_veredicto_conforme_reintegra_a_disponible(): void
    {
        $this->actingAs($this->panolero);

        $this->equipo->update(['estado' => 'en_mantenimiento']);

        $mantenimiento = Mantenimiento::create([
            'equipo_id' => $this->equipo->id,
            'tipo' => 'preventivo',
            'frecuencia' => 'semestral',
            'fecha_programada' => now()->toDateString(),
            'estado' => 'en_proceso',
        ]);

        Volt::test('pages.mantenimientos.index')
            ->call('abrirModalEjecutar', $mantenimiento->id)
            ->assertSet('mostrarModalEjecutar', true)
            ->assertSet('veredicto', 'conforme')
            ->set('observaciones_ejecucion', 'Limpieza profunda de componentes y validación de encendido.')
            ->call('registrarEjecucion')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalEjecutar', false)
            ->assertSee('reintegrado a disponible');

        $this->assertEquals('realizado', $mantenimiento->fresh()->estado);
        $this->assertEquals('disponible', $this->equipo->fresh()->estado);
    }

    public function test_finalizar_mantenimiento_con_veredicto_falla_mantiene_en_mantenimiento_y_crea_falla(): void
    {
        Storage::fake('public');
        $this->actingAs($this->panolero);

        $this->equipo->update(['estado' => 'en_mantenimiento']);

        $mantenimiento = Mantenimiento::create([
            'equipo_id' => $this->equipo->id,
            'tipo' => 'preventivo',
            'frecuencia' => 'semestral',
            'fecha_programada' => now()->toDateString(),
            'estado' => 'en_proceso',
        ]);

        $archivo = UploadedFile::fake()->create('informe_falla.pdf', 150, 'application/pdf');

        Volt::test('pages.mantenimientos.index')
            ->call('abrirModalEjecutar', $mantenimiento->id)
            ->set('veredicto', 'falla')
            ->set('falla_descripcion', 'Falla en conector de alimentación detectada durante pruebas de encendido.')
            ->set('informe_tecnico', $archivo)
            ->call('registrarEjecucion')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalEjecutar', false);

        $this->assertEquals('realizado', $mantenimiento->fresh()->estado);
        $this->assertEquals('en_mantenimiento', $this->equipo->fresh()->estado);

        $this->assertDatabaseHas('fallas', [
            'equipo_id' => $this->equipo->id,
            'descripcion' => 'Falla en conector de alimentación detectada durante pruebas de encendido.',
            'estado' => 'en_revision',
        ]);

        $falla = Falla::where('equipo_id', $this->equipo->id)->first();
        $this->assertNotNull($falla);
        $this->assertDatabaseHas('documentos', [
            'documentable_type' => Falla::class,
            'documentable_id' => $falla->id,
            'tipo' => 'informe_tecnico',
        ]);

        Volt::test('pages.mantenimientos.index')
            ->call('cambiarPestana', 'fallas')
            ->assertSee('Ver PDF');
    }

    public function test_finalizar_mantenimiento_con_veredicto_baja_pasa_a_pendiente_resolucion(): void
    {
        $this->actingAs($this->panolero);

        $this->equipo->update(['estado' => 'en_mantenimiento']);

        $mantenimiento = Mantenimiento::create([
            'equipo_id' => $this->equipo->id,
            'tipo' => 'preventivo',
            'frecuencia' => 'semestral',
            'fecha_programada' => now()->toDateString(),
            'estado' => 'en_proceso',
        ]);

        Volt::test('pages.mantenimientos.index')
            ->call('abrirModalEjecutar', $mantenimiento->id)
            ->set('veredicto', 'baja')
            ->set('baja_tipo', 'reemplazo')
            ->set('baja_motivo', 'Placa madre quemada sin repuestos en el mercado; conviene reponer por equipo nuevo.')
            ->call('registrarEjecucion')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalEjecutar', false);

        $this->assertEquals('realizado', $mantenimiento->fresh()->estado);
        $this->assertEquals('pendiente_resolucion', $this->equipo->fresh()->estado);

        $this->assertDatabaseHas('bajas_reemplazos', [
            'equipo_id' => $this->equipo->id,
            'tipo' => 'reemplazo',
            'estado' => 'propuesta',
        ]);
    }

    public function test_iniciar_mantenimiento_vencido_no_se_revierte_al_rerenderizar(): void
    {
        $this->actingAs($this->panolero);

        $mantenimiento = Mantenimiento::create([
            'equipo_id' => $this->equipo->id,
            'tipo' => 'preventivo',
            'frecuencia' => 'semestral',
            'fecha_programada' => now()->subDays(2)->toDateString(),
            'estado' => 'vencido',
        ]);

        Volt::test('pages.mantenimientos.index')
            ->assertSee('Iniciar Mantenimiento')
            ->call('iniciarMantenimiento', $mantenimiento->id)
            ->assertHasNoErrors()
            ->assertSee('En Proceso')
            ->assertSee('Finalizar Mantenimiento');

        $this->assertEquals('en_proceso', $mantenimiento->fresh()->estado);
        $this->assertEquals('en_mantenimiento', $this->equipo->fresh()->estado);
    }

    public function test_modal_programar_mantenimiento_solo_lista_proveedores_de_mantenimiento_y_excluye_insumos(): void
    {
        $this->actingAs($this->panolero);

        $provInsumos = Proveedor::create([
            'rut' => '76.111.111-1',
            'razon_social' => 'Insumos y Redes Austral SpA',
            'correo' => 'ventas@redesaustral.cl',
            'tipo' => 'insumos',
            'activo' => true,
        ]);

        $provMantenimiento = Proveedor::create([
            'rut' => '76.222.222-2',
            'razon_social' => 'Soporte y Tecnología Computacional Ltda.',
            'correo' => 'contacto@soportetec.cl',
            'tipo' => 'mantenimiento',
            'activo' => true,
        ]);

        $provAmbos = Proveedor::create([
            'rut' => '76.333.333-3',
            'razon_social' => 'Comercializadora Hardware Temuco SpA',
            'correo' => 'ventas@hardtemuco.cl',
            'tipo' => 'ambos',
            'activo' => true,
        ]);

        $component = Volt::test('pages.mantenimientos.index')
            ->call('abrirModalProgramar')
            ->assertSet('mostrarModalProgramar', true)
            ->assertSee('Soporte y Tecnología Computacional Ltda.')
            ->assertSee('Comercializadora Hardware Temuco SpA')
            ->assertDontSee('Insumos y Redes Austral SpA');

        // Intentar guardar con proveedor de tipo insumos debe fallar validación
        $component
            ->set('equipo_id', $this->equipo->id)
            ->set('frecuencia', 'semestral')
            ->set('fecha_programada', now()->addMonths(6)->toDateString())
            ->set('proveedor_id', $provInsumos->id)
            ->call('guardarMantenimiento')
            ->assertHasErrors(['proveedor_id'])
            ->assertSet('mostrarModalProgramar', true);

        // Guardar con proveedor de mantenimiento debe ser exitoso
        $component
            ->set('proveedor_id', $provMantenimiento->id)
            ->call('guardarMantenimiento')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalProgramar', false)
            ->assertSee('Mantenimiento preventivo programado con éxito');

        $this->assertDatabaseHas('mantenimientos', [
            'equipo_id' => $this->equipo->id,
            'proveedor_id' => $provMantenimiento->id,
            'estado' => 'programado',
        ]);
    }

    public function test_pestana_fallas_muestra_puntito_rojo_cuando_hay_nuevo_equipo_reportado_y_desaparece_al_abrir(): void
    {
        $this->actingAs($this->panolero);

        // Sin fallas: no debe mostrar el puntito rojo
        Volt::test('pages.mantenimientos.index')
            ->assertSet('pestanaActiva', 'preventivo')
            ->assertDontSee('data-testid="indicador-nuevas-fallas"', false);

        // Se reporta un equipo con fallas
        $falla1 = Falla::create([
            'equipo_id' => $this->equipo->id,
            'reportada_por' => $this->panolero->id,
            'descripcion' => 'Pantalla con líneas verticales y teclado con teclas trabadas.',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);

        // Al estar en Mantenimiento Preventivo, debe aparecer el puntito rojo indicador
        $component = Volt::test('pages.mantenimientos.index')
            ->assertSet('pestanaActiva', 'preventivo')
            ->assertSee('data-testid="indicador-nuevas-fallas"', false);

        // Al abrir la pestaña 'fallas', desaparece el puntito rojo
        $component->call('cambiarPestana', 'fallas')
            ->assertSet('pestanaActiva', 'fallas')
            ->assertDontSee('data-testid="indicador-nuevas-fallas"', false);

        // Al volver a la pestaña 'preventivo', sigue oculto porque ya fue revisado
        $component->call('cambiarPestana', 'preventivo')
            ->assertSet('pestanaActiva', 'preventivo')
            ->assertDontSee('data-testid="indicador-nuevas-fallas"', false);

        // Si se reporta un nuevo equipo con fallas, el puntito rojo vuelve a aparecer
        $otroEquipo = Equipo::create([
            'nombre' => 'Osciloscopio Digital Rigol DS1054Z',
            'marca' => 'Rigol',
            'modelo' => 'DS1054Z',
            'numero_serie' => 'SN-RIG-001',
            'codigo_barras' => 'EQ-RIG-001',
            'ubicacion_id' => $this->ubicacion->id,
            'estado' => 'disponible',
            'criticidad' => 'media',
        ]);

        Falla::create([
            'equipo_id' => $otroEquipo->id,
            'reportada_por' => $this->panolero->id,
            'descripcion' => 'Canal 1 no detecta señal de entrada.',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);

        // Ahora debe volver a mostrarse el puntito rojo
        $component->call('$refresh')
            ->assertSet('pestanaActiva', 'preventivo')
            ->assertSee('data-testid="indicador-nuevas-fallas"', false);

        // Y al abrir nuevamente la pestaña 'fallas', vuelve a desaparecer
        $component->call('cambiarPestana', 'fallas')
            ->assertSet('pestanaActiva', 'fallas')
            ->assertDontSee('data-testid="indicador-nuevas-fallas"', false);
    }
}
