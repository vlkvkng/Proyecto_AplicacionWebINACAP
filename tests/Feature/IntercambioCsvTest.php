<?php

namespace Tests\Feature;

use App\Models\AreaProveedor;
use App\Models\Carrera;
use App\Models\Categoria;
use App\Models\Entrega;
use App\Models\Equipo;
use App\Models\Insumo;
use App\Models\Marca;
use App\Models\ModeloEquipo;
use App\Models\Presupuesto;
use App\Models\Proveedor;
use App\Models\SolicitudMaterial;
use App\Models\Subcategoria;
use App\Models\Ubicacion;
use App\Models\User;
use App\Services\CatalogoService;
use App\Services\CsvService;
use App\Services\EsquemaCsv;
use App\Services\ImportacionCsvService;
use App\Services\InventarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

class IntercambioCsvTest extends TestCase
{
    use RefreshDatabase;

    public function test_matriz_de_permisos_para_exportar_e_importar(): void
    {
        foreach (['administrador', 'encargado_panol', 'docente'] as $rol) {
            $user = User::factory()->create(['rol' => $rol]);
            foreach (array_keys(EsquemaCsv::MODULOS) as $modulo) {
                $exportar = $rol === 'administrador' || ($rol === 'encargado_panol' && ! in_array($modulo, ['carreras', 'areas', 'proveedores', 'metricas'], true));
                $importar = $exportar && isset(EsquemaCsv::MODELOS[$modulo]) && ($modulo !== 'ubicaciones' || $rol === 'administrador');
                $this->assertSame($exportar, Gate::forUser($user)->allows('datos.exportar', $modulo), $rol.' / '.$modulo);
                $this->assertSame($importar, Gate::forUser($user)->allows('datos.importar', $modulo), $rol.' / '.$modulo);
            }
            $user->update(['activo' => false]);
            $this->assertFalse(Gate::forUser($user)->allows('datos.exportar', 'equipos'));
            $this->assertFalse(Gate::forUser($user)->allows('datos.importar', 'equipos'));
        }
    }

    public function test_descargas_y_pantalla_exigen_sesion_y_rechazan_docentes(): void
    {
        foreach (['/datos/equipos', '/datos/equipos/exportar', '/datos/equipos/plantilla'] as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        $this->actingAs(User::factory()->create());
        foreach (['/datos/equipos', '/datos/equipos/exportar', '/datos/equipos/plantilla'] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_administrador_ve_los_doce_modulos_y_descarga_sus_exportaciones(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach (EsquemaCsv::MODULOS as $modulo => $titulo) {
            $this->get('/datos/'.$modulo)->assertOk()->assertSee($titulo);
            $response = $this->get('/datos/'.$modulo.'/exportar')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
            $this->assertStringStartsWith("\xEF\xBB\xBF", $response->streamedContent());
        }
        $this->get('/datos/desconocido/exportar')->assertNotFound();
    }

    public function test_plantillas_para_nueve_modulos_y_reportes_solo_exportables(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach (array_keys(EsquemaCsv::MODELOS) as $modulo) {
            $contenido = $this->get('/datos/'.$modulo.'/plantilla')->assertOk()->streamedContent();
            $this->assertSame(EsquemaCsv::COLUMNAS[$modulo], $this->leer($contenido)[0]);
        }
        foreach (['metricas', 'prestamos_vigentes', 'historial_prestamos'] as $modulo) {
            $this->get('/datos/'.$modulo.'/plantilla')->assertForbidden();
            Volt::test('pages.intercambio.index', ['modulo' => $modulo])->assertDontSee('Confirmar importación')->call('previsualizar')->assertStatus(403);
        }
    }

    public function test_panolero_no_descarga_datos_administrativos(): void
    {
        $this->actingAs(User::factory()->panolero()->create());
        foreach (['areas', 'proveedores', 'carreras', 'metricas'] as $modulo) {
            $this->get('/datos/'.$modulo.'/exportar')->assertForbidden();
            $this->get('/datos/'.$modulo)->assertForbidden();
        }
        $this->get('/datos/ubicaciones/exportar')->assertOk();
        $this->get('/datos/ubicaciones/plantilla')->assertForbidden();
    }

    public function test_exportacion_incluye_todos_los_registros_filtrados_no_solo_quince(): void
    {
        $ubicacion = $this->base();
        foreach (range(1, 22) as $numero) {
            Insumo::create(['codigo_barras' => 'INS-CSV-'.$numero, 'nombre' => 'Cable de prueba '.$numero, 'unidad' => 'metro', 'stock_actual' => $numero, 'stock_minimo' => 0, 'ubicacion_id' => $ubicacion->id]);
        }
        Insumo::create(['codigo_barras' => 'INS-OTRO', 'nombre' => 'Producto ajeno', 'unidad' => 'unidad', 'ubicacion_id' => $ubicacion->id]);
        $this->actingAs(User::factory()->panolero()->create());

        $contenido = $this->get('/datos/insumos/exportar?q=Cable')->assertOk()->streamedContent();

        $filas = $this->leer($contenido);
        $this->assertCount(23, $filas);
        $this->assertStringNotContainsString('Producto ajeno', $contenido);
        $this->assertStringContainsString('Pañol CSV', $contenido);
    }

    public function test_csv_conserva_comillas_acentos_y_punto_y_coma_y_protege_formulas(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $nombres = ['Fabricante; "Robótica"', '=1+1', "'Nombre literal"];
        foreach ($nombres as $nombre) {
            Marca::create(['nombre' => $nombre, 'clave' => mb_strtolower($nombre)]);
        }

        $contenido = $this->get('/datos/marcas/exportar')->assertOk()->streamedContent();

        $this->assertStringContainsString("'=1+1", $contenido);
        $archivo = UploadedFile::fake()->createWithContent('marcas.csv', $contenido);
        $filas = app(CsvService::class)->leer($archivo->getRealPath(), 'marcas');
        $this->assertSame($nombres, array_column(array_column($filas, 'datos'), 'nombre'));
    }

    public function test_previsualizacion_no_guarda_y_confirmacion_importa_una_sola_vez(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('marcas', [['nombre' => 'Marca CSV', 'activo' => '1']]);
        $service = app(ImportacionCsvService::class);

        $vista = $service->previsualizar('marcas', $archivo->getRealPath(), 'rechazar');

        $this->assertSame(1, $vista['resumen']['crear']);
        $this->assertDatabaseMissing('marcas', ['nombre' => 'Marca CSV']);
        $resultado = $service->confirmar('marcas', $archivo->getRealPath(), 'rechazar', $vista['token']);
        $this->assertSame(['crear' => 1, 'actualizar' => 0, 'saltar' => 0], $resultado);
        $this->assertDatabaseHas('marcas', ['nombre' => 'Marca CSV']);
        try {
            $service->confirmar('marcas', $archivo->getRealPath(), 'rechazar', $vista['token']);
            $this->fail('Una vista previa consumida no puede volver a importarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('archivo', $e->errors());
        }
        $this->assertSame(1, Marca::count());
    }

    public function test_error_en_una_fila_no_deja_registros_de_la_previsualizacion(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('marcas', [['nombre' => 'Válida', 'activo' => '1'], ['nombre' => '', 'activo' => '1']]);

        $vista = app(ImportacionCsvService::class)->previsualizar('marcas', $archivo->getRealPath(), 'rechazar');

        $this->assertSame(1, $vista['resumen']['error']);
        $this->assertNull($vista['token']);
        $this->assertSame(3, $vista['filas'][1]['linea']);
        $this->assertDatabaseEmpty('marcas');
    }

    public function test_rechazar_actualizar_y_saltar_duplicados_existentes(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $marca = Marca::create(['nombre' => 'Existente', 'clave' => 'existente', 'activo' => true]);
        $archivo = $this->archivo('marcas', [['nombre' => 'Existente', 'activo' => '0']]);
        $service = app(ImportacionCsvService::class);

        $rechazo = $service->previsualizar('marcas', $archivo->getRealPath(), 'rechazar');
        $this->assertSame(1, $rechazo['resumen']['error']);
        $salto = $service->previsualizar('marcas', $archivo->getRealPath(), 'saltar');
        $service->confirmar('marcas', $archivo->getRealPath(), 'saltar', $salto['token']);
        $this->assertTrue($marca->fresh()->activo);
        $actualizacion = $service->previsualizar('marcas', $archivo->getRealPath(), 'actualizar');
        $service->confirmar('marcas', $archivo->getRealPath(), 'actualizar', $actualizacion['token']);
        $this->assertFalse($marca->fresh()->activo);
        $this->assertSame(1, Marca::count());
    }

    public function test_duplicado_dentro_del_archivo_se_informa_por_fila(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('marcas', [['nombre' => 'Duplicada'], ['nombre' => ' duplicada ']]);

        $vista = app(ImportacionCsvService::class)->previsualizar('marcas', $archivo->getRealPath(), 'actualizar');

        $this->assertSame('error', $vista['filas'][1]['accion']);
        $this->assertStringContainsString('fila 2', implode(' ', $vista['filas'][1]['errores']));
        $this->assertDatabaseEmpty('marcas');
    }

    public function test_panolero_puede_crear_catalogo_pero_no_actualizar_duplicados(): void
    {
        $this->actingAs(User::factory()->panolero()->create());
        Marca::create(['nombre' => 'Actual', 'clave' => 'actual']);
        $archivo = $this->archivo('marcas', [['nombre' => 'Actual', 'activo' => '0'], ['nombre' => 'Nueva', 'activo' => '1']]);
        $service = app(ImportacionCsvService::class);

        $vista = $service->previsualizar('marcas', $archivo->getRealPath(), 'actualizar');
        $this->assertSame(1, $vista['resumen']['error']);
        $salto = $service->previsualizar('marcas', $archivo->getRealPath(), 'saltar');
        $service->confirmar('marcas', $archivo->getRealPath(), 'saltar', $salto['token']);

        $this->assertDatabaseHas('marcas', ['nombre' => 'Actual', 'activo' => true]);
        $this->assertDatabaseHas('marcas', ['nombre' => 'Nueva', 'activo' => true]);
    }

    public function test_insumo_nuevo_con_decimales_registra_ingreso_solo_al_confirmar(): void
    {
        $this->base();
        $this->actingAs(User::factory()->panolero()->create());
        $archivo = $this->archivo('insumos', [$this->datosInsumo(['stock_actual' => '2,50', 'stock_minimo' => '1,25', 'stock_minimo_clases' => '0,50'])]);
        $service = app(ImportacionCsvService::class);

        $vista = $service->previsualizar('insumos', $archivo->getRealPath(), 'rechazar');
        $this->assertSame(0, $vista['resumen']['error']);
        $this->assertDatabaseEmpty('insumos');
        $this->assertDatabaseEmpty('movimientos_inventario');
        $service->confirmar('insumos', $archivo->getRealPath(), 'rechazar', $vista['token']);

        $insumo = Insumo::firstOrFail();
        $this->assertSame('2.50', $insumo->stock_actual);
        $this->assertSame('1.25', $insumo->stock_minimo);
        $this->assertSame('0.50', $insumo->stock_minimo_clases);
        $this->assertDatabaseHas('movimientos_inventario', ['insumo_id' => $insumo->id, 'cantidad' => 2.5, 'tipo' => 'ingreso_manual']);
    }

    public function test_actualizar_insumo_con_stock_vacio_conserva_existencias_sin_movimiento(): void
    {
        $insumo = $this->insumo();
        $this->actingAs(User::factory()->panolero()->create());
        $archivo = $this->archivo('insumos', [$this->datosInsumo(['nombre' => 'Nombre actualizado', 'stock_actual' => '', 'stock_minimo' => '12'])]);
        $this->importar('insumos', $archivo, 'actualizar');

        $this->assertSame('10.00', $insumo->fresh()->stock_actual);
        $this->assertSame('12.00', $insumo->fresh()->stock_minimo);
        $this->assertSame('Nombre actualizado', $insumo->fresh()->nombre);
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public function test_actualizar_stock_existente_registra_un_ajuste(): void
    {
        $insumo = $this->insumo();
        $this->actingAs(User::factory()->panolero()->create());
        $archivo = $this->archivo('insumos', [$this->datosInsumo(['stock_actual' => '3.5'])]);

        $this->importar('insumos', $archivo, 'actualizar');

        $this->assertSame('3.50', $insumo->fresh()->stock_actual);
        $this->assertDatabaseCount('movimientos_inventario', 1);
        $this->assertDatabaseHas('movimientos_inventario', ['insumo_id' => $insumo->id, 'tipo' => 'ajuste', 'cantidad' => 6.5]);
    }

    public function test_no_se_convierte_unidad_existente_ni_se_aceptan_fracciones_en_unidades_enteras(): void
    {
        $insumo = $this->insumo();
        $this->actingAs(User::factory()->panolero()->create());
        $archivo = $this->archivo('insumos', [$this->datosInsumo(['unidad' => 'unidad', 'stock_actual' => '1.5'])]);

        $vista = app(ImportacionCsvService::class)->previsualizar('insumos', $archivo->getRealPath(), 'actualizar');
        $this->assertSame(1, $vista['resumen']['error']);
        $nuevo = $this->archivo('insumos', [$this->datosInsumo(['codigo_barras' => 'INS-ENTERO', 'unidad' => 'unidad', 'stock_actual' => '1.5'])]);
        $vistaNuevo = app(ImportacionCsvService::class)->previsualizar('insumos', $nuevo->getRealPath(), 'rechazar');
        $this->assertSame(1, $vistaNuevo['resumen']['error']);
        $this->assertSame('metro', $insumo->fresh()->unidad);
        $this->assertDatabaseCount('insumos', 1);
        $this->assertDatabaseEmpty('movimientos_inventario');
    }

    public function test_cambio_de_stock_tras_previsualizar_impide_sobrescribirlo(): void
    {
        $insumo = $this->insumo();
        $user = User::factory()->panolero()->create();
        $this->actingAs($user);
        $archivo = $this->archivo('insumos', [$this->datosInsumo(['stock_actual' => '5'])]);
        $service = app(ImportacionCsvService::class);
        $vista = $service->previsualizar('insumos', $archivo->getRealPath(), 'actualizar');
        app(InventarioService::class)->registrarIngreso($insumo, 2, $user);

        try {
            $service->confirmar('insumos', $archivo->getRealPath(), 'actualizar', $vista['token']);
            $this->fail('Debe exigirse una nueva vista previa si cambió el stock.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('cambió desde la vista previa', implode(' ', $e->errors()['archivo']));
        }
        $this->assertSame('12.00', $insumo->fresh()->stock_actual);
        $this->assertDatabaseCount('movimientos_inventario', 1);
    }

    public function test_conflicto_al_confirmar_revierte_todas_las_filas_anteriores(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $existente = Marca::create(['nombre' => 'Existente', 'clave' => 'existente']);
        $archivo = $this->archivo('marcas', [['nombre' => 'Nueva'], ['nombre' => 'Existente']]);
        $service = app(ImportacionCsvService::class);
        $vista = $service->previsualizar('marcas', $archivo->getRealPath(), 'actualizar');
        $existente->update(['activo' => false]);

        try {
            $service->confirmar('marcas', $archivo->getRealPath(), 'actualizar', $vista['token']);
            $this->fail('El archivo completo debe revertirse si hay un conflicto.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('archivo', $e->errors());
        }
        $this->assertDatabaseMissing('marcas', ['nombre' => 'Nueva']);
        $this->assertFalse($existente->fresh()->activo);
    }

    public function test_equipos_importan_ficha_y_no_modifican_estado_codigo_ni_etiquetas(): void
    {
        $datos = $this->datosEquipo();
        $this->actingAs(User::factory()->panolero()->create());
        $this->importar('equipos', $this->archivo('equipos', [$datos]));
        $equipo = Equipo::firstOrFail();
        $equipo->update(['estado' => 'prestado', 'etiqueta_impresa' => true, 'fotografia' => 'equipos/anterior.jpg']);
        $archivo = $this->archivo('equipos', [[...$datos, 'nombre' => 'Notebook CSV Actualizado', 'estado' => 'disponible', 'fotografia' => 'otra/ruta.jpg', 'etiqueta_impresa' => '0']], EsquemaCsv::columnas('equipos'));

        $this->importar('equipos', $archivo, 'actualizar');

        $this->assertSame('Notebook CSV Actualizado', $equipo->fresh()->nombre);
        $this->assertSame('prestado', $equipo->fresh()->estado);
        $this->assertTrue($equipo->fresh()->etiqueta_impresa);
        $this->assertSame('equipos/anterior.jpg', $equipo->fresh()->fotografia);
        $this->assertSame('EQ-CSV-001', $equipo->fresh()->codigo_barras);
        $this->assertDatabaseCount('equipos', 1);
    }

    public function test_equipo_rechaza_serie_repetida_y_referencias_ausentes(): void
    {
        $datos = $this->datosEquipo();
        $this->actingAs(User::factory()->admin()->create());
        $this->importar('equipos', $this->archivo('equipos', [$datos]));
        $archivo = $this->archivo('equipos', [[...$datos, 'codigo_barras' => 'EQ-OTRO'], [...$datos, 'codigo_barras' => 'EQ-SIN-MARCA', 'marca' => 'No existe']]);

        $vista = app(ImportacionCsvService::class)->previsualizar('equipos', $archivo->getRealPath(), 'rechazar');

        $this->assertSame(2, $vista['resumen']['error']);
        $this->assertDatabaseCount('equipos', 1);
        $this->assertDatabaseCount('documentos', 1);
    }

    public function test_importar_ubicaciones_ordena_padres_y_no_depende_de_ids(): void
    {
        Carrera::create(['codigo' => 'CSV', 'nombre' => 'Carrera CSV', 'activa' => true]);
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('ubicaciones', [
            ['carrera_codigo' => 'CSV', 'ubicacion_ruta' => 'Pañol CSV > Estante A', 'tipo' => 'mueble'],
            ['carrera_codigo' => 'CSV', 'ubicacion_ruta' => 'Pañol CSV', 'tipo' => 'panol'],
        ]);
        $service = app(ImportacionCsvService::class);
        $vista = $service->previsualizar('ubicaciones', $archivo->getRealPath(), 'rechazar');
        $this->assertSame(2, $vista['resumen']['crear']);
        $this->assertDatabaseEmpty('ubicaciones');

        $service->confirmar('ubicaciones', $archivo->getRealPath(), 'rechazar', $vista['token']);

        $padre = Ubicacion::where('nombre', 'Pañol CSV')->firstOrFail();
        $hijo = Ubicacion::where('nombre', 'Estante A')->firstOrFail();
        $this->assertSame($padre->id, $hijo->padre_id);
    }

    public function test_proveedores_importan_varias_areas_y_carreras_y_se_exportan_con_sus_nombres(): void
    {
        $this->base();
        Carrera::create(['codigo' => 'OTRA', 'nombre' => 'Otra Carrera', 'activa' => true]);
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('proveedores', [[
            'rut' => '76123456-7', 'razon_social' => 'Proveedor CSV', 'correo' => 'csv@example.com', 'telefono' => '+56 9 1234 5678',
            'tipo' => 'ambos', 'activo' => '1', 'carreras' => 'CSV|OTRA', 'areas' => 'Informática|Robótica',
        ]]);

        $this->importar('proveedores', $archivo);

        $proveedor = Proveedor::firstOrFail();
        $this->assertSame(2, $proveedor->areas()->count());
        $this->assertSame(2, $proveedor->carreras()->count());
        $exportado = $this->get('/datos/proveedores/exportar')->assertOk()->streamedContent();
        $this->assertStringContainsString('Informática|Robótica', $exportado);
        $this->assertStringContainsString('CSV|OTRA', $exportado);
        $this->assertStringNotContainsString('password', $exportado);
    }

    public function test_carreras_se_actualizan_sin_alterar_presupuestos(): void
    {
        $ubicacion = $this->base();
        $presupuesto = Presupuesto::create(['carrera_id' => $ubicacion->carrera_id, 'anio' => now()->year, 'monto_asignado' => 1000, 'saldo_actual' => 400]);
        $this->actingAs(User::factory()->admin()->create());

        $this->importar('carreras', $this->archivo('carreras', [['codigo' => 'CSV', 'nombre' => 'Nombre nuevo', 'activa' => '1']]), 'actualizar');

        $this->assertSame('Nombre nuevo', $ubicacion->carrera->fresh()->nombre);
        $this->assertSame(1000.0, (float) $presupuesto->fresh()->monto_asignado);
        $this->assertSame(400.0, (float) $presupuesto->fresh()->saldo_actual);
    }

    public function test_modelos_se_asocian_a_marca_y_permiten_reserva_por_producto(): void
    {
        Marca::create(['nombre' => 'Marca CSV', 'clave' => 'marca csv']);
        $categoria = Categoria::create(['slug' => 'csv-modelos', 'nombre' => 'Categoría CSV', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $subcategoria = Subcategoria::create(['slug' => 'csv-modelos-notebooks', 'nombre' => 'Notebooks CSV Modelos', 'categoria_id' => $categoria->id, 'codigo_prefijo' => 'EQ-CSVM', 'orden' => 1, 'activo' => true]);
        $this->actingAs(User::factory()->panolero()->create());

        $this->importar('modelos', $this->archivo('modelos', [['marca' => 'Marca CSV', 'modelo' => 'Modelo CSV', 'categoria' => 'csv-modelos', 'subcategoria' => 'csv-modelos-notebooks', 'reserva_clases' => '3', 'activo' => '1']]));

        $modelo = ModeloEquipo::firstOrFail();
        $this->assertSame('Marca CSV', $modelo->marca->nombre);
        $this->assertSame($categoria->id, $modelo->categoria_id);
        $this->assertSame($subcategoria->id, $modelo->subcategoria_id);
        $this->assertSame(3, $modelo->reserva_clases);

        $contenido = $this->get('/datos/modelos/exportar')->assertOk()->streamedContent();
        $this->assertStringContainsString('csv-modelos-notebooks', $contenido);
    }

    public function test_importacion_modelos_rechaza_subcategoria_de_otra_categoria(): void
    {
        Marca::create(['nombre' => 'Marca CSV', 'clave' => 'marca csv']);
        $categoria = Categoria::create(['slug' => 'csv-modelos-categoria', 'nombre' => 'Categoría CSV Modelos', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $otraCategoria = Categoria::create(['slug' => 'csv-modelos-otra', 'nombre' => 'Otra Categoría CSV Modelos', 'orden' => 2, 'activo' => true, 'criticidad_sugerida' => 'media']);
        Subcategoria::create(['slug' => 'csv-sub-ajena', 'nombre' => 'Subcategoría Ajena CSV', 'categoria_id' => $otraCategoria->id, 'codigo_prefijo' => 'EQ-CSVA', 'orden' => 1, 'activo' => true]);
        $this->actingAs(User::factory()->admin()->create());

        $archivo = $this->archivo('modelos', [['marca' => 'Marca CSV', 'modelo' => 'Modelo Sub Ajena', 'categoria' => $categoria->slug, 'subcategoria' => 'csv-sub-ajena', 'reserva_clases' => '0', 'activo' => '1']]);
        $vista = app(ImportacionCsvService::class)->previsualizar('modelos', $archivo->getRealPath(), 'rechazar');

        $this->assertSame(1, $vista['resumen']['error']);
        $this->assertStringContainsString('subcategoría', implode(' ', $vista['filas'][0]['errores']));
        $this->assertDatabaseMissing('modelos_equipo', ['nombre' => 'Modelo Sub Ajena']);
    }

    public function test_exportar_prestamos_filtra_vigentes_e_historial_y_rango_de_fechas(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 26)->setTime(12, 0));
        $user = User::factory()->panolero()->create();
        $this->actingAs($user);
        $this->entrega($user, 'Vigente CSV', 'entregada_abierta', now()->toDateString());
        $this->entrega($user, 'Cerrado CSV', 'cerrada', '2020-01-01');

        $vigentes = $this->get('/datos/prestamos_vigentes/exportar')->assertOk()->streamedContent();
        $historial = $this->get('/datos/historial_prestamos/exportar')->assertOk()->streamedContent();
        $filtrado = $this->get('/datos/historial_prestamos/exportar?desde=2026-11-01&hasta=2026-11-30')->assertOk()->streamedContent();

        $this->assertStringContainsString('Vigente CSV', $vigentes);
        $this->assertStringNotContainsString('Cerrado CSV', $vigentes);
        $this->assertStringContainsString('Cerrado CSV', $historial);
        $this->assertStringNotContainsString('Cerrado CSV', $filtrado);
        $this->assertStringContainsString('2026-11-26 10:00:00', $filtrado);
    }

    public function test_metricas_exporta_los_valores_calculados_del_periodo(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 26)->setTime(12, 0));
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $this->entrega($user, 'Actual CSV', 'cerrada', now()->toDateString());
        $this->entrega($user, 'Antigua CSV', 'cerrada', '2020-01-01');

        $contenido = $this->get('/datos/metricas/exportar?periodo=30_dias&tab=demanda')->assertOk()->streamedContent();

        $filas = $this->leer($contenido);
        $total = collect(array_slice($filas, 1))->first(fn ($fila) => $fila[1] === 'total_prestamos');
        $this->assertSame('1', $total[3]);
        $this->assertSame('30_dias', $total[5]);
        $this->assertStringNotContainsString('presupuesto_por_carrera', $contenido);
    }

    public function test_livewire_previsualiza_confirma_y_limpia_el_archivo(): void
    {
        $user = User::factory()->admin()->create();
        $archivo = $this->archivo('marcas', [['nombre' => 'Marca desde interfaz', 'activo' => '1']]);
        $component = Volt::actingAs($user)->test('pages.intercambio.index', ['modulo' => 'marcas'])
            ->set('archivo', $archivo)->call('previsualizar')->assertHasNoErrors()->assertSet('vista.resumen.crear', 1);
        $this->assertDatabaseEmpty('marcas');

        $component->call('confirmar')->assertHasNoErrors()->assertSet('resultado.crear', 1)->assertSet('archivo', null)->assertSet('token', null);

        $this->assertDatabaseHas('marcas', ['nombre' => 'Marca desde interfaz']);
    }

    public function test_cambiar_opcion_de_duplicados_invalida_la_vista_previa(): void
    {
        $archivo = $this->archivo('marcas', [['nombre' => 'Marca pendiente']]);
        $component = Volt::actingAs(User::factory()->admin()->create())->test('pages.intercambio.index', ['modulo' => 'marcas'])
            ->set('archivo', $archivo)->call('previsualizar')->assertHasNoErrors();
        $token = $component->get('token');

        $component->set('duplicados', 'saltar')->assertSet('token', null)->call('confirmar')->assertHasErrors(['archivo']);

        $this->assertNull(Cache::get('csv-vista:'.$token));
        $this->assertDatabaseEmpty('marcas');
    }

    public function test_token_no_puede_ser_usado_por_otro_usuario(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('marcas', [['nombre' => 'Marca privada de vista previa']]);
        $service = app(ImportacionCsvService::class);
        $vista = $service->previsualizar('marcas', $archivo->getRealPath(), 'rechazar');
        $this->actingAs(User::factory()->admin()->create());
        $this->expectException(ValidationException::class);

        $service->confirmar('marcas', $archivo->getRealPath(), 'rechazar', $vista['token']);
    }

    public function test_archivo_cambiado_despues_de_previsualizar_es_rechazado(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $primero = $this->archivo('marcas', [['nombre' => 'Primera']]);
        $segundo = $this->archivo('marcas', [['nombre' => 'Otra']]);
        $service = app(ImportacionCsvService::class);
        $vista = $service->previsualizar('marcas', $primero->getRealPath(), 'rechazar');

        try {
            $service->confirmar('marcas', $segundo->getRealPath(), 'rechazar', $vista['token']);
            $this->fail('Un archivo diferente requiere otra vista previa.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('archivo', $e->errors());
        }
        $this->assertDatabaseEmpty('marcas');
    }

    public function test_csv_vacio_cabecera_incorrecta_y_columnas_repetidas_se_rechazan(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach (['', "nombre,activo\nMarca,1\n", "nombre;activo;nombre\nA;1;A\n", "nombre;activo\n"] as $contenido) {
            $archivo = UploadedFile::fake()->createWithContent('error.csv', $contenido);
            try {
                app(ImportacionCsvService::class)->previsualizar('marcas', $archivo->getRealPath(), 'rechazar');
                $this->fail('El CSV no cumple la plantilla.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('archivo', $e->errors());
            }
        }
        $this->assertDatabaseEmpty('marcas');
    }

    public function test_importar_unidades_y_areas_las_habilita_para_los_formularios(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->importar('unidades', $this->archivo('unidades', [['nombre' => 'mililitro CSV', 'abreviatura' => 'ml', 'permite_decimales' => 'sí', 'activo' => '1']]));
        $this->importar('areas', $this->archivo('areas', [['nombre' => 'Automatización CSV', 'activo' => 'sí']]));

        $this->assertDatabaseHas('unidades_medida', ['nombre' => 'mililitro CSV', 'abreviatura' => 'ml', 'permite_decimales' => true, 'activo' => true]);
        $this->assertDatabaseHas('areas_proveedor', ['nombre' => 'Automatización CSV', 'activo' => true]);
        Volt::test('pages.catalogos.index')->set('tipo', 'unidades')->assertSee('mililitro CSV');
        Volt::test('pages.proveedores.index')->call('abrirModalCrear')->assertSee('Automatización CSV');
    }

    public function test_csv_invalido_en_codificacion_comillas_y_numero_de_campos_no_se_importa(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach (["nombre;activo\nM\xffrca;1\n", "nombre;activo\nMarca\0;1\n", "nombre;activo\nMarca;1;extra\n", "nombre;activo\n\"Marca sin cerrar;1\n"] as $contenido) {
            $archivo = UploadedFile::fake()->createWithContent('invalido.csv', $contenido);
            try {
                app(ImportacionCsvService::class)->previsualizar('marcas', $archivo->getRealPath(), 'rechazar');
                $this->fail('Debe rechazarse el formato inválido.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('archivo', $e->errors());
            }
        }
        $this->assertDatabaseEmpty('marcas');
    }

    public function test_csv_superior_al_limite_de_registros_se_rechaza_antes_de_guardar(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('marcas', array_map(fn ($numero) => ['nombre' => 'Marca '.$numero], range(1, CsvService::MAX_FILAS + 1)));

        try {
            app(ImportacionCsvService::class)->previsualizar('marcas', $archivo->getRealPath(), 'rechazar');
            $this->fail('El archivo excede el límite.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('máximo', implode(' ', $e->errors()['archivo']));
        }
        $this->assertDatabaseEmpty('marcas');
    }

    public function test_archivo_con_extension_distinta_a_csv_se_rechaza_en_interfaz(): void
    {
        $archivo = UploadedFile::fake()->createWithContent('datos.txt', "nombre;activo\nMarca;1\n");

        Volt::actingAs(User::factory()->admin()->create())->test('pages.intercambio.index', ['modulo' => 'marcas'])
            ->set('archivo', $archivo)->call('previsualizar')->assertHasErrors(['archivo'])->assertSet('token', null);

        $this->assertDatabaseEmpty('marcas');
    }

    public function test_datos_del_csv_se_muestran_escapados_en_la_vista_previa(): void
    {
        $nombre = '<script>alert(1)</script>';
        $archivo = $this->archivo('marcas', [['nombre' => $nombre, 'activo' => '1']]);

        Volt::actingAs(User::factory()->admin()->create())->test('pages.intercambio.index', ['modulo' => 'marcas'])
            ->set('archivo', $archivo)->call('previsualizar')->assertHasNoErrors()
            ->assertSet('vista.filas.0.datos.nombre', $nombre)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee($nombre, false);

        $this->assertDatabaseEmpty('marcas');
    }

    public function test_vista_previa_vencida_no_se_puede_confirmar(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('marcas', [['nombre' => 'Marca con vista previa vencida']]);
        $service = app(ImportacionCsvService::class);
        $vista = $service->previsualizar('marcas', $archivo->getRealPath(), 'rechazar');
        $this->travel(16)->minutes();

        try {
            $service->confirmar('marcas', $archivo->getRealPath(), 'rechazar', $vista['token']);
            $this->fail('La vista previa tiene una vigencia limitada.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('archivo', $e->errors());
        }
        $this->assertDatabaseEmpty('marcas');
    }

    public function test_ubicacion_de_otra_carrera_no_se_confunde_por_el_nombre(): void
    {
        $this->base();
        Carrera::create(['codigo' => 'OTRA', 'nombre' => 'Otra carrera CSV', 'activa' => true]);
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('insumos', [$this->datosInsumo(['carrera_codigo' => 'OTRA'])]);

        $vista = app(ImportacionCsvService::class)->previsualizar('insumos', $archivo->getRealPath(), 'rechazar');

        $this->assertSame(1, $vista['resumen']['error']);
        $this->assertStringContainsString('ubicación no existe', implode(' ', $vista['filas'][0]['errores']));
        $this->assertDatabaseEmpty('insumos');
    }

    public function test_referencias_inexistentes_y_booleanos_invalidos_producen_errores_por_fila(): void
    {
        Categoria::create(['slug' => 'csv-referencias', 'nombre' => 'Categoría Referencias', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('modelos', [['marca' => 'Marca inexistente', 'modelo' => 'Modelo nuevo', 'categoria' => 'csv-referencias', 'reserva_clases' => '1', 'activo' => '1']]);
        $vista = app(ImportacionCsvService::class)->previsualizar('modelos', $archivo->getRealPath(), 'rechazar');
        $this->assertSame(1, $vista['resumen']['error']);
        $unidad = $this->archivo('unidades', [['nombre' => 'Unidad inválida', 'abreviatura' => 'ui', 'permite_decimales' => 'quizás', 'activo' => '1']]);
        $vistaUnidad = app(ImportacionCsvService::class)->previsualizar('unidades', $unidad->getRealPath(), 'rechazar');
        $this->assertSame(1, $vistaUnidad['resumen']['error']);
        $this->assertDatabaseEmpty('modelos_equipo');
        $this->assertDatabaseMissing('unidades_medida', ['nombre' => 'Unidad inválida']);
    }

    public function test_rango_de_fechas_invertido_se_rechaza_al_exportar(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->getJson('/datos/historial_prestamos/exportar?desde=2026-11-30&hasta=2026-11-01')
            ->assertUnprocessable()->assertJsonValidationErrors(['hasta']);
    }

    public function test_proveedores_exportados_respetan_area_y_rubro_incluyendo_todos_los_rubros(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $robotica = AreaProveedor::where('nombre', 'Robótica')->firstOrFail();
        $primero = Proveedor::create(['razon_social' => 'Proveedor ambos robótica', 'rut' => '76.123.456-7', 'correo' => 'ambos@example.com', 'tipo' => 'ambos', 'activo' => true]);
        $primero->areas()->attach($robotica);
        $equipos = Proveedor::create(['razon_social' => 'Proveedor equipos robótica', 'rut' => '76.345.678-9', 'correo' => 'equipos@example.com', 'tipo' => 'equipos', 'activo' => true]);
        $equipos->areas()->attach($robotica);
        Proveedor::create(['razon_social' => 'Proveedor sin área', 'rut' => '76.234.567-8', 'correo' => 'otro@example.com', 'tipo' => 'insumos', 'activo' => true]);

        $contenido = $this->get('/datos/proveedores/exportar?tipo=insumos&area_id='.$robotica->id)->assertOk()->streamedContent();

        $this->assertStringContainsString('Proveedor ambos robótica', $contenido);
        $this->assertStringNotContainsString('Proveedor equipos robótica', $contenido);
        $this->assertStringNotContainsString('Proveedor sin área', $contenido);

        $contenidoEquipos = $this->get('/datos/proveedores/exportar?tipo=equipos&area_id='.$robotica->id)->assertOk()->streamedContent();

        $this->assertStringContainsString('Proveedor ambos robótica', $contenidoEquipos);
        $this->assertStringContainsString('Proveedor equipos robótica', $contenidoEquipos);
        $this->assertStringNotContainsString('Proveedor sin área', $contenidoEquipos);
    }

    public function test_claves_compuestas_de_modelos_no_se_confunden_por_separadores_en_los_nombres(): void
    {
        Marca::create(['nombre' => 'Marca / Línea', 'clave' => 'marca / línea']);
        Marca::create(['nombre' => 'Marca', 'clave' => 'marca']);
        Categoria::create(['slug' => 'csv-separadores', 'nombre' => 'Categoría Separadores', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $this->actingAs(User::factory()->admin()->create());
        $archivo = $this->archivo('modelos', [
            ['marca' => 'Marca / Línea', 'modelo' => 'Modelo', 'categoria' => 'csv-separadores', 'reserva_clases' => '0', 'activo' => '1'],
            ['marca' => 'Marca', 'modelo' => 'Línea / Modelo', 'categoria' => 'csv-separadores', 'reserva_clases' => '0', 'activo' => '1'],
        ]);

        $resultado = $this->importar('modelos', $archivo);

        $this->assertSame(2, $resultado['crear']);
        $this->assertDatabaseCount('modelos_equipo', 2);
    }

    private function importar(string $modulo, UploadedFile $archivo, string $duplicados = 'rechazar'): array
    {
        $service = app(ImportacionCsvService::class);
        $vista = $service->previsualizar($modulo, $archivo->getRealPath(), $duplicados);
        $this->assertSame(0, $vista['resumen']['error'], json_encode($vista['filas'], JSON_UNESCAPED_UNICODE));

        return $service->confirmar($modulo, $archivo->getRealPath(), $duplicados, $vista['token']);
    }

    private function archivo(string $modulo, array $filas, ?array $cabecera = null): UploadedFile
    {
        $cabecera ??= EsquemaCsv::COLUMNAS[$modulo];
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $cabecera, ';', '"', '');
        foreach ($filas as $fila) {
            fputcsv($stream, array_map(fn ($columna) => $fila[$columna] ?? '', $cabecera), ';', '"', '');
        }
        rewind($stream);
        $contenido = stream_get_contents($stream);
        fclose($stream);

        return UploadedFile::fake()->createWithContent($modulo.'.csv', $contenido);
    }

    private function leer(string $contenido): array
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $contenido));
        rewind($stream);
        $filas = [];
        while (($fila = fgetcsv($stream, 0, ';', '"', '')) !== false) {
            $filas[] = $fila;
        }
        fclose($stream);

        return $filas;
    }

    private function base(): Ubicacion
    {
        $carrera = Carrera::firstOrCreate(['codigo' => 'CSV'], ['nombre' => 'Carrera CSV', 'activa' => true]);

        return Ubicacion::firstOrCreate(['carrera_id' => $carrera->id, 'nombre' => 'Pañol CSV'], ['tipo' => 'panol']);
    }

    private function datosInsumo(array $cambios = []): array
    {
        return [...['codigo_barras' => 'INS-CSV-001', 'nombre' => 'Cable CSV de prueba', 'unidad' => 'metro', 'es_retornable' => '1', 'stock_actual' => '10', 'stock_minimo' => '2', 'stock_minimo_clases' => '0', 'carrera_codigo' => 'CSV', 'ubicacion_ruta' => 'Pañol CSV'], ...$cambios];
    }

    private function insumo(): Insumo
    {
        return Insumo::create(['codigo_barras' => 'INS-CSV-001', 'nombre' => 'Cable CSV de prueba', 'unidad' => 'metro', 'es_retornable' => true, 'stock_actual' => 10, 'stock_minimo' => 2, 'stock_minimo_clases' => 0, 'ubicacion_id' => $this->base()->id]);
    }

    private function datosEquipo(): array
    {
        $this->base();
        app(CatalogoService::class)->asegurarModelo('Marca CSV', 'Modelo CSV');
        $categoria = Categoria::firstOrCreate(['slug' => 'computo-csv'], ['nombre' => 'Cómputo CSV', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        Subcategoria::firstOrCreate(['slug' => 'notebooks-csv'], ['categoria_id' => $categoria->id, 'nombre' => 'Notebooks CSV', 'codigo_prefijo' => 'EQ-CSV', 'orden' => 1, 'activo' => true]);

        return ['codigo_barras' => 'EQ-CSV-001', 'nombre' => 'Notebook CSV de Prueba', 'marca' => 'Marca CSV', 'modelo' => 'Modelo CSV', 'numero_serie' => 'SERIE-CSV-001', 'categoria' => 'computo-csv', 'subcategoria' => 'notebooks-csv', 'carrera_codigo' => 'CSV', 'ubicacion_ruta' => 'Pañol CSV', 'criticidad' => 'media', 'fecha_adquisicion' => '2026-01-01', 'reservado_clases' => '0'];
    }

    private function entrega(User $user, string $receptor, string $estado, string $fecha): Entrega
    {
        $solicitud = SolicitudMaterial::create(['solicitante_id' => $user->id, 'estado' => $estado, 'fecha_solicitud' => $fecha, 'fecha_requerida' => $fecha]);

        return Entrega::create(['solicitud_id' => $solicitud->id, 'entregado_por' => $user->id, 'receptor_nombre' => $receptor, 'receptor_tipo' => 'estudiante', 'receptor_credencial_rut' => '20.123.456-7', 'credencial_verificada' => true, 'fecha_entrega' => $fecha.' 10:00:00', 'hora_entrega' => '10:00:00', 'hora_devolucion_acordada' => '18:00:00']);
    }
}
