<?php

namespace Tests\Feature;

use App\Exceptions\StockReservadoClasesException;
use App\Models\AreaProveedor;
use App\Models\Carrera;
use App\Models\Categoria;
use App\Models\Entrega;
use App\Models\Equipo;
use App\Models\Insumo;
use App\Models\Marca;
use App\Models\ModeloEquipo;
use App\Models\ParametroSistema;
use App\Models\Proveedor;
use App\Models\Subcategoria;
use App\Models\Ubicacion;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\CatalogoService;
use App\Services\FormatoHelper;
use App\Services\InventarioService;
use App\Services\PrestamoService;
use App\Services\ProveedorService;
use App\Services\ReservaClasesService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

class CatalogosYReservasTest extends TestCase
{
    use RefreshDatabase;

    public function test_permisos_de_catalogos_respetan_roles_y_usuarios_inactivos(): void
    {
        foreach (['administrador', 'encargado_panol', 'docente'] as $rol) {
            $user = User::factory()->create(['rol' => $rol]);
            foreach ([Marca::class, ModeloEquipo::class, UnidadMedida::class] as $clase) {
                $this->assertSame($rol !== 'docente', Gate::forUser($user)->allows('create', $clase));
                $this->assertSame($rol !== 'docente', Gate::forUser($user)->allows('viewAny', $clase));
            }
            $this->assertSame($rol === 'administrador', Gate::forUser($user)->allows('create', AreaProveedor::class));
            $marca = Marca::create(['nombre' => $rol, 'clave' => $rol]);
            $this->assertSame($rol === 'administrador', Gate::forUser($user)->allows('update', $marca));
            $user->update(['activo' => false]);
            $this->assertFalse(Gate::forUser($user)->allows('create', Marca::class));
            $this->assertFalse(Gate::forUser($user)->allows('update', $marca));
        }
    }

    public function test_catalogos_exige_sesion_y_rechaza_docentes(): void
    {
        $this->get('/panol/catalogos')->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get('/panol/catalogos')->assertForbidden();
    }

    public function test_panolero_agrega_marca_modelo_y_unidad_desde_catalogos(): void
    {
        $panolero = User::factory()->panolero()->create();
        $categoria = Categoria::create(['slug' => 'catalogo-computo', 'nombre' => 'Cómputo Catálogo', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $subcategoria = Subcategoria::create(['slug' => 'notebooks-catalogo', 'nombre' => 'Notebooks Catálogo', 'categoria_id' => $categoria->id, 'codigo_prefijo' => 'EQ-NBC', 'orden' => 1, 'activo' => true]);
        $component = Volt::actingAs($panolero)->test('pages.catalogos.index')
            ->assertSet('mostrarModal', false)->call('nuevo')->assertSet('mostrarModal', true)
            ->set('nombre', 'Fabricante Nuevo')->call('guardar')->assertHasNoErrors()->assertSet('mostrarModal', false);
        $marca = Marca::where('nombre', 'Fabricante Nuevo')->firstOrFail();

        $component->set('tipo', 'modelos')->call('nuevo')->set('marca_id', $marca->id)->set('categoria_id', $categoria->id)
            ->set('subcategoria_id', $subcategoria->id)->set('nombre', 'Modelo Uno')
            ->call('guardar')->assertHasNoErrors()->assertSet('mostrarModal', false)
            ->set('tipo', 'unidades')->call('nuevo')->set('nombre', 'centímetro')->set('abreviatura', 'cm')->set('permite_decimales', true)
            ->call('guardar')->assertHasNoErrors()->assertSet('mostrarModal', false);

        $this->assertDatabaseHas('modelos_equipo', ['marca_id' => $marca->id, 'categoria_id' => $categoria->id, 'subcategoria_id' => $subcategoria->id, 'nombre' => 'Modelo Uno', 'reserva_clases' => 0]);
        $this->assertDatabaseHas('unidades_medida', ['nombre' => 'centímetro', 'abreviatura' => 'cm', 'permite_decimales' => true]);
    }

    public function test_cancelar_modal_de_cualquier_catalogo_descarta_el_borrador(): void
    {
        $component = Volt::actingAs(User::factory()->admin()->create())->test('pages.catalogos.index');

        foreach (['marcas', 'modelos', 'unidades', 'areas'] as $tipo) {
            $component->set('tipo', $tipo)->call('nuevo')->assertSet('mostrarModal', true)
                ->set('nombre', 'Borrador sin guardar')->call('cerrarModal')
                ->assertSet('mostrarModal', false)->assertSet('registroId', null)->assertSet('nombre', '');
            $clase = CatalogoService::TIPOS[$tipo];
            $this->assertDatabaseMissing((new $clase)->getTable(), ['nombre' => 'Borrador sin guardar']);
        }
    }

    public function test_error_de_validacion_conserva_modal_abierto_y_datos_para_corregir(): void
    {
        $component = Volt::actingAs(User::factory()->panolero()->create())->test('pages.catalogos.index')
            ->set('tipo', 'unidades')->call('nuevo')->set('nombre', 'Unidad pendiente')->call('guardar')
            ->assertHasErrors(['abreviatura'])->assertSet('mostrarModal', true)->assertSet('nombre', 'Unidad pendiente');

        $component->set('abreviatura', 'up')->call('guardar')->assertHasNoErrors()->assertSet('mostrarModal', false);

        $this->assertDatabaseHas('unidades_medida', ['nombre' => 'Unidad pendiente', 'abreviatura' => 'up']);
    }

    public function test_catalogo_exige_categoria_activa_para_modelos(): void
    {
        $marca = Marca::create(['nombre' => 'Marca Con Categoria', 'clave' => 'marca con categoria']);

        Volt::actingAs(User::factory()->admin()->create())->test('pages.catalogos.index')
            ->set('tipo', 'modelos')->call('nuevo')->set('marca_id', $marca->id)->set('nombre', 'Modelo Sin Categoria')
            ->call('guardar')->assertHasErrors(['categoria_id'])->assertSet('mostrarModal', true);

        $this->assertDatabaseMissing('modelos_equipo', ['nombre' => 'Modelo Sin Categoria']);
    }

    public function test_catalogo_rechaza_subcategoria_de_otra_categoria_para_modelos(): void
    {
        $categoria = Categoria::create(['slug' => 'modelos-subcategoria', 'nombre' => 'Categoría Modelo', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $otraCategoria = Categoria::create(['slug' => 'modelos-subcategoria-ajena', 'nombre' => 'Otra Categoría Modelo', 'orden' => 2, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $subcategoriaAjena = Subcategoria::create(['slug' => 'subcategoria-ajena-modelo', 'nombre' => 'Subcategoría Ajena', 'categoria_id' => $otraCategoria->id, 'codigo_prefijo' => 'EQ-AJM', 'orden' => 1, 'activo' => true]);
        $marca = Marca::create(['nombre' => 'Marca Subcategoría', 'clave' => 'marca subcategoria']);

        Volt::actingAs(User::factory()->admin()->create())->test('pages.catalogos.index')
            ->set('tipo', 'modelos')->call('nuevo')->set('marca_id', $marca->id)
            ->set('categoria_id', $categoria->id)->set('subcategoria_id', $subcategoriaAjena->id)
            ->set('nombre', 'Modelo Subcategoría Ajena')->call('guardar')
            ->assertHasErrors(['subcategoria_id'])->assertSet('mostrarModal', true);

        $this->assertDatabaseMissing('modelos_equipo', ['nombre' => 'Modelo Subcategoría Ajena']);
    }

    public function test_editar_desde_listado_abre_modal_y_actualiza_el_registro_existente(): void
    {
        $marca = Marca::create(['nombre' => 'Marca Inicial', 'clave' => 'marca inicial']);

        Volt::actingAs(User::factory()->admin()->create())->test('pages.catalogos.index')
            ->call('editar', $marca->id)->assertSet('mostrarModal', true)->assertSet('registroId', $marca->id)
            ->assertSet('nombre', 'Marca Inicial')->set('nombre', 'Marca Editada')->call('guardar')
            ->assertHasNoErrors()->assertSet('mostrarModal', false)->assertSet('registroId', null);

        $this->assertSame('Marca Editada', $marca->fresh()->nombre);
        $this->assertSame(1, Marca::count());
    }

    public function test_cambiar_catalogo_cierra_modal_y_limpia_campos_y_errores_anteriores(): void
    {
        Volt::actingAs(User::factory()->admin()->create())->test('pages.catalogos.index')
            ->set('tipo', 'unidades')->call('nuevo')->set('nombre', 'Borrador')->set('permite_decimales', true)
            ->call('guardar')->assertHasErrors(['abreviatura'])->set('tipo', 'marcas')
            ->assertSet('mostrarModal', false)->assertSet('nombre', '')->assertSet('permite_decimales', false)
            ->assertHasNoErrors()->call('nuevo')->assertSet('mostrarModal', true)->assertSet('nombre', '');
    }

    public function test_catalogos_filtran_por_estado_y_modelos_por_marca_categoria_y_subcategoria(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $servicio = app(CatalogoService::class);

        $servicio->guardar('marcas', ['nombre' => 'Marca Activa Filtro']);
        $servicio->guardar('marcas', ['nombre' => 'Marca Inactiva Filtro']);
        Marca::where('nombre', 'Marca Inactiva Filtro')->firstOrFail()->update(['activo' => false]);

        $servicio->guardar('unidades', ['nombre' => 'Unidad Activa Filtro', 'abreviatura' => 'uaf', 'permite_decimales' => false]);
        $servicio->guardar('unidades', ['nombre' => 'Unidad Inactiva Filtro', 'abreviatura' => 'uif', 'permite_decimales' => false]);
        UnidadMedida::where('nombre', 'Unidad Inactiva Filtro')->firstOrFail()->update(['activo' => false]);

        $servicio->guardar('areas', ['nombre' => 'Área Activa Filtro']);
        $servicio->guardar('areas', ['nombre' => 'Área Inactiva Filtro']);
        AreaProveedor::where('nombre', 'Área Inactiva Filtro')->firstOrFail()->update(['activo' => false]);

        $categoriaUno = Categoria::create(['slug' => 'cat-filtro-uno', 'nombre' => 'Categoría Filtro Uno', 'orden' => 90, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $categoriaDos = Categoria::create(['slug' => 'cat-filtro-dos', 'nombre' => 'Categoría Filtro Dos', 'orden' => 91, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $subUno = Subcategoria::create(['slug' => 'sub-filtro-uno', 'nombre' => 'Subcategoría Filtro Uno', 'categoria_id' => $categoriaUno->id, 'codigo_prefijo' => 'EQ-FU', 'orden' => 90, 'activo' => true]);
        $subDos = Subcategoria::create(['slug' => 'sub-filtro-dos', 'nombre' => 'Subcategoría Filtro Dos', 'categoria_id' => $categoriaUno->id, 'codigo_prefijo' => 'EQ-FD', 'orden' => 91, 'activo' => true]);
        $subTres = Subcategoria::create(['slug' => 'sub-filtro-tres', 'nombre' => 'Subcategoría Filtro Tres', 'categoria_id' => $categoriaDos->id, 'codigo_prefijo' => 'EQ-FT', 'orden' => 92, 'activo' => true]);

        $marca = $servicio->asegurarModelo('Marca Modelos Filtro', 'Modelo Visible Filtro', $categoriaUno->id, $subUno->id)->marca;
        $servicio->asegurarModelo('Marca Modelos Filtro', 'Modelo Inactivo Filtro', $categoriaUno->id, $subUno->id)->update(['activo' => false]);
        $servicio->asegurarModelo('Otra Marca Filtro', 'Modelo Otra Marca Filtro', $categoriaUno->id, $subUno->id);
        $servicio->asegurarModelo('Marca Modelos Filtro', 'Modelo Otra Sub Filtro', $categoriaUno->id, $subDos->id);
        $servicio->asegurarModelo('Marca Modelos Filtro', 'Modelo Otra Categoría Filtro', $categoriaDos->id, $subTres->id);

        $componente = Volt::actingAs($admin)->test('pages.catalogos.index');

        $componente->set('tipo', 'marcas')->set('filtroEstado', 'activo')
            ->assertSee('Marca Activa Filtro')->assertDontSee('Marca Inactiva Filtro')
            ->set('filtroEstado', 'inactivo')
            ->assertSee('Marca Inactiva Filtro')->assertDontSee('Marca Activa Filtro');

        $componente->set('tipo', 'unidades')->set('filtroEstado', 'inactivo')
            ->assertSee('Unidad Inactiva Filtro')->assertDontSee('Unidad Activa Filtro');

        $componente->set('tipo', 'areas')->set('filtroEstado', 'activo')
            ->assertSee('Área Activa Filtro')->assertDontSee('Área Inactiva Filtro');

        $componente->set('tipo', 'modelos')->set('filtroMarcaId', $marca->id)
            ->assertSee('Modelo Visible Filtro')->assertDontSee('Modelo Otra Marca Filtro')
            ->set('filtroCategoriaId', $categoriaUno->id)->assertSet('filtroSubcategoriaId', null)
            ->assertSee('Modelo Visible Filtro')->assertDontSee('Modelo Otra Categoría Filtro')
            ->set('filtroSubcategoriaId', $subUno->id)
            ->assertSee('Modelo Visible Filtro')->assertDontSee('Modelo Otra Sub Filtro')
            ->set('filtroEstado', 'inactivo')
            ->assertSee('Modelo Inactivo Filtro')->assertDontSee('Modelo Visible Filtro');
    }

    public function test_panolero_no_puede_editar_catalogo_manipulando_el_id(): void
    {
        $marca = Marca::create(['nombre' => 'Original', 'clave' => 'original']);

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.catalogos.index')
            ->set('registroId', $marca->id)->set('nombre', 'Alterada')->call('guardar')->assertStatus(403);

        $this->assertSame('Original', $marca->fresh()->nombre);
    }

    public function test_panolero_no_puede_acceder_al_catalogo_de_areas(): void
    {
        Volt::actingAs(User::factory()->panolero()->create())->test('pages.catalogos.index')
            ->set('tipo', 'areas')->assertStatus(403);
    }

    public function test_nombres_duplicados_se_rechazan_sin_importar_mayusculas(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        app(CatalogoService::class)->guardar('marcas', ['nombre' => 'Fabricante']);

        try {
            app(CatalogoService::class)->guardar('marcas', ['nombre' => ' fabricante ']);
            $this->fail('Debe rechazarse la marca duplicada.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('clave', $e->errors());
        }
        $this->assertSame(1, Marca::where('clave', 'fabricante')->count());
    }

    public function test_admin_puede_editar_y_desactivar_sin_perder_referencias(): void
    {
        $equipo = $this->equipo();
        $this->actingAs(User::factory()->admin()->create());
        $categoria = Categoria::create(['slug' => 'editar-modelo', 'nombre' => 'Categoría Edición', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $subcategoria = Subcategoria::create(['slug' => 'editar-modelo-sub', 'nombre' => 'Subcategoría Edición', 'categoria_id' => $categoria->id, 'codigo_prefijo' => 'EQ-EDM', 'orden' => 1, 'activo' => true]);
        $modelo = app(CatalogoService::class)->asegurarModelo($equipo->marca, $equipo->modelo, $categoria->id, $subcategoria->id);
        $modelo->update(['reserva_clases' => 3]);

        app(CatalogoService::class)->guardar('modelos', ['nombre' => 'M200', 'marca_id' => $modelo->marca_id, 'categoria_id' => $categoria->id, 'subcategoria_id' => $subcategoria->id], $modelo->id);
        app(CatalogoService::class)->alternarActivo('modelos', $modelo->id);

        $this->assertSame('M200', $equipo->fresh()->modelo);
        $this->assertSame($subcategoria->id, $modelo->fresh()->subcategoria_id);
        $this->assertSame(3, $modelo->fresh()->reserva_clases);
        $this->assertFalse($modelo->fresh()->activo);
        $this->assertModelExists($equipo);
    }

    public function test_modelos_del_selector_pertenecen_a_la_marca_y_no_muestran_inactivos(): void
    {
        $this->ubicacion();
        $primero = app(CatalogoService::class)->asegurarModelo('Marca Uno', 'Modelo Visible');
        $inactivo = app(CatalogoService::class)->asegurarModelo('Marca Uno', 'Modelo Inactivo');
        $inactivo->update(['activo' => false]);
        app(CatalogoService::class)->asegurarModelo('Marca Dos', 'Modelo Ajeno');

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.equipos.index')->call('abrirModalCrear')
            ->set('familiaSeleccionada', '__nuevo__')->set('marca', $primero->marca->nombre)
            ->assertSee('Modelo Visible')->assertDontSee('Modelo Inactivo')->assertDontSee('Modelo Ajeno');
    }

    public function test_proveedor_admite_varias_areas_y_se_filtra_por_cualquiera(): void
    {
        $admin = User::factory()->admin()->create();
        $areas = AreaProveedor::whereIn('nombre', ['Informática', 'Robótica'])->get();
        $proveedor = app(ProveedorService::class)->registrarProveedor([
            'razon_social' => 'Empresa Dos Áreas', 'rut' => '76123456-7', 'correo' => 'dos@example.com', 'tipo' => 'insumos', 'areas_ids' => $areas->pluck('id')->all(),
        ]);
        app(ProveedorService::class)->registrarProveedor(['razon_social' => 'Empresa Sin Área', 'rut' => '76234567-8', 'correo' => 'sin@example.com', 'tipo' => 'insumos']);

        foreach ($areas as $area) {
            Volt::actingAs($admin)->test('pages.proveedores.index')->set('filtroAreaId', $area->id)
                ->assertSee('Empresa Dos Áreas')->assertDontSee('Empresa Sin Área');
        }
        $this->assertSame(2, $proveedor->areas()->count());
    }

    public function test_area_inexistente_no_actualiza_proveedor_ni_sus_relaciones(): void
    {
        $service = app(ProveedorService::class);
        $datos = ['razon_social' => 'Original', 'rut' => '76123456-7', 'correo' => 'original@example.com', 'tipo' => 'insumos'];
        $proveedor = $service->registrarProveedor($datos);

        try {
            $service->actualizarProveedor($proveedor, [...$datos, 'razon_social' => 'Alterado', 'areas_ids' => [999999]]);
            $this->fail('Debe rechazarse el área inexistente.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('areas_ids.0', $e->errors());
        }
        $this->assertSame('Original', $proveedor->fresh()->razon_social);
        $this->assertSame(0, $proveedor->areas()->count());
    }

    public function test_gestores_editan_umbrales_sin_modificar_existencias_y_alerta_se_actualiza(): void
    {
        $insumo = $this->insumo();
        foreach (['administrador', 'encargado_panol'] as $rol) {
            Volt::actingAs(User::factory()->create(['rol' => $rol]))->test('pages.inventario.index')
                ->call('abrirModalMovimiento', $insumo->id, 'ajuste')->assertSet('cantidadMovimiento', null)
                ->set('minimoReposicion', '12')->set('reservaClases', '3')
                ->call('procesarMovimiento')->assertHasNoErrors()->assertSet('mostrarModalMovimiento', false)->assertSee('Crítico');
        }

        $this->assertSame('10.00', $insumo->fresh()->stock_actual);
        $this->assertSame('12.00', $insumo->fresh()->stock_minimo);
        $this->assertSame('3.00', $insumo->fresh()->stock_minimo_clases);
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public function test_docente_no_puede_cambiar_umbrales(): void
    {
        $insumo = $this->insumo();
        $this->actingAs(User::factory()->create());
        $this->expectException(AuthorizationException::class);

        app(InventarioService::class)->configurarUmbrales($insumo, ['stock_minimo' => 20, 'stock_minimo_clases' => 4]);
    }

    public function test_umbral_negativo_es_rechazado_sin_cambiar_producto(): void
    {
        $insumo = $this->insumo();

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalMovimiento', $insumo->id, 'ajuste')->set('cantidadMovimiento', 3)
            ->set('minimoReposicion', '-1')->set('reservaClases', '3')
            ->call('procesarMovimiento')->assertHasErrors(['stock_minimo'])->assertSet('mostrarModalMovimiento', true);

        $this->assertSame('10.00', $insumo->fresh()->stock_actual);
        $this->assertSame('2.00', $insumo->fresh()->stock_minimo);
        $this->assertSame('0.00', $insumo->fresh()->stock_minimo_clases);
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public function test_ajuste_muestra_unidad_y_admite_decimales_en_metros(): void
    {
        $insumo = $this->insumo('metro');

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalMovimiento', $insumo->id, 'ajuste')->assertSee('Stock actual: 10 metro')->assertSee('Nuevo Stock Físico Verificado')
            ->set('cantidadMovimiento', 7.5)->set('justificacionAjuste', 'Conteo físico')->call('procesarMovimiento')->assertHasNoErrors();

        $this->assertSame('7.50', $insumo->fresh()->stock_actual);
        $this->assertDatabaseHas('movimientos_inventario', ['insumo_id' => $insumo->id, 'tipo' => 'ajuste', 'cantidad' => 2.5]);
    }

    public function test_unidades_enteras_rechazan_ajustes_fraccionarios(): void
    {
        $insumo = $this->insumo();

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalMovimiento', $insumo->id, 'ajuste')->set('cantidadMovimiento', 1.5)
            ->set('minimoReposicion', '8')->set('reservaClases', '4')
            ->set('justificacionAjuste', 'Conteo físico')->call('procesarMovimiento')->assertSee('solo admite cantidades enteras');

        $this->assertSame('10.00', $insumo->fresh()->stock_actual);
        $this->assertSame('2.00', $insumo->fresh()->stock_minimo);
        $this->assertSame('0.00', $insumo->fresh()->stock_minimo_clases);
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public function test_ajuste_guarda_existencias_y_umbrales_en_la_misma_operacion(): void
    {
        $insumo = $this->insumo();

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalMovimiento', $insumo->id, 'ajuste')
            ->assertSet('minimoReposicion', '2.00')->assertSet('reservaClases', '0.00')
            ->set('cantidadMovimiento', 6)->set('minimoReposicion', '4')->set('reservaClases', '2')
            ->set('justificacionAjuste', 'Conteo físico')->call('procesarMovimiento')
            ->assertHasNoErrors()->assertSet('mostrarModalMovimiento', false);

        $this->assertSame('6.00', $insumo->fresh()->stock_actual);
        $this->assertSame('4.00', $insumo->fresh()->stock_minimo);
        $this->assertSame('2.00', $insumo->fresh()->stock_minimo_clases);
        $this->assertDatabaseCount('movimientos_inventario', 1);
        $this->assertDatabaseHas('movimientos_inventario', ['insumo_id' => $insumo->id, 'tipo' => 'ajuste', 'cantidad' => 4]);
    }

    public function test_nuevo_stock_igual_al_actual_solo_actualiza_los_umbrales(): void
    {
        $insumo = $this->insumo();

        Volt::actingAs(User::factory()->admin()->create())->test('pages.inventario.index')
            ->call('abrirModalMovimiento', $insumo->id, 'ajuste')->set('cantidadMovimiento', 10)
            ->set('minimoReposicion', '5')->set('reservaClases', '1')->call('procesarMovimiento')->assertHasNoErrors();

        $this->assertSame('10.00', $insumo->fresh()->stock_actual);
        $this->assertSame('5.00', $insumo->fresh()->stock_minimo);
        $this->assertSame('1.00', $insumo->fresh()->stock_minimo_clases);
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public function test_cambiar_solo_umbrales_no_sobrescribe_ingreso_ocurrido_con_modal_abierto(): void
    {
        $insumo = $this->insumo();
        $panolero = User::factory()->panolero()->create();
        $component = Volt::actingAs($panolero)->test('pages.inventario.index')
            ->call('abrirModalMovimiento', $insumo->id, 'ajuste');
        app(InventarioService::class)->registrarIngreso($insumo, 5, $panolero);

        $component->set('minimoReposicion', '12')->set('reservaClases', '3')->call('procesarMovimiento')->assertHasNoErrors();

        $this->assertSame('15.00', $insumo->fresh()->stock_actual);
        $this->assertSame('12.00', $insumo->fresh()->stock_minimo);
        $this->assertSame('3.00', $insumo->fresh()->stock_minimo_clases);
        $this->assertDatabaseCount('movimientos_inventario', 1);
        $this->assertDatabaseHas('movimientos_inventario', ['insumo_id' => $insumo->id, 'tipo' => 'ingreso_manual', 'cantidad' => 5]);
    }

    public function test_cancelar_ajuste_descarta_existencias_minimo_y_reserva_del_formulario(): void
    {
        $insumo = $this->insumo();

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')
            ->call('abrirModalMovimiento', $insumo->id, 'ajuste')->set('cantidadMovimiento', 0)
            ->set('minimoReposicion', '8')->set('reservaClases', '3')->call('cerrarModalMovimiento')
            ->assertSet('mostrarModalMovimiento', false)->call('abrirModalMovimiento', $insumo->id, 'ajuste')
            ->assertSet('cantidadMovimiento', null)->assertSet('minimoReposicion', '2.00')->assertSet('reservaClases', '0.00');

        $this->assertSame('10.00', $insumo->fresh()->stock_actual);
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public function test_docente_no_puede_guardar_ajuste_y_umbrales_llamando_la_accion(): void
    {
        $insumo = $this->insumo();

        Volt::actingAs(User::factory()->create())->test('pages.inventario.index')
            ->set('insumoSeleccionadoId', $insumo->id)->set('tipoOperacion', 'ajuste')
            ->set('cantidadMovimiento', 0)->set('minimoReposicion', '12')->set('reservaClases', '3')
            ->call('procesarMovimiento')->assertStatus(403);

        $this->assertSame('10.00', $insumo->fresh()->stock_actual);
        $this->assertSame('2.00', $insumo->fresh()->stock_minimo);
        $this->assertSame('0.00', $insumo->fresh()->stock_minimo_clases);
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public function test_reserva_de_insumo_admite_decimales_segun_unidad(): void
    {
        $insumo = $this->insumo('metro');
        $this->actingAs(User::factory()->panolero()->create());

        app(InventarioService::class)->configurarUmbrales($insumo, ['stock_minimo' => 2.5, 'stock_minimo_clases' => 1.25]);

        $this->assertSame('1.25', $insumo->fresh()->stock_minimo_clases);
        $this->assertSame('2.50', $insumo->fresh()->stock_minimo);
    }

    public function test_configuracion_equipo_comparte_reserva_del_modelo_y_marca_solo_una_unidad(): void
    {
        $primero = $this->equipo();
        $segundo = $this->equipo($primero->ubicacion_id, 'M100', '002');

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.equipos.index')
            ->call('abrirReserva', $primero->id)->set('reservaModelo', '1')->set('exclusivoClases', true)->call('guardarReserva')->assertHasNoErrors()
            ->call('abrirReserva', $segundo->id)->assertSet('reservaModelo', '1')->assertSet('exclusivoClases', false);

        $this->assertTrue($primero->fresh()->reservado_clases);
        $this->assertFalse($segundo->fresh()->reservado_clases);
    }

    public function test_reserva_cero_permite_ultimo_equipo_aunque_exista_antiguo_parametro_global(): void
    {
        $equipo = $this->equipo();
        $panolero = User::factory()->panolero()->create();
        ParametroSistema::set('stock_minimo_clases_default', 99);

        $entrega = $this->prestarEstudiante($panolero, [$equipo]);

        $this->assertSame('prestado', $equipo->fresh()->estado);
        $this->assertModelExists($entrega);
    }

    public function test_otro_modelo_no_aumenta_disponibilidad_del_producto_reservado(): void
    {
        $equipo = $this->equipo();
        $this->equipo($equipo->ubicacion_id, 'OTRO', '002');
        app(CatalogoService::class)->asegurarModelo($equipo->marca, $equipo->modelo)->update(['reserva_clases' => 1]);
        $panolero = User::factory()->panolero()->create();

        try {
            $this->prestarEstudiante($panolero, [$equipo]);
            $this->fail('La reserva de este modelo debe impedir la entrega.');
        } catch (StockReservadoClasesException $e) {
            $this->assertStringContainsString('reserva de este producto es 1', $e->getMessage());
        }
        $this->assertSame('disponible', $equipo->fresh()->estado);
        $this->assertDatabaseEmpty('entregas');
        $this->assertDatabaseEmpty('solicitudes_material');
    }

    public function test_exclusivos_cuentan_en_reserva_sin_duplicarla(): void
    {
        $exclusivo = $this->equipo();
        $exclusivo->update(['reservado_clases' => true]);
        $libre = $this->equipo($exclusivo->ubicacion_id, 'M100', '002');
        app(CatalogoService::class)->asegurarModelo($libre->marca, $libre->modelo)->update(['reserva_clases' => 1]);

        $this->prestarEstudiante(User::factory()->panolero()->create(), [$libre]);

        $this->assertSame('prestado', $libre->fresh()->estado);
        $this->assertSame('disponible', $exclusivo->fresh()->estado);
    }

    public function test_entrega_multiple_no_permite_superar_la_reserva_y_revierte_todo(): void
    {
        $primero = $this->equipo();
        $segundo = $this->equipo($primero->ubicacion_id, 'M100', '002');
        app(CatalogoService::class)->asegurarModelo($primero->marca, $primero->modelo)->update(['reserva_clases' => 1]);

        try {
            $this->prestarEstudiante(User::factory()->panolero()->create(), [$primero, $segundo]);
            $this->fail('Dos entregas dejarían menos que la reserva.');
        } catch (StockReservadoClasesException) {
            $this->assertSame('disponible', $primero->fresh()->estado);
            $this->assertSame('disponible', $segundo->fresh()->estado);
        }
        $this->assertDatabaseEmpty('entregas');
        $this->assertDatabaseEmpty('solicitudes_material');
    }

    public function test_docente_puede_recibir_equipo_exclusivo_aunque_consuma_la_reserva(): void
    {
        $equipo = $this->equipo();
        $equipo->update(['reservado_clases' => true]);
        app(CatalogoService::class)->asegurarModelo($equipo->marca, $equipo->modelo)->update(['reserva_clases' => 2]);
        $docente = User::factory()->create();
        $panolero = User::factory()->panolero()->create();
        $solicitud = app(PrestamoService::class)->crearSolicitud($docente, ['fecha_requerida' => now()->toDateString(), 'hora_requerida' => '09:00', 'hora_termino' => '11:00'], [['equipo_id' => $equipo->id, 'cantidad' => 1]]);

        $entrega = app(PrestamoService::class)->entregarMateriales($solicitud, $panolero, 'Docente Prueba', 'docente');

        $this->assertSame('prestado', $equipo->fresh()->estado);
        $this->assertSame('docente', $entrega->receptor_tipo);
    }

    public function test_estudiante_no_recibe_equipo_exclusivo_ni_desde_solicitud_docente(): void
    {
        $equipo = $this->equipo();
        $equipo->update(['reservado_clases' => true]);
        $panolero = User::factory()->panolero()->create();
        $solicitud = app(PrestamoService::class)->crearSolicitud(User::factory()->create(), ['fecha_requerida' => now()->toDateString(), 'hora_requerida' => '09:00', 'hora_termino' => '11:00'], [['equipo_id' => $equipo->id, 'cantidad' => 1]]);

        try {
            app(PrestamoService::class)->entregarMateriales($solicitud, $panolero, 'Estudiante Prueba', 'estudiante');
            $this->fail('No se puede eludir el uso exclusivo con una solicitud docente.');
        } catch (StockReservadoClasesException) {
            $this->assertSame('disponible', $equipo->fresh()->estado);
        }
        $this->assertDatabaseEmpty('entregas');
    }

    public function test_despacho_muestra_y_rechaza_el_mismo_bloqueo_del_servicio(): void
    {
        $equipo = $this->equipo();
        app(CatalogoService::class)->asegurarModelo($equipo->marca, $equipo->modelo)->update(['reserva_clases' => 1]);

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.despacho.index')
            ->call('abrirModalPresencial')->assertSee('Reserva clases (1/1)')
            ->call('agregarItemPresencial', 'equipo', $equipo->id)->assertSet('presencialItems', [])
            ->assertSee('Stock reservado para clases');
    }

    public function test_migracion_conserva_marcas_unidades_y_reserva_anterior(): void
    {
        $equipo = $this->equipo();
        $insumo = $this->insumo('metro');
        $insumo->update(['stock_minimo_clases' => 2]);
        $migracion = require database_path('migrations/2026_11_26_022812_crear_catalogos_y_reservas_por_producto.php');
        $migracion->down();
        ParametroSistema::set('stock_minimo_clases_default', 4);

        $migracion->up();

        $this->assertSame(4, app(ReservaClasesService::class)->modelo($equipo)->reserva_clases);
        $this->assertSame('2.00', $insumo->fresh()->stock_minimo_clases);
        $this->assertDatabaseHas('unidades_medida', ['nombre' => 'metro', 'permite_decimales' => true]);
    }

    public function test_alta_de_marcas_y_modelos_desde_formulario_equipo(): void
    {
        $this->ubicacion();
        $categoria = Categoria::create(['slug' => 'formulario-equipos', 'nombre' => 'Categoría Formulario', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $subcategoria = Subcategoria::create(['slug' => 'formulario-equipos-sub', 'nombre' => 'Subcategoría Formulario', 'categoria_id' => $categoria->id, 'codigo_prefijo' => 'EQ-FRM', 'orden' => 1, 'activo' => true]);

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.equipos.index')->call('abrirModalCrear')
            ->set('categoria_id', $categoria->id)->set('familiaSeleccionada', '__nuevo__')->set('nuevaMarca', 'Marca Formulario')->call('agregarMarca')
            ->assertSet('marca', 'Marca Formulario')->set('subcategoria_id', $subcategoria->id)
            ->set('nuevoModelo', 'Modelo Formulario')->call('agregarModelo')
            ->assertSet('modelo', 'Modelo Formulario')->assertHasNoErrors();

        $this->assertDatabaseHas('marcas', ['nombre' => 'Marca Formulario']);
        $this->assertDatabaseHas('modelos_equipo', ['nombre' => 'Modelo Formulario', 'subcategoria_id' => $subcategoria->id]);
    }

    public function test_alta_de_unidad_desde_insumos_queda_disponible_para_creacion(): void
    {
        $ubicacion = $this->ubicacion();

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.inventario.index')->call('abrirModalCrear')
            ->set('nuevaUnidad', 'mililitro')->set('abreviaturaUnidad', 'ml')->set('decimalesUnidad', true)
            ->call('agregarUnidad')->assertSet('unidad', 'mililitro')
            ->set('nombre', 'Líquido de prueba')->set('stock_actual', 2.5)->set('stock_minimo', 0.5)
            ->set('ubicacion_id', $ubicacion->id)->call('guardarInsumo')->assertHasNoErrors();

        $this->assertDatabaseHas('insumos', ['nombre' => 'Líquido de prueba', 'unidad' => 'mililitro', 'stock_actual' => 2.5, 'stock_minimo' => 0.5]);
    }

    public function test_admin_agrega_area_desde_proveedores_y_edita_areas_asignadas(): void
    {
        $admin = User::factory()->admin()->create();
        $component = Volt::actingAs($admin)->test('pages.proveedores.index')->call('abrirModalCrear')
            ->set('nuevaArea', 'Automatización')->call('agregarArea')->set('razon_social', 'Empresa Automatización')
            ->set('rut', '76123456-7')->set('correo', 'automatico@example.com')->call('guardarProveedor')->assertHasNoErrors();
        $proveedor = Proveedor::where('correo', 'automatico@example.com')->firstOrFail();
        $this->assertSame(['Automatización'], $proveedor->areas->pluck('nombre')->all());

        $component->call('abrirModalEditar', $proveedor->id)->set('areasSeleccionadas', [AreaProveedor::where('nombre', 'Robótica')->value('id')])
            ->call('guardarProveedor')->assertHasNoErrors();

        $this->assertSame(['Robótica'], $proveedor->fresh()->areas->pluck('nombre')->all());
    }

    public function test_docente_no_puede_crear_unidad_llamando_directamente_la_accion(): void
    {
        $this->ubicacion();

        Volt::actingAs(User::factory()->create())->test('pages.inventario.index')
            ->set('nuevaUnidad', 'Unidad Prohibida')->set('abreviaturaUnidad', 'up')->call('agregarUnidad')->assertStatus(403);

        $this->assertDatabaseMissing('unidades_medida', ['nombre' => 'Unidad Prohibida']);
    }

    public function test_precision_de_unidad_en_uso_no_se_puede_alterar(): void
    {
        $this->insumo('metro');
        $unidad = UnidadMedida::where('nombre', 'metro')->firstOrFail();
        $this->actingAs(User::factory()->admin()->create());

        try {
            app(CatalogoService::class)->guardar('unidades', ['nombre' => 'metro', 'abreviatura' => 'm', 'permite_decimales' => false], $unidad->id);
            $this->fail('No debe cambiar la precisión de una unidad en uso.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('permite_decimales', $e->errors());
        }
        $this->assertTrue($unidad->fresh()->permite_decimales);
    }

    public function test_insumo_retornable_permite_llegar_al_limite_decimal_de_reserva(): void
    {
        $insumo = $this->insumo('metro');
        $insumo->update(['stock_minimo_clases' => 1.25]);
        $panolero = User::factory()->panolero()->create();

        app(PrestamoService::class)->registrarPrestamoPresencialEnMeson($panolero, [
            'nombre' => 'Estudiante Prueba', 'rut' => '20123456-7', 'credencial_verificada' => true, 'hora_devolucion_acordada' => '18:00',
        ], [['tipo' => 'insumo', 'id' => $insumo->id, 'cantidad' => 8.75]]);

        $this->assertSame('1.25', $insumo->fresh()->stock_actual);
        $this->assertDatabaseHas('movimientos_inventario', ['insumo_id' => $insumo->id, 'cantidad' => 8.75, 'tipo' => 'salida_prestamo']);
    }

    public function test_insumo_retornable_no_permite_bajar_de_reserva_decimal(): void
    {
        $insumo = $this->insumo('metro');
        $insumo->update(['stock_minimo_clases' => 1.25]);
        $panolero = User::factory()->panolero()->create();

        try {
            app(PrestamoService::class)->registrarPrestamoPresencialEnMeson($panolero, [
                'nombre' => 'Estudiante Prueba', 'rut' => '20123456-7', 'credencial_verificada' => true, 'hora_devolucion_acordada' => '18:00',
            ], [['tipo' => 'insumo', 'id' => $insumo->id, 'cantidad' => 8.76]]);
            $this->fail('La reserva decimal debe respetarse.');
        } catch (StockReservadoClasesException) {
            $this->assertSame('10.00', $insumo->fresh()->stock_actual);
        }
        $this->assertDatabaseEmpty('entregas');
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public function test_reserva_negativa_de_equipo_no_cambia_configuracion(): void
    {
        $equipo = $this->equipo();

        Volt::actingAs(User::factory()->panolero()->create())->test('pages.equipos.index')->call('abrirReserva', $equipo->id)
            ->set('reservaModelo', '-1')->set('exclusivoClases', true)->call('guardarReserva')->assertHasErrors(['reservaModelo']);

        $this->assertFalse($equipo->fresh()->reservado_clases);
        $this->assertSame(0, app(ReservaClasesService::class)->modelo($equipo)?->reserva_clases ?? 0);
    }

    public function test_despacho_de_fraccion_menor_a_uno_no_se_redondea_y_muestra_unidad(): void
    {
        $insumo = $this->insumo('metro');
        $insumo->update(['stock_actual' => 0.5]);
        $panolero = User::factory()->panolero()->create();

        Volt::actingAs($panolero)->test('pages.despacho.index')->call('abrirModalPresencial')
            ->call('agregarItemPresencial', 'insumo', $insumo->id)
            ->assertSet('presencialItems.0.cantidad', 0.5)->assertSet('presencialItems.0.unidad', 'metro');
        app(PrestamoService::class)->registrarPrestamoPresencialEnMeson($panolero, [
            'nombre' => 'Estudiante Prueba', 'rut' => '20123456-7', 'credencial_verificada' => true, 'hora_devolucion_acordada' => '18:00',
        ], [['tipo' => 'insumo', 'id' => $insumo->id, 'cantidad' => 0.5]]);

        $this->assertSame('0.00', $insumo->fresh()->stock_actual);
        $this->assertDatabaseHas('movimientos_inventario', ['insumo_id' => $insumo->id, 'cantidad' => 0.5]);
    }

    public function test_renombrar_unidad_actualiza_insumos_anteriores_con_mayusculas(): void
    {
        $insumo = $this->insumo('METRO');
        $unidad = UnidadMedida::where('clave', 'metro')->firstOrFail();
        $this->actingAs(User::factory()->admin()->create());

        app(CatalogoService::class)->guardar('unidades', ['nombre' => 'metros', 'abreviatura' => 'm', 'permite_decimales' => true], $unidad->id);

        $this->assertSame('metros', $insumo->fresh()->unidad);
        app(CatalogoService::class)->validarCantidad($insumo->fresh()->unidad, 0.5, 'cantidad');
    }

    public function test_area_inactiva_se_conserva_en_historial_pero_no_se_asigna_a_nuevo_proveedor(): void
    {
        $area = AreaProveedor::where('nombre', 'Robótica')->firstOrFail();
        $service = app(ProveedorService::class);
        $datos = ['razon_social' => 'Empresa Área Antigua', 'rut' => '76123456-7', 'correo' => 'antigua@example.com', 'tipo' => 'insumos', 'areas_ids' => [$area->id]];
        $proveedor = $service->registrarProveedor($datos);
        $area->update(['activo' => false]);
        $service->actualizarProveedor($proveedor, $datos);

        try {
            $service->registrarProveedor([...$datos, 'rut' => '76234567-8', 'correo' => 'nueva@example.com']);
            $this->fail('No se pueden asignar áreas inactivas a proveedores nuevos.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('areas_ids.0', $e->errors());
        }
        $this->assertSame(1, $proveedor->areas()->count());
        $this->assertDatabaseMissing('proveedores', ['correo' => 'nueva@example.com']);
    }

    public function test_administrador_puede_eliminar_catalogos_sin_usos_y_los_protege_si_ya_estan_en_uso(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $service = app(CatalogoService::class);

        $marca = Marca::create(['nombre' => 'Marca Temporal', 'clave' => 'marca temporal']);
        $this->assertTrue(Gate::forUser($admin)->allows('delete', $marca));
        $service->eliminar('marcas', $marca->id);
        $this->assertDatabaseMissing('marcas', ['id' => $marca->id]);

        $marcaEnUso = Marca::create(['nombre' => 'Marca En Uso', 'clave' => 'marca en uso']);
        ModeloEquipo::create(['marca_id' => $marcaEnUso->id, 'nombre' => 'Modelo Asociado', 'clave' => 'modelo asociado']);

        try {
            $service->eliminar('marcas', $marcaEnUso->id);
            $this->fail('No se puede eliminar una marca con modelos asociados.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('registro', $e->errors());
        }
        $this->assertDatabaseHas('marcas', ['id' => $marcaEnUso->id]);
    }

    public function test_proveedor_rechaza_rut_fuera_de_rango_y_telefono_no_muestra_prefijo_en_formulario(): void
    {
        $service = app(ProveedorService::class);

        foreach (['1234', '1234567890'] as $rut) {
            try {
                $service->registrarProveedor([
                    'razon_social' => 'Proveedor RUT Inválido',
                    'rut' => $rut,
                    'correo' => 'rut-invalido@example.com',
                    'tipo' => 'insumos',
                ]);
                $this->fail("Se esperaba ValidationException para el RUT {$rut}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('rut', $e->errors());
            }
        }
        $this->assertDatabaseMissing('proveedores', ['correo' => 'rut-invalido@example.com']);

        $this->assertSame('9 1234 5678', FormatoHelper::formatearTelefono('+56 9 1234 5678', false));
        Volt::actingAs(User::factory()->admin()->create())
            ->test('pages.proveedores.index')
            ->set('telefono', '+56 9 1234 5678')
            ->assertSet('telefono', '9 1234 5678');
    }

    private function ubicacion(): Ubicacion
    {
        $carrera = Carrera::firstOrCreate(['codigo' => 'CAT-TEST'], ['nombre' => 'Catálogos Prueba', 'activa' => true]);

        return Ubicacion::firstOrCreate(['carrera_id' => $carrera->id, 'nombre' => 'Pañol Prueba'], ['tipo' => 'panol']);
    }

    private function equipo(?int $ubicacionId = null, string $modelo = 'M100', string $serie = '001'): Equipo
    {
        return Equipo::create([
            'codigo_barras' => 'EQ-PRUEBA-'.$serie, 'nombre' => 'Multímetro Digital Prueba',
            'marca' => 'PruebaLab', 'modelo' => $modelo, 'numero_serie' => 'SERIE-'.$serie,
            'estado' => 'disponible', 'ubicacion_id' => $ubicacionId ?? $this->ubicacion()->id,
        ]);
    }

    private function insumo(string $unidad = 'unidad'): Insumo
    {
        return Insumo::create([
            'codigo_barras' => 'INS-PRUEBA-001', 'nombre' => 'Material de prueba', 'unidad' => $unidad,
            'es_retornable' => true, 'stock_actual' => 10, 'stock_minimo' => 2,
            'stock_minimo_clases' => 0, 'ubicacion_id' => $this->ubicacion()->id,
        ]);
    }

    private function prestarEstudiante(User $panolero, array $equipos): Entrega
    {
        return app(PrestamoService::class)->registrarPrestamoPresencialEnMeson($panolero, [
            'nombre' => 'Estudiante Prueba', 'rut' => '20123456-7', 'credencial_verificada' => true,
            'hora_devolucion_acordada' => '18:00',
        ], array_map(fn (Equipo $equipo) => ['tipo' => 'equipo', 'id' => $equipo->id, 'cantidad' => 1], $equipos));
    }
}
