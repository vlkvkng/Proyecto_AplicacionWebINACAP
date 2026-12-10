<?php

namespace Tests\Feature\Cotizaciones;

use App\Models\Adjudicacion;
use App\Models\Carrera;
use App\Models\Cotizacion;
use App\Models\Proveedor;
use App\Models\SolicitudCotizacion;
use App\Models\User;
use App\Services\CotizacionService;
use App\Services\PresupuestoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CotizacionJustificacionTest extends TestCase
{
    use RefreshDatabase;

    public static function justificacionesInvalidas(): array
    {
        return [
            'insumos menor precio sin motivo' => ['insumos', 100000, null],
            'equipos precio intermedio motivo vacío' => ['equipos', 200000, ''],
            'mantenimiento mayor precio solo espacios' => ['mantenimiento', 300000, " \t\r\n "],
        ];
    }

    #[DataProvider('justificacionesInvalidas')]
    public function test_rechaza_adjudicar_cualquier_oferta_sin_justificacion(string $tipo, int $monto, ?string $justificacion): void
    {
        [$admin, $solicitud, $cotizacion] = $this->escenario($tipo, $monto);

        try {
            app(CotizacionService::class)->adjudicarCotizacion($cotizacion, $admin, justificacion: $justificacion);
            $this->fail('Debe rechazarse la adjudicación sin una justificación de la oferta elegida.');
        } catch (ValidationException $e) {
            $this->assertSame([
                'justificacion' => ['Debe justificar la elección de la oferta para confirmar la adjudicación.'],
            ], $e->errors());
        }

        $this->assertDatabaseCount('adjudicaciones', 0);
        $this->assertSame('en_evaluacion', $solicitud->fresh()->estado);
    }

    public static function ofertasElegidas(): array
    {
        return [
            'insumos menor precio' => ['insumos', 100000],
            'equipos precio intermedio' => ['equipos', 200000],
            'mantenimiento mayor precio' => ['mantenimiento', 300000],
        ];
    }

    #[DataProvider('ofertasElegidas')]
    public function test_guarda_justificacion_de_cualquier_oferta_sin_requerir_excepcion(string $tipo, int $monto): void
    {
        [$admin, $solicitud, $cotizacion] = $this->escenario($tipo, $monto);

        $adjudicacion = app(CotizacionService::class)->adjudicarCotizacion(
            $cotizacion,
            $admin,
            justificacion: '  Cumple los requisitos técnicos y el plazo solicitado.  '
        );

        $this->assertDatabaseHas('adjudicaciones', [
            'id' => $adjudicacion->id,
            'cotizacion_id' => $cotizacion->id,
            'adjudicada_por' => $admin->id,
            'excepcion_autorizada' => false,
            'justificacion' => 'Cumple los requisitos técnicos y el plazo solicitado.',
        ]);
        $this->assertSame('adjudicada', $solicitud->fresh()->estado);
    }

    public function test_modal_exige_justificacion_y_la_muestra_escapada_tras_adjudicar(): void
    {
        [$admin, $solicitud, $cotizacion] = $this->escenario('insumos', 100000);

        $component = Volt::actingAs($admin)->test('pages.cotizaciones.index')
            ->call('abrirModalAdjudicar', $cotizacion->id)
            ->assertSet('excepcionAutorizada', false)
            ->assertSee('Justificación de la Oferta Elegida')
            ->set('justificacionAdjudicacion', '   ')
            ->call('confirmarAdjudicacion')
            ->assertHasErrors(['justificacion'])
            ->assertSee('Debe justificar la elección de la oferta para confirmar la adjudicación.')
            ->assertSet('mostrarModalAdjudicar', true);

        $this->assertDatabaseCount('adjudicaciones', 0);

        $component->set('justificacionAdjudicacion', '  Menor precio y garantía <extendida>.  ')
            ->call('confirmarAdjudicacion')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalAdjudicar', false)
            ->assertSet('justificacionAdjudicacion', '')
            ->assertSee('Menor precio y garantía <extendida>.')
            ->assertDontSee('Menor precio y garantía <extendida>.', false);

        $this->assertDatabaseHas('adjudicaciones', [
            'cotizacion_id' => $cotizacion->id,
            'justificacion' => 'Menor precio y garantía <extendida>.',
            'excepcion_autorizada' => false,
        ]);
        $this->assertSame('adjudicada', $solicitud->fresh()->estado);
    }

    public function test_adjudicacion_historica_sin_motivo_se_muestra_sin_alterarla(): void
    {
        [$admin, $solicitud, $cotizacion] = $this->escenario('equipos', 200000);
        $adjudicacion = Adjudicacion::create([
            'cotizacion_id' => $cotizacion->id,
            'adjudicada_por' => $admin->id,
            'excepcion_autorizada' => false,
            'justificacion' => null,
        ]);
        $solicitud->update(['estado' => 'adjudicada']);

        Volt::actingAs($admin)->test('pages.cotizaciones.index')
            ->assertSee('Sin justificación registrada');

        $this->assertNull($adjudicacion->fresh()->justificacion);
    }

    private function escenario(string $tipo, int $montoElegido): array
    {
        $admin = User::factory()->admin()->create();
        $carrera = Carrera::create([
            'codigo' => 'COT-JUST',
            'nombre' => 'Carrera para adjudicación justificada',
            'activa' => true,
        ]);
        app(PresupuestoService::class)->obtenerOCrearPresupuesto($carrera, now()->year, 1000000);
        $solicitud = SolicitudCotizacion::create([
            'carrera_id' => $carrera->id,
            'creada_por' => $admin->id,
            'tipo' => $tipo,
            'descripcion' => 'Solicitud con tres ofertas para comparar',
            'estado' => 'en_evaluacion',
            'fecha_creacion' => now(),
        ]);

        $cotizaciones = [];
        foreach ([100000, 200000, 300000] as $indice => $monto) {
            $proveedor = Proveedor::create([
                'razon_social' => 'Proveedor oferta '.$indice,
                'rut' => '76.100.10'.$indice.'-1',
                'correo' => 'oferta'.$indice.'@example.com',
                'tipo' => $tipo,
                'activo' => true,
            ]);
            $cotizaciones[$monto] = Cotizacion::create([
                'solicitud_cotizacion_id' => $solicitud->id,
                'proveedor_id' => $proveedor->id,
                'monto_total' => $monto,
                'fecha_recepcion' => now()->toDateString(),
            ]);
        }

        return [$admin, $solicitud, $cotizaciones[$montoElegido]];
    }
}
