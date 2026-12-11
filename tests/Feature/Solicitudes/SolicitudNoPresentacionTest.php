<?php

namespace Tests\Feature\Solicitudes;

use App\Models\Carrera;
use App\Models\Entrega;
use App\Models\Equipo;
use App\Models\Insumo;
use App\Models\SolicitudMaterial;
use App\Models\Ubicacion;
use App\Models\User;
use App\Services\PrestamoService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SolicitudNoPresentacionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-09 11:30:00', 'America/Santiago'));
    }

    public static function registrosPermitidos(): array
    {
        return [
            'pañolero con solicitud pendiente' => ['encargado_panol', 'pendiente'],
            'administrador con solicitud aprobada' => ['administrador', 'aprobada'],
        ];
    }

    #[DataProvider('registrosPermitidos')]
    public function test_registra_no_presentacion_con_auditoria_sin_modificar_inventario(string $rol, string $estado): void
    {
        [$docente, $solicitud, $insumo, $equipo] = $this->escenario($estado);
        $registrador = User::factory()->create(['rol' => $rol, 'activo' => true]);
        $revisorOriginal = $solicitud->revisada_por;

        $resultado = app(PrestamoService::class)->marcarNoSePresento($solicitud, $registrador, '  No retiró los materiales al finalizar la actividad.  ');

        $this->assertSame('no_se_presento', $resultado->estado);
        $this->assertSame($registrador->id, $resultado->no_presentacion_por);
        $this->assertSame('2026-12-09 11:30:00', $resultado->no_presentacion_en->format('Y-m-d H:i:s'));
        $this->assertSame('No retiró los materiales al finalizar la actividad.', $resultado->observaciones_no_presentacion);
        $this->assertSame($docente->id, $resultado->solicitante_id);
        $this->assertSame($revisorOriginal, $resultado->revisada_por);
        $this->assertSame('Práctica de laboratorio previamente solicitada.', $resultado->observaciones);
        $this->assertSame(25.0, (float) $insumo->fresh()->stock_actual);
        $this->assertSame('disponible', $equipo->fresh()->estado);
        $this->assertDatabaseEmpty('entregas');
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public static function observacionesOpcionales(): array
    {
        return [
            'sin observación' => [null, null],
            'vacía' => ['', null],
            'solo espacios' => ['   ', null],
            'límite permitido' => [str_repeat('a', 1000), str_repeat('a', 1000)],
        ];
    }

    #[DataProvider('observacionesOpcionales')]
    public function test_observacion_es_opcional_y_admite_hasta_mil_caracteres(?string $observacion, ?string $esperada): void
    {
        [, $solicitud] = $this->escenario();
        $panolero = User::factory()->panolero()->create();

        $resultado = app(PrestamoService::class)->marcarNoSePresento($solicitud, $panolero, $observacion);

        $this->assertSame($esperada, $resultado->fresh()->observaciones_no_presentacion);
        $this->assertSame('no_se_presento', $resultado->estado);
    }

    public function test_rechaza_observacion_demasiado_larga_sin_cambiar_la_solicitud(): void
    {
        [, $solicitud] = $this->escenario();
        $panolero = User::factory()->panolero()->create();

        try {
            app(PrestamoService::class)->marcarNoSePresento($solicitud, $panolero, str_repeat('a', 1001));
            $this->fail('La observación supera el límite permitido.');
        } catch (ValidationException $e) {
            $this->assertSame(['La observación no debe superar los 1000 caracteres.'], $e->errors()['observacionNoPresentacion']);
        }

        $this->assertSame('pendiente', $solicitud->fresh()->estado);
        $this->assertNull($solicitud->fresh()->no_presentacion_en);
    }

    public static function permisosPorRol(): array
    {
        return [
            'administrador activo' => ['administrador', true, true],
            'pañolero activo' => ['encargado_panol', true, true],
            'docente activo' => ['docente', true, false],
            'administrador inactivo' => ['administrador', false, false],
            'pañolero inactivo' => ['encargado_panol', false, false],
            'docente inactivo' => ['docente', false, false],
        ];
    }

    #[DataProvider('permisosPorRol')]
    public function test_policy_limita_el_registro_a_administradores_y_panoleros_activos(string $rol, bool $activo, bool $permitido): void
    {
        [, $solicitud] = $this->escenario();
        $usuario = User::factory()->create(['rol' => $rol, 'activo' => $activo]);

        $this->assertSame($permitido, Gate::forUser($usuario)->allows('marcarNoSePresento', $solicitud));
    }

    public function test_servicio_rechaza_al_docente_aunque_sea_dueno_de_la_solicitud(): void
    {
        [$docente, $solicitud] = $this->escenario();

        try {
            app(PrestamoService::class)->marcarNoSePresento($solicitud, $docente);
            $this->fail('El docente no puede registrar su propia no presentación.');
        } catch (AuthorizationException) {
            $this->assertSame('pendiente', $solicitud->fresh()->estado);
            $this->assertNull($solicitud->fresh()->no_presentacion_por);
        }
    }

    public function test_accion_livewire_revalida_el_rol_al_confirmar(): void
    {
        [$docente, $solicitud] = $this->escenario();
        $component = Volt::actingAs(User::factory()->admin()->create())->test('pages.despacho.index')
            ->call('abrirModalNoPresentacion', $solicitud->id);
        $this->actingAs($docente);

        $component->call('confirmarNoPresentacion')->assertForbidden();

        $this->assertSame('pendiente', $solicitud->fresh()->estado);
        $this->assertNull($solicitud->fresh()->no_presentacion_en);
    }

    public static function actividadesNoFinalizadas(): array
    {
        return [
            'un segundo antes del término' => ['2026-12-09', '2026-12-09 10:59:59'],
            'actividad de mañana' => ['2026-12-10', '2026-12-09 18:00:00'],
        ];
    }

    #[DataProvider('actividadesNoFinalizadas')]
    public function test_rechaza_marcar_antes_del_termino_y_oculta_el_boton(string $fecha, string $ahora): void
    {
        [, $solicitud] = $this->escenario(fecha: $fecha);
        $this->travelTo(Carbon::parse($ahora, 'America/Santiago'));
        $panolero = User::factory()->panolero()->create();

        Volt::actingAs($panolero)->test('pages.despacho.index')
            ->assertDontSee('abrirModalNoPresentacion('.$solicitud->id.')', false)
            ->call('abrirModalNoPresentacion', $solicitud->id)
            ->call('confirmarNoPresentacion')
            ->assertHasErrors(['no_presentacion'])
            ->assertSee('Solo puede registrar la no presentación una vez finalizado el horario de la actividad.');

        $this->assertSame('pendiente', $solicitud->fresh()->estado);
        $this->assertNull($solicitud->fresh()->no_presentacion_en);
    }

    public static function terminosEnHoraChile(): array
    {
        return [
            'verano UTC menos tres' => ['2026-12-09', '2026-12-09 14:00:00'],
            'invierno UTC menos cuatro' => ['2026-06-09', '2026-06-09 15:00:00'],
        ];
    }

    #[DataProvider('terminosEnHoraChile')]
    public function test_habilita_la_accion_al_finalizar_el_horario_local_de_chile(string $fecha, string $ahoraUtc): void
    {
        [, $solicitud] = $this->escenario(fecha: $fecha);
        $this->travelTo(Carbon::parse($ahoraUtc, 'UTC'));
        $panolero = User::factory()->panolero()->create();

        $resultado = app(PrestamoService::class)->marcarNoSePresento($solicitud, $panolero);

        $this->assertSame('no_se_presento', $resultado->estado);
        $this->assertSame($fecha.' 11:00', $resultado->no_presentacion_en->format('Y-m-d H:i'));
        $this->assertSame('00:00', $solicitud->fecha_requerida->format('H:i'));
    }

    public function test_solicitud_historica_sin_hora_de_termino_no_se_marca(): void
    {
        [, $solicitud] = $this->escenario();
        $solicitud->update(['hora_termino' => null]);

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.despacho.index')
            ->assertDontSee('abrirModalNoPresentacion('.$solicitud->id.')', false)
            ->call('abrirModalNoPresentacion', $solicitud->id)
            ->call('confirmarNoPresentacion')
            ->assertHasErrors(['no_presentacion'])
            ->assertSee('La solicitud no tiene una hora de término registrada.');

        $this->assertSame('pendiente', $solicitud->fresh()->estado);
    }

    public static function estadosNoPermitidos(): array
    {
        return [
            'rechazada' => ['rechazada'],
            'sin disponibilidad' => ['sin_disponibilidad'],
            'cancelada' => ['cancelada'],
            'cerrada' => ['cerrada'],
            'entregada' => ['entregada_abierta'],
        ];
    }

    #[DataProvider('estadosNoPermitidos')]
    public function test_solo_pendientes_y_aprobadas_pueden_marcarse(string $estado): void
    {
        [, $solicitud] = $this->escenario($estado);
        $panolero = User::factory()->panolero()->create();

        try {
            app(PrestamoService::class)->marcarNoSePresento($solicitud, $panolero);
            $this->fail('El estado actual no admite registrar una inasistencia.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('no_presentacion', $e->errors());
        }

        $this->assertSame($estado, $solicitud->fresh()->estado);
        $this->assertNull($solicitud->fresh()->no_presentacion_en);
    }

    public function test_entrega_realizada_mientras_modal_estaba_abierto_impide_la_no_presentacion(): void
    {
        [, $solicitud, $insumo, $equipo] = $this->escenario();
        $panolero = User::factory()->panolero()->create();
        $component = Volt::actingAs($panolero)->test('pages.despacho.index')
            ->call('abrirModalNoPresentacion', $solicitud->id);
        $service = app(PrestamoService::class);
        $detalleEquipo = $solicitud->detalles()->where('equipo_id', $equipo->id)->firstOrFail();
        $service->entregarMateriales($solicitud, $panolero, 'Docente Receptor', 'docente', [$detalleEquipo->id]);

        $component->call('confirmarNoPresentacion')->assertHasErrors(['no_presentacion']);

        $this->assertSame('entregada_abierta', $solicitud->fresh()->estado);
        $this->assertNull($solicitud->fresh()->no_presentacion_en);
        $this->assertSame('prestado', $equipo->fresh()->estado);
        $this->assertSame(25.0, (float) $insumo->fresh()->stock_actual);
        $this->assertDatabaseCount('entregas', 1);
    }

    public function test_contador_de_material_entregado_impide_la_no_presentacion_aunque_siga_pendiente(): void
    {
        [, $solicitud] = $this->escenario();
        $solicitud->detalles()->firstOrFail()->update(['cantidad_entregada' => 1]);
        $panolero = User::factory()->panolero()->create();

        try {
            app(PrestamoService::class)->marcarNoSePresento($solicitud, $panolero);
            $this->fail('No debe marcarse la inasistencia si hay material entregado.');
        } catch (ValidationException $e) {
            $this->assertSame(['No se puede registrar una no presentación si ya se entregaron materiales.'], $e->errors()['no_presentacion']);
        }

        $this->assertSame('pendiente', $solicitud->fresh()->estado);
        $this->assertNull($solicitud->fresh()->no_presentacion_en);
    }

    public function test_registro_de_entrega_impide_la_no_presentacion_aunque_los_contadores_sean_cero(): void
    {
        [, $solicitud] = $this->escenario();
        $panolero = User::factory()->panolero()->create();
        Entrega::create([
            'solicitud_id' => $solicitud->id,
            'entregado_por' => $panolero->id,
            'receptor_nombre' => 'Docente Receptor',
            'receptor_tipo' => 'docente',
            'fecha_entrega' => now(),
        ]);

        try {
            app(PrestamoService::class)->marcarNoSePresento($solicitud, $panolero);
            $this->fail('Una solicitud con una entrega registrada no admite inasistencia.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('no_presentacion', $e->errors());
        }

        $this->assertSame('pendiente', $solicitud->fresh()->estado);
    }

    public function test_doble_confirmacion_conserva_el_primer_responsable_fecha_y_observacion(): void
    {
        [, $solicitud] = $this->escenario();
        $panolero = User::factory()->panolero()->create();
        $service = app(PrestamoService::class);
        $service->marcarNoSePresento($solicitud, $panolero, 'Primer registro');
        $this->travelTo(Carbon::parse('2026-12-09 11:45:00', 'America/Santiago'));

        try {
            $service->marcarNoSePresento($solicitud, User::factory()->admin()->create(), 'Registro duplicado');
            $this->fail('No debe sobrescribirse la auditoría con una segunda confirmación.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('no_presentacion', $e->errors());
        }

        $this->assertSame($panolero->id, $solicitud->fresh()->no_presentacion_por);
        $this->assertSame('2026-12-09 11:30:00', $solicitud->fresh()->no_presentacion_en->format('Y-m-d H:i:s'));
        $this->assertSame('Primer registro', $solicitud->fresh()->observaciones_no_presentacion);
    }

    public static function transicionesPosteriores(): array
    {
        return [
            'aprobar' => ['aprobarSolicitud'],
            'rechazar' => ['rechazarSolicitud'],
            'sin disponibilidad' => ['marcarSinDisponibilidad'],
            'cancelar' => ['cancelarSolicitud'],
        ];
    }

    #[DataProvider('transicionesPosteriores')]
    public function test_estado_final_no_se_cambia_desde_un_objeto_desactualizado(string $metodo): void
    {
        [, $solicitud] = $this->escenario();
        $panolero = User::factory()->panolero()->create();
        $service = app(PrestamoService::class);
        $service->marcarNoSePresento($solicitud, $panolero);

        try {
            $service->{$metodo}($solicitud, $panolero);
            $this->fail('La no presentación es un estado final.');
        } catch (InvalidArgumentException) {
            $this->assertSame('no_se_presento', $solicitud->fresh()->estado);
            $this->assertSame($panolero->id, $solicitud->fresh()->no_presentacion_por);
        }
    }

    public function test_estado_final_no_permite_entregas_aunque_se_use_la_solicitud_desactualizada(): void
    {
        [, $solicitud, $insumo, $equipo] = $this->escenario();
        $panolero = User::factory()->panolero()->create();
        $service = app(PrestamoService::class);
        $service->marcarNoSePresento($solicitud, $panolero);

        try {
            $service->entregarMateriales($solicitud, $panolero, 'Docente Receptor', 'docente');
            $this->fail('No debe entregarse material después de registrar una no presentación.');
        } catch (InvalidArgumentException) {
            $this->assertSame('no_se_presento', $solicitud->fresh()->estado);
        }

        $this->assertDatabaseEmpty('entregas');
        $this->assertDatabaseEmpty('movimientos_inventario');
        $this->assertSame(25.0, (float) $insumo->fresh()->stock_actual);
        $this->assertSame('disponible', $equipo->fresh()->estado);
    }

    public function test_accion_retira_solicitud_de_la_cola_y_docente_consulta_el_registro(): void
    {
        [$docente, $solicitud] = $this->escenario();
        $panolero = User::factory()->panolero()->create(['nombre' => 'Responsable Pañol HU17']);
        $folio = '#SOL-'.str_pad((string) $solicitud->id, 5, '0', STR_PAD_LEFT);
        $observacion = 'No retiró los materiales <registro>.';

        $component = Volt::actingAs($panolero)->test('pages.despacho.index')
            ->assertSee('abrirModalNoPresentacion('.$solicitud->id.')', false)
            ->call('abrirModalNoPresentacion', $solicitud->id)
            ->set('observacionNoPresentacion', $observacion)
            ->call('confirmarNoPresentacion')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalNoPresentacion', false)
            ->assertDontSee('abrirModalNoPresentacion('.$solicitud->id.')', false);
        $this->assertSame(0, $component->instance()->conteoAbiertas());

        Volt::actingAs($docente)->test('pages.solicitudes.index')
            ->set('filtroEstadoSolicitud', 'no_se_presento')
            ->assertSee($folio)
            ->assertSee('No se presentó')
            ->assertSee('Responsable Pañol HU17')
            ->assertSee('09/12/2026 11:30')
            ->assertSee($observacion)
            ->assertDontSee($observacion, false)
            ->assertDontSee('Cancelar solicitud')
            ->call('verDetalle', $solicitud->id)
            ->assertSee('NO SE PRESENTÓ');
    }

    public function test_historial_muestra_entregas_reales_y_excluye_solicitudes_sin_retiro(): void
    {
        [$docente, $noPresentada, , $equipo] = $this->escenario();
        $panolero = User::factory()->panolero()->create();
        $service = app(PrestamoService::class);
        $solicitudReal = $service->crearSolicitud($docente, [
            'fecha_requerida' => '2026-12-09', 'hora_requerida' => '09:00', 'hora_termino' => '11:00',
        ], [['equipo_id' => $equipo->id, 'cantidad' => 1]]);
        $entrega = $service->entregarMateriales($solicitudReal, $panolero, $docente->nombre, 'docente');
        $service->marcarNoSePresento($noPresentada, $panolero);

        $component = Volt::actingAs($panolero)->test('pages.despacho.index')
            ->set('pestanaActiva', 'historial')
            ->assertSee('#ENT-'.str_pad((string) $entrega->id, 5, '0', STR_PAD_LEFT))
            ->assertDontSee('No presentación registrada');

        $this->assertSame([$entrega->id], $component->instance()->historialEntregas()->pluck('id')->all());
        $this->assertSame('entregada_abierta', $solicitudReal->fresh()->estado);
        $this->assertSame('no_se_presento', $noPresentada->fresh()->estado);
        $this->assertSame(0, $noPresentada->entregas()->count());
    }

    private function escenario(string $estado = 'pendiente', string $fecha = '2026-12-09'): array
    {
        $docente = User::factory()->docente()->create();
        $carrera = Carrera::create(['codigo' => 'HU17', 'nombre' => 'Carrera Prueba HU17', 'activa' => true]);
        $docente->carreras()->attach($carrera->id);
        $ubicacion = Ubicacion::create(['carrera_id' => $carrera->id, 'nombre' => 'Laboratorio HU17', 'tipo' => 'laboratorio']);
        $insumo = Insumo::create([
            'codigo_barras' => 'INS-HU17', 'nombre' => 'Material HU17', 'unidad' => 'unidad',
            'es_retornable' => false, 'stock_actual' => 25, 'stock_minimo' => 0, 'ubicacion_id' => $ubicacion->id,
        ]);
        $equipo = Equipo::create([
            'codigo_barras' => 'EQ-HU17', 'nombre' => 'Equipo HU17', 'marca' => 'Fluke', 'modelo' => '179',
            'numero_serie' => 'SERIE-HU17', 'estado' => 'disponible', 'ubicacion_id' => $ubicacion->id,
        ]);
        $solicitud = SolicitudMaterial::create([
            'solicitante_id' => $docente->id,
            'revisada_por' => $estado === 'aprobada' ? User::factory()->panolero()->create()->id : null,
            'fecha_solicitud' => now()->subDay(), 'fecha_requerida' => $fecha,
            'hora_requerida' => '08:30', 'hora_termino' => '11:00', 'estado' => $estado,
            'ubicacion_destino_id' => $ubicacion->id, 'observaciones' => 'Práctica de laboratorio previamente solicitada.',
        ]);
        $solicitud->detalles()->createMany([
            ['equipo_id' => $equipo->id, 'cantidad_solicitada' => 1, 'cantidad_entregada' => 0, 'cantidad_devuelta' => 0, 'estado_devolucion' => 'no_aplica'],
            ['insumo_id' => $insumo->id, 'cantidad_solicitada' => 5, 'cantidad_entregada' => 0, 'cantidad_devuelta' => 0, 'estado_devolucion' => 'no_aplica'],
        ]);

        return [$docente, $solicitud, $insumo, $equipo];
    }
}
