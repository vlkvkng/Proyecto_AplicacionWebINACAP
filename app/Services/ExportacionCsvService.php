<?php

namespace App\Services;

use App\Models\Entrega;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportacionCsvService
{
    public function __construct(private CsvService $csv, private ReferenciasCsvService $referencias) {}

    public function descargar(string $modulo, array $filtros = []): StreamedResponse
    {
        EsquemaCsv::comprobar($modulo);
        Gate::authorize('datos.exportar', $modulo);
        $filtros = $this->validarFiltros($filtros);
        $this->referencias->reiniciar();

        return $this->csv->descargar($modulo.'_'.now()->format('Y-m-d_His').'.csv', EsquemaCsv::columnas($modulo), $this->filas($modulo, $filtros));
    }

    public function plantilla(string $modulo): StreamedResponse
    {
        EsquemaCsv::comprobar($modulo);
        Gate::authorize('datos.importar', $modulo);

        return $this->csv->descargar('plantilla_'.$modulo.'.csv', EsquemaCsv::columnas($modulo, true), []);
    }

    private function validarFiltros(array $filtros): array
    {
        return Validator::make($filtros, [
            'q' => 'nullable|string|max:255', 'estado' => 'nullable|string|max:50', 'tipo' => 'nullable|string|max:50',
            'categoria_id' => 'nullable|integer', 'subcategoria_id' => 'nullable|integer', 'ubicacion_id' => 'nullable|integer',
            'carrera_id' => 'nullable|integer', 'area_id' => 'nullable|integer', 'solo_activos' => 'nullable|boolean',
            'solo_criticos' => 'nullable|boolean', 'vencidos' => 'nullable|boolean',
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => ['nullable', 'date_format:Y-m-d', ...(! empty($filtros['desde']) ? ['after_or_equal:desde'] : [])],
            'periodo' => ['nullable', Rule::in(['30_dias', 'semestre', 'anio', 'historico'])],
            'tab' => ['nullable', Rule::in(['demanda', 'confiabilidad', 'presupuesto', 'todas'])],
        ])->validate();
    }

    private function filas(string $modulo, array $filtros): \Generator
    {
        if ($modulo === 'metricas') {
            yield from $this->metricas($filtros);

            return;
        }
        foreach ($this->consulta($modulo, $filtros)->lazyById(200) as $registro) {
            yield $this->fila($modulo, $registro);
        }
    }

    private function consulta(string $modulo, array $filtros): Builder
    {
        $q = trim($filtros['q'] ?? '');
        if (in_array($modulo, ['prestamos_vigentes', 'historial_prestamos'], true)) {
            $query = Entrega::with(['solicitud.solicitante', 'solicitud.detalles.equipo', 'solicitud.detalles.insumo', 'entregador', 'devoluciones']);
            if ($modulo === 'prestamos_vigentes' || ($filtros['vencidos'] ?? false)) {
                $query->whereHas('solicitud', fn ($solicitud) => $solicitud->where('estado', 'entregada_abierta'));
            }
            if ($filtros['vencidos'] ?? false) {
                $query->where('receptor_tipo', 'estudiante')->whereNotNull('hora_devolucion_acordada')
                    ->where(fn ($vencida) => $vencida->whereDate('fecha_entrega', '<', now()->toDateString())
                        ->orWhere(fn ($hoy) => $hoy->whereDate('fecha_entrega', now()->toDateString())->where('hora_devolucion_acordada', '<', now()->format('H:i:s'))));
            }
            if ($q !== '') {
                $query->where(fn ($busqueda) => $busqueda->whereRaw('LOWER(receptor_nombre) LIKE ?', ['%'.mb_strtolower($q).'%'])
                    ->orWhereRaw('LOWER(receptor_credencial_rut) LIKE ?', ['%'.mb_strtolower($q).'%'])
                    ->orWhereHas('solicitud.solicitante', fn ($usuario) => $usuario->whereRaw('LOWER(nombre) LIKE ?', ['%'.mb_strtolower($q).'%'])->orWhereRaw('LOWER(email) LIKE ?', ['%'.mb_strtolower($q).'%']))
                    ->orWhereHas('solicitud.detalles.equipo', fn ($equipo) => $equipo->whereRaw('LOWER(nombre) LIKE ?', ['%'.mb_strtolower($q).'%'])->orWhereRaw('LOWER(codigo_barras) LIKE ?', ['%'.mb_strtolower($q).'%']))
                    ->orWhereHas('solicitud.detalles.insumo', fn ($insumo) => $insumo->whereRaw('LOWER(nombre) LIKE ?', ['%'.mb_strtolower($q).'%'])->orWhereRaw('LOWER(codigo_barras) LIKE ?', ['%'.mb_strtolower($q).'%']))
                    ->when(ctype_digit($q), fn ($id) => $id->orWhere('id', (int) $q)));
            }
            $query->when($filtros['desde'] ?? null, fn ($consulta, $desde) => $consulta->where('fecha_entrega', '>=', Carbon::parse($desde)->startOfDay()))
                ->when($filtros['hasta'] ?? null, fn ($consulta, $hasta) => $consulta->where('fecha_entrega', '<=', Carbon::parse($hasta)->endOfDay()));

            return $query;
        }

        $clase = EsquemaCsv::MODELOS[$modulo];
        $query = $clase::query();
        $relaciones = match ($modulo) {
            'equipos' => ['categoria', 'subcategoria', 'ubicacion.carrera'],
            'insumos' => ['ubicacion.carrera'], 'modelos' => ['marca', 'categoria', 'subcategoria'],
            'proveedores' => ['carreras', 'areas'], 'ubicaciones' => ['carrera'], default => [],
        };
        $query->with($relaciones);
        $campos = match ($modulo) {
            'equipos' => ['nombre', 'codigo_barras', 'marca', 'modelo', 'numero_serie'],
            'insumos' => ['nombre', 'codigo_barras'], 'proveedores' => ['razon_social', 'rut', 'correo'],
            'carreras' => ['nombre', 'codigo'], default => ['nombre'],
        };
        if ($q !== '') {
            $query->where(function ($busqueda) use ($campos, $q, $modulo) {
                foreach ($campos as $campo) {
                    if (in_array($modulo, ['marcas', 'modelos', 'unidades', 'areas', 'ubicaciones'], true)) {
                        $busqueda->orWhereRaw('LOWER('.$campo.') LIKE ?', ['%'.mb_strtolower($q).'%']);
                    } else {
                        $busqueda->orWhere($campo, 'LIKE', '%'.$q.'%');
                    }
                }
                if ($modulo === 'equipos') {
                    $busqueda->orWhereHas('categoria', fn ($categoria) => $categoria->where('nombre', 'LIKE', '%'.$q.'%'))
                        ->orWhereHas('subcategoria', fn ($subcategoria) => $subcategoria->where('nombre', 'LIKE', '%'.$q.'%'));
                }
            });
        }
        if ($modulo === 'equipos') {
            foreach (['categoria_id', 'subcategoria_id', 'ubicacion_id'] as $campo) {
                $query->when($filtros[$campo] ?? null, fn ($consulta, $valor) => $consulta->where($campo, $valor));
            }
            $query->when($filtros['estado'] ?? null, fn ($consulta, $estado) => $consulta->where('estado', $estado));
        } elseif ($modulo === 'insumos') {
            $query->when($filtros['ubicacion_id'] ?? null, fn ($consulta, $id) => $consulta->where('ubicacion_id', $id));
            if ($filtros['solo_criticos'] ?? false) {
                $query->whereColumn('stock_actual', '<=', 'stock_minimo');
            }
        } elseif ($modulo === 'proveedores') {
            if ($filtros['tipo'] ?? null) {
                $query->whereIn('tipo', in_array($filtros['tipo'], ['insumos', 'equipos', 'mantenimiento'], true) ? [$filtros['tipo'], 'ambos'] : [$filtros['tipo']]);
            }
            $query->when($filtros['area_id'] ?? null, fn ($consulta, $id) => $consulta->whereHas('areas', fn ($area) => $area->where('areas_proveedor.id', $id)));
            $query->when($filtros['carrera_id'] ?? null, fn ($consulta, $id) => $consulta->where(fn ($carrera) => $carrera->whereHas('carreras', fn ($relacion) => $relacion->where('carreras.id', $id))->orDoesntHave('carreras')));
        }
        if (($filtros['solo_activos'] ?? false) && ! in_array($modulo, ['equipos', 'insumos', 'ubicaciones'], true)) {
            $query->where($modulo === 'carreras' ? 'activa' : 'activo', true);
        }

        return $query;
    }

    private function fila(string $modulo, $registro): array
    {
        if (in_array($modulo, ['prestamos_vigentes', 'historial_prestamos'], true)) {
            $devolucion = $registro->devoluciones->max('fecha_devolucion');

            return [
                'entrega_folio' => $registro->id, 'solicitud_folio' => $registro->solicitud_id,
                'solicitante' => $registro->solicitud?->solicitante?->nombre, 'receptor' => $registro->receptor_nombre,
                'receptor_tipo' => $registro->receptor_tipo, 'receptor_rut' => $registro->receptor_credencial_rut,
                'entregado_por' => $registro->entregador?->nombre, 'fecha_entrega' => $registro->fecha_entrega?->format('Y-m-d H:i:s'),
                'devolucion_acordada' => $registro->fecha_hora_acordada?->format('Y-m-d H:i:s'),
                'ultima_devolucion' => $devolucion?->format('Y-m-d H:i:s'), 'estado_solicitud' => $registro->solicitud?->estado,
                'vencido' => $registro->solicitud?->estado === 'entregada_abierta' && $registro->esta_vencida,
                'materiales_solicitud' => $this->csv->unirLista($registro->solicitud?->detalles->map(fn ($detalle) => ($detalle->equipo?->codigo_barras ?? $detalle->insumo?->codigo_barras).' — '.($detalle->equipo?->nombre ?? $detalle->insumo?->nombre))->all() ?? []),
            ];
        }
        $datos = $registro->getAttributes();
        if (in_array($modulo, ['equipos', 'insumos'], true)) {
            $datos['carrera_codigo'] = $registro->ubicacion?->carrera?->codigo;
            $datos['ubicacion_ruta'] = $registro->ubicacion ? $this->referencias->ruta($registro->ubicacion) : '';
        }
        if ($modulo === 'equipos') {
            $datos['categoria'] = $registro->categoria?->slug;
            $datos['subcategoria'] = $registro->subcategoria?->slug;
            $datos['fecha_adquisicion'] = $registro->fecha_adquisicion?->format('Y-m-d');
        } elseif ($modulo === 'modelos') {
            $datos['marca'] = $registro->marca->nombre;
            $datos['modelo'] = $registro->nombre;
            $datos['categoria'] = $registro->categoria?->slug;
            $datos['subcategoria'] = $registro->subcategoria?->slug;
        } elseif ($modulo === 'ubicaciones') {
            $datos['carrera_codigo'] = $registro->carrera?->codigo;
            $datos['ubicacion_ruta'] = $this->referencias->ruta($registro);
        } elseif ($modulo === 'proveedores') {
            $datos['carreras'] = $this->csv->unirLista($registro->carreras->pluck('codigo')->all());
            $datos['areas'] = $this->csv->unirLista($registro->areas->pluck('nombre')->all());
        }

        return $datos;
    }

    private function metricas(array $filtros): \Generator
    {
        $service = app(DashboardMetricasService::class);
        $periodo = $filtros['periodo'] ?? '30_dias';
        $tab = $filtros['tab'] ?? 'todas';
        $generado = now()->format('Y-m-d H:i:s');
        $fila = fn ($seccion, $indicador, $detalle, $valor, $unidad = 'cantidad') => compact('seccion', 'indicador', 'detalle', 'valor', 'unidad') + ['periodo' => $periodo, 'generado_en' => $generado];
        foreach (['resumen' => $service->obtenerResumenGeneral($periodo), 'puntualidad' => $service->obtenerMetricasPuntualidadEstudiantes($periodo)] as $seccion => $datos) {
            foreach ($datos as $indicador => $valor) {
                yield $fila($seccion, $indicador, '', $valor, str_contains($indicador, 'porcentaje') ? '%' : 'cantidad');
            }
        }
        if (in_array($tab, ['demanda', 'todas'], true)) {
            foreach ($service->obtenerDistribucionHoraria($periodo)['horas'] as $hora) {
                yield $fila('demanda', 'entregas_por_hora', $hora['hora'], $hora['total']);
            }
            foreach ($service->obtenerTopMateriales(5, $periodo) as $tipo => $materiales) {
                foreach ($materiales as $material) {
                    yield $fila('demanda', 'top_'.$tipo, $material->nombre, $tipo === 'equipos' ? $material->veces_pedido : $material->total_entregado, $tipo === 'equipos' ? 'solicitudes' : $material->unidad);
                }
            }
        }
        if (in_array($tab, ['confiabilidad', 'todas'], true)) {
            foreach ($service->obtenerResumenMantenimientosYBajas($periodo) as $indicador => $valor) {
                yield $fila('confiabilidad', $indicador, '', $valor);
            }
            foreach ($service->obtenerTopEquiposConFallas(8, $periodo) as $falla) {
                yield $fila('confiabilidad', 'fallas_por_equipo', $falla->equipo?->codigo_barras.' — '.$falla->equipo?->nombre, $falla->total_fallas);
            }
        }
        if (in_array($tab, ['presupuesto', 'todas'], true)) {
            $presupuesto = $service->obtenerMetricasPresupuestosYCompras($periodo);
            foreach ($presupuesto as $indicador => $valor) {
                if ($indicador !== 'carreras') {
                    yield $fila('presupuesto', $indicador, '', $valor, str_contains($indicador, 'porcentaje') ? '%' : (str_contains($indicador, 'monto') || str_starts_with($indicador, 'total_') && ! str_contains($indicador, 'compras') ? 'CLP' : 'cantidad'));
                }
            }
            foreach ($presupuesto['carreras'] as $carrera) {
                foreach (['monto_asignado', 'saldo_actual', 'monto_ejecutado', 'porcentaje_ejecutado'] as $indicador) {
                    yield $fila('presupuesto_por_carrera', $indicador, $carrera['carrera_codigo'].' — '.$carrera['carrera_nombre'], $carrera[$indicador], $indicador === 'porcentaje_ejecutado' ? '%' : 'CLP');
                }
            }
        }
    }
}
