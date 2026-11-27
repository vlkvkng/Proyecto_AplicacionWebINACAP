<?php

namespace Tests\Feature;

use App\Models\Carrera;
use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Documento;
use App\Models\Equipo;
use App\Models\Falla;
use App\Models\Insumo;
use App\Models\Proveedor;
use App\Models\Subcategoria;
use App\Models\Ubicacion;
use App\Models\User;
use App\Services\CatalogoService;
use App\Services\CompraService;
use App\Services\PresupuestoService;
use App\Services\RecepcionCompraService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Support\FacturaPdfFixture;
use Tests\TestCase;

class RecepcionCompraTest extends TestCase
{
    use RefreshDatabase;

    public function test_factura_carga_presupuesto_completo_y_solo_crea_equipos_recibidos(): void
    {
        $base = $this->base();
        $linea = $this->linea($base, 5, ['SN-1', 'SN-2', 'SN-3']);

        $compra = $this->compra($base, [$linea]);

        $this->assertSame('pendiente_recepcion', $compra->estado);
        $this->assertSame('3867500.00', $compra->monto_total);
        $this->assertSame('3250000.00', $compra->monto_neto);
        $this->assertSame('617500.00', $compra->monto_iva);
        $this->assertSame(6132500.0, app(PresupuestoService::class)->consultarSaldo($base['carrera'], 2026));
        $this->assertDatabaseCount('equipos', 3);
        $this->assertDatabaseCount('recepciones_compra', 1);
        $this->assertDatabaseCount('movimientos_presupuesto', 1);
        $this->assertSame('3.00', $compra->detalles->first()->cantidad_recibida);
        foreach ($compra->equipos as $equipo) {
            $this->assertSame($compra->detalles->first()->id, $equipo->compra_detalle_id);
            $this->assertNotNull($equipo->recepcion_compra_id);
        }
    }

    public function test_completar_pendientes_no_vuelve_a_descontar_presupuesto(): void
    {
        $base = $this->base();
        $compra = $this->compra($base, [$this->linea($base, 5, ['SN-1', 'SN-2', 'SN-3'])]);
        $detalle = $compra->detalles->first();
        $saldo = app(PresupuestoService::class)->consultarSaldo($base['carrera'], 2026);

        app(CompraService::class)->recibirPendientes($compra, [['detalle_id' => $detalle->id, 'cantidad' => 2, 'unidades' => $this->unidades($base, ['SN-4', 'SN-5'])]], $base['admin'], (string) Str::uuid());

        $this->assertSame('ingresada_inventario', $compra->fresh()->estado);
        $this->assertSame('5.00', $detalle->fresh()->cantidad_recibida);
        $this->assertDatabaseCount('equipos', 5);
        $this->assertSame(5, Equipo::pluck('codigo_barras')->unique()->count());
        $this->assertDatabaseCount('recepciones_compra', 2);
        $this->assertDatabaseCount('movimientos_presupuesto', 1);
        $this->assertSame($saldo, app(PresupuestoService::class)->consultarSaldo($base['carrera'], 2026));
    }

    public function test_se_puede_registrar_factura_sin_equipos_recibidos_y_completar_ficha_despues(): void
    {
        $base = $this->base();
        $linea = $this->linea($base, 2, []);
        unset($linea['ficha_equipo']);

        $compra = $this->compra($base, [$linea]);

        $this->assertSame('pendiente_recepcion', $compra->estado);
        $this->assertDatabaseEmpty('equipos');
        $this->assertDatabaseEmpty('recepciones_compra');
        app(CompraService::class)->recibirPendientes($compra, [['detalle_id' => $compra->detalles->first()->id, 'cantidad' => 2, 'ficha_equipo' => $base['ficha'], 'unidades' => $this->unidades($base, ['SN-1', 'SN-2'])]], $base['admin'], (string) Str::uuid());
        $this->assertDatabaseCount('equipos', 2);
        $this->assertDatabaseCount('movimientos_presupuesto', 1);
    }

    public function test_reenvio_de_la_misma_recepcion_es_idempotente(): void
    {
        $base = $this->base();
        $compra = $this->compra($base, [$this->linea($base, 2, [])]);
        $lineas = [['detalle_id' => $compra->detalles->first()->id, 'cantidad' => 2, 'ficha_equipo' => $base['ficha'], 'unidades' => $this->unidades($base, ['SN-1', 'SN-2'])]];
        $clave = (string) Str::uuid();

        $primera = app(CompraService::class)->recibirPendientes($compra, $lineas, $base['admin'], $clave);
        $repetida = app(CompraService::class)->recibirPendientes($compra, $lineas, $base['admin'], $clave);

        $this->assertSame($primera->id, $repetida->id);
        $this->assertDatabaseCount('equipos', 2);
        $this->assertDatabaseCount('recepciones_compra', 1);
        $this->assertDatabaseCount('movimientos_presupuesto', 1);
    }

    public function test_no_se_pueden_recibir_mas_unidades_que_las_pendientes(): void
    {
        $base = $this->base();
        $compra = $this->compra($base, [$this->linea($base, 2, ['SN-1'])]);

        try {
            app(CompraService::class)->recibirPendientes($compra, [['detalle_id' => $compra->detalles->first()->id, 'cantidad' => 2, 'unidades' => $this->unidades($base, ['SN-2', 'SN-3'])]], $base['admin'], (string) Str::uuid());
            $this->fail('Solo queda una unidad pendiente.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('recepcion', $e->errors());
        }
        $this->assertDatabaseCount('equipos', 1);
        $this->assertDatabaseCount('recepciones_compra', 1);
        $this->assertDatabaseCount('movimientos_presupuesto', 1);
    }

    public function test_series_duplicadas_en_el_lote_revierten_compra_y_cargo_presupuestario(): void
    {
        $base = $this->base();

        try {
            $this->compra($base, [$this->linea($base, 2, ['SN-1', ' sn-1 '])]);
            $this->fail('Las series deben ser únicas.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('recepcion', $e->errors());
        }
        $this->assertDatabaseEmpty('compras');
        $this->assertDatabaseEmpty('equipos');
        $this->assertDatabaseEmpty('movimientos_presupuesto');
        $this->assertSame(10000000.0, app(PresupuestoService::class)->consultarSaldo($base['carrera'], 2026));
    }

    public function test_serie_existente_no_genera_otra_recepcion_ni_otro_cargo(): void
    {
        $base = $this->base();
        $compra = $this->compra($base, [$this->linea($base, 2, ['SN-1'])]);

        try {
            app(CompraService::class)->recibirPendientes($compra, [['detalle_id' => $compra->detalles->first()->id, 'cantidad' => 1, 'unidades' => $this->unidades($base, ['sn-1'])]], $base['admin'], (string) Str::uuid());
            $this->fail('La serie ya existe.');
        } catch (ValidationException) {
            $this->assertSame('1.00', $compra->detalles->first()->fresh()->cantidad_recibida);
        }
        $this->assertDatabaseCount('equipos', 1);
        $this->assertDatabaseCount('recepciones_compra', 1);
        $this->assertDatabaseCount('movimientos_presupuesto', 1);
    }

    public function test_insumos_se_reciben_por_etapas_con_kardex_y_cargo_unico(): void
    {
        $base = $this->base();
        $insumo = Insumo::create(['codigo_barras' => 'INS-REC', 'nombre' => 'Cable de Prueba', 'unidad' => 'metro', 'stock_actual' => 10, 'ubicacion_id' => $base['ubicacion']->id]);
        $compra = $this->compra($base, [['tipo_item' => 'insumo', 'insumo_id' => $insumo->id, 'descripcion' => $insumo->nombre, 'cantidad' => 5.75, 'cantidad_recibida' => 2.5, 'costo_unitario' => 100, 'impuesto' => 0]]);
        $this->assertSame('12.50', $insumo->fresh()->stock_actual);

        app(CompraService::class)->recibirPendientes($compra, [['detalle_id' => $compra->detalles->first()->id, 'cantidad' => 3.25]], $base['admin'], (string) Str::uuid());

        $this->assertSame('15.75', $insumo->fresh()->stock_actual);
        $this->assertSame('ingresada_inventario', $compra->fresh()->estado);
        $this->assertDatabaseCount('movimientos_inventario', 2);
        $this->assertDatabaseCount('movimientos_presupuesto', 1);
        $this->assertNotNull($compra->movimientosInventario->first()->recepcion_compra_id);
    }

    public function test_total_documento_incorrecto_bloquea_el_ingreso(): void
    {
        $base = $this->base();
        $this->expectException(ValidationException::class);

        app(CompraService::class)->registrarCompraEIngreso([...$this->datos($base), 'monto_total_documento' => 1], [$this->linea($base, 1, [])], $base['admin']);
    }

    public function test_iva_se_refleja_en_total_de_factura_y_presupuesto(): void
    {
        $base = $this->base();

        $compra = app(CompraService::class)->registrarCompraEIngreso([...$this->datos($base), 'monto_total_documento' => 2380], [['tipo_item' => 'otro', 'descripcion' => 'Servicio de Prueba', 'cantidad' => 2, 'costo_unitario' => 1000, 'impuesto' => 380]], $base['admin']);

        $this->assertSame('2000.00', $compra->monto_neto);
        $this->assertSame('380.00', $compra->monto_iva);
        $this->assertSame('2380.00', $compra->monto_total);
        $this->assertSame(9997620.0, app(PresupuestoService::class)->consultarSaldo($base['carrera'], 2026));
    }

    public function test_descuento_por_linea_porcentual_recalcula_iva_ignora_descuento_global_y_descuenta_presupuesto_una_vez(): void
    {
        $base = $this->base();

        $compra = app(CompraService::class)->registrarCompraEIngreso(
            [...$this->datos($base), 'descuento' => 100, 'monto_total_documento' => 2142],
            [['tipo_item' => 'otro', 'descripcion' => 'Servicio de Prueba', 'cantidad' => 2, 'costo_unitario' => 1000, 'descuento_porcentaje' => 10, 'impuesto' => 380]],
            $base['admin']
        );

        $detalle = $compra->detalles->first();
        $this->assertSame('10.00', $detalle->descuento_porcentaje);
        $this->assertSame('200.00', $detalle->descuento_monto);
        $this->assertSame('342.00', $detalle->impuesto);
        $this->assertSame('1800.00', $compra->monto_neto);
        $this->assertSame('342.00', $compra->monto_iva);
        $this->assertSame('2142.00', $compra->monto_total);
        $this->assertSame('0.00', $compra->descuento);
        $this->assertSame(9997858.0, app(PresupuestoService::class)->consultarSaldo($base['carrera'], 2026));
        $this->assertDatabaseCount('movimientos_presupuesto', 1);
    }

    public function test_descuento_por_linea_fuera_de_rango_se_rechaza_sin_registrar_compra(): void
    {
        $base = $this->base();

        try {
            app(CompraService::class)->registrarCompraEIngreso(
                $this->datos($base),
                [['tipo_item' => 'otro', 'descripcion' => 'Servicio de Prueba', 'cantidad' => 1, 'costo_unitario' => 1000, 'descuento_porcentaje' => 101, 'impuesto' => 0]],
                $base['admin']
            );
            $this->fail('El descuento por línea superior al 100 % debía rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.0.descuento_porcentaje', $e->errors());
            $this->assertDatabaseEmpty('compras');
            $this->assertDatabaseEmpty('movimientos_presupuesto');
        }
    }

    public function test_panolero_y_docente_no_pueden_recibir_compras_por_accion_publica(): void
    {
        $base = $this->base();
        $compra = $this->compra($base, [$this->linea($base, 1, [])]);
        foreach (['encargado_panol', 'docente'] as $rol) {
            try {
                app(CompraService::class)->recibirPendientes($compra, [['detalle_id' => $compra->detalles->first()->id, 'cantidad' => 1, 'unidades' => $this->unidades($base, ['SN-1'])]], User::factory()->create(['rol' => $rol]), (string) Str::uuid());
                $this->fail('El rol no puede recibir facturas.');
            } catch (AuthorizationException) {
                $this->assertDatabaseEmpty('equipos');
            }
        }
    }

    public function test_respaldo_pdf_solo_se_entrega_con_sesion_permiso_y_compra_correcta(): void
    {
        Storage::fake('local');
        $base = $this->base();
        $compra = app(CompraService::class)->registrarCompraEIngreso($this->datos($base), [$this->linea($base, 1, [])], $base['admin'], FacturaPdfFixture::archivo());
        $documento = $compra->documentos->first();
        $url = $documento->url();
        $this->assertSame('local', $documento->disco());

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->panolero()->create())->get($url)->assertForbidden();
        $this->actingAs($base['admin'])->get($url)->assertOk();
        $otra = app(CompraService::class)->registrarCompraEIngreso([...$this->datos($base), 'numero_documento' => 'OTRA'], [$this->linea($base, 1, [])], $base['admin']);
        $this->get(route('admin.compras.documento', ['compra' => $otra, 'documento' => $documento]))->assertNotFound();
    }

    public function test_interfaz_registra_factura_y_completa_luego_las_unidades_pendientes(): void
    {
        $base = $this->base();
        $linea = $this->linea($base, 2, []);
        $linea['cantidad_recibida'] = 1;
        $component = Volt::actingAs($base['admin'])->test('pages.compras.index')->call('abrirModalIngreso')
            ->set('pasoActual', 2)->set('proveedor_id', $base['proveedor']->id)->set('carrera_id', $base['carrera']->id)
            ->set('numero_documento', 'UI-001')->set('fecha', '2026-11-23')->set('items', [$linea])
            ->call('prepararUnidades', 0)->assertSet('items.0.unidades.0.numero_serie', '')
            ->set('items.0.unidades.0.numero_serie', 'SN-1')->call('confirmarIngresoInventario')->assertHasNoErrors();
        $compra = Compra::firstOrFail();
        $this->assertSame('pendiente_recepcion', $compra->estado);

        $component->call('abrirRecepcion', $compra->id)->set('recepcionLineas.0.cantidad_recibida', 1)
            ->call('prepararUnidades', 0, true)->set('recepcionLineas.0.unidades.0.numero_serie', 'SN-2')
            ->call('confirmarRecepcion')->assertHasNoErrors()->assertSet('mostrarModalRecepcion', false);

        $this->assertSame('ingresada_inventario', $compra->fresh()->estado);
        $this->assertDatabaseCount('equipos', 2);
        $this->assertDatabaseCount('movimientos_presupuesto', 1);
    }

    public function test_wizard_filtra_por_categoria_subcategoria_marca_y_modelo(): void
    {
        $base = $this->base();
        $categoriaComputo = Categoria::create(['slug' => 'computo-filtro', 'nombre' => 'Cómputo Filtro', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $categoriaRedes = Categoria::create(['slug' => 'redes-filtro', 'nombre' => 'Redes Filtro', 'orden' => 2, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $subNotebooks = Subcategoria::create(['slug' => 'notebooks-filtro', 'nombre' => 'Notebooks Filtro', 'categoria_id' => $categoriaComputo->id, 'codigo_prefijo' => 'EQ-NBF', 'orden' => 1, 'activo' => true]);
        $subTablets = Subcategoria::create(['slug' => 'tablets-filtro', 'nombre' => 'Tablets Filtro', 'categoria_id' => $categoriaComputo->id, 'codigo_prefijo' => 'EQ-TBF', 'orden' => 2, 'activo' => true]);
        $subRouters = Subcategoria::create(['slug' => 'routers-filtro', 'nombre' => 'Routers Filtro', 'categoria_id' => $categoriaRedes->id, 'codigo_prefijo' => 'EQ-RTF', 'orden' => 1, 'activo' => true]);
        $modeloComputo = app(CatalogoService::class)->asegurarModelo('Marca Computo', 'Modelo Computo', $categoriaComputo->id, $subNotebooks->id);
        app(CatalogoService::class)->asegurarModelo('Marca Computo', 'Modelo Tablet', $categoriaComputo->id, $subTablets->id);
        $modeloRedes = app(CatalogoService::class)->asegurarModelo('Marca Redes', 'Modelo Redes', $categoriaRedes->id, $subRouters->id);
        $linea = $this->linea($base, 1, []);
        $linea['descripcion'] = 'Equipo de prueba';
        $linea['ficha_equipo'] = ['nombre' => 'Equipo de prueba', 'marca_id' => null, 'modelo_equipo_id' => null, 'categoria_id' => $categoriaComputo->id, 'subcategoria_id' => null];

        $component = Volt::actingAs($base['admin'])->test('pages.compras.index')
            ->call('abrirModalIngreso')->set('pasoActual', 2)->set('items', [$linea])
            ->assertSee('Notebooks Filtro')->assertSee('Tablets Filtro')
            ->assertSee('min="1" step="1"', false)
            ->assertSee('Marca Computo')->assertDontSee('Marca Redes')
            ->set('items.0.ficha_equipo.subcategoria_id', $subNotebooks->id)
            ->assertSet('items.0.ficha_equipo.marca_id', null)
            ->assertSet('items.0.ficha_equipo.modelo_equipo_id', null)
            ->assertSee('Notebooks Filtro')
            ->set('items.0.ficha_equipo.marca_id', $modeloComputo->marca_id)
            ->assertSee('Modelo Computo')->assertDontSee('Modelo Tablet')
            ->set('items.0.ficha_equipo.categoria_id', $categoriaRedes->id)
            ->assertSet('items.0.ficha_equipo.subcategoria_id', null)
            ->assertSet('items.0.ficha_equipo.marca_id', null)
            ->assertSet('items.0.ficha_equipo.modelo_equipo_id', null)
            ->assertSee('Routers Filtro')->assertSee('Marca Redes')->assertDontSee('Marca Computo')
            ->set('items.0.ficha_equipo.marca_id', $modeloRedes->marca_id)
            ->assertSee('Modelo Redes');
    }

    public function test_recepcion_rechaza_modelo_incoherente_con_categoria_o_marca(): void
    {
        $base = $this->base();
        $otraCategoria = Categoria::create(['slug' => 'incoherente', 'nombre' => 'Categoría Incoherente', 'orden' => 9, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $otroModelo = app(CatalogoService::class)->asegurarModelo('Marca Ajena', 'Modelo Ajeno', $otraCategoria->id);
        $compra = $this->compra($base, [$this->linea($base, 1, [])]);
        $detalleId = $compra->detalles->first()->id;

        $linea = $this->linea($base, 1, ['SN-INC-1']);
        $linea['detalle_id'] = $detalleId;
        $linea['ficha_equipo']['categoria_id'] = $otraCategoria->id;
        try {
            app(RecepcionCompraService::class)->registrar($compra, [$linea], $base['admin'], (string) Str::uuid());
            $this->fail('Debe rechazar un modelo de otra categoría.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('recepcion', $e->errors());
        }

        $linea = $this->linea($base, 1, ['SN-INC-2']);
        $linea['detalle_id'] = $detalleId;
        $linea['ficha_equipo']['marca_id'] = $otroModelo->marca_id;
        try {
            app(RecepcionCompraService::class)->registrar($compra, [$linea], $base['admin'], (string) Str::uuid());
            $this->fail('Debe rechazar una marca distinta a la del modelo.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('recepcion', $e->errors());
        }
    }

    public function test_recepcion_deriva_subcategoria_del_modelo_y_rechaza_una_distinta(): void
    {
        $base = $this->base();
        $compra = $this->compra($base, [$this->linea($base, 1, [])]);
        $detalleId = $compra->detalles->first()->id;

        $otraSub = Subcategoria::create(['slug' => 'tablets-recepcion', 'nombre' => 'Tablets Recepciones', 'categoria_id' => $base['categoria']->id, 'codigo_prefijo' => 'EQ-TBR', 'orden' => 2, 'activo' => true]);
        $linea = $this->linea($base, 1, ['SN-SUB-1']);
        $linea['detalle_id'] = $detalleId;
        $linea['ficha_equipo']['subcategoria_id'] = $otraSub->id;
        try {
            app(RecepcionCompraService::class)->registrar($compra, [$linea], $base['admin'], (string) Str::uuid());
            $this->fail('Debe rechazar una subcategoría distinta a la del modelo.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('recepcion', $e->errors());
        }

        $linea = $this->linea($base, 1, ['SN-SUB-2']);
        $linea['detalle_id'] = $detalleId;
        $linea['ficha_equipo']['subcategoria_id'] = null;
        app(RecepcionCompraService::class)->registrar($compra, [$linea], $base['admin'], (string) Str::uuid());

        $this->assertDatabaseHas('equipos', ['numero_serie' => 'SN-SUB-2', 'subcategoria_id' => $base['sub']->id]);
    }

    public function test_hash_repetido_en_otro_modulo_no_bloquea_el_respaldo_de_la_compra(): void
    {
        Storage::fake('local');
        $base = $this->base();
        $archivo = FacturaPdfFixture::archivo();
        $hash = hash_file('sha256', $archivo->getRealPath());
        Documento::create([
            'tipo' => 'informe_tecnico', 'ruta' => 'incidencias/otro.pdf', 'nombre_original' => 'otro.pdf',
            'hash_sha256' => $hash, 'documentable_type' => Falla::class, 'documentable_id' => 1,
            'subido_por' => $base['admin']->id, 'creado_en' => now(),
        ]);

        $compra = app(CompraService::class)->registrarCompraEIngreso(
            [...$this->datos($base), 'numero_documento' => 'OTRO-MODULO'],
            [$this->linea($base, 1, [])],
            $base['admin'],
            $archivo
        );

        $this->assertDatabaseCount('documentos', 2);
        $this->assertSame($hash, $compra->documentos->first()->hash_sha256);
    }

    private function base(): array
    {
        $admin = User::factory()->admin()->create();
        $carrera = Carrera::create(['codigo' => 'REC', 'nombre' => 'Carrera Recepciones', 'activa' => true]);
        $ubicacion = Ubicacion::create(['carrera_id' => $carrera->id, 'nombre' => 'Pañol Recepciones', 'tipo' => 'panol']);
        $proveedor = Proveedor::create(['rut' => '76.543.210-8', 'razon_social' => 'Proveedor Recepciones', 'correo' => 'recepcion@example.com', 'tipo' => 'insumos', 'activo' => true]);
        $categoria = Categoria::create(['slug' => 'computo-recepcion', 'nombre' => 'Cómputo Recepciones', 'orden' => 1, 'activo' => true, 'criticidad_sugerida' => 'media']);
        $sub = Subcategoria::create(['slug' => 'notebooks-recepcion', 'nombre' => 'Notebooks Recepciones', 'categoria_id' => $categoria->id, 'codigo_prefijo' => 'EQ-NB', 'orden' => 1, 'activo' => true]);
        $modelo = app(CatalogoService::class)->asegurarModelo('HP', 'ProBook 14', $categoria->id, $sub->id);
        app(PresupuestoService::class)->obtenerOCrearPresupuesto($carrera, 2026, 10000000);
        $ficha = ['nombre' => 'Notebook HP 14 Pulgadas', 'marca_id' => $modelo->marca_id, 'modelo_equipo_id' => $modelo->id, 'categoria_id' => $categoria->id, 'subcategoria_id' => $sub->id];

        return compact('admin', 'carrera', 'ubicacion', 'proveedor', 'categoria', 'sub', 'ficha');
    }

    private function datos(array $base): array
    {
        return ['proveedor_id' => $base['proveedor']->id, 'carrera_id' => $base['carrera']->id, 'numero_documento' => '000856', 'fecha' => '2026-11-23'];
    }

    private function unidades(array $base, array $series): array
    {
        return array_map(fn ($serie) => ['numero_serie' => $serie, 'ubicacion_id' => $base['ubicacion']->id, 'reservado_clases' => false], $series);
    }

    private function linea(array $base, int $cantidad, array $series): array
    {
        return ['tipo_item' => 'equipo', 'descripcion' => 'Notebook HP 14 Pulgadas', 'cantidad' => $cantidad, 'costo_unitario' => 650000, 'impuesto' => round($cantidad * 650000 * 0.19), 'cantidad_recibida' => count($series), 'unidades' => $this->unidades($base, $series), 'ficha_equipo' => $base['ficha'], 'ubicacion_id' => $base['ubicacion']->id];
    }

    private function compra(array $base, array $lineas): Compra
    {
        return app(CompraService::class)->registrarCompraEIngreso($this->datos($base), $lineas, $base['admin']);
    }
}
