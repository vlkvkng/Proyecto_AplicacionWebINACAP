<?php

namespace Tests\Feature\Panol;

use App\Models\Carrera;
use App\Models\Equipo;
use App\Models\Insumo;
use App\Models\Ubicacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PanoleroEtiquetasImpresionTest extends TestCase
{
    use RefreshDatabase;

    private User $panolero;

    private Carrera $carrera;

    private Ubicacion $ubicacion;

    private Equipo $equipo;

    private Insumo $insumo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->panolero = User::factory()->create([
            'name' => 'Pañolero Etiquetas Test',
            'email' => 'panolero.etiquetas@inacap.cl',
            'rol' => 'encargado_panol',
            'activo' => true,
        ]);

        $this->carrera = Carrera::create([
            'codigo' => 'TEL-01',
            'nombre' => 'Telecomunicaciones',
            'activa' => true,
        ]);

        $this->ubicacion = Ubicacion::create([
            'carrera_id' => $this->carrera->id,
            'nombre' => 'Laboratorio Telecomunicaciones',
            'tipo' => 'laboratorio',
        ]);

        $this->equipo = Equipo::create([
            'codigo_barras' => 'EQ-TEL-001',
            'nombre' => 'Router Cisco 2911',
            'marca' => 'Cisco',
            'modelo' => '2911',
            'numero_serie' => 'SN-CISCO-2911',
            'estado' => 'disponible',
            'ubicacion_id' => $this->ubicacion->id,
        ]);

        $this->insumo = Insumo::create([
            'codigo_barras' => 'INS-CAB-CAT6',
            'nombre' => 'Cable UTP Cat6',
            'unidad' => 'unidades',
            'stock_actual' => 50,
            'stock_minimo' => 10,
            'ubicacion_id' => $this->ubicacion->id,
        ]);
    }

    public function test_vista_etiquetas_muestra_titulo_limpio_y_boton_generar_etiquetas(): void
    {
        $this->actingAs($this->panolero);

        $component = Volt::test('pages.etiquetas.index');

        // Título simplificado
        $component->assertSee('Etiquetas');
        $component->assertSee('Generar Etiquetas');

        // Subtítulos académicos y técnicos removidos de la vista principal
        $component->assertDontSee('Generación de códigos lineales 1D estandarizados');
        $component->assertDontSee('Renderizado de alta fidelidad cumpliendo SLA-07');
        $component->assertDontSee('Generar Lote Seleccionado');
    }

    public function test_panel_metricas_cobertura_y_rendimiento_fue_removido(): void
    {
        $this->actingAs($this->panolero);

        $component = Volt::test('pages.etiquetas.index');

        $component->assertDontSee('Métricas de Cobertura y Rendimiento');
        $component->assertDontSee('Cobertura de Etiquetado (KPI-05)');
        $component->assertDontSee('Rendimiento de Lotes (SLA-07)');
    }

    public function test_generar_lote_etiquetas_muestra_contenedor_impresion_sin_banner_sla(): void
    {
        $this->actingAs($this->panolero);

        $component = Volt::test('pages.etiquetas.index')
            ->set('seleccionadosEquipos', [$this->equipo->id])
            ->set('seleccionadosInsumos', [$this->insumo->id])
            ->call('generarLote');

        // Verifica que se generó el lote con el contenedor específico para imprimir
        $component->assertSee('id="seccion-impresion-etiquetas"', false);
        $component->assertSee('Imprimir Etiquetas');
        $component->assertSee('window.print()', false);
        $component->assertSee('EQ-TEL-001');
        $component->assertSee('INS-CAB-CAT6');

        // Verifica que el banner azul ruidoso de SLA-07 fue eliminado
        $component->assertDontSee('Métrica SLA-07: Lote de');
    }

    public function test_estilos_media_print_configurados_para_imprimir_solo_etiquetas(): void
    {
        $this->actingAs($this->panolero);

        $response = $this->get(route('panol.etiquetas'));
        $response->assertOk();

        // Reglas de CSS @media print para etiquetadora horizontal 50mm x 30mm
        $response->assertSee('@media print', false);
        $response->assertSee('#seccion-impresion-etiquetas', false);
        $response->assertSee('display: none !important', false);
        $response->assertSee('size: 50mm 30mm', false);
        $response->assertSee('width: 50mm !important', false);
        $response->assertSee('max-width: 50mm !important', false);
        $response->assertSee(':has(#seccion-impresion-etiquetas)', false);
        $response->assertSee('height: 30mm !important', false);
        $response->assertSee('break-after: page !important', false);
    }

    public function test_etiqueta_generada_usa_dimensiones_horizontales_50x30mm_y_svg_fluido(): void
    {
        $this->actingAs($this->panolero);

        $component = Volt::test('pages.etiquetas.index')
            ->set('seleccionadosEquipos', [$this->equipo->id])
            ->call('generarLote');

        $html = $component->get('htmlLote');
        $this->assertIsString($html);
        $this->assertStringContainsString('width:50mm;height:30mm', $html);
        $this->assertStringContainsString('preserveAspectRatio="none"', $html);
        $this->assertStringContainsString('width="100%" height="100%"', $html);
        $this->assertStringContainsString('*EQ-TEL-001*', $html);
        $this->assertStringNotContainsString('Ubicación:', $html);
    }

    public function test_selector_modo_impresion_cambia_reglas_entre_etiquetadora_y_hoja_bond(): void
    {
        $this->actingAs($this->panolero);

        $component = Volt::test('pages.etiquetas.index')
            ->set('seleccionadosEquipos', [$this->equipo->id])
            ->call('generarLote');

        $component->assertSet('modoImpresion', 'etiquetadora')
            ->assertSee('size: 50mm 30mm', false)
            ->assertSee('border: none !important', false);

        $component->set('modoImpresion', 'hoja')
            ->assertSet('modoImpresion', 'hoja')
            ->assertSee('size: auto', false)
            ->assertSee('margin: 8mm', false)
            ->assertSee('0.25mm dashed', false)
            ->assertSee('width: 50mm !important', false)
            ->assertSee('height: 30mm !important', false);

        // Un valor inválido vuelve al modo seguro por defecto (etiquetadora)
        $component->set('modoImpresion', 'formato_invalido')
            ->assertSet('modoImpresion', 'etiquetadora');
    }
}
