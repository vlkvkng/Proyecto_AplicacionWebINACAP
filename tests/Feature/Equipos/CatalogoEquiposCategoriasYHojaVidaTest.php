<?php

namespace Tests\Feature\Equipos;

use App\Models\Carrera;
use App\Models\Categoria;
use App\Models\Equipo;
use App\Models\Mantenimiento;
use App\Models\Subcategoria;
use App\Models\Ubicacion;
use App\Models\User;
use App\Services\CatalogoService;
use App\Services\EquipoService;
use App\Services\ReservaClasesService;
use Database\Seeders\CategoriasEquiposSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

class CatalogoEquiposCategoriasYHojaVidaTest extends TestCase
{
    use RefreshDatabase;

    protected User $panolero;

    protected User $docente;

    protected Ubicacion $ubicacion;

    protected function setUp(): void
    {
        parent::setUp();

        $carrera = Carrera::create([
            'codigo' => 'INF-TEST',
            'nombre' => 'Ingeniería en Informática',
            'activa' => true,
        ]);

        $this->ubicacion = Ubicacion::create([
            'carrera_id' => $carrera->id,
            'nombre' => 'LTEL',
            'tipo' => 'laboratorio',
        ]);

        $this->panolero = User::factory()->create([
            'email' => 'panolero.cat@inacap.cl',
            'rol' => 'encargado_panol',
        ]);

        $this->docente = User::factory()->create([
            'email' => 'docente.cat@inacap.cl',
            'rol' => 'docente',
        ]);

        $this->seed(CategoriasEquiposSeeder::class);
    }

    /**
     * Verifica que existan las 6 categorías oficiales y 22 subcategorías, y que la vista las liste con contadores.
     */
    public function test_catalogo_muestra_las_6_categorias_con_contadores_y_equipos(): void
    {
        $this->assertEquals(6, Categoria::count());
        $this->assertEquals(22, Subcategoria::count());

        $component = Volt::actingAs($this->panolero)
            ->test('pages.equipos.index');

        $component->assertStatus(200);

        // Verifica la presencia de los nombres de las 6 categorías oficiales
        $component->assertSee('Cómputo Móvil')
            ->assertSee('Redes y Telecomunicaciones')
            ->assertSee('Instrumentación Electrónica')
            ->assertSee('Sistemas Embebidos, IoT y Robótica')
            ->assertSee('Impresión, Captura y Punto de Venta (Auto-ID)')
            ->assertSee('Audiovisual y Realidad Extendida')
            ->assertDontSee('Herramientas de Taller y Redes');

        // Verifica que aparezca el formato de contador de disponibilidad
        $component->assertSee('disponibles')
            ->assertSee('total');
    }

    /**
     * Verifica que el registro de equipo asigne categoría, subcategoría y deduzca automáticamente la criticidad.
     */
    public function test_registro_nuevo_equipo_asigna_categoria_subcategoria_y_default_criticidad(): void
    {
        $categoriaRedes = Categoria::where('slug', 'redes-telecomunicaciones')->firstOrFail();
        $subcategoriaSwitch = Subcategoria::where('slug', 'switches')->firstOrFail();

        $equipoService = app(EquipoService::class);
        $codigoSugerido = $equipoService->sugerirCodigoBarrasPorSubcategoria($subcategoriaSwitch->id, 'Cisco Systems', 'Catalyst 3850');
        $this->assertEquals('EQ-SW-CSC-3850-01', $codigoSugerido);

        $subcategoriaTablets = Subcategoria::where('slug', 'tablets')->firstOrFail();
        $codigoSiguienteTablet = $equipoService->sugerirCodigoBarrasPorSubcategoria($subcategoriaTablets->id, 'Lenovo', 'Tab M11');
        $this->assertEquals('EQ-TAB-LNV-M11-02', $codigoSiguienteTablet);

        $this->assertDatabaseHas('equipos', ['codigo_barras' => 'EQ-TAB-APL-IPAD-01']);
        $this->assertDatabaseHas('equipos', ['codigo_barras' => 'EQ-VR-HTC-VIVE-01']);
        $this->assertDatabaseMissing('equipos', ['codigo_barras' => 'EQ-CRIMP-01']);

        $datos = [
            'codigo_barras' => 'EQ-TEST-NET-99',
            'nombre' => 'Switch Administrable Gigabit Ethernet 48 Puertos',
            'marca' => 'Cisco Systems',
            'modelo' => 'Catalyst 3850',
            'numero_serie' => 'SN-NET-3850-99',
            'categoria_id' => $categoriaRedes->id,
            'subcategoria_id' => $subcategoriaSwitch->id,
            'ubicacion_id' => $this->ubicacion->id,
        ];

        $equipo = $equipoService->registrarEquipo($datos, $this->panolero);

        $this->assertInstanceOf(Equipo::class, $equipo);
        $this->assertEquals($categoriaRedes->id, $equipo->categoria_id);
        $this->assertEquals($subcategoriaSwitch->id, $equipo->subcategoria_id);
        // La criticidad sugerida de redes es 'alta'
        $this->assertEquals('alta', $equipo->criticidad);
        $this->assertEquals('disponible', $equipo->estado);
        $this->assertFalse($equipo->etiqueta_impresa);

        $this->assertDatabaseHas('equipos', [
            'codigo_barras' => 'EQ-TEST-NET-99',
            'categoria_id' => $categoriaRedes->id,
            'subcategoria_id' => $subcategoriaSwitch->id,
            'criticidad' => 'alta',
        ]);
    }

    /**
     * Verifica que la acción "Hoja de Vida" abra el modal técnico con métricas y SIN botón de registrar mantenimiento.
     */
    public function test_hoja_de_vida_muestra_metricas_correctas_y_sin_boton_registrar_mantenimiento(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();

        $component = Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->call('abrirHojaVida', $equipo->id);

        $component->assertSet('mostrarModalHojaVida', true)
            ->assertSet('equipoHojaVidaId', $equipo->id)
            ->assertSee('Hoja de Vida de Mantenimiento')
            ->assertSee('Notebook Lenovo ThinkPad T14')
            ->assertSee('SN-LNV-T14-001')
            ->assertSee('Total Mantenimientos')
            ->assertSee('Último Preventivo')
            ->assertSee('Próximo Programado')
            ->assertSee('Historial de Intervenciones y Fallas')
            ->assertSee('Limpieza interna de ventilador, cambio de pasta térmica')
            // Requerimiento explícito: NO debe tener botón para registrar mantenimiento
            ->assertDontSee('+ Registrar Mantenimiento')
            ->assertDontSee('Registrar Mantenimiento');
    }

    /**
     * Verifica que la búsqueda reactiva mantenga abiertas las categorías coincidentes.
     */
    public function test_busqueda_reactiva_encuentra_activos_especificos(): void
    {
        $component = Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->set('buscar', 'ThinkPad');

        $component->assertStatus(200)
            ->assertSee('Notebook Lenovo ThinkPad T14')
            ->assertDontSee('Switch Cisco Catalyst');
    }

    /**
     * Verifica que las categorías inicien colapsadas por defecto y no se desplieguen automáticamente al abrir o guardar un nuevo equipo.
     */
    public function test_categorias_inician_cerradas_y_no_se_abren_al_agregar_nuevo_equipo(): void
    {
        $categoriaRedes = Categoria::where('slug', 'redes-telecomunicaciones')->firstOrFail();

        $component = Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->assertSet('categoriasAbiertas', [])
            ->assertSee('aria-expanded="false"', false)
            ->assertDontSee('aria-expanded="true"', false);

        // Abrir modal de nuevo equipo no debe desplegar categorías
        $component->call('abrirModalCrear')
            ->assertSet('mostrarModalCrear', true)
            ->assertSet('categoriasAbiertas', [])
            ->assertDontSee('aria-expanded="true"', false);

        // Expandir y luego colapsar todas, seguido de abrir modal y guardar equipo, debe mantenerlas cerradas
        $component->call('expandirTodas')
            ->assertNotSet('categoriasAbiertas', [])
            ->call('colapsarTodas')
            ->assertSet('categoriasAbiertas', [])
            ->call('abrirModalCrear')
            ->assertSet('categoriasAbiertas', [])
            ->call('seleccionarTipoRegistro', 'diferente')
            ->set('categoria_id', $categoriaRedes->id)
            ->set('subcategoria_id', Subcategoria::where('slug', 'routers')->value('id'))
            ->set('sufijoCodigoNuevo', 'CSC-4321')
            ->set('nombre', 'Router Empresarial Cisco ISR 4321')
            ->set('numero_serie', 'SN-RTR-4321-01')
            ->set('marca', 'Cisco')
            ->set('modelo', 'ISR 4321')
            ->set('ubicacion_id', $this->ubicacion->id)
            ->call('guardarEquipo')
            ->assertSet('mostrarModalCrear', false)
            ->assertSet('categoriasAbiertas', [])
            ->assertDontSee('aria-expanded="true"', false);
    }

    /**
     * Verifica Escenario A (familia existente autocompletada y correlativo) y Escenario B (+ Otro / Nuevo modelo + Guardar y agregar otro igual + S/N único).
     */
    public function test_modal_nuevo_equipo_escenario_a_y_escenario_b_con_rafaga_y_serie_unica(): void
    {
        $categoriaComputo = Categoria::where('slug', 'computo-movil')->firstOrFail();
        $subTablets = Subcategoria::where('slug', 'tablets')->firstOrFail();

        // Escenario A: seleccionar familia existente EQ-TAB-LNV-M11
        $component = Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->call('abrirModalCrear')
            ->set('categoria_id', $categoriaComputo->id)
            ->set('subcategoria_id', $subTablets->id)
            ->assertSet('prefijoSubcategoria', 'EQ-TAB')
            ->call('seleccionarTipoRegistro', 'igual')
            ->set('familiaSeleccionada', 'EQ-TAB-LNV-M11')
            ->assertSet('nombre', 'Tablet Lenovo Tab M11 128GB Wi-Fi')
            ->assertSet('marca', 'Lenovo')
            ->assertSet('modelo', 'Tab M11')
            ->assertSet('codigo_barras', 'EQ-TAB-LNV-M11-02')
            ->set('numero_serie', 'HA19X02')
            ->set('ubicacion_id', $this->ubicacion->id)
            ->call('guardarEquipo')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalCrear', false);

        $this->assertDatabaseHas('equipos', [
            'codigo_barras' => 'EQ-TAB-LNV-M11-02',
            'numero_serie' => 'HA19X02',
            'etiqueta_impresa' => false,
        ]);

        // Intentar registrar otro equipo con S/N duplicado debe ser rechazado
        Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->call('abrirModalCrear')
            ->set('categoria_id', $categoriaComputo->id)
            ->set('subcategoria_id', $subTablets->id)
            ->set('familiaSeleccionada', 'EQ-TAB-LNV-M11')
            ->set('numero_serie', 'ha19x02')
            ->set('ubicacion_id', $this->ubicacion->id)
            ->call('guardarEquipo')
            ->assertHasErrors(['numero_serie']);

        // Escenario B: + Otro / Nuevo modelo -> constructor EQ-TAB- + SAM-S9 -> EQ-TAB-SAM-S9-01
        // Y uso de "Guardar y agregar otro igual" para avanzar automáticamente a EQ-TAB-SAM-S9-02
        $componentB = Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->call('abrirModalCrear')
            ->set('categoria_id', $categoriaComputo->id)
            ->set('subcategoria_id', $subTablets->id)
            ->call('seleccionarTipoRegistro', 'diferente')
            ->set('sufijoCodigoNuevo', 'sam-s9')
            ->assertSet('codigo_barras', 'EQ-TAB-SAM-S9-01')
            ->set('nombre', 'Tablet Samsung Galaxy Tab S9 256GB')
            ->set('marca', 'Samsung')
            ->set('modelo', 'Galaxy Tab S9')
            ->set('numero_serie', 'SN-SAMS9-001')
            ->set('ubicacion_id', $this->ubicacion->id)
            ->call('guardarEquipo', true)
            ->assertHasNoErrors()
            ->assertSet('mostrarModalCrear', true)
            ->assertSet('familiaSeleccionada', 'EQ-TAB-SAM-S9')
            ->assertSet('codigo_barras', 'EQ-TAB-SAM-S9-02')
            ->assertSet('numero_serie', '')
            ->set('numero_serie', 'SN-SAMS9-002')
            ->call('guardarEquipo')
            ->assertHasNoErrors()
            ->assertSet('mostrarModalCrear', false);

        $this->assertDatabaseHas('equipos', ['codigo_barras' => 'EQ-TAB-SAM-S9-01', 'numero_serie' => 'SN-SAMS9-001']);
        $this->assertDatabaseHas('equipos', ['codigo_barras' => 'EQ-TAB-SAM-S9-02', 'numero_serie' => 'SN-SAMS9-002']);

        // Al reabrir modal en Tablets, EQ-TAB-SAM-S9 ya aparece como familia existente en Escenario A
        Volt::actingAs($this->panolero)
            ->test('pages.equipos.index')
            ->call('abrirModalCrear')
            ->set('categoria_id', $categoriaComputo->id)
            ->set('subcategoria_id', $subTablets->id)
            ->assertSee('EQ-TAB-SAM-S9 — Tablet Samsung Galaxy Tab S9 256GB');
    }

    public function test_al_repetir_equipo_los_datos_base_se_obtienen_del_servidor(): void
    {
        $original = Equipo::where('codigo_barras', 'EQ-TAB-LNV-M11-01')->firstOrFail();
        $cantidad = Equipo::count();

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalCrear')
            ->set('subcategoria_id', $original->subcategoria_id)->call('seleccionarTipoRegistro', 'igual')
            ->set('familiaSeleccionada', 'EQ-TAB-LNV-M11')->set('nombre', 'Nombre alterado desde cliente')
            ->set('marca', 'Marca alterada')->set('modelo', 'Modelo alterado')->set('numero_serie', 'NUEVA-SERIE-CLON')
            ->call('guardarEquipo')->assertHasNoErrors();

        $nuevo = Equipo::where('numero_serie', 'NUEVA-SERIE-CLON')->firstOrFail();
        $this->assertSame($original->nombre, $nuevo->nombre);
        $this->assertSame($original->marca, $nuevo->marca);
        $this->assertSame($original->modelo, $nuevo->modelo);
        $this->assertSame($cantidad + 1, Equipo::count());
    }

    public function test_no_se_puede_guardar_sin_elegir_equipo_a_repetir(): void
    {
        $cantidad = Equipo::count();

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalCrear')
            ->call('seleccionarTipoRegistro', 'igual')->set('codigo_barras', 'EQ-CLIENTE-01')
            ->call('guardarEquipo')->assertHasErrors(['familiaSeleccionada'])->assertSet('mostrarModalCrear', true);

        $this->assertSame($cantidad, Equipo::count());
    }

    public function test_cambiar_tipo_de_registro_limpia_la_ficha_base_y_conserva_serie_individual(): void
    {
        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalCrear')
            ->call('seleccionarTipoRegistro', 'diferente')->set('nombre', 'Notebook de prueba diferente')
            ->set('marca', 'Marca de prueba')->set('modelo', 'Modelo de prueba')->set('numero_serie', 'SERIE-PENDIENTE')
            ->call('seleccionarTipoRegistro', 'igual')->assertSet('familiaSeleccionada', '')
            ->assertSet('nombre', '')->assertSet('marca', '')->assertSet('modelo', '')
            ->assertSet('numero_serie', 'SERIE-PENDIENTE')->call('seleccionarTipoRegistro', 'diferente')
            ->assertSet('familiaSeleccionada', '__nuevo__')->assertSet('tipoRegistro', 'diferente');
    }

    public function test_admin_y_panolero_editan_ficha_conservando_identidad_estado_y_fotografia(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();
        $equipo->update(['estado' => 'prestado', 'fotografia' => 'equipos/foto-anterior.jpg']);
        $cantidad = Equipo::count();
        $historial = $equipo->mantenimientos()->pluck('id')->all();
        $ubicacion = Ubicacion::create(['carrera_id' => $this->ubicacion->carrera_id, 'nombre' => 'Laboratorio de Edición', 'tipo' => 'laboratorio']);

        foreach (['administrador', 'encargado_panol'] as $rol) {
            Volt::actingAs(User::factory()->create(['rol' => $rol]))->test('pages.equipos.index')
                ->call('abrirModalEditar', $equipo->id)->assertSet('equipoEditarId', $equipo->id)
                ->assertSet('numero_serie', $equipo->numero_serie)->set('nombre', 'Notebook Lenovo ThinkPad T14 Revisado')
                ->set('ubicacion_id', $ubicacion->id)->set('codigo_barras', 'CODIGO-ALTERADO')
                ->call('guardarEquipo')->assertHasNoErrors()->assertSet('mostrarModalCrear', false)->assertSet('equipoEditarId', null);
        }

        $equipo->refresh();
        $this->assertSame('Notebook Lenovo ThinkPad T14 Revisado', $equipo->nombre);
        $this->assertSame('EQ-NB-LNV-T14-01', $equipo->codigo_barras);
        $this->assertSame('prestado', $equipo->estado);
        $this->assertSame('equipos/foto-anterior.jpg', $equipo->fotografia);
        $this->assertSame($ubicacion->id, $equipo->ubicacion_id);
        $this->assertSame($historial, $equipo->mantenimientos()->pluck('id')->all());
        $this->assertSame($cantidad, Equipo::count());
    }

    public function test_edicion_rechaza_serie_de_otro_equipo_ignorando_espacios_y_mayusculas(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();
        $otro = Equipo::where('codigo_barras', 'EQ-TAB-LNV-M11-01')->firstOrFail();

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalEditar', $equipo->id)
            ->set('nombre', 'Nombre que no debe guardarse')->set('numero_serie', ' '.mb_strtolower($otro->numero_serie).' ')
            ->call('guardarEquipo')->assertHasErrors(['numero_serie'])->assertSet('mostrarModalCrear', true);

        $this->assertSame('SN-LNV-T14-001', $equipo->fresh()->numero_serie);
        $this->assertSame('Notebook Lenovo ThinkPad T14', $equipo->fresh()->nombre);
    }

    public function test_edicion_rechaza_campos_base_vacios_y_no_guarda_cambios_parciales(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();
        $component = Volt::actingAs($this->panolero)->test('pages.equipos.index');

        foreach (['nombre', 'marca', 'modelo', 'numero_serie'] as $campo) {
            $component->call('abrirModalEditar', $equipo->id)->set($campo, '')
                ->call('guardarEquipo')->assertHasErrors([$campo]);
        }

        $this->assertSame('Notebook Lenovo ThinkPad T14', $equipo->fresh()->nombre);
        $this->assertSame('Lenovo', $equipo->fresh()->marca);
        $this->assertSame('ThinkPad T14 Gen 3', $equipo->fresh()->modelo);
        $this->assertSame('SN-LNV-T14-001', $equipo->fresh()->numero_serie);
    }

    public function test_edicion_rechaza_subcategoria_de_otra_categoria(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalEditar', $equipo->id)
            ->set('categoria_id', Categoria::where('slug', 'redes-telecomunicaciones')->value('id'))
            ->set('subcategoria_id', $equipo->subcategoria_id)->call('guardarEquipo')->assertHasErrors(['subcategoria_id']);

        $this->assertSame($equipo->categoria_id, $equipo->fresh()->categoria_id);
        $this->assertSame('EQ-NB-LNV-T14-01', $equipo->fresh()->codigo_barras);
    }

    public function test_docente_no_puede_abrir_edicion_ni_actualizar_por_servicio(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();
        Volt::actingAs($this->docente)->test('pages.equipos.index')->call('abrirModalEditar', $equipo->id)->assertStatus(403);

        $this->expectException(AuthorizationException::class);
        app(EquipoService::class)->actualizarEquipo($equipo, ['nombre' => 'Cambio no autorizado'], $this->docente);
    }

    public function test_administrador_inactivo_no_puede_actualizar_ficha(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();
        $inactivo = User::factory()->admin()->inactivo()->create();
        $this->expectException(AuthorizationException::class);

        app(EquipoService::class)->actualizarEquipo($equipo, ['nombre' => 'Cambio no autorizado'], $inactivo);
    }

    public function test_reemplazar_fotografia_registra_documento_y_conserva_el_equipo(): void
    {
        Storage::fake('public');
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();
        $cantidad = Equipo::count();
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalEditar', $equipo->id)
            ->set('fotografia', UploadedFile::fake()->createWithContent('ficha.png', $png))->call('guardarEquipo')->assertHasNoErrors();

        Storage::disk('public')->assertExists($equipo->fresh()->fotografia);
        $this->assertDatabaseHas('documentos', ['documentable_type' => Equipo::class, 'documentable_id' => $equipo->id, 'ruta' => $equipo->fresh()->fotografia, 'subido_por' => $this->panolero->id]);
        $this->assertSame($cantidad, Equipo::count());
    }

    public function test_cancelar_edicion_descarta_el_borrador_y_permite_crear_despues(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalEditar', $equipo->id)
            ->set('nombre', 'Borrador de equipo')->call('cerrarModalEquipo')
            ->assertSet('equipoEditarId', null)->assertSet('mostrarModalCrear', false)
            ->call('abrirModalCrear')->assertSet('equipoEditarId', null)->assertSet('nombre', '')->assertSet('numero_serie', '');

        $this->assertSame('Notebook Lenovo ThinkPad T14', $equipo->fresh()->nombre);
    }

    public function test_corregir_marca_y_modelo_usa_reserva_destino_sin_modificar_otro_modelo(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();
        $original = app(CatalogoService::class)->asegurarModelo($equipo->marca, $equipo->modelo);
        $original->update(['reserva_clases' => 3]);
        $destino = app(CatalogoService::class)->asegurarModelo('Marca Corregida', 'Modelo Corregido');
        $destino->update(['reserva_clases' => 6]);

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalEditar', $equipo->id)
            ->set('marca', 'Marca Corregida')->set('modelo', 'Modelo Corregido')->call('guardarEquipo')->assertHasNoErrors();

        $this->assertSame(6, app(ReservaClasesService::class)->modelo($equipo->fresh())->reserva_clases);
        $this->assertSame(3, $original->fresh()->reserva_clases);
        $this->assertSame('EQ-NB-LNV-T14-01', $equipo->fresh()->codigo_barras);
    }

    public function test_repetir_ficha_corregida_no_mezcla_datos_con_otra_unidad_del_mismo_codigo_base(): void
    {
        $original = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();
        $this->actingAs($this->panolero);
        $service = app(EquipoService::class);
        $segundo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-02')->firstOrFail();
        $service->actualizarEquipo($segundo, ['nombre' => 'Notebook Lenovo ThinkPad Ficha Corregida'], $this->panolero);
        $referencia = $service->obtenerFamiliasPorSubcategoria($original->subcategoria_id)->firstWhere('nombre', 'Notebook Lenovo ThinkPad Ficha Corregida');

        Volt::test('pages.equipos.index')->call('abrirModalCrear')->set('subcategoria_id', $original->subcategoria_id)
            ->call('seleccionarTipoRegistro', 'igual')->set('familiaSeleccionada', $referencia['clave'])
            ->set('numero_serie', 'TERCERA-UNIDAD')->call('guardarEquipo', true)->assertHasNoErrors()->assertSet('tipoRegistro', 'igual');

        $this->assertDatabaseHas('equipos', ['codigo_barras' => 'EQ-NB-LNV-T14-03', 'nombre' => 'Notebook Lenovo ThinkPad Ficha Corregida', 'numero_serie' => 'TERCERA-UNIDAD']);
        $this->assertSame('Notebook Lenovo ThinkPad T14', $original->fresh()->nombre);
    }

    public function test_edicion_no_permite_cambiar_codigo_estado_ni_etiquetas_desde_datos_adicionales(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();
        $equipo->update(['estado' => 'prestado', 'etiqueta_impresa' => true]);

        app(EquipoService::class)->actualizarEquipo($equipo, [
            'nombre' => 'Notebook Lenovo Ficha Actualizada', 'codigo_barras' => 'OTRO-CODIGO',
            'estado' => 'disponible', 'etiqueta_impresa' => false,
        ], $this->panolero);

        $this->assertSame('Notebook Lenovo Ficha Actualizada', $equipo->fresh()->nombre);
        $this->assertSame('EQ-NB-LNV-T14-01', $equipo->fresh()->codigo_barras);
        $this->assertSame('prestado', $equipo->fresh()->estado);
        $this->assertTrue($equipo->fresh()->etiqueta_impresa);
    }

    public function test_edicion_rechaza_fotografia_no_valida_sin_modificar_ficha(): void
    {
        Storage::fake('public');
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();
        $documentos = $equipo->documentos()->count();

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalEditar', $equipo->id)
            ->set('nombre', 'Nombre que no debe guardarse')->set('fotografia', UploadedFile::fake()->create('documento.pdf', 10, 'application/pdf'))
            ->call('guardarEquipo')->assertHasErrors(['fotografia']);

        $this->assertSame($equipo->fotografia, $equipo->fresh()->fotografia);
        $this->assertSame('Notebook Lenovo ThinkPad T14', $equipo->fresh()->nombre);
        $this->assertSame($documentos, $equipo->documentos()->count());
    }

    public function test_edicion_rechaza_ubicacion_inexistente(): void
    {
        $equipo = Equipo::where('codigo_barras', 'EQ-NB-LNV-T14-01')->firstOrFail();

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalEditar', $equipo->id)
            ->set('ubicacion_id', 999999)->call('guardarEquipo')->assertHasErrors(['ubicacion_id']);

        $this->assertSame($equipo->ubicacion_id, $equipo->fresh()->ubicacion_id);
    }

    public function test_cambiar_subcategoria_en_registro_diferente_descarta_codigo_anterior(): void
    {
        $notebooks = Subcategoria::where('slug', 'notebooks')->firstOrFail();
        $tablets = Subcategoria::where('slug', 'tablets')->firstOrFail();

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalCrear')
            ->set('subcategoria_id', $notebooks->id)->call('seleccionarTipoRegistro', 'diferente')
            ->set('sufijoCodigoNuevo', 'PRU-M100')->assertSet('codigo_barras', 'EQ-NB-PRU-M100-01')
            ->set('subcategoria_id', $tablets->id)->assertSet('codigo_barras', '')->assertSet('sufijoCodigoNuevo', '')
            ->call('guardarEquipo')->assertHasErrors(['sufijoCodigoNuevo']);

        $this->assertDatabaseMissing('equipos', ['codigo_barras' => 'EQ-NB-PRU-M100-01']);
    }

    public function test_registro_diferente_calcula_prefijo_desde_subcategoria_en_servidor(): void
    {
        $tablets = Subcategoria::where('slug', 'tablets')->firstOrFail();

        Volt::actingAs($this->panolero)->test('pages.equipos.index')->call('abrirModalCrear')
            ->set('subcategoria_id', $tablets->id)->call('seleccionarTipoRegistro', 'diferente')
            ->set('prefijoSubcategoria', 'FORJADO')->set('sufijoCodigoNuevo', 'PRU-M100')
            ->set('nombre', 'Tablet de Prueba Modelo M100')->set('marca', 'Prueba')->set('modelo', 'M100')
            ->set('numero_serie', 'SERIE-PREFIJO-PRUEBA')->call('guardarEquipo')->assertHasNoErrors();

        $this->assertDatabaseHas('equipos', ['numero_serie' => 'SERIE-PREFIJO-PRUEBA', 'codigo_barras' => 'EQ-TAB-PRU-M100-01']);
    }

    /**
     * Verifica que los docentes no tengan acceso al catálogo ni a la hoja de vida.
     */
    public function test_docente_no_puede_acceder_al_catalogo_de_equipos(): void
    {
        $response = $this->actingAs($this->docente)->get('/panol/equipos');
        $response->assertStatus(403);
    }
}
