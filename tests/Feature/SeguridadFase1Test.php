<?php

namespace Tests\Feature;

use App\Models\BajaReemplazo;
use App\Models\Documento;
use App\Models\Equipo;
use App\Models\Falla;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

class SeguridadFase1Test extends TestCase
{
    use RefreshDatabase;

    public function test_usuario_inactivo_con_sesion_viva_es_deslogueado(): void
    {
        $usuario = User::factory()->inactivo()->create();

        $this->actingAs($usuario)
            ->get('/dashboard')
            ->assertForbidden();

        $this->assertGuest();
    }

    public function test_desactivar_usuario_cierra_sus_sesiones_abiertas(): void
    {
        $admin = User::factory()->admin()->create();
        $docente = User::factory()->docente()->create();

        DB::table('sessions')->insert([
            'id' => 'sesion-activa',
            'user_id' => $docente->id,
            'payload' => 'a:0:{}',
            'last_activity' => now()->timestamp,
        ]);

        Volt::actingAs($admin)
            ->test('pages.administracion.usuarios')
            ->call('toggleActivo', $docente->id);

        $this->assertFalse($docente->fresh()->activo);
        $this->assertDatabaseMissing('sessions', ['user_id' => $docente->id]);
    }

    public function test_editar_usuario_como_inactivo_cierra_sus_sesiones_abiertas(): void
    {
        $admin = User::factory()->admin()->create();
        $docente = User::factory()->docente()->create();

        DB::table('sessions')->insert([
            'id' => 'sesion-activa',
            'user_id' => $docente->id,
            'payload' => 'a:0:{}',
            'last_activity' => now()->timestamp,
        ]);

        Volt::actingAs($admin)
            ->test('pages.administracion.usuarios')
            ->call('abrirModalEditar', $docente->id)
            ->set('activo', false)
            ->call('guardar')
            ->assertHasNoErrors();

        $this->assertFalse($docente->fresh()->activo);
        $this->assertDatabaseMissing('sessions', ['user_id' => $docente->id]);
    }

    public function test_produccion_redirige_http_a_https_y_anade_cabeceras_de_seguridad(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        Config::set('app.env', 'production');
        Config::set('app.force_https', true);

        $this->get('http://localhost/')
            ->assertRedirect('https://localhost');

        $response = $this->get('https://localhost/')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_documento_privado_solo_se_entrega_a_usuario_autorizado(): void
    {
        Storage::fake('local');

        $autor = User::factory()->docente()->create();
        $otro = User::factory()->docente()->create();
        $admin = User::factory()->admin()->create();

        $falla = Falla::create([
            'reportada_por' => $autor->id,
            'descripcion' => 'Informe privado',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);

        $ruta = 'mantenimientos/informes/informe.pdf';
        Storage::disk('local')->put($ruta, '%PDF-1.4');

        $documento = Documento::create([
            'tipo' => 'informe_tecnico',
            'ruta' => $ruta,
            'nombre_original' => '../../Informe Final.pdf',
            'hash_sha256' => hash('sha256', '%PDF-1.4'),
            'documentable_type' => Falla::class,
            'documentable_id' => $falla->id,
            'subido_por' => $autor->id,
        ]);

        $url = $documento->url();

        $this->assertSame('local', $documento->disco());
        $this->assertSame(route('documentos.show', $documento), $url);
        $this->assertSame('Informe Final.pdf', $documento->nombreDescarga());

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($otro)->get($url)->assertForbidden();

        $response = $this->actingAs($autor)->get($url)->assertOk();
        $this->assertStringContainsString('Informe Final.pdf', (string) $response->headers->get('content-disposition'));

        $this->actingAs($admin)->get($url)->assertOk();
    }

    public function test_comando_privatiza_documentos_heredados_y_fotografias_de_equipos(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $usuario = User::factory()->create();
        $contenido = '%PDF-1.4';
        $rutaDocumento = 'bajas/documentos/antiguo.pdf';
        $rutaFoto = 'equipos/fotografias/foto.jpg';

        Storage::disk('public')->put($rutaDocumento, $contenido);
        Storage::disk('public')->put($rutaFoto, 'foto');

        Documento::create([
            'tipo' => 'informe_tecnico',
            'ruta' => $rutaDocumento,
            'nombre_original' => 'antiguo.pdf',
            'hash_sha256' => hash('sha256', $contenido),
            'documentable_type' => BajaReemplazo::class,
            'documentable_id' => 1,
            'subido_por' => $usuario->id,
        ]);

        Documento::create([
            'tipo' => 'otro',
            'ruta' => $rutaFoto,
            'nombre_original' => 'foto.jpg',
            'hash_sha256' => hash('sha256', 'foto'),
            'documentable_type' => Equipo::class,
            'documentable_id' => 1,
            'subido_por' => $usuario->id,
        ]);

        $this->artisan('panol:privatizar-documentos')->assertSuccessful();

        Storage::disk('local')->assertExists($rutaDocumento);
        Storage::disk('public')->assertMissing($rutaDocumento);
        Storage::disk('local')->assertExists($rutaFoto);
        Storage::disk('public')->assertMissing($rutaFoto);
        $this->assertSame('local', Documento::where('ruta', $rutaFoto)->firstOrFail()->disco());
    }
}
