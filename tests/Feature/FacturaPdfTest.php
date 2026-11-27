<?php

namespace Tests\Feature;

use App\Models\Carrera;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\OcrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Volt\Volt;
use Tests\Support\FacturaPdfFixture;
use Tests\TestCase;

class FacturaPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_extrae_factura_pdf_digital_con_iva_y_descripciones_multilinea(): void
    {
        $archivo = getenv('FACTURA_PDF_EJEMPLO') ?: FacturaPdfFixture::archivo();

        $datos = app(OcrService::class)->extraerDatos($archivo);

        $this->assertTrue($datos['ocr_exitoso']);
        $this->assertSame('000856', $datos['numero_documento']);
        $this->assertSame('76.543.210-8', $datos['proveedor_rut']);
        $this->assertSame('TECNOLOGÍA DEL SUR SpA', $datos['proveedor_nombre']);
        $this->assertSame('2026-11-23', $datos['fecha']);
        $this->assertSame(6604500.0, $datos['monto_total']);
        $this->assertSame(5550000.0, $datos['monto_neto']);
        $this->assertSame(1054500.0, $datos['monto_iva']);
        $this->assertCount(2, $datos['items']);
        $this->assertSame(5.0, $datos['items'][0]['cantidad']);
        $this->assertSame(650000.0, $datos['items'][0]['costo_unitario']);
        $this->assertSame(617500.0, $datos['items'][0]['impuesto']);
        $this->assertSame(0.0, $datos['items'][0]['descuento_porcentaje']);
        $this->assertStringContainsString('512GB SSD', $datos['items'][0]['descripcion']);
        $this->assertSame(10.0, $datos['items'][1]['cantidad']);
        $this->assertSame(437000.0, $datos['items'][1]['impuesto']);
        $this->assertSame([], $datos['advertencias']);
        $this->assertDatabaseEmpty('compras');
        $this->assertDatabaseEmpty('equipos');
        $this->assertDatabaseEmpty('movimientos_presupuesto');
    }

    public function test_interfaz_carga_sugerencias_de_pdf_y_encuentra_rut_sin_formato_sin_ingresar_stock(): void
    {
        Carrera::create(['codigo' => 'PDF', 'nombre' => 'Carrera PDF', 'activa' => true]);
        $proveedor = Proveedor::create(['rut' => '76543210-8', 'razon_social' => 'TECNOLOGÍA DEL SUR SpA', 'correo' => 'pdf@example.com', 'tipo' => 'insumos', 'activo' => true]);

        Volt::actingAs(User::factory()->admin()->create())->test('pages.compras.index')->call('abrirModalIngreso')
            ->set('archivoDocumento', FacturaPdfFixture::archivo())->call('procesarOcr')->assertHasNoErrors()
            ->assertSet('pasoActual', 2)->assertSet('numero_documento', '000856')->assertSet('proveedor_id', $proveedor->id)
            ->assertSet('monto_total_documento', '6604500')->assertSet('items.0.tipo_item', 'equipo')
            ->assertSet('items.0.cantidad_recibida', 0)->assertSet('items.0.impuesto', 617500.0);

        $this->assertDatabaseEmpty('compras');
        $this->assertDatabaseEmpty('equipos');
        $this->assertDatabaseEmpty('movimientos_inventario');
        $this->assertDatabaseEmpty('movimientos_presupuesto');
    }

    public function test_pdf_sin_texto_retorna_falla_controlada_para_completado_manual(): void
    {
        $datos = app(OcrService::class)->extraerDatos(FacturaPdfFixture::archivo(''));

        $this->assertFalse($datos['ocr_exitoso']);
        $this->assertStringContainsString('texto seleccionable', $datos['error']);
        $this->assertSame([], $datos['items']);
    }

    public function test_pdf_corrupto_no_lanza_error_y_no_crea_registros(): void
    {
        $datos = app(OcrService::class)->extraerDatos(UploadedFile::fake()->createWithContent('roto.pdf', '%PDF-1.4 documento corrupto'));

        $this->assertFalse($datos['ocr_exitoso']);
        $this->assertNotNull($datos['error']);
        $this->assertDatabaseEmpty('compras');
    }

    public function test_total_desigual_se_advierte_para_revision_humana(): void
    {
        $texto = str_replace('6.604.500', '7.000.000', FacturaPdfFixture::texto());

        $datos = app(OcrService::class)->extraerDatos(FacturaPdfFixture::archivo($texto));

        $this->assertSame(7000000.0, $datos['monto_total']);
        $this->assertNotEmpty($datos['advertencias']);
        $this->assertDatabaseEmpty('movimientos_presupuesto');
    }

    public function test_prioriza_rut_emisor_y_fecha_emision_sobre_los_del_cliente(): void
    {
        $texto = "RUT Cliente: 76.255.244-9\nRUT Emisor: 76543210-8\nFACTURA ELECTRONICA N°: 000856\nFecha de Emisión: 23/11/2026\nFecha Vencimiento: 24/11/2026\nTOTAL A PAGAR: 1000";

        $datos = app(OcrService::class)->extraerDatos($texto);

        $this->assertSame('76.543.210-8', $datos['proveedor_rut']);
        $this->assertSame('2026-11-23', $datos['fecha']);
        $this->assertSame('000856', $datos['numero_documento']);
    }
}
