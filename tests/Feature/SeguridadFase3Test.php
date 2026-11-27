<?php

namespace Tests\Feature;

use App\Logging\RedactSensitiveDataProcessor;
use App\Models\Asignatura;
use App\Models\Carrera;
use App\Models\Documento;
use App\Models\Equipo;
use App\Models\Falla;
use App\Models\SolicitudMaterial;
use App\Models\Ubicacion;
use App\Models\User;
use App\Support\ArchivoSeguro;
use App\Support\CarreraScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

class SeguridadFase3Test extends TestCase
{
    use RefreshDatabase;

    public function test_redactor_de_logs_oculta_secretos_en_mensaje_y_contexto(): void
    {
        $registro = (new RedactSensitiveDataProcessor)(new LogRecord(
            datetime: new \DateTimeImmutable,
            channel: 'seguridad',
            level: Level::Debug,
            message: 'Bearer ABC123 token=XYZ password:Secreto',
            context: [
                'password' => 'SuperSecreto',
                'datos' => ['api_key' => 'ClaveApi'],
            ],
        ));

        $this->assertStringNotContainsString('ABC123', $registro->message);
        $this->assertStringNotContainsString('XYZ', $registro->message);
        $this->assertStringNotContainsString('Secreto', $registro->message);
        $this->assertSame('[REDACTED]', $registro->context['password']);
        $this->assertSame('[REDACTED]', $registro->context['datos']['api_key']);
    }

    public function test_error_500_json_no_expone_secretos_ni_stack_trace(): void
    {
        Config::set('app.debug', false);
        Route::middleware('web')->get('/_seguridad/error-500', function () {
            throw new \RuntimeException('password=SuperSecreto500');
        });

        $respuesta = $this->getJson('/_seguridad/error-500');
        $contenido = (string) $respuesta->getContent();

        $respuesta->assertStatus(500)
            ->assertJsonPath('message', 'Incidencia técnica interna controlada en servidor.');
        $this->assertStringNotContainsString('SuperSecreto500', $contenido);
        $this->assertStringNotContainsString('#0', $contenido);
    }

    public function test_error_json_no_500_redacta_secretos_en_el_mensaje(): void
    {
        Config::set('app.debug', false);
        Route::middleware('web')->get('/_seguridad/error-422', function () {
            throw ValidationException::withMessages(['campo' => 'token=SuperSecreto422']);
        });

        $respuesta = $this->getJson('/_seguridad/error-422');
        $contenido = (string) $respuesta->getContent();

        $respuesta->assertStatus(422);
        $this->assertStringNotContainsString('SuperSecreto422', $contenido);
        $this->assertStringContainsString('[REDACTED]', $contenido);
    }

    public function test_archivo_seguro_rechaza_contenido_que_no_coincide_con_la_extension(): void
    {
        $contenidoPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
        $archivo = UploadedFile::fake()->createWithContent('factura.pdf', $contenidoPng);

        try {
            ArchivoSeguro::validar($archivo, ['pdf'], ArchivoSeguro::LIMITE_DOCUMENTOS_KB, 'archivoDocumento');
            $this->fail('El contenido no PDF debió ser rechazado.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('archivoDocumento', $e->errors());
        }

        $valido = UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4');
        ArchivoSeguro::validar($valido, ['pdf'], ArchivoSeguro::LIMITE_DOCUMENTOS_KB, 'archivoDocumento');
        $this->assertTrue(true);
    }

    public function test_nombre_seguro_elimina_rutas_relativas_y_caracteres_de_control(): void
    {
        $nombre = ArchivoSeguro::nombreSeguro("../../Informe <Final>\n2026.pdf");

        $this->assertStringNotContainsString('..', $nombre);
        $this->assertStringNotContainsString('/', $nombre);
        $this->assertStringNotContainsString('\\', $nombre);
        $this->assertStringNotContainsString("\n", $nombre);
    }

    public function test_descarga_privada_rechaza_documento_con_hash_modificado(): void
    {
        Storage::fake('local');

        $admin = User::factory()->admin()->create();
        $autor = User::factory()->docente()->create();
        $carrera = Carrera::create(['codigo' => 'CARR-HASH', 'nombre' => 'Carrera Hash']);
        $ubicacion = Ubicacion::create([
            'carrera_id' => $carrera->id,
            'tipo' => 'laboratorio',
            'nombre' => 'Laboratorio Hash',
        ]);
        $equipo = Equipo::create([
            'codigo_barras' => 'EQ-HASH-1',
            'nombre' => 'Equipo Hash',
            'marca' => 'Marca',
            'modelo' => 'Modelo',
            'numero_serie' => 'SERIE-HASH-1',
            'ubicacion_id' => $ubicacion->id,
        ]);
        $falla = Falla::create([
            'equipo_id' => $equipo->id,
            'reportada_por' => $autor->id,
            'descripcion' => 'Falla para prueba de integridad',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);

        $ruta = 'mantenimientos/informes/hash.pdf';
        Storage::disk('local')->put($ruta, '%PDF-1.4');

        $documento = Documento::create([
            'tipo' => 'informe_tecnico',
            'ruta' => $ruta,
            'nombre_original' => 'informe.pdf',
            'hash_sha256' => hash('sha256', 'contenido distinto'),
            'documentable_type' => Falla::class,
            'documentable_id' => $falla->id,
            'subido_por' => $autor->id,
        ]);

        $this->actingAs($admin)->get($documento->url())->assertStatus(409);

        $documento->update(['hash_sha256' => hash('sha256', '%PDF-1.4')]);
        $this->actingAs($admin)->get($documento->url())->assertOk();
    }

    public function test_docente_ve_solicitudes_de_sus_carreras_y_admin_ve_todas(): void
    {
        $carrera = Carrera::create(['codigo' => 'CARR-SI', 'nombre' => 'Carrera SI']);
        $otraCarrera = Carrera::create(['codigo' => 'CARR-OT', 'nombre' => 'Otra Carrera']);
        $docente = User::factory()->docente()->create();
        $otroDocente = User::factory()->docente()->create();
        $admin = User::factory()->admin()->create();
        $docente->carreras()->attach($carrera->id);

        $asignatura = Asignatura::create([
            'carrera_id' => $carrera->id,
            'codigo' => 'ASIG-SI',
            'nombre' => 'Asignatura SI',
        ]);
        $otraAsignatura = Asignatura::create([
            'carrera_id' => $otraCarrera->id,
            'codigo' => 'ASIG-OT',
            'nombre' => 'Asignatura OT',
        ]);

        $solicitud = SolicitudMaterial::create([
            'solicitante_id' => $otroDocente->id,
            'asignatura_id' => $asignatura->id,
            'fecha_requerida' => now()->toDateString(),
        ]);
        $otraSolicitud = SolicitudMaterial::create([
            'solicitante_id' => $otroDocente->id,
            'asignatura_id' => $otraAsignatura->id,
            'fecha_requerida' => now()->toDateString(),
        ]);

        $this->assertTrue(Gate::forUser($docente)->allows('view', $solicitud));
        $this->assertFalse(Gate::forUser($docente)->allows('view', $otraSolicitud));
        $this->assertTrue(Gate::forUser($admin)->allows('view', $otraSolicitud));

        $visibles = CarreraScope::filtrarSolicitudes(SolicitudMaterial::query(), $docente)
            ->pluck('id')
            ->all();
        $this->assertContains($solicitud->id, $visibles);
        $this->assertNotContains($otraSolicitud->id, $visibles);
    }

    public function test_docente_ve_fallas_de_sus_carreras_y_admin_ve_todas(): void
    {
        $carrera = Carrera::create(['codigo' => 'CARR-FA', 'nombre' => 'Carrera FA']);
        $otraCarrera = Carrera::create(['codigo' => 'CARR-FB', 'nombre' => 'Otra Carrera FB']);
        $docente = User::factory()->docente()->create();
        $otroDocente = User::factory()->docente()->create();
        $admin = User::factory()->admin()->create();
        $docente->carreras()->attach($carrera->id);

        $ubicacion = Ubicacion::create([
            'carrera_id' => $carrera->id,
            'tipo' => 'laboratorio',
            'nombre' => 'Laboratorio FA',
        ]);
        $otraUbicacion = Ubicacion::create([
            'carrera_id' => $otraCarrera->id,
            'tipo' => 'laboratorio',
            'nombre' => 'Laboratorio FB',
        ]);
        $equipo = Equipo::create([
            'codigo_barras' => 'EQ-SCOPE-1',
            'nombre' => 'Equipo FA',
            'marca' => 'Marca',
            'modelo' => 'Modelo',
            'numero_serie' => 'SERIE-SCOPE-1',
            'ubicacion_id' => $ubicacion->id,
        ]);
        $otroEquipo = Equipo::create([
            'codigo_barras' => 'EQ-SCOPE-2',
            'nombre' => 'Equipo FB',
            'marca' => 'Marca',
            'modelo' => 'Modelo',
            'numero_serie' => 'SERIE-SCOPE-2',
            'ubicacion_id' => $otraUbicacion->id,
        ]);

        $falla = Falla::create([
            'equipo_id' => $equipo->id,
            'reportada_por' => $otroDocente->id,
            'descripcion' => 'Falla de la carrera del docente',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);
        $otraFalla = Falla::create([
            'equipo_id' => $otroEquipo->id,
            'reportada_por' => $otroDocente->id,
            'descripcion' => 'Falla de otra carrera',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);

        $this->assertTrue(Gate::forUser($docente)->allows('view', $falla));
        $this->assertFalse(Gate::forUser($docente)->allows('view', $otraFalla));
        $this->assertTrue(Gate::forUser($admin)->allows('view', $otraFalla));

        $visibles = CarreraScope::filtrarFallas(Falla::query(), $docente)
            ->pluck('id')
            ->all();
        $this->assertContains($falla->id, $visibles);
        $this->assertNotContains($otraFalla->id, $visibles);
    }
}
