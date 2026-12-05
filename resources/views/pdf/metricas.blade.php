@extends('pdf.layouts.reporte')

@php
    use App\Services\FormatoHelper;

    $etiquetaPeriodo = match ($periodo) {
        '30_dias' => 'Últimos 30 días',
        'semestre' => 'Último Semestre',
        'anio' => 'Último Año',
        default => 'Histórico Completo',
    };

    $generadoEn = now()->format('d/m/Y H:i:s');
@endphp

@section('titulo', 'Reporte Ejecutivo de Métricas - Pañol INACAP Temuco')
@section('encabezado_titulo', 'REPORTE EJECUTIVO DE MÉTRICAS')
@section('encabezado_folio', 'PERÍODO: '.mb_strtoupper($etiquetaPeriodo))
@section('encabezado_fecha', 'Generado: '.$generadoEn.' hrs · Emitido por: '.$emisor->name)
@section('encabezado_badges')
    <span class="badge badge-slate">Año Presupuestario {{ $resumenPresupuesto['anio'] }}</span>
@endsection

@section('pie_nota', 'Reporte gerencial consolidado · Cifras expresadas en Pesos Chilenos (CLP) sin decimales.')

@section('contenido')
    {{-- KPIs Principales --}}
    <table class="summary-strip avoid-break">
        <tr>
            <td class="summary-cell" style="width: 25%;">
                <div class="summary-label">Puntualidad</div>
                <div class="summary-value" style="font-size: 13pt; color: {{ $puntualidad['porcentaje_a_tiempo'] >= 90 ? '#065F46' : '#92400E' }};">
                    {{ number_format($puntualidad['porcentaje_a_tiempo'], 1, ',', '.') }}%
                </div>
                <div class="summary-sub">{{ $puntualidad['a_tiempo'] }} a tiempo · {{ $puntualidad['con_retraso'] }} atrasadas</div>
            </td>
            <td class="summary-cell" style="width: 25%;">
                <div class="summary-label">Préstamos</div>
                <div class="summary-value" style="font-size: 13pt;">
                    {{ number_format($resumenGeneral['total_prestamos'], 0, ',', '.') }}
                </div>
                <div class="summary-sub">Entregas en ventanilla</div>
            </td>
            <td class="summary-cell" style="width: 25%;">
                <div class="summary-label">Fallas / Averías</div>
                <div class="summary-value" style="font-size: 13pt; color: #92400E;">
                    {{ number_format($resumenGeneral['total_fallas'], 0, ',', '.') }}
                </div>
                <div class="summary-sub">Reportes técnicos</div>
            </td>
            <td class="summary-cell" style="width: 25%;">
                <div class="summary-label">Mora Activa</div>
                <div class="summary-value" style="font-size: 13pt; color: {{ $puntualidad['retrasos_activos'] > 0 ? '#991B1B' : '#065F46' }};">
                    {{ $puntualidad['retrasos_activos'] }}
                </div>
                <div class="summary-sub">{{ $puntualidad['retrasos_activos'] > 0 ? 'Con hora cumplida' : 'Sin mora vigente' }}</div>
            </td>
        </tr>
    </table>

    {{-- Sección 1: Demanda y Materiales Más Solicitados --}}
    <div class="section">
        <h2 class="section-title">1. Operación y Materiales Más Solicitados</h2>
        <table class="grid-table">
            <tr>
                <td style="width: 49%; padding-right: 6px;">
                    <div class="card avoid-break">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Top Equipos Solicitados</th>
                                    <th class="text-right" style="width: 24%;">Préstamos</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($topMateriales['equipos'] as $eq)
                                    <tr>
                                        <td>
                                            <strong>{{ $eq->nombre }}</strong>
                                            <div style="font-size: 7.2pt; color: #64748B;">{{ trim(($eq->marca ?? '').' '.($eq->modelo ?? '')) }}</div>
                                        </td>
                                        <td class="text-right"><strong>{{ $eq->veces_pedido }}</strong></td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="2" class="text-center" style="color: #64748B;">Sin préstamos de equipos en el período.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </td>
                <td style="width: 51%; padding-left: 6px;">
                    <div class="card avoid-break">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Top Insumos Entregados</th>
                                    <th class="text-right" style="width: 28%;">Cantidad</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($topMateriales['insumos'] as $ins)
                                    <tr>
                                        <td>
                                            <strong>{{ $ins->nombre }}</strong>
                                            <div style="font-size: 7.2pt; color: #64748B;">Unidad: {{ $ins->unidad }}</div>
                                        </td>
                                        <td class="text-right"><strong>{{ FormatoHelper::formatearCantidad($ins->total_entregado, true) }}</strong></td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="2" class="text-center" style="color: #64748B;">Sin entregas de insumos en el período.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </td>
            </tr>
        </table>
    </div>

    {{-- Sección 2: Distribución Horaria de Atenciones --}}
    <div class="section avoid-break">
        <h2 class="section-title">2. Distribución Horaria en Ventanilla (08:00 a 21:00 hrs)</h2>
        <div class="card">
            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 14%;">Bloque</th>
                        <th style="width: 66%;">Intensidad Relativa de Demanda ({{ $distribucionHoraria['total_entregas'] }} entregas)</th>
                        <th class="text-right" style="width: 20%;">Atenciones</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($distribucionHoraria['horas'] as $bloque)
                        <tr>
                            <td class="mono"><strong>{{ $bloque['hora'] }}</strong></td>
                            <td>
                                <div class="progress-track">
                                    <div
                                        class="progress-fill"
                                        style="width: {{ max(0, min(100, $bloque['porcentaje'])) }}%; background-color: {{ $bloque['es_punta'] ? '#CC0000' : '#475569' }};"
                                    ></div>
                                </div>
                            </td>
                            <td class="text-right">
                                <strong>{{ $bloque['total'] }}</strong>
                                @if($bloque['es_punta'])
                                    <span class="badge badge-red" style="margin-left: 4px; font-size: 6.4pt;">Punta</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    {{-- Sección 3: Confiabilidad de Equipos, Mantenimientos y Flota --}}
    <div class="section">
        <h2 class="section-title">3. Confiabilidad, Mantenimientos y Salud de Flota</h2>
        <table class="grid-table">
            <tr>
                <td style="width: 58%; padding-right: 6px;">
                    <div class="card avoid-break">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Equipos con Más Fallas</th>
                                    <th>Código</th>
                                    <th class="text-right" style="width: 18%;">Fallas</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($topFallas as $fila)
                                    <tr>
                                        <td>
                                            <strong>{{ $fila->equipo?->nombre ?? 'Equipo eliminado' }}</strong>
                                            <div style="font-size: 7.2pt; color: #64748B;">Estado: {{ ucfirst(str_replace('_', ' ', $fila->equipo?->estado ?? '-')) }}</div>
                                        </td>
                                        <td class="mono" style="font-size: 7.5pt;">{{ $fila->equipo?->codigo_barras ?? '-' }}</td>
                                        <td class="text-right"><span class="badge badge-red">{{ $fila->total_fallas }}</span></td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="3" class="text-center" style="color: #64748B;">Sin fallas registradas en el período.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </td>
                <td style="width: 42%; padding-left: 6px;">
                    <div class="card avoid-break">
                        <table class="kv-table">
                            <tr>
                                <td style="background-color: #F8FAFC;"><span class="kv-label">Mantenimientos Preventivos</span><span class="kv-value">{{ $resumenMantenimientos['mantenimientos_preventivos'] }}</span></td>
                                <td style="background-color: #F8FAFC;"><span class="kv-label">Correctivos</span><span class="kv-value">{{ $resumenMantenimientos['mantenimientos_correctivos'] }}</span></td>
                            </tr>
                            <tr>
                                <td><span class="kv-label">Realizados</span><span class="kv-value" style="color: #065F46;">{{ $resumenMantenimientos['mantenimientos_realizados'] }}</span></td>
                                <td><span class="kv-label">Pendientes / Vencidos</span><span class="kv-value" style="color: #92400E;">{{ $resumenMantenimientos['mantenimientos_pendientes'] }}</span></td>
                            </tr>
                            <tr>
                                <td style="background-color: #F8FAFC;"><span class="kv-label">Equipos Operativos</span><span class="kv-value" style="color: #065F46;">{{ $resumenMantenimientos['equipos_activos'] }}</span></td>
                                <td style="background-color: #F8FAFC;"><span class="kv-label">En Mantenimiento</span><span class="kv-value" style="color: #92400E;">{{ $resumenMantenimientos['equipos_en_mantenimiento'] }}</span></td>
                            </tr>
                            <tr>
                                <td><span class="kv-label">Bajas Propuestas</span><span class="kv-value" style="color: #991B1B;">{{ $resumenMantenimientos['bajas_propuestas'] }}</span></td>
                                <td><span class="kv-label">Bajas Aprobadas</span><span class="kv-value">{{ $resumenMantenimientos['bajas_aprobadas'] }}</span></td>
                            </tr>
                        </table>
                    </div>
                </td>
            </tr>
        </table>
    </div>

    {{-- Sección 4: Ejecución Presupuestaria y Compras --}}
    <div class="section avoid-break">
        <h2 class="section-title">4. Ejecución Presupuestaria ({{ $resumenPresupuesto['anio'] }}) y Compras del Período</h2>
        <div class="card-muted" style="margin-bottom: 8px;">
            <table class="kv-table">
                <tr>
                    <td style="width: 33.3%;">
                        <span class="kv-label">Presupuesto Anual Asignado</span>
                        <span class="kv-value">{{ FormatoHelper::formatearMoneda($resumenPresupuesto['total_asignado']) }}</span>
                    </td>
                    <td style="width: 33.3%;">
                        <span class="kv-label">Saldo Disponible Vigente</span>
                        <span class="kv-value" style="color: #065F46;">{{ FormatoHelper::formatearMoneda($resumenPresupuesto['total_saldo']) }}</span>
                        <span class="kv-subvalue">({{ number_format($resumenPresupuesto['porcentaje_ejecutado'], 1, ',', '.') }}% ejecutado)</span>
                    </td>
                    <td style="width: 33.4%;">
                        <span class="kv-label">Compras Registradas (Período)</span>
                        <span class="kv-value" style="color: #CC0000;">{{ FormatoHelper::formatearMoneda($resumenPresupuesto['monto_compras_periodo']) }}</span>
                        <span class="kv-subvalue">{{ $resumenPresupuesto['total_compras_periodo'] }} documentos válidos</span>
                    </td>
                </tr>
            </table>
        </div>

        <div class="card">
            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 12%;">Código</th>
                        <th style="width: 28%;">Carrera</th>
                        <th class="text-right" style="width: 16%;">Asignado</th>
                        <th class="text-right" style="width: 16%;">Ejecutado</th>
                        <th class="text-right" style="width: 16%;">Saldo</th>
                        <th style="width: 12%;">Uso %</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($resumenPresupuesto['carreras'] as $carreraItem)
                        @php
                            $pct = $carreraItem['porcentaje_ejecutado'];
                            $colorBarra = $pct >= 85 ? '#CC0000' : ($pct >= 60 ? '#D97706' : '#059669');
                        @endphp
                        <tr>
                            <td class="mono"><strong>{{ $carreraItem['carrera_codigo'] }}</strong></td>
                            <td>{{ $carreraItem['carrera_nombre'] }}</td>
                            <td class="text-right">{{ FormatoHelper::formatearMoneda($carreraItem['monto_asignado']) }}</td>
                            <td class="text-right">{{ FormatoHelper::formatearMoneda($carreraItem['monto_ejecutado']) }}</td>
                            <td class="text-right" style="color: #065F46;"><strong>{{ FormatoHelper::formatearMoneda($carreraItem['saldo_actual']) }}</strong></td>
                            <td>
                                <div style="font-size: 7.4pt; font-weight: bold; text-align: right; margin-bottom: 2px;">{{ number_format($pct, 1, ',', '.') }}%</div>
                                <div class="progress-track">
                                    <div class="progress-fill" style="width: {{ max(0, min(100, $pct)) }}%; background-color: {{ $colorBarra }};"></div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center" style="color: #64748B;">No hay presupuestos configurados para el año {{ $resumenPresupuesto['anio'] }}.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
