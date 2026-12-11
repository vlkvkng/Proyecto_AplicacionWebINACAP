<?php

namespace Tests\Feature\Insumos;

use App\Models\Carrera;
use App\Models\Insumo;
use App\Models\Ubicacion;
use App\Models\User;
use App\Services\InventarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ImagenRespaldoFixture;
use Tests\TestCase;

class FotografiaInsumoTest extends TestCase
{
    use RefreshDatabase;

    public function test_crear_insumo_con_foto_privada_muestra_miniatura_y_visor(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $ubicacion = $this->ubicacion();
        $panolero = User::factory()->panolero()->create();

        Volt::actingAs($panolero)->test('pages.inventario.index')
            ->call('abrirModalCrear')
            ->set('nombre', 'Cable de prueba con fotografía')
            ->set('codigo_barras', 'INS-FOTO')
            ->set('ubicacion_id', $ubicacion->id)
            ->set('stock_actual', 25)
            ->set('fotografia', ImagenRespaldoFixture::crear('png'))
            ->call('guardarInsumo')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalCrear', false);

        $insumo = Insumo::where('codigo_barras', 'INS-FOTO')->firstOrFail();
        Storage::disk('local')->assertExists($insumo->fotografia);
        Storage::disk('public')->assertMissing($insumo->fotografia);
        Volt::test('pages.inventario.index')->assertSee($insumo->urlFotografia(), false)->assertSee('abrir-visor-foto', false);

        foreach ([$panolero, User::factory()->admin()->create(), User::factory()->docente()->create()] as $usuario) {
            $this->actingAs($usuario)->get($insumo->urlFotografia())->assertOk()
                ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        }
        $this->actingAs(User::factory()->panolero()->inactivo()->create())->get($insumo->urlFotografia())->assertForbidden();
    }

    public function test_docente_ve_la_miniatura_del_insumo_en_el_panel_de_disponibilidad(): void
    {
        Storage::fake('local');
        $insumo = $this->insumo();
        $this->actingAs(User::factory()->panolero()->create());
        app(InventarioService::class)->actualizarFotografia($insumo, ImagenRespaldoFixture::crear('png'));

        Volt::actingAs(User::factory()->docente()->create())->test('pages.solicitudes.index')
            ->assertSee($insumo->fresh()->urlFotografia(), false)
            ->assertSee('Insumo de prueba');
    }

    public function test_editar_reemplazar_y_quitar_foto_no_modifica_existencias_ni_unidad(): void
    {
        Storage::fake('local');
        $insumo = $this->insumo();
        $panolero = User::factory()->panolero()->create();
        $service = app(InventarioService::class);
        $this->actingAs($panolero);
        $service->actualizarFotografia($insumo, ImagenRespaldoFixture::crear('png'));
        $anterior = $insumo->fresh()->fotografia;

        $component = Volt::test('pages.inventario.index')
            ->call('abrirModalEditar', $insumo->id)
            ->assertSee('Quitar fotografía')
            ->set('fotografia', ImagenRespaldoFixture::crear('jpg'))
            ->call('guardarInsumo')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalCrear', false);

        $nueva = $insumo->fresh()->fotografia;
        $this->assertNotSame($anterior, $nueva);
        Storage::disk('local')->assertMissing($anterior);
        Storage::disk('local')->assertExists($nueva);
        $component->call('abrirModalEditar', $insumo->id)
            ->set('eliminarFotografia', true)->call('guardarInsumo')->assertHasNoErrors();

        $this->assertNull($insumo->fresh()->fotografia);
        $this->assertSame(25.0, (float) $insumo->fresh()->stock_actual);
        $this->assertSame('unidad', $insumo->fresh()->unidad);
        Storage::disk('local')->assertMissing($nueva);
        $this->assertDatabaseEmpty('movimientos_inventario');
        $this->assertDatabaseEmpty('cambios_unidad_insumo');
    }

    public function test_archivo_no_imagen_se_rechaza_sin_error_de_vista_previa(): void
    {
        Storage::fake('local');
        $insumo = $this->insumo();

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalEditar', $insumo->id)
            ->set('fotografia', UploadedFile::fake()->create('informe.pdf', 10, 'application/pdf'))
            ->call('guardarInsumo')->assertHasErrors(['fotografia'])
            ->assertSee('La fotografía debe ser JPG, PNG o WEBP.');

        $this->assertNull($insumo->fresh()->fotografia);
    }

    public function test_docente_no_puede_modificar_la_foto_llamando_directamente_la_accion(): void
    {
        $insumo = $this->insumo();

        Volt::actingAs(User::factory()->docente()->create())->test('pages.inventario.index')
            ->call('abrirModalEditar', $insumo->id)->assertForbidden();
    }

    public static function rutasInvalidas(): array
    {
        return [
            'traversal' => ['insumos/fotografias/../../secreto.png'],
            'otro documento privado' => ['bajas/documentos/secreto.png'],
            'svg' => ['insumos/fotografias/imagen.svg'],
            'absoluta' => ['/insumos/fotografias/imagen.png'],
        ];
    }

    #[DataProvider('rutasInvalidas')]
    public function test_controlador_no_sirve_archivos_fuera_de_su_carpeta(string $ruta): void
    {
        $insumo = $this->insumo();
        $insumo->update(['fotografia' => $ruta]);

        $this->actingAs(User::factory()->panolero()->create())->get($insumo->urlFotografia())->assertNotFound();
    }

    public function test_foto_requiere_login_y_no_usa_copias_publicas_si_falta_el_archivo_privado(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $insumo = $this->insumo();
        $insumo->update(['fotografia' => 'insumos/fotografias/ausente.png']);
        Storage::disk('public')->put($insumo->fotografia, 'copia pública');

        $this->get($insumo->urlFotografia())->assertRedirect(route('login'));
        $this->actingAs(User::factory()->panolero()->create())->get($insumo->urlFotografia())->assertNotFound();
    }

    public function test_foto_mayor_a_cinco_mb_muestra_el_error_y_conserva_el_insumo(): void
    {
        $insumo = $this->insumo();
        $imagen = ImagenRespaldoFixture::crear('png');
        $grande = UploadedFile::fake()->createWithContent('grande.png', file_get_contents($imagen->getRealPath()).str_repeat(' ', 5120 * 1024));

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalEditar', $insumo->id)
            ->set('fotografia', $grande)
            ->call('guardarInsumo')->assertHasErrors(['fotografia'])
            ->assertSee('La fotografía no debe superar 5 MB.');

        $this->assertNull($insumo->fresh()->fotografia);
    }

    public function test_reemplazar_foto_compartida_no_borra_la_referencia_de_otro_insumo(): void
    {
        Storage::fake('local');
        $insumo = $this->insumo();
        $this->actingAs(User::factory()->panolero()->create());
        $service = app(InventarioService::class);
        $service->actualizarFotografia($insumo, ImagenRespaldoFixture::crear('png'));
        $rutaAnterior = $insumo->fresh()->fotografia;
        $otro = $insumo->fresh()->replicate()->fill(['codigo_barras' => 'INS-FOTO-COMPARTIDA']);
        $otro->save();

        $service->actualizarFotografia($insumo, ImagenRespaldoFixture::crear('jpg'));

        Storage::disk('local')->assertExists($rutaAnterior);
        $this->get($otro->urlFotografia())->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    private function ubicacion(): Ubicacion
    {
        $carrera = Carrera::firstOrCreate(['codigo' => 'FOTO-INS'], ['nombre' => 'Fotografías de Insumos', 'activa' => true]);

        return Ubicacion::firstOrCreate(['carrera_id' => $carrera->id, 'nombre' => 'Pañol Fotografía'], ['tipo' => 'panol']);
    }

    private function insumo(): Insumo
    {
        return Insumo::create([
            'codigo_barras' => 'INS-FOTO', 'nombre' => 'Insumo de prueba', 'unidad' => 'unidad',
            'stock_actual' => 25, 'stock_minimo' => 5, 'ubicacion_id' => $this->ubicacion()->id,
        ]);
    }
}
