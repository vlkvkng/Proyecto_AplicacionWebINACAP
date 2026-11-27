<?php

namespace App\Services;

use App\Models\AreaProveedor;
use App\Models\Carrera;
use App\Models\Equipo;
use App\Models\Insumo;
use App\Models\Marca;
use App\Models\ModeloEquipo;
use App\Models\Proveedor;
use App\Models\Ubicacion;
use App\Models\UnidadMedida;

class EsquemaCsv
{
    public const MODULOS = [
        'equipos' => 'Equipos', 'insumos' => 'Insumos', 'carreras' => 'Carreras',
        'marcas' => 'Marcas', 'modelos' => 'Modelos', 'unidades' => 'Unidades de medida',
        'ubicaciones' => 'Ubicaciones', 'areas' => 'Áreas de proveedores', 'proveedores' => 'Proveedores',
        'prestamos_vigentes' => 'Préstamos vigentes', 'historial_prestamos' => 'Historial de préstamos', 'metricas' => 'Métricas',
    ];

    public const MODELOS = [
        'equipos' => Equipo::class, 'insumos' => Insumo::class, 'carreras' => Carrera::class,
        'marcas' => Marca::class, 'modelos' => ModeloEquipo::class, 'unidades' => UnidadMedida::class,
        'ubicaciones' => Ubicacion::class, 'areas' => AreaProveedor::class, 'proveedores' => Proveedor::class,
    ];

    public const COLUMNAS = [
        'equipos' => ['codigo_barras', 'nombre', 'marca', 'modelo', 'numero_serie', 'categoria', 'subcategoria', 'carrera_codigo', 'ubicacion_ruta', 'criticidad', 'fecha_adquisicion', 'reservado_clases'],
        'insumos' => ['codigo_barras', 'nombre', 'unidad', 'es_retornable', 'stock_actual', 'stock_minimo', 'stock_minimo_clases', 'carrera_codigo', 'ubicacion_ruta'],
        'carreras' => ['codigo', 'nombre', 'activa'],
        'marcas' => ['nombre', 'activo'],
        'modelos' => ['marca', 'modelo', 'categoria', 'subcategoria', 'reserva_clases', 'activo'],
        'unidades' => ['nombre', 'abreviatura', 'permite_decimales', 'activo'],
        'ubicaciones' => ['carrera_codigo', 'ubicacion_ruta', 'tipo'],
        'areas' => ['nombre', 'activo'],
        'proveedores' => ['rut', 'razon_social', 'correo', 'telefono', 'tipo', 'activo', 'carreras', 'areas'],
        'prestamos_vigentes' => ['entrega_folio', 'solicitud_folio', 'solicitante', 'receptor', 'receptor_tipo', 'receptor_rut', 'entregado_por', 'fecha_entrega', 'devolucion_acordada', 'ultima_devolucion', 'estado_solicitud', 'vencido', 'materiales_solicitud'],
        'historial_prestamos' => ['entrega_folio', 'solicitud_folio', 'solicitante', 'receptor', 'receptor_tipo', 'receptor_rut', 'entregado_por', 'fecha_entrega', 'devolucion_acordada', 'ultima_devolucion', 'estado_solicitud', 'vencido', 'materiales_solicitud'],
        'metricas' => ['seccion', 'indicador', 'detalle', 'valor', 'unidad', 'periodo', 'generado_en'],
    ];

    public const INFORMATIVAS = ['equipos' => ['estado', 'fotografia', 'etiqueta_impresa']];

    public static function comprobar(string $modulo): void
    {
        abort_unless(isset(self::MODULOS[$modulo]), 404);
    }

    public static function columnas(string $modulo, bool $plantilla = false): array
    {
        self::comprobar($modulo);

        return [...self::COLUMNAS[$modulo], ...($plantilla ? [] : (self::INFORMATIVAS[$modulo] ?? []))];
    }
}
