<?php

namespace Tests\Feature\Equipos;

use App\Models\Carrera;
use App\Models\Categoria;
use App\Models\DetalleSolicitud;
use App\Models\Documento;
use App\Models\Entrega;
use App\Models\Equipo;
use App\Models\SolicitudMaterial;
use App\Models\Subcategoria;
use App\Models\Ubicacion;
use App\Models\User;
use App\Services\EquipoService;
use Database\Seeders\CategoriasEquiposSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

class FotografiaEquipoTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $panolero;

    protected User $docente;

    protected Ubicacion $ubicacion;

    protected Subcategoria $subcategoria;

    protected function setUp(): void
    {
        parent::setUp();

        $carrera = Carrera::create([
            'codigo' => 'INF-FOTO',
            'nombre' => 'Ingeniería en Informática',
            'activa' => true,
        ]);

        $this->ubicacion = Ubicacion::create([
            'carrera_id' => $carrera->id,
            'nombre' => 'Laboratorio Fotografía Test',
            'tipo' => 'laboratorio',
        ]);

        $this->admin = User::factory()->admin()->create(['email' => 'admin.foto@inacap.cl']);
        $this->panolero = User::factory()->panolero()->create(['email' => 'panolero.foto@inacap.cl']);
        $this->docente = User::factory()->create(['email' => 'docente.foto@inacap.cl', 'rol' => 'docente']);

        $this->seed(CategoriasEquiposSeeder::class);
        $this->subcategoria = Subcategoria::where('slug', 'notebooks')->firstOrFail();
    }

    private function imagenFake(string $nombre = 'equipo.png'): UploadedFile
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);

        return UploadedFile::fake()->createWithContent($nombre, (string) $png);
    }

    public function test_controlador_entrega_fotografia_solo_a_usuarios_activos_y_valida_seguridad(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $equipoConFoto = app(EquipoService::class)->registrarEquipo([
            'codigo_barras' => 'EQ-NB-FOTO-01',
            'nombre' => 'Notebook Lenovo ThinkPad X1',
            'marca' => 'Lenovo',
            'modelo' => 'ThinkPad X1 Carbon',
            'numero_serie' => 'SN-FOTO-001',
            'ubicacion_id' => $this->ubicacion->id,
            'categoria_id' => $this->subcategoria->categoria_id,
            'subcategoria_id' => $this->subcategoria->id,
            'fotografia' => $this->imagenFake('equipo.png'),
        ], $this->panolero);

        $url = $equipoConFoto->urlFotografia();
        $this->assertNotNull($url);

        $this->get($url)->assertRedirect(route('login'));

        $inactivo = User::factory()->panolero()->inactivo()->create();
        $this->actingAs($inactivo)->get($url)->assertForbidden();

        foreach ([$this->admin, $this->panolero, $this->docente] as $usuario) {
            $respuesta = $this->actingAs($usuario)->get($url)->assertOk();
            $this->assertStringStartsWith('image/', (string) $respuesta->headers->get('content-type'));
            $this->assertSame('nosniff', $respuesta->headers->get('x-content-type-options'));
        }

        // Equipo con marcador por defecto devuelve 404
        $equipoSinFoto = app(EquipoService::class)->registrarEquipo([
            'codigo_barras' => 'EQ-NB-SINFOTO-01',
            'nombre' => 'Notebook Lenovo ThinkPad E14',
            'marca' => 'Lenovo',
            'modelo' => 'ThinkPad E14',
            'numero_serie' => 'SN-FOTO-002',
            'ubicacion_id' => $this->ubicacion->id,
            'categoria_id' => $this->subcategoria->categoria_id,
            'subcategoria_id' => $this->subcategoria->id,
        ], $this->panolero);

        $this->assertNull($equipoSinFoto->urlFotografia());
        $this->actingAs($this->panolero)
            ->get(route('equipos.fotografia', $equipoSinFoto))
            ->assertNotFound();

        // Archivo ausente en el disco privado devuelve 404, aunque exista una copia pública heredada
        Storage::disk('public')->put($equipoConFoto->fotografia, 'copia-publica');
        Storage::disk('local')->delete($equipoConFoto->fotografia);
        $this->actingAs($this->panolero)->get($url)->assertNotFound();

        // Path traversal o extensión no permitida devuelve 404
        $equipoConFoto->update(['fotografia' => '../private/secreto.jpg']);
        $this->actingAs($this->panolero)
            ->get(route('equipos.fotografia', $equipoConFoto))
            ->assertNotFound();

        Storage::disk('local')->put('equipos/fotografias/vector.svg', '<svg></svg>');
        $equipoConFoto->update(['fotografia' => 'equipos/fotografias/vector.svg']);
        $this->actingAs($this->panolero)
            ->get(route('equipos.fotografia', $equipoConFoto))
            ->assertNotFound();
    }

    public function test_vistas_muestran_miniatura_visor_y_hoja_de_vida_sin_error_en_archivos_invalidos(): void
    {
        Storage::fake('local');

        $equipo = app(EquipoService::class)->registrarEquipo([
            'codigo_barras' => 'EQ-NB-VISTA-01',
            'nombre' => 'Notebook Dell Latitude 5430',
            'marca' => 'Dell',
            'modelo' => 'Latitude 5430',
            'numero_serie' => 'SN-VISTA-001',
            'ubicacion_id' => $this->ubicacion->id,
            'categoria_id' => $this->subcategoria->categoria_id,
            'subcategoria_id' => $this->subcategoria->id,
            'fotografia' => $this->imagenFake('dell.png'),
        ], $this->panolero);

        $urlFoto = route('equipos.fotografia', $equipo);

        // Catálogo de equipos y Hoja de Vida
        Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->assertSee($urlFoto, false)
            ->assertSee('abrir-visor-foto', false)
            ->assertSee('Sin fotografía de referencia')
            ->call('abrirHojaVida', $equipo->id)
            ->assertSet('mostrarModalHojaVida', true)
            ->assertSee($urlFoto, false);

        // Modal Editar con archivo inválido (.pdf) no debe lanzar FileNotPreviewableException
        Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->call('abrirModalEditar', $equipo->id)
            ->assertSee($urlFoto, false)
            ->assertSee('Quitar fotografía')
            ->set('fotografia', UploadedFile::fake()->create('no-imagen.pdf', 10, 'application/pdf'))
            ->call('guardarEquipo')
            ->assertHasErrors(['fotografia']);

        // Solicitudes docente: disponibilidad muestra miniatura clicable
        Volt::actingAs($this->docente)
            ->test('pages.solicitudes.index')
            ->assertSee($urlFoto, false)
            ->assertSee('abrir-visor-foto', false);

        // Despacho y Devoluciones: muestran miniatura junto a ítems de equipo
        $solicitudPendiente = SolicitudMaterial::create([
            'solicitante_id' => $this->docente->id,
            'ubicacion_destino_id' => $this->ubicacion->id,
            'tipo_destino' => 'laboratorio',
            'fecha_solicitud' => now(),
            'fecha_requerida' => now()->toDateString(),
            'hora_requerida' => '09:00',
            'estado' => 'pendiente',
        ]);
        DetalleSolicitud::create([
            'solicitud_id' => $solicitudPendiente->id,
            'equipo_id' => $equipo->id,
            'cantidad_solicitada' => 1,
            'cantidad_entregada' => 0,
            'cantidad_devuelta' => 0,
            'estado_devolucion' => 'pendiente',
        ]);

        Volt::actingAs($this->panolero)
            ->test('pages.despacho.index')
            ->assertSee($urlFoto, false);

        $solicitudEntregada = SolicitudMaterial::create([
            'solicitante_id' => $this->docente->id,
            'ubicacion_destino_id' => $this->ubicacion->id,
            'tipo_destino' => 'laboratorio',
            'fecha_solicitud' => now(),
            'fecha_requerida' => now()->toDateString(),
            'hora_requerida' => '10:00',
            'estado' => 'entregada_abierta',
        ]);
        DetalleSolicitud::create([
            'solicitud_id' => $solicitudEntregada->id,
            'equipo_id' => $equipo->id,
            'cantidad_solicitada' => 1,
            'cantidad_entregada' => 1,
            'cantidad_devuelta' => 0,
            'estado_devolucion' => 'pendiente',
        ]);
        Entrega::create([
            'solicitud_id' => $solicitudEntregada->id,
            'entregado_por' => $this->panolero->id,
            'receptor_nombre' => $this->docente->nombre,
            'receptor_tipo' => 'docente',
            'fecha_entrega' => now(),
        ]);

        Volt::actingAs($this->panolero)
            ->test('pages.devoluciones.index')
            ->assertSee($urlFoto, false);
    }

    public function test_herencia_de_fotografia_en_lotes_iguales_y_opcion_de_desmarcar(): void
    {
        Storage::fake('local');

        $categoriaId = Categoria::whereKey($this->subcategoria->categoria_id)->value('id');

        $component = Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->call('abrirModalCrear')
            ->set('categoria_id', $categoriaId)
            ->set('subcategoria_id', $this->subcategoria->id)
            ->call('seleccionarTipoRegistro', 'diferente')
            ->set('sufijoCodigoNuevo', 'LOTE-PRO')
            ->set('nombre', 'Notebook Asus Zenbook Pro 14')
            ->set('marca', 'Lenovo')
            ->set('modelo', 'ThinkPad T14 Gen 3')
            ->set('numero_serie', 'SN-LOTE-01')
            ->set('ubicacion_id', $this->ubicacion->id)
            ->set('fotografia', $this->imagenFake('lote_base.png'))
            ->assertSee('Vista previa de la nueva fotografía')
            ->assertSee('lote_base.png')
            ->call('guardarEquipo', true)
            ->assertHasNoErrors();

        $unidad1 = Equipo::where('codigo_barras', 'EQ-NB-LOTE-PRO-01')->firstOrFail();
        $this->assertNotSame(Equipo::FOTOGRAFIA_DEFECTO, $unidad1->fotografia);
        Storage::disk('local')->assertExists($unidad1->fotografia);

        // La segunda unidad ("Guardar y agregar otro igual") debe heredar la foto automáticamente
        $component->assertSet('tipoRegistro', 'igual')
            ->assertSet('heredarFotoReferencia', true)
            ->assertSee('Foto de referencia disponible para este modelo')
            ->set('numero_serie', 'SN-LOTE-02')
            ->call('guardarEquipo', true)
            ->assertHasNoErrors();

        $unidad2 = Equipo::where('codigo_barras', 'EQ-NB-LOTE-PRO-02')->firstOrFail();
        $this->assertSame($unidad1->fotografia, $unidad2->fotografia);

        // Si se desmarca la herencia, la tercera unidad queda sin foto de referencia
        $component->set('heredarFotoReferencia', false)
            ->set('numero_serie', 'SN-LOTE-03')
            ->call('guardarEquipo', false)
            ->assertHasNoErrors();

        $unidad3 = Equipo::where('codigo_barras', 'EQ-NB-LOTE-PRO-03')->firstOrFail();
        $this->assertSame(Equipo::FOTOGRAFIA_DEFECTO, $unidad3->fotografia);
    }

    public function test_quitar_o_reemplazar_fotografia_conserva_archivo_con_historial_o_compartido(): void
    {
        Storage::fake('local');

        $servicio = app(EquipoService::class);
        $eq1 = $servicio->registrarEquipo([
            'codigo_barras' => 'EQ-NB-COMP-01',
            'nombre' => 'Notebook HP EliteBook 840',
            'marca' => 'HP',
            'modelo' => 'EliteBook 840',
            'numero_serie' => 'SN-COMP-01',
            'ubicacion_id' => $this->ubicacion->id,
            'categoria_id' => $this->subcategoria->categoria_id,
            'subcategoria_id' => $this->subcategoria->id,
            'fotografia' => $this->imagenFake('compartida.png'),
        ], $this->panolero);

        $rutaCompartida = $eq1->fotografia;

        $eq2 = $servicio->registrarEquipo([
            'codigo_barras' => 'EQ-NB-COMP-02',
            'nombre' => 'Notebook HP EliteBook 840',
            'marca' => 'HP',
            'modelo' => 'EliteBook 840',
            'numero_serie' => 'SN-COMP-02',
            'ubicacion_id' => $this->ubicacion->id,
            'categoria_id' => $this->subcategoria->categoria_id,
            'subcategoria_id' => $this->subcategoria->id,
            'fotografia' => $rutaCompartida,
        ], $this->panolero);

        // Al quitar la foto de eq1, el archivo sigue existiendo porque eq2 aún lo referencia
        Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->call('abrirModalEditar', $eq1->id)
            ->set('eliminarFotografia', true)
            ->call('guardarEquipo')
            ->assertHasNoErrors();

        $this->assertSame(Equipo::FOTOGRAFIA_DEFECTO, $eq1->fresh()->fotografia);
        Storage::disk('local')->assertExists($rutaCompartida);

        // Al reemplazar la foto de eq2, el archivo anterior se conserva porque tiene historial documental
        Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->call('abrirModalEditar', $eq2->id)
            ->set('fotografia', $this->imagenFake('nueva_eq2.png'))
            ->call('guardarEquipo')
            ->assertHasNoErrors();

        $nuevaRuta = $eq2->fresh()->fotografia;
        $this->assertNotSame($rutaCompartida, $nuevaRuta);
        Storage::disk('local')->assertExists($rutaCompartida);
        Storage::disk('local')->assertExists($nuevaRuta);
        $this->assertTrue(Documento::where('ruta', $rutaCompartida)->exists());
    }

    public function test_reemplazar_fotografia_sin_historial_ni_otras_unidades_elimina_el_archivo_anterior(): void
    {
        Storage::fake('local');

        $rutaAnterior = 'equipos/fotografias/sin-historial.png';
        Storage::disk('local')->put($rutaAnterior, 'contenido');

        $equipo = Equipo::create([
            'codigo_barras' => 'EQ-NB-SIN-HISTORIAL',
            'nombre' => 'Notebook Lenovo ThinkPad L14',
            'marca' => 'Lenovo',
            'modelo' => 'ThinkPad L14',
            'numero_serie' => 'SN-SIN-HISTORIAL',
            'ubicacion_id' => $this->ubicacion->id,
            'fotografia' => $rutaAnterior,
        ]);

        app(EquipoService::class)->actualizarEquipo($equipo, [
            'fotografia' => $this->imagenFake('nueva-sin-historial.png'),
        ], $this->panolero);

        $rutaNueva = $equipo->fresh()->fotografia;
        Storage::disk('local')->assertMissing($rutaAnterior);
        Storage::disk('local')->assertExists($rutaNueva);
    }
}
