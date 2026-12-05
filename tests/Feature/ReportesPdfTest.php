<?php

namespace Tests\Feature;

use App\Mail\ReporteIncidenciaMail;
use App\Models\BajaReemplazo;
use App\Models\Carrera;
use App\Models\Compra;
use App\Models\Documento;
use App\Models\Entrega;
use App\Models\Equipo;
use App\Models\Insumo;
use App\Models\Presupuesto;
use App\Models\Proveedor;
use App\Models\SolicitudMaterial;
use App\Models\Ubicacion;
use App\Models\User;
use App\Services\FallaService;
use App\Services\MantenimientoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class ReportesPdfTest extends TestCase
{
    use RefreshDatabase;

    private Carrera $carrera;

    private Ubicacion $laboratorio;

    private User $admin;

    private User $panolero;

    private User $docente;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        $this->carrera = Carrera::create([
            'codigo' => 'ELC-01',
            'nombre' => 'Electricidad Industrial',
            'activa' => true,
        ]);

        $this->laboratorio = Ubicacion::create([
            'carrera_id' => $this->carrera->id,
            'nombre' => 'Laboratorio de Automatización',
            'tipo' => 'laboratorio',
        ]);

        $this->admin = User::factory()->admin()->create([
            'nombre' => 'Directora Carolina Muñoz',
            'email' => 'carolina.admin@inacap.cl',
        ]);

        $this->panolero = User::factory()->create([
            'nombre' => 'Rodrigo Fuentealba',
            'email' => 'rodrigo.panol@inacap.cl',
            'rol' => 'encargado_panol',
            'activo' => true,
        ]);

        $this->docente = User::factory()->create([
            'nombre' => 'María José Ñandú',
            'email' => 'maria.nandu@inacap.cl',
            'rol' => 'docente',
            'activo' => true,
        ]);
        $this->docente->carreras()->attach($this->carrera->id);
    }

    public function test_pdf_incidencia_conserva_utf8_descripcion_completa_y_datos_de_sala(): void
    {
        Queue::fake();

        $equipo = Equipo::create([
            'codigo_barras' => 'EQ-ELC-PDF-001',
            'nombre' => 'Osciloscopio Digital Tektronix',
            'marca' => 'Tektronix',
            'modelo' => 'TBS1052B',
            'numero_serie' => 'SN-TEK-PDF-01',
            'estado' => 'disponible',
            'ubicacion_id' => $this->laboratorio->id,
        ]);

        $descripcionLarga = str_repeat('Falla intermitente en canal de medición con pérdida de calibración y señal inestable en taller. ', 5)
            .'Diagnóstico inicial con tildes áéíóú y ñÑ — PALABRA_FINAL_COMPLETA_SIN_RECORTE.';

        $falla = app(FallaService::class)->reportarIncidencia($this->docente, [
            'tipo_item' => 'equipo',
            'equipo_id' => $equipo->id,
            'ubicacion_id' => null,
            'tipo_destino' => 'sala',
            'edificio_destino' => 'Edificio C',
            'espacio_destino' => 'Edificio C - C201',
            'severidad' => 'alta',
            'descripcion' => $descripcionLarga,
        ]);

        $ruta = "incidencias/Reporte_Incidencia_{$falla->id}.pdf";
        Storage::disk('local')->assertExists($ruta);
        $binario = Storage::disk('local')->get($ruta);

        $this->assertStringStartsWith('%PDF-1.', $binario);

        $texto = (new Parser)->parseContent($binario)->getText();
        $textoNormalizado = preg_replace('/\s+/u', ' ', $texto) ?? $texto;

        $this->assertStringContainsString('COMPROBANTE DE INCIDENCIA TÉCNICA', $textoNormalizado);
        $this->assertStringContainsString('#'.$falla->folio(), $textoNormalizado);
        $this->assertStringContainsString('María José Ñandú', $textoNormalizado);
        $this->assertStringContainsString('Edificio C - C201', $textoNormalizado);
        $this->assertStringContainsString('EQ-ELC-PDF-001', $textoNormalizado);
        $this->assertStringContainsString('SN-TEK-PDF-01', $textoNormalizado);
        $this->assertStringContainsString('SEVERIDAD: ALTA', $textoNormalizado);
        $this->assertStringContainsString('PALABRA_FINAL_COMPLETA_SIN_RECORTE', $textoNormalizado);
    }

    public function test_pdf_incidencia_para_insumo_y_otro_se_generan_correctamente(): void
    {
        Queue::fake();

        $insumo = Insumo::create([
            'codigo_barras' => 'INS-ELC-PDF-002',
            'nombre' => 'Multímetro de Tenaza Digital',
            'unidad' => 'unidad',
            'es_retornable' => true,
            'stock_actual' => 5,
            'stock_minimo' => 2,
            'ubicacion_id' => $this->laboratorio->id,
        ]);

        $fallaService = app(FallaService::class);
        $fallaInsumo = $fallaService->reportarIncidencia($this->docente, [
            'tipo_item' => 'insumo',
            'insumo_id' => $insumo->id,
            'ubicacion_id' => $this->laboratorio->id,
            'severidad' => 'media',
            'descripcion' => 'Puntas de prueba con aislación dañada en bornera común.',
        ]);

        $fallaOtro = $fallaService->reportarIncidencia($this->docente, [
            'tipo_item' => 'otro',
            'tipo_destino' => 'sala',
            'edificio_destino' => 'Edificio A',
            'espacio_destino' => 'Edificio A - A104',
            'severidad' => 'critica',
            'descripcion' => 'Tablero eléctrico de mesón sin energía en fase principal.',
        ]);

        $parser = new Parser;

        $textoInsumo = $parser->parseContent(Storage::disk('local')->get("incidencias/Reporte_Incidencia_{$fallaInsumo->id}.pdf"))->getText();
        $this->assertStringContainsString('Insumo / Material', $textoInsumo);
        $this->assertStringContainsString('INS-ELC-PDF-002', $textoInsumo);

        $textoOtro = $parser->parseContent(Storage::disk('local')->get("incidencias/Reporte_Incidencia_{$fallaOtro->id}.pdf"))->getText();
        $this->assertStringContainsString('Infraestructura / Otro', $textoOtro);
        $this->assertStringContainsString('Edificio A - A104', $textoOtro);
        $this->assertStringContainsString('SEVERIDAD: CRÍTICA', $textoOtro);
    }

    public function test_atender_y_derivar_a_baja_regenera_pdf_y_sincroniza_hash_en_falla_y_baja(): void
    {
        Queue::fake();

        $equipo = Equipo::create([
            'codigo_barras' => 'EQ-ELC-BAJA-01',
            'nombre' => 'Variador Industrial ABB ACS580',
            'marca' => 'ABB',
            'modelo' => 'ACS580',
            'numero_serie' => 'SN-ABB-580',
            'estado' => 'disponible',
            'ubicacion_id' => $this->laboratorio->id,
        ]);

        $fallaService = app(FallaService::class);
        $falla = $fallaService->reportarIncidencia($this->docente, [
            'tipo_item' => 'equipo',
            'equipo_id' => $equipo->id,
            'ubicacion_id' => $this->laboratorio->id,
            'severidad' => 'alta',
            'descripcion' => 'Cortocircuito interno en etapa de potencia al energizar.',
        ]);

        $docInicial = $falla->documentos()->firstOrFail();
        $hashInicial = $docInicial->hash_sha256;

        $fallaService->atenderFalla(
            $falla,
            $this->panolero,
            'derivada_a_baja',
            'Módulo IGBT quemado irreparablemente; reparación excede el valor comercial.'
        );

        $docActualizado = $docInicial->fresh();
        $this->assertNotSame($hashInicial, $docActualizado->hash_sha256);

        $baja = BajaReemplazo::where('falla_id', $falla->id)->firstOrFail();
        $docBaja = Documento::where('documentable_type', BajaReemplazo::class)
            ->where('documentable_id', $baja->id)
            ->firstOrFail();

        $this->assertSame($docActualizado->hash_sha256, $docBaja->hash_sha256);

        $texto = (new Parser)->parseContent(Storage::disk('local')->get($docActualizado->ruta))->getText();
        $textoNormalizado = preg_replace('/\s+/u', ' ', $texto) ?? $texto;
        $this->assertStringContainsString('Derivada a baja', $textoNormalizado);
        $this->assertStringContainsString($this->panolero->nombre, $textoNormalizado);
        $this->assertStringContainsString('Módulo IGBT quemado irreparablemente', $textoNormalizado);

        $this->actingAs($this->docente)
            ->get(route('incidencias.pdf', $falla))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($this->admin)
            ->get(route('documentos.show', $docBaja))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_mantenimiento_correctivo_conforme_regenera_pdf_sin_romper_integridad(): void
    {
        Queue::fake();

        $equipo = Equipo::create([
            'codigo_barras' => 'EQ-ELC-MANT-01',
            'nombre' => 'Fuente Regulada Dual 30V',
            'marca' => 'Keysight',
            'modelo' => 'E36312A',
            'numero_serie' => 'SN-KEY-30V',
            'estado' => 'disponible',
            'ubicacion_id' => $this->laboratorio->id,
        ]);

        $falla = app(FallaService::class)->reportarIncidencia($this->docente, [
            'tipo_item' => 'equipo',
            'equipo_id' => $equipo->id,
            'ubicacion_id' => $this->laboratorio->id,
            'severidad' => 'media',
            'descripcion' => 'Canal 2 entrega tensión oscilante bajo carga nominal.',
        ]);

        $mantService = app(MantenimientoService::class);
        $mant = $mantService->programarMantenimiento(
            $equipo,
            'correctivo',
            'no_aplica',
            now()->toDateString(),
            null,
            'Ajuste de regulador lineal',
            'MC-PLAN',
            $falla->id
        );

        $mantService->iniciarMantenimiento($mant);
        $mantService->registrarEjecucion($mant, now()->toDateString(), 'Calibrado en banco de pruebas', null, $this->panolero, 'conforme');

        $texto = (new Parser)->parseContent(Storage::disk('local')->get("incidencias/Reporte_Incidencia_{$falla->id}.pdf"))->getText();
        $textoNormalizado = preg_replace('/\s+/u', ' ', $texto) ?? $texto;

        $this->assertStringContainsString('Resuelta', $textoNormalizado);
        $this->assertStringContainsString('Resolución por Mantenimiento', $textoNormalizado);

        $this->actingAs($this->panolero)
            ->get(route('incidencias.pdf', $falla))
            ->assertOk();
    }

    public function test_correo_incidencia_muestra_folio_unificado_sala_real_y_severidad(): void
    {
        Queue::fake();

        $falla = app(FallaService::class)->reportarIncidencia($this->docente, [
            'tipo_item' => 'otro',
            'tipo_destino' => 'sala',
            'edificio_destino' => 'Edificio C',
            'espacio_destino' => 'Edificio C - C201',
            'severidad' => 'critica',
            'descripcion' => 'Proyector de sala con falla eléctrica y olor a quemado.',
        ]);

        $mailable = new ReporteIncidenciaMail($falla);

        $mailable->assertHasSubject('Alerta de Incidencia Técnica: #'.$falla->folio().' - INACAP Temuco');
        $mailable->assertSeeInHtml('#'.$falla->folio());
        $mailable->assertSeeInHtml('Edificio C - C201');
        $mailable->assertSeeInHtml('Crítica');
        $this->assertCount(1, $mailable->attachments());
    }

    public function test_reporte_pdf_de_metricas_restringido_a_admin_y_renderiza_indicadores(): void
    {
        Presupuesto::create([
            'carrera_id' => $this->carrera->id,
            'anio' => (int) now()->year,
            'monto_asignado' => 1500000,
            'saldo_actual' => 950000,
        ]);

        $proveedor = Proveedor::create([
            'rut' => '76.123.456-7',
            'razon_social' => 'ElectroTemuco SpA',
            'correo' => 'ventas@electrotemuco.cl',
            'tipo' => 'insumos',
            'activo' => true,
        ]);

        Compra::create([
            'proveedor_id' => $proveedor->id,
            'carrera_id' => $this->carrera->id,
            'numero_documento' => 'FAC-9001',
            'tipo_documento' => 'factura',
            'fecha' => now()->toDateString(),
            'monto_total' => 550000,
            'estado' => 'registrada',
        ]);

        $solicitud = SolicitudMaterial::create([
            'solicitante_id' => $this->docente->id,
            'fecha_solicitud' => now(),
            'fecha_requerida' => now()->toDateString(),
            'estado' => 'cerrada',
        ]);

        Entrega::create([
            'solicitud_id' => $solicitud->id,
            'entregado_por' => $this->panolero->id,
            'receptor_tipo' => 'estudiante',
            'receptor_nombre' => 'Estudiante Demo',
            'fecha_entrega' => now(),
            'hora_entrega' => '10:00:00',
            'hora_devolucion_acordada' => '12:00:00',
        ]);

        $url = route('admin.metricas.pdf', ['periodo' => '30_dias']);

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->docente)->get($url)->assertForbidden();
        $this->actingAs($this->panolero)->get($url)->assertForbidden();

        $respuesta = $this->actingAs($this->admin)->get($url);
        $respuesta->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $binario = $respuesta->getContent();
        $this->assertStringStartsWith('%PDF-1.', (string) $binario);

        $texto = (new Parser)->parseContent((string) $binario)->getText();
        $textoNormalizado = preg_replace('/\s+/u', ' ', $texto) ?? $texto;

        $this->assertStringContainsString('REPORTE EJECUTIVO DE MÉTRICAS', $textoNormalizado);
        $this->assertStringContainsString('ÚLTIMOS 30 DÍAS', $textoNormalizado);
        $this->assertStringContainsString('Electricidad Industrial', $textoNormalizado);
        $this->assertStringContainsString('$ 1.500.000', $textoNormalizado);
        $this->assertStringContainsString('$ 950.000', $textoNormalizado);

        $this->actingAs($this->admin)
            ->get(route('admin.metricas.pdf', ['periodo' => 'historico']))
            ->assertOk();

        $this->actingAs($this->admin)
            ->getJson(route('admin.metricas.pdf', ['periodo' => 'invalido']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['periodo']);
    }
}
