<?php

namespace Tests\Feature\Solicitudes;

use App\Models\Carrera;
use App\Models\Equipo;
use App\Models\Insumo;
use App\Models\ParametroSistema;
use App\Models\SolicitudMaterial;
use App\Models\Ubicacion;
use App\Models\User;
use App\Services\PrestamoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SolicitudHorarioDisponibilidadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-09 08:00:00', 'America/Santiago'));
    }

    public static function horariosInvalidos(): array
    {
        return [
            'sin inicio' => [null, '11:00', 'hora_requerida', 'La hora de inicio es obligatoria.'],
            'sin término' => ['09:00', null, 'hora_termino', 'La hora de término es obligatoria.'],
            'inicio inválido' => ['99:00', '11:00', 'hora_requerida', 'La hora de inicio debe tener formato HH:MM.'],
            'término inválido' => ['09:00', '11:99', 'hora_termino', 'La hora de término debe tener formato HH:MM.'],
            'mismo horario' => ['09:00', '09:00', 'hora_termino', 'La hora de término debe ser posterior a la hora de inicio del mismo día.'],
            'término anterior' => ['09:00', '08:59', 'hora_termino', 'La hora de término debe ser posterior a la hora de inicio del mismo día.'],
            'cruza medianoche' => ['23:00', '01:00', 'hora_termino', 'La hora de término debe ser posterior a la hora de inicio del mismo día.'],
        ];
    }

    #[DataProvider('horariosInvalidos')]
    public function test_servicio_rechaza_horarios_invalidos_sin_crear_solicitud(?string $inicio, ?string $termino, string $campo, string $mensaje): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo();
        $datos = [...$this->horario(), 'hora_requerida' => $inicio, 'hora_termino' => $termino];

        try {
            app(PrestamoService::class)->crearSolicitud($docente, $datos, [['insumo_id' => $insumo->id, 'cantidad' => 1]]);
            $this->fail('Debe rechazarse un horario incompleto o inválido.');
        } catch (ValidationException $e) {
            $this->assertSame([$mensaje], $e->errors()[$campo]);
        }

        $this->assertDatabaseEmpty('solicitudes_material');
        $this->assertDatabaseEmpty('detalle_solicitud');
    }

    public static function horariosLimiteValidos(): array
    {
        return [
            'inicio del horario' => ['08:00', '08:01'],
            'fin del horario' => ['21:59', '22:00'],
        ];
    }

    #[DataProvider('horariosLimiteValidos')]
    public function test_acepta_limites_validos_del_horario_de_atencion(string $inicio, string $termino): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo();

        $solicitud = app(PrestamoService::class)->crearSolicitud(
            $docente,
            [...$this->horario(), 'hora_requerida' => $inicio, 'hora_termino' => $termino],
            [['insumo_id' => $insumo->id, 'cantidad' => 1]]
        );

        $this->assertSame('pendiente', $solicitud->estado);
        $this->assertStringStartsWith($inicio, $solicitud->fresh()->hora_requerida);
        $this->assertStringStartsWith($termino, $solicitud->fresh()->hora_termino);
        $this->assertSame(25.0, (float) $insumo->fresh()->stock_actual);
    }

    public static function cantidadesInvalidas(): array
    {
        return [
            'cero' => [0],
            'negativa' => [-1],
            'infinita' => [INF],
            'no finita' => [NAN],
        ];
    }

    #[DataProvider('cantidadesInvalidas')]
    public function test_cantidades_invalidas_no_crean_solicitud_ni_movimientos(float $cantidad): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo();

        try {
            app(PrestamoService::class)->crearSolicitud($docente, $this->horario(), [['insumo_id' => $insumo->id, 'cantidad' => $cantidad]]);
            $this->fail('Una cantidad no positiva o no finita debe rechazarse antes de guardarse.');
        } catch (ValidationException $e) {
            $this->assertSame(['La cantidad solicitada debe ser estrictamente mayor a 0.'], $e->errors()['items.0.cantidad']);
        }

        $this->assertDatabaseEmpty('solicitudes_material');
        $this->assertDatabaseEmpty('detalle_solicitud');
        $this->assertDatabaseEmpty('movimientos_inventario');
        $this->assertSame(25.0, (float) $insumo->fresh()->stock_actual);
    }

    public static function excesosDeStock(): array
    {
        return [
            '999 con stock 25' => [25, 999, 'actualmente hay 25 disponibles'],
            'una unidad de exceso' => [25, 26, 'actualmente hay 25 disponibles'],
            'stock agotado' => [0, 1, 'actualmente hay 0 disponibles'],
        ];
    }

    #[DataProvider('excesosDeStock')]
    public function test_servicio_rechaza_cantidades_mayores_al_stock_actual(float $stock, float $cantidad, string $mensaje): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo($stock);
        $equipo = $this->equipo();

        try {
            app(PrestamoService::class)->crearSolicitud($docente, $this->horario(), [
                ['equipo_id' => $equipo->id, 'cantidad' => 1],
                ['insumo_id' => $insumo->id, 'cantidad' => $cantidad],
            ]);
            $this->fail('Debe rechazarse una cantidad superior al stock actual.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($mensaje, $e->errors()['items.1.cantidad'][0]);
        }

        $this->assertDatabaseEmpty('solicitudes_material');
        $this->assertDatabaseEmpty('detalle_solicitud');
        $this->assertDatabaseEmpty('movimientos_inventario');
        $this->assertSame($stock, (float) $insumo->fresh()->stock_actual);
        $this->assertSame('disponible', $equipo->fresh()->estado);
    }

    public function test_valida_la_suma_de_lineas_repetidas_del_mismo_insumo(): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo(25);

        try {
            app(PrestamoService::class)->crearSolicitud($docente, $this->horario(), [
                ['insumo_id' => $insumo->id, 'cantidad' => 15],
                ['insumo_id' => $insumo->id, 'cantidad' => 15],
            ]);
            $this->fail('La suma de ambas líneas supera las 25 unidades disponibles.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Solicitaste 30', $e->errors()['items.1.cantidad'][0]);
        }

        $this->assertDatabaseEmpty('solicitudes_material');
        $this->assertDatabaseEmpty('detalle_solicitud');
    }

    public function test_acepta_el_stock_exacto_y_no_reserva_ni_descontabiliza_materiales(): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo(25);
        $equipo = $this->equipo();
        $service = app(PrestamoService::class);
        $items = [
            ['equipo_id' => $equipo->id, 'cantidad' => 1],
            ['insumo_id' => $insumo->id, 'cantidad' => 25],
        ];

        $solicitud = $service->crearSolicitud($docente, $this->horario(), $items);
        $otra = $service->crearSolicitud($docente, $this->horario(), $items);

        $this->assertSame('pendiente', $solicitud->estado);
        $this->assertSame('pendiente', $otra->estado);
        $this->assertStringStartsWith('09:00', $solicitud->hora_requerida);
        $this->assertStringStartsWith('11:00', $solicitud->hora_termino);
        $this->assertSame(25.0, (float) $insumo->fresh()->stock_actual);
        $this->assertSame('disponible', $equipo->fresh()->estado);
        $this->assertDatabaseCount('solicitudes_material', 2);
        $this->assertDatabaseCount('detalle_solicitud', 4);
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public function test_suma_cantidades_decimales_sin_rechazar_el_stock_exacto_por_redondeo(): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo(0.3, 'metro');

        $solicitud = app(PrestamoService::class)->crearSolicitud($docente, $this->horario(), [
            ['insumo_id' => $insumo->id, 'cantidad' => 0.1],
            ['insumo_id' => $insumo->id, 'cantidad' => 0.2],
        ]);

        $this->assertCount(2, $solicitud->detalles);
        $this->assertSame(0.3, (float) $insumo->fresh()->stock_actual);
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public static function estadosNoDisponibles(): array
    {
        return [
            'prestado' => ['prestado'],
            'en mantenimiento' => ['en_mantenimiento'],
            'dado de baja' => ['dado_de_baja'],
            'pendiente resolución' => ['pendiente_resolucion'],
            'no disponible' => ['no_disponible'],
        ];
    }

    #[DataProvider('estadosNoDisponibles')]
    public function test_rechaza_equipo_que_no_esta_disponible_al_enviar(string $estado): void
    {
        $docente = User::factory()->docente()->create();
        $equipo = $this->equipo($estado);

        try {
            app(PrestamoService::class)->crearSolicitud($docente, $this->horario(), [['equipo_id' => $equipo->id, 'cantidad' => 1]]);
            $this->fail('Debe rechazarse un equipo que no está disponible actualmente.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.0.equipo_id', $e->errors());
        }

        $this->assertDatabaseEmpty('solicitudes_material');
        $this->assertSame($estado, $equipo->fresh()->estado);
    }

    public static function equiposRepetidos(): array
    {
        return ['cantidad mayor a uno' => [[2]], 'dos líneas del mismo equipo' => [[1, 1]]];
    }

    #[DataProvider('equiposRepetidos')]
    public function test_rechaza_mas_de_una_unidad_del_mismo_equipo(array $cantidades): void
    {
        $docente = User::factory()->docente()->create();
        $equipo = $this->equipo();
        $items = array_map(fn ($cantidad) => ['equipo_id' => $equipo->id, 'cantidad' => $cantidad], $cantidades);

        try {
            app(PrestamoService::class)->crearSolicitud($docente, $this->horario(), $items);
            $this->fail('Cada equipo físico solo se puede solicitar una vez.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Cada equipo representa una unidad', $e->getMessage());
        }

        $this->assertDatabaseEmpty('solicitudes_material');
        $this->assertDatabaseEmpty('detalle_solicitud');
    }

    public function test_formulario_exige_hora_de_termino(): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo();

        Volt::actingAs($docente)->test('pages.solicitudes.index')
            ->call('abrirModalCrear')
            ->call('agregarItem', 'insumo', $insumo->id)
            ->call('registrarSolicitud')
            ->assertHasErrors(['hora_termino'])
            ->assertSee('La hora de término es obligatoria.')
            ->assertSet('mostrarModalCrear', true);

        $this->assertDatabaseEmpty('solicitudes_material');
    }

    public function test_formulario_revalida_stock_y_conserva_la_seleccion_hasta_corregirla(): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo();
        $docente->carreras()->attach($insumo->ubicacion->carrera_id);
        $component = Volt::actingAs($docente)->test('pages.solicitudes.index')
            ->call('abrirModalCrear')
            ->set('hora_requerida', '09:00')
            ->set('hora_termino', '11:00')
            ->call('agregarItem', 'insumo', $insumo->id)
            ->set('itemsSeleccionados.0.cantidad', 20)
            ->set('itemsSeleccionados.0.stock_max', 999);
        $insumo->update(['stock_actual' => 10]);

        $component->call('registrarSolicitud')
            ->assertHasErrors(['itemsSeleccionados.0.cantidad'])
            ->assertSee('actualmente hay 10 disponibles')
            ->assertSet('mostrarModalCrear', true)
            ->assertSet('itemsSeleccionados.0.cantidad', 20);
        $this->assertDatabaseEmpty('solicitudes_material');

        $component->set('itemsSeleccionados.0.cantidad', 10)
            ->call('registrarSolicitud')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalCrear', false)
            ->assertSee('11:00 hrs');
        $solicitud = SolicitudMaterial::firstOrFail();
        $component->call('verDetalle', $solicitud->id)->assertSee('11:00 hrs');

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.despacho.index')
            ->assertSee('Término: 11:00');
        $this->assertSame(10.0, (float) $insumo->fresh()->stock_actual);
    }

    public function test_formulario_revalida_equipo_que_cambio_de_estado_despues_de_seleccionarlo(): void
    {
        $docente = User::factory()->docente()->create();
        $equipo = $this->equipo();
        $component = Volt::actingAs($docente)->test('pages.solicitudes.index')
            ->call('abrirModalCrear')
            ->set('hora_termino', '11:00')
            ->call('agregarItem', 'equipo', $equipo->id);
        $equipo->update(['estado' => 'prestado']);

        $component->call('registrarSolicitud')
            ->assertHasErrors(['itemsSeleccionados.0.equipo_id'])
            ->assertSee('ya no se encuentra disponible')
            ->assertSet('mostrarModalCrear', true);

        $this->assertDatabaseEmpty('solicitudes_material');
    }

    public function test_formulario_rechaza_fracciones_en_unidades_indivisibles(): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo();

        Volt::actingAs($docente)->test('pages.solicitudes.index')
            ->call('abrirModalCrear')
            ->set('hora_termino', '11:00')
            ->call('agregarItem', 'insumo', $insumo->id)
            ->set('itemsSeleccionados.0.cantidad', 0.5)
            ->call('registrarSolicitud')
            ->assertHasErrors(['itemsSeleccionados.0.cantidad'])
            ->assertSee('La unidad unidad solo admite cantidades enteras.')
            ->assertSet('mostrarModalCrear', true);

        $this->assertDatabaseEmpty('solicitudes_material');
        $this->assertDatabaseEmpty('detalle_solicitud');
        $this->assertSame(25.0, (float) $insumo->fresh()->stock_actual);
    }

    public function test_formulario_admite_existencias_menores_a_una_unidad_decimal(): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo(0.3, 'metro');

        Volt::actingAs($docente)->test('pages.solicitudes.index')
            ->call('abrirModalCrear')
            ->set('hora_termino', '11:00')
            ->call('agregarItem', 'insumo', $insumo->id)
            ->assertSet('itemsSeleccionados.0.cantidad', 0.3)
            ->call('registrarSolicitud')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalCrear', false);

        $this->assertDatabaseHas('detalle_solicitud', ['insumo_id' => $insumo->id, 'cantidad_solicitada' => 0.3]);
        $this->assertSame(0.3, (float) $insumo->fresh()->stock_actual);
    }

    public function test_servicio_rechaza_solicitud_antes_del_horario_de_atencion(): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo();

        try {
            app(PrestamoService::class)->crearSolicitud(
                $docente,
                [...$this->horario(), 'hora_requerida' => '01:00', 'hora_termino' => '02:00'],
                [['insumo_id' => $insumo->id, 'cantidad' => 1]]
            );
            $this->fail('No debe permitirse solicitar un bloque antes del horario de atención.');
        } catch (ValidationException $e) {
            $this->assertSame(['El horario de préstamo comienza a las 08:00 hrs.'], $e->errors()['hora_requerida']);
        }

        $this->assertDatabaseEmpty('solicitudes_material');
        $this->assertDatabaseEmpty('detalle_solicitud');
    }

    public function test_servicio_rechaza_solicitud_que_termina_despues_del_horario_de_atencion(): void
    {
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo();

        try {
            app(PrestamoService::class)->crearSolicitud(
                $docente,
                [...$this->horario(), 'hora_requerida' => '21:00', 'hora_termino' => '23:00'],
                [['insumo_id' => $insumo->id, 'cantidad' => 1]]
            );
            $this->fail('No debe permitirse solicitar un bloque que termine después del horario de atención.');
        } catch (ValidationException $e) {
            $this->assertSame(['El horario de préstamo termina a las 22:00 hrs.'], $e->errors()['hora_termino']);
        }

        $this->assertDatabaseEmpty('solicitudes_material');
        $this->assertDatabaseEmpty('detalle_solicitud');
    }

    public function test_horario_de_atencion_configurado_se_aplica_a_las_solicitudes(): void
    {
        ParametroSistema::set('horario_atencion_inicio', '09:00', 'string');
        ParametroSistema::set('horario_atencion_termino', '18:00', 'string');
        $docente = User::factory()->docente()->create();
        $insumo = $this->insumo();
        $service = app(PrestamoService::class);

        try {
            $service->crearSolicitud(
                $docente,
                [...$this->horario(), 'hora_requerida' => '08:30', 'hora_termino' => '10:00'],
                [['insumo_id' => $insumo->id, 'cantidad' => 1]]
            );
            $this->fail('Debe usarse el horario configurado, no el valor por defecto.');
        } catch (ValidationException $e) {
            $this->assertSame(['El horario de préstamo comienza a las 09:00 hrs.'], $e->errors()['hora_requerida']);
        }

        $solicitud = $service->crearSolicitud(
            $docente,
            [...$this->horario(), 'hora_requerida' => '09:00', 'hora_termino' => '18:00'],
            [['insumo_id' => $insumo->id, 'cantidad' => 1]]
        );

        $this->assertSame('pendiente', $solicitud->estado);
    }

    public function test_prestamo_presencial_en_meson_queda_exento_del_horario_de_atencion(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 23:30:00', 'America/Santiago'));
        ParametroSistema::set('horario_atencion_inicio', '08:00', 'string');
        ParametroSistema::set('horario_atencion_termino', '22:00', 'string');

        $equipo = $this->equipo();
        $entrega = app(PrestamoService::class)->registrarPrestamoPresencialEnMeson(
            User::factory()->panolero()->create(),
            [
                'nombre' => 'Estudiante Nocturno',
                'rut' => '20.987.654-K',
                'credencial_verificada' => true,
                'hora_devolucion_acordada' => '23:55:00',
                'ubicacion_destino_id' => $this->ubicacion()->id,
            ],
            [['tipo' => 'equipo', 'id' => $equipo->id, 'cantidad' => 1]]
        );

        $this->assertNotNull($entrega->id);
        $this->assertSame('prestado', $equipo->fresh()->estado);
    }

    public function test_admin_puede_configurar_el_horario_de_atencion(): void
    {
        $admin = User::factory()->admin()->create();

        Volt::actingAs($admin)->test('pages.administracion.parametros')
            ->set('horario_atencion_inicio', '07:30')
            ->set('horario_atencion_termino', '21:30')
            ->call('guardar')
            ->assertHasNoErrors()
            ->assertSee('Parámetros del sistema actualizados en tiempo real.');

        $this->assertSame('07:30', ParametroSistema::get('horario_atencion_inicio'));
        $this->assertSame('21:30', ParametroSistema::get('horario_atencion_termino'));
    }

    public function test_admin_no_puede_guardar_un_horario_invertido(): void
    {
        $admin = User::factory()->admin()->create();

        Volt::actingAs($admin)->test('pages.administracion.parametros')
            ->set('horario_atencion_inicio', '18:00')
            ->set('horario_atencion_termino', '08:00')
            ->call('guardar')
            ->assertHasErrors(['horario_atencion_termino']);

        $this->assertNull(ParametroSistema::get('horario_atencion_inicio'));
    }

    private function horario(): array
    {
        return ['fecha_requerida' => '2026-12-10', 'hora_requerida' => '09:00', 'hora_termino' => '11:00'];
    }

    private function ubicacion(): Ubicacion
    {
        $carrera = Carrera::firstOrCreate(['codigo' => 'HU16'], ['nombre' => 'Carrera de Pruebas HU16', 'activa' => true]);

        return Ubicacion::firstOrCreate(['carrera_id' => $carrera->id, 'nombre' => 'Laboratorio HU16'], ['tipo' => 'laboratorio']);
    }

    private function insumo(float $stock = 25, string $unidad = 'unidad'): Insumo
    {
        return Insumo::create([
            'codigo_barras' => 'INS-HU16',
            'nombre' => 'Material HU16',
            'unidad' => $unidad,
            'es_retornable' => false,
            'stock_actual' => $stock,
            'stock_minimo' => 0,
            'ubicacion_id' => $this->ubicacion()->id,
        ]);
    }

    private function equipo(string $estado = 'disponible'): Equipo
    {
        return Equipo::create([
            'codigo_barras' => 'EQ-HU16',
            'nombre' => 'Equipo HU16',
            'marca' => 'Fluke',
            'modelo' => '179',
            'numero_serie' => 'SERIE-HU16',
            'estado' => $estado,
            'ubicacion_id' => $this->ubicacion()->id,
        ]);
    }
}
