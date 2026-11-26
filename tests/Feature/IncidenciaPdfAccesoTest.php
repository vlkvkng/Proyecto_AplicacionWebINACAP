<?php

namespace Tests\Feature;

use App\Models\Documento;
use App\Models\Falla;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class IncidenciaPdfAccesoTest extends TestCase
{
    use RefreshDatabase;

    public function test_pdf_de_incidencia_solo_para_autor_y_panol(): void
    {
        Storage::fake('local');

        $autor = User::factory()->create(['rol' => 'docente', 'activo' => true]);
        $otro = User::factory()->create(['rol' => 'docente', 'activo' => true]);
        $panolero = User::factory()->create(['rol' => 'encargado_panol', 'activo' => true]);

        $falla = Falla::create([
            'reportada_por' => $autor->id,
            'descripcion' => 'Prueba de acceso',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);
        Storage::disk('local')->put("incidencias/Reporte_Incidencia_{$falla->id}.pdf", '%PDF-1.4');

        $url = route('incidencias.pdf', $falla);

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($otro)->get($url)->assertForbidden();
        $this->actingAs($autor)->get($url)->assertOk();
        $this->actingAs($panolero)->get($url)->assertOk();
    }

    public function test_admin_puede_ver_pdf_de_incidencia(): void
    {
        Storage::fake('local');

        $admin = User::factory()->admin()->create();
        $falla = Falla::create([
            'reportada_por' => $admin->id,
            'descripcion' => 'Prueba de acceso administrador',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);
        Storage::disk('local')->put("incidencias/Reporte_Incidencia_{$falla->id}.pdf", '%PDF-1.4');

        $this->actingAs($admin)
            ->get(route('incidencias.pdf', $falla))
            ->assertOk();
    }

    public function test_usuario_inactivo_no_puede_ver_pdf_de_incidencia(): void
    {
        Storage::fake('local');

        $autor = User::factory()->create();
        $inactivo = User::factory()->inactivo()->create();
        $falla = Falla::create([
            'reportada_por' => $autor->id,
            'descripcion' => 'Prueba de usuario inactivo',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);
        Storage::disk('local')->put("incidencias/Reporte_Incidencia_{$falla->id}.pdf", '%PDF-1.4');

        $this->actingAs($inactivo)
            ->get(route('incidencias.pdf', $falla))
            ->assertForbidden();
    }

    public function test_pdf_inexistente_devuelve_404(): void
    {
        Storage::fake('local');

        $autor = User::factory()->create();
        $falla = Falla::create([
            'reportada_por' => $autor->id,
            'descripcion' => 'Prueba de PDF inexistente',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);

        $this->actingAs($autor)
            ->get(route('incidencias.pdf', $falla))
            ->assertNotFound();
    }

    public function test_documento_incidencia_con_nombre_no_estandar_se_sirve_por_ruta_privada(): void
    {
        Storage::fake('local');

        $autor = User::factory()->create();
        $falla = Falla::create([
            'reportada_por' => $autor->id,
            'descripcion' => 'Prueba de nombre no estándar',
            'fecha_reporte' => now(),
            'estado' => 'reportada',
        ]);
        Storage::disk('local')->put('incidencias/Reporte_Personalizado.pdf', '%PDF-1.4');
        $documento = Documento::create([
            'tipo' => 'informe_tecnico',
            'ruta' => 'incidencias/Reporte_Personalizado.pdf',
            'nombre_original' => 'Reporte_Personalizado.pdf',
            'hash_sha256' => hash('sha256', '%PDF-1.4'),
            'documentable_type' => Falla::class,
            'documentable_id' => $falla->id,
            'subido_por' => $autor->id,
        ]);

        $url = route('incidencias.pdf', $falla);

        $this->assertSame($url, $documento->url());
        $this->actingAs($autor)
            ->get($url)
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }
}
