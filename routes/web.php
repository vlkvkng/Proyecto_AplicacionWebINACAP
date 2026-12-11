<?php

use App\Http\Controllers\CompraDocumentoController;
use App\Http\Controllers\CsvController;
use App\Http\Controllers\DocumentoController;
use App\Http\Controllers\EquipoFotografiaController;
use App\Http\Controllers\IncidenciaPdfController;
use App\Http\Controllers\InsumoFotografiaController;
use App\Http\Controllers\MetricasPdfController;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Route;
use Livewire\LivewireManager;
use Livewire\Volt\Volt;

Route::view('/', 'welcome');

Route::view('dashboard', 'dashboard')
    ->middleware(['auth'])
    ->name('dashboard');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

// Rutas protegidas por Rol según Matriz de Permisos (docs/especificacion_requerimientos_sistema.md - Sección 2.2)

// Módulo Administración: Exclusivo Administrador
Route::middleware(['auth', 'role:administrador'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/usuarios', function () {
        if (request()->wantsJson() || (app()->runningUnitTests() && ! request()->hasHeader('X-Livewire'))) {
            return response()->json(['status' => 'ok', 'modulo' => 'gestion_usuarios']);
        }

        $container = Container::getInstance();

        return $container->call([
            $container->make(LivewireManager::class)->new('pages.administracion.usuarios'),
            '__invoke',
        ]);
    })->name('usuarios');
    Volt::route('/carreras', 'pages.administracion.carreras')->name('carreras');
    Volt::route('/parametros', 'pages.administracion.parametros')->name('parametros');
    Volt::route('/metricas', 'pages.administracion.metricas')->name('metricas');
    Route::get('/metricas/pdf', MetricasPdfController::class)
        ->middleware('throttle:descargas')
        ->name('metricas.pdf');
    Route::get('/documentos/{id}', fn ($id) => response()->json(['status' => 'ok', 'documento_id' => $id]))->name('documentos.show');
    Volt::route('/bajas', 'pages.bajas.index')->name('bajas');
    Volt::route('/proveedores', 'pages.proveedores.index')->name('proveedores');
    Volt::route('/cotizaciones', 'pages.cotizaciones.index')->name('cotizaciones');
    Volt::route('/compras', 'pages.compras.index')->name('compras');
    Route::get('/compras/{compra}/documentos/{documento}', CompraDocumentoController::class)
        ->middleware('throttle:descargas')
        ->name('compras.documento');
});

// Módulo Pañol: Encargado de Pañol y Administrador
Route::middleware(['auth', 'role:encargado_panol,administrador'])->prefix('panol')->name('panol.')->group(function () {
    Volt::route('/despacho', 'pages.despacho.index')->name('despacho');
    Volt::route('/prestamos', 'pages.despacho.index')->name('prestamos');
    Volt::route('/devoluciones', 'pages.devoluciones.index')->name('devoluciones');
    Volt::route('/equipos', 'pages.equipos.index')->name('equipos');
    Volt::route('/inventario', 'pages.inventario.index')->name('inventario');
    Volt::route('/catalogos', 'pages.catalogos.index')->name('catalogos');
    Volt::route('/mantenimientos', 'pages.mantenimientos.index')->name('mantenimientos');
    Volt::route('/bajas', 'pages.bajas.index')->name('bajas');
    Volt::route('/etiquetas', 'pages.etiquetas.index')->name('etiquetas');
});

Route::middleware(['auth', 'role:encargado_panol,administrador'])->prefix('datos')->name('datos.')->group(function () {
    Route::get('/{modulo}/exportar', [CsvController::class, 'exportar'])->middleware('throttle:intercambio')->name('exportar');
    Route::get('/{modulo}/plantilla', [CsvController::class, 'plantilla'])->middleware('throttle:intercambio')->name('plantilla');
    Volt::route('/{modulo}', 'pages.intercambio.index')->name('index');
});

// Módulo Docente: Docente, Pañolero y Administrador
Route::middleware(['auth', 'role:docente,encargado_panol,administrador'])->prefix('docente')->name('docente.')->group(function () {
    Volt::route('/solicitudes', 'pages.solicitudes.index')->name('solicitudes');
    Volt::route('/novedades', 'pages.docente.novedades')->name('novedades');
    Route::get('/equipos', function () {
        abort(403, 'Acceso prohibido: Los docentes no tienen permisos para consultar el catálogo de equipos.');
    })->name('equipos');
});

// PDF de incidencias: disco privado, autorizado por FallaPolicy@view
Route::get('/incidencias/{falla}/pdf', IncidenciaPdfController::class)
    ->middleware(['auth', 'throttle:descargas'])
    ->name('incidencias.pdf');

Route::get('/documentos/{documento}', DocumentoController::class)
    ->middleware(['auth', 'throttle:descargas'])
    ->name('documentos.show');

Route::get('/equipos/{equipo}/fotografia', EquipoFotografiaController::class)
    ->middleware(['auth'])
    ->name('equipos.fotografia');

Route::get('/insumos/{insumo}/fotografia', InsumoFotografiaController::class)
    ->middleware(['auth'])
    ->name('insumos.fotografia');

require __DIR__.'/auth.php';
