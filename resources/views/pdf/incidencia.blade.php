@extends('pdf.layouts.reporte')

@php
    $estadoNorm = strtolower(trim((string) $falla->estado));
    $badgeEstadoClase = match ($estadoNorm) {
        'resuelta' => 'badge-emerald',
        'en_revision' => 'badge-blue',
        'en_reparacion' => 'badge-purple',
        'derivada_a_baja' => 'badge-red',
        default => 'badge-amber',
    };

    $severidadNorm = $falla->severidadNormalizada();
    $badgeSeveridadClase = match ($severidadNorm) {
        'critica', 'alta' => 'badge-red',
        'media' => 'badge-amber',
        default => 'badge-slate',
    };

    if ($falla->equipo) {
        $tipoRecurso = 'Equipo / Maquinaria';
        $nombreRecurso = $falla->equipo->nombre;
        $codigoRecurso = $falla->equipo->codigo_barras;
        $carreraRecurso = $falla->equipo->ubicacion?->carrera?->nombre;
        $ubicacionBase = $falla->equipo->ubicacion?->nombre;
        $accionPreventiva = match ($falla->equipo->estado) {
            'disponible' => 'Activo reintegrado (Disponible)',
            'pendiente_resolucion' => 'Pendiente de resolución / baja',
            'dado_de_baja' => 'Activo dado de baja',
            default => 'Bloqueo preventivo (En mantenimiento)',
        };
    } elseif ($falla->insumo) {
        $tipoRecurso = 'Insumo / Material';
        $nombreRecurso = $falla->insumo->nombre;
        $codigoRecurso = $falla->insumo->codigo_barras;
        $carreraRecurso = $falla->insumo->ubicacion?->carrera?->nombre;
        $ubicacionBase = $falla->insumo->ubicacion?->nombre;
        $accionPreventiva = 'Revisión de stock / integridad';
    } else {
        $tipoRecurso = 'Infraestructura / Otro';
        $nombreRecurso = 'Incidencia general de espacio o instalaciones';
        $codigoRecurso = null;
        $carreraRecurso = $falla->ubicacion?->carrera?->nombre;
        $ubicacionBase = $falla->ubicacion?->nombre;
        $accionPreventiva = 'Inspección física requerida';
    }

    $origenTipo = $falla->tipo_destino === 'sala'
        ? 'Sala de Clases'
        : ($falla->tipo_destino === 'laboratorio' ? 'Laboratorio / Taller' : 'Espacio Institucional');

    $partes = $falla->partesDescripcion();
    $fechaEmision = ($falla->fecha_reporte ?? now())->format('d/m/Y H:i:s');
@endphp

@section('titulo', 'Reporte de Incidencia #'.$falla->folio().' - INACAP Temuco')
@section('encabezado_titulo', 'COMPROBANTE DE INCIDENCIA TÉCNICA')
@section('encabezado_folio', '#'.$falla->folio())
@section('encabezado_fecha', 'Emitido: '.$fechaEmision.' hrs (Chile)')
@section('encabezado_badges')
    <span class="badge {{ $badgeEstadoClase }}">{{ $falla->etiquetaEstado() }}</span>
    <span class="badge {{ $badgeSeveridadClase }}">Severidad: {{ $falla->etiquetaSeveridad() }}</span>
@endsection

@section('pie_nota', 'Folio #'.$falla->folio().' · Respaldado con verificación criptográfica SHA-256 en el expediente digital.')

@section('contenido')
    {{-- Franja resumen ejecutivo --}}
    <table class="summary-strip avoid-break">
        <tr>
            <td class="summary-cell" style="width: 33.3%;">
                <div class="summary-label">Tipo de Recurso</div>
                <div class="summary-value">{{ $tipoRecurso }}</div>
                @if($codigoRecurso)
                    <div class="summary-sub mono">{{ $codigoRecurso }}</div>
                @endif
            </td>
            <td class="summary-cell" style="width: 33.3%;">
                <div class="summary-label">Lugar Detectado ({{ $origenTipo }})</div>
                <div class="summary-value">{{ $falla->ubicacionLegible() }}</div>
                @if($falla->edificio_destino)
                    <div class="summary-sub">{{ $falla->edificio_destino }}</div>
                @endif
            </td>
            <td class="summary-cell" style="width: 33.4%;">
                <div class="summary-label">Estado Operativo / Acción</div>
                <div class="summary-value">{{ $accionPreventiva }}</div>
                <div class="summary-sub">Estado reporte: {{ $falla->etiquetaEstado() }}</div>
            </td>
        </tr>
    </table>

    {{-- Sección 1: Datos del Informante --}}
    <div class="section avoid-break">
        <h2 class="section-title">1. Datos del Informante y Registro</h2>
        <div class="card">
            <table class="kv-table">
                <tr>
                    <td style="width: 50%; background-color: #F8FAFC;">
                        <span class="kv-label">Informante</span>
                        <span class="kv-value">{{ $falla->reportador?->name ?: 'No especificado' }}</span>
                    </td>
                    <td style="width: 50%;">
                        <span class="kv-label">Correo Institucional</span>
                        <span class="kv-value">{{ $falla->reportador?->email ?: 'No registrado' }}</span>
                    </td>
                </tr>
                <tr>
                    <td style="background-color: #F8FAFC;">
                        <span class="kv-label">Fecha y Hora del Reporte</span>
                        <span class="kv-value">{{ $fechaEmision }} hrs</span>
                    </td>
                    <td>
                        <span class="kv-label">Nivel de Severidad Declarado</span>
                        <span class="badge {{ $badgeSeveridadClase }}">{{ $falla->etiquetaSeveridad() }}</span>
                    </td>
                </tr>
            </table>
        </div>
    </div>

    {{-- Sección 2: Recurso Afectado y Código de Barras --}}
    <div class="section avoid-break">
        <h2 class="section-title">2. Recurso Afectado y Ubicación</h2>
        <div class="card">
            <table class="grid-table">
                <tr>
                    <td style="width: {{ ! empty($barcodeDataUri) ? '68%' : '100%' }}; border-right: {{ ! empty($barcodeDataUri) ? '1px solid #E2E8F0' : 'none' }};">
                        <table class="kv-table">
                            <tr>
                                <td style="width: 50%;">
                                    <span class="kv-label">Recurso / Detalle</span>
                                    <span class="kv-value">{{ $nombreRecurso }}</span>
                                </td>
                                <td style="width: 50%;">
                                    <span class="kv-label">Ubicación del Incidente</span>
                                    <span class="kv-value">{{ $falla->ubicacionLegible() }}</span>
                                    @if($ubicacionBase && $ubicacionBase !== $falla->ubicacionLegible())
                                        <span class="kv-subvalue">Base: {{ $ubicacionBase }}</span>
                                    @endif
                                </td>
                            </tr>

                            @if($falla->equipo)
                                <tr>
                                    <td>
                                        <span class="kv-label">Marca / Modelo</span>
                                        <span class="kv-value">{{ trim(($falla->equipo->marca ?? '').' '.($falla->equipo->modelo ?? '')) ?: 'No especificado' }}</span>
                                    </td>
                                    <td>
                                        <span class="kv-label">Número de Serie</span>
                                        <span class="kv-value mono">{{ $falla->equipo->numero_serie ?: 'Sin serie' }}</span>
                                    </td>
                                </tr>
                            @elseif($falla->insumo)
                                <tr>
                                    <td>
                                        <span class="kv-label">Unidad de Medida</span>
                                        <span class="kv-value">{{ ucfirst($falla->insumo->unidad ?? 'unidad') }}</span>
                                    </td>
                                    <td>
                                        <span class="kv-label">Tipo de Insumo</span>
                                        <span class="kv-value">{{ $falla->insumo->es_retornable ? 'Retornable' : 'Consumible' }}</span>
                                    </td>
                                </tr>
                            @endif

                            <tr>
                                <td>
                                    <span class="kv-label">Carrera / Área Asociada</span>
                                    <span class="kv-value">{{ $carreraRecurso ?: 'Transversal / Sede Temuco' }}</span>
                                </td>
                                <td>
                                    <span class="kv-label">Código Institucional</span>
                                    <span class="kv-value mono">{{ $codigoRecurso ?: 'No aplica' }}</span>
                                </td>
                            </tr>
                        </table>
                    </td>

                    @if(! empty($barcodeDataUri) && $codigoRecurso)
                        <td style="width: 32%; background-color: #F8FAFC; vertical-align: middle; text-align: center; padding: 10px 8px;">
                            <div class="kv-label" style="margin-bottom: 6px;">Etiqueta de Escaneo</div>
                            <div style="background-color: #FFFFFF; border: 1px solid #CBD5E1; border-radius: 4px; padding: 7px 6px;">
                                <img src="{{ $barcodeDataUri }}" alt="Código de barras {{ $codigoRecurso }}" style="max-width: 100%; height: 34px; width: auto; display: block; margin: 0 auto;">
                                <div class="mono" style="font-size: 7.5pt; font-weight: bold; color: #0F172A; margin-top: 4px; word-break: break-all;">*{{ $codigoRecurso }}*</div>
                            </div>
                        </td>
                    @endif
                </tr>
            </table>
        </div>
    </div>

    {{-- Sección 3: Descripción Completa de la Anomalía --}}
    <div class="section">
        <h2 class="section-title">3. Descripción del Desperfecto o Anomalía</h2>
        <div class="callout-box">
            {!! nl2br(e($partes['inicial'] !== '' ? $partes['inicial'] : $falla->descripcion)) !!}
        </div>
    </div>

    {{-- Sección 4: Seguimiento y Bitácora Técnica --}}
    <div class="section">
        <h2 class="section-title">4. Seguimiento y Bitácora Técnica en Pañol</h2>
        <div class="card-muted avoid-break" style="margin-bottom: 7px;">
            <table class="kv-table">
                <tr>
                    <td style="width: 40%;">
                        <span class="kv-label">Estado Actual</span>
                        <span class="badge {{ $badgeEstadoClase }}">{{ $falla->etiquetaEstado() }}</span>
                    </td>
                    <td style="width: 60%;">
                        <span class="kv-label">Responsable de Atención en Pañol</span>
                        <span class="kv-value">{{ $falla->atendedor?->name ?: 'Pendiente de recepción / asignación' }}</span>
                    </td>
                </tr>
            </table>
        </div>

        @if(! empty($partes['historial']))
            @foreach($partes['historial'] as $evento)
                <div class="timeline-item">
                    <div class="timeline-header">
                        {{ $evento['titulo'] }}
                        @if(! empty($evento['fecha']))
                            <span class="timeline-date">· {{ $evento['fecha'] }} hrs</span>
                        @endif
                    </div>
                    <div class="timeline-body">{!! nl2br(e($evento['detalle'])) !!}</div>
                </div>
            @endforeach
        @endif

        @if($falla->mantenimientos->isNotEmpty())
            <div class="card" style="margin-top: 6px;">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Mantenimiento</th>
                            <th>Tipo / Subtipo</th>
                            <th>Proveedor</th>
                            <th>Fecha</th>
                            <th>Estado</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($falla->mantenimientos as $mant)
                            <tr>
                                <td class="mono">#MANT-{{ $mant->id }}</td>
                                <td>{{ ucfirst($mant->tipo) }} ({{ $mant->subtipo }})</td>
                                <td>{{ $mant->proveedor?->razon_social ?? 'Interno Pañol' }}</td>
                                <td>{{ ($mant->fecha_realizada ?? $mant->fecha_programada)?->format('d/m/Y') ?? '-' }}</td>
                                <td>{{ ucfirst(str_replace('_', ' ', $mant->estado)) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
