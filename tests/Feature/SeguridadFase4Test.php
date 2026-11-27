<?php

namespace Tests\Feature;

use App\Models\Carrera;
use App\Models\Equipo;
use App\Models\Falla;
use App\Models\SolicitudMaterial;
use App\Models\Ubicacion;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Volt\Volt;
use Tests\TestCase;

class SeguridadFase4Test extends TestCase
{
    use RefreshDatabase;

    public function test_login_respeta_el_limite_configurado(): void
    {
        Config::set('security.rate_limits.login', 2);
        $correo = 'bloqueado@inacap.cl';

        for ($intento = 1; $intento <= 2; $intento++) {
            Volt::test('pages.auth.login')
                ->set('form.email', $correo)
                ->set('form.password', 'credencial-invalida')
                ->call('login')
                ->assertHasErrors('form.email');
        }

        Volt::test('pages.auth.login')
            ->set('form.email', $correo)
            ->set('form.password', 'credencial-invalida')
            ->call('login')
            ->assertHasErrors('form.email');

        $clave = Str::transliterate(Str::lower($correo).'|'.request()->ip());
        $this->assertTrue(RateLimiter::tooManyAttempts($clave, 2));
    }

    public function test_descargas_devuelven_429_al_superar_el_limite(): void
    {
        Config::set('security.rate_limits.descargas', 2);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/documentos/999999')->assertNotFound();
        $this->actingAs($admin)->get('/documentos/999999')->assertNotFound();
        $this->actingAs($admin)->get('/documentos/999999')->assertStatus(429);
    }

    public function test_intercambio_csv_devuelve_429_al_superar_el_limite(): void
    {
        Config::set('security.rate_limits.intercambio', 2);
        $panolero = User::factory()->panolero()->create();

        $this->actingAs($panolero)->get('/datos/modulo-inexistente/exportar')->assertNotFound();
        $this->actingAs($panolero)->get('/datos/modulo-inexistente/exportar')->assertNotFound();
        $this->actingAs($panolero)->get('/datos/modulo-inexistente/exportar')->assertStatus(429);
    }

    public function test_grupo_web_mantiene_proteccion_csrf_y_cookies_seguras(): void
    {
        $middlewareWeb = app(Kernel::class)->getMiddlewareGroups()['web'];

        $this->assertContains(PreventRequestForgery::class, $middlewareWeb);
        $this->assertTrue((bool) config('session.http_only'));
        $this->assertContains((string) config('session.same_site'), ['lax', 'strict']);
        $this->assertSame('json', config('session.serialization'));
    }

    public function test_login_regenera_el_identificador_de_sesion(): void
    {
        $usuario = User::factory()->create([
            'email' => 'sesion@inacap.cl',
            'email_verified_at' => now(),
        ]);
        $idAntes = session()->getId();

        Volt::test('pages.auth.login')
            ->set('form.email', $usuario->email)
            ->set('form.password', 'password')
            ->call('login');

        $this->assertAuthenticatedAs($usuario);
        $this->assertNotSame($idAntes, session()->getId());
    }

    public function test_plantilla_de_produccion_usa_cookies_y_limites_seguros(): void
    {
        $entorno = (string) file_get_contents(base_path('.env.production.example'));

        foreach ([
            'APP_DEBUG=false',
            'SESSION_SECURE_COOKIE=true',
            'SESSION_HTTP_ONLY=true',
            'SESSION_SAME_SITE=strict',
            'SESSION_ENCRYPT=true',
            'SESSION_EXPIRE_ON_CLOSE=true',
            'SESSION_LIFETIME=60',
            'LOGIN_RATE_LIMIT=5',
            'DOWNLOAD_RATE_LIMIT=60',
            'CSV_RATE_LIMIT=30',
        ] as $linea) {
            $this->assertStringContainsString($linea, $entorno);
        }

        $this->assertStringNotContainsString('SESSION_SAME_SITE=none', $entorno);
        $this->assertStringNotContainsString('APP_DEBUG=true', $entorno);
    }

    public function test_matriz_de_rutas_por_rol(): void
    {
        $admin = User::factory()->admin()->create();
        $panolero = User::factory()->panolero()->create();
        $docente = User::factory()->docente()->create();

        $this->actingAs($admin)->get('/admin/usuarios')->assertOk();
        $this->actingAs($admin)->get('/panol/despacho')->assertOk();
        $this->actingAs($admin)->get('/docente/solicitudes')->assertOk();

        $this->actingAs($panolero)->get('/admin/usuarios')->assertForbidden();
        $this->actingAs($panolero)->get('/panol/despacho')->assertOk();
        $this->actingAs($panolero)->get('/docente/solicitudes')->assertOk();

        $this->actingAs($docente)->get('/admin/usuarios')->assertForbidden();
        $this->actingAs($docente)->get('/panol/despacho')->assertForbidden();
        $this->actingAs($docente)->get('/docente/solicitudes')->assertOk();
        $this->actingAs($docente)->get('/docente/equipos')->assertForbidden();
    }

    public function test_matriz_de_acciones_sensibles_por_rol(): void
    {
        $admin = User::factory()->admin()->create();
        $panolero = User::factory()->panolero()->create();
        $docente = User::factory()->docente()->create();
        $solicitud = SolicitudMaterial::create([
            'solicitante_id' => $docente->id,
            'fecha_requerida' => now()->toDateString(),
        ]);
        $falla = Falla::create([
            'reportada_por' => $docente->id,
            'descripcion' => 'Falla para matriz de permisos',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);

        $this->assertTrue(Gate::forUser($admin)->allows('aprobar', $solicitud));
        $this->assertTrue(Gate::forUser($panolero)->allows('aprobar', $solicitud));
        $this->assertFalse(Gate::forUser($docente)->allows('aprobar', $solicitud));
        $this->assertFalse(Gate::forUser($docente)->allows('rechazar', $solicitud));

        $this->assertTrue(Gate::forUser($admin)->allows('delete', $falla));
        $this->assertTrue(Gate::forUser($panolero)->allows('update', $falla));
        $this->assertFalse(Gate::forUser($panolero)->allows('delete', $falla));
        $this->assertFalse(Gate::forUser($docente)->allows('update', $falla));
        $this->assertFalse(Gate::forUser($docente)->allows('delete', $falla));
    }

    public function test_docente_no_descarga_incidencia_de_otra_carrera(): void
    {
        Storage::fake('local');

        $carrera = Carrera::create(['codigo' => 'CARR-F4-A', 'nombre' => 'Carrera F4 A']);
        $otraCarrera = Carrera::create(['codigo' => 'CARR-F4-B', 'nombre' => 'Carrera F4 B']);
        $docente = User::factory()->docente()->create();
        $otroDocente = User::factory()->docente()->create();
        $admin = User::factory()->admin()->create();
        $docente->carreras()->attach($carrera->id);

        $ubicacion = Ubicacion::create([
            'carrera_id' => $otraCarrera->id,
            'tipo' => 'laboratorio',
            'nombre' => 'Laboratorio F4 B',
        ]);
        $equipo = Equipo::create([
            'codigo_barras' => 'EQ-F4-1',
            'nombre' => 'Equipo F4',
            'marca' => 'Marca',
            'modelo' => 'Modelo',
            'numero_serie' => 'SERIE-F4-1',
            'ubicacion_id' => $ubicacion->id,
        ]);
        $falla = Falla::create([
            'equipo_id' => $equipo->id,
            'reportada_por' => $otroDocente->id,
            'descripcion' => 'Falla de carrera ajena',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);

        $ruta = "incidencias/Reporte_Incidencia_{$falla->id}.pdf";
        Storage::disk('local')->put($ruta, '%PDF-1.4');

        $this->actingAs($docente)->get(route('incidencias.pdf', $falla))->assertForbidden();
        $this->actingAs($admin)->get(route('incidencias.pdf', $falla))->assertOk();
    }
}
