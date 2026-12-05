<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Reporte de Incidencia Técnica</title>
</head>
@php
    $severidadNorm = $falla->severidadNormalizada();
    $severidadEstilo = match ($severidadNorm) {
        'critica', 'alta' => 'background-color: #FEF2F2; color: #991B1B; border: 1px solid #FECACA;',
        'media' => 'background-color: #FFFBEB; color: #92400E; border: 1px solid #FCD34D;',
        default => 'background-color: #F1F5F9; color: #334155; border: 1px solid #CBD5E1;',
    };
@endphp
<body style="font-family: Arial, sans-serif; color: #1E293B; line-height: 1.5; padding: 20px; background-color: #F8FAFC;">
    <div style="max-width: 620px; margin: 0 auto; border: 1px solid #E2E8F0; border-radius: 8px; overflow: hidden; background-color: #FFFFFF;">
        <div style="background-color: #CC0000; color: #FFFFFF; padding: 16px 20px;">
            <h2 style="margin: 0; font-size: 17px; letter-spacing: 0.2px;">INACAP Sede Temuco · Gestión de Pañol</h2>
            <p style="margin: 4px 0 0; font-size: 12px; opacity: 0.92;">Alerta de Incidencia Técnica · Folio #{{ $falla->folio() }}</p>
        </div>
        <div style="padding: 20px; background-color: #FFFFFF;">
            <p style="margin-top: 0;">Estimado equipo de Pañol y Administración,</p>
            <p>Se ha registrado un nuevo reporte de falla o desperfecto técnico que requiere atención preventiva:</p>

            <table style="width: 100%; border-collapse: collapse; margin: 15px 0; border: 1px solid #E2E8F0;">
                <tr>
                    <td style="padding: 9px 10px; background-color: #F8FAFC; font-weight: bold; width: 34%; border-bottom: 1px solid #E2E8F0;">Folio Incidencia:</td>
                    <td style="padding: 9px 10px; border-bottom: 1px solid #E2E8F0; font-family: monospace; font-weight: bold; color: #CC0000;">#{{ $falla->folio() }}</td>
                </tr>
                <tr>
                    <td style="padding: 9px 10px; background-color: #F8FAFC; font-weight: bold; border-bottom: 1px solid #E2E8F0;">Severidad:</td>
                    <td style="padding: 9px 10px; border-bottom: 1px solid #E2E8F0;">
                        <span style="display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: bold; text-transform: uppercase; {{ $severidadEstilo }}">
                            {{ $falla->etiquetaSeveridad() }}
                        </span>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 9px 10px; background-color: #F8FAFC; font-weight: bold; border-bottom: 1px solid #E2E8F0;">Docente Informante:</td>
                    <td style="padding: 9px 10px; border-bottom: 1px solid #E2E8F0;">{{ $falla->reportador?->name }} ({{ $falla->reportador?->email }})</td>
                </tr>
                <tr>
                    <td style="padding: 9px 10px; background-color: #F8FAFC; font-weight: bold; border-bottom: 1px solid #E2E8F0;">Ubicación / Sala:</td>
                    <td style="padding: 9px 10px; border-bottom: 1px solid #E2E8F0;">{{ $falla->ubicacionLegible() }}</td>
                </tr>
                <tr>
                    <td style="padding: 9px 10px; background-color: #F8FAFC; font-weight: bold; border-bottom: 1px solid #E2E8F0;">Recurso Afectado:</td>
                    <td style="padding: 9px 10px; border-bottom: 1px solid #E2E8F0;">
                        @if($falla->equipo)
                            Equipo: <strong>{{ $falla->equipo->nombre }}</strong>
                            (Serie: {{ $falla->equipo->numero_serie }} · CB: {{ $falla->equipo->codigo_barras }})
                        @elseif($falla->insumo)
                            Insumo: <strong>{{ $falla->insumo->nombre }}</strong>
                            (Código: {{ $falla->insumo->codigo_barras }})
                        @else
                            Otro / Infraestructura e Instalaciones
                        @endif
                    </td>
                </tr>
                <tr>
                    <td style="padding: 9px 10px; background-color: #F8FAFC; font-weight: bold;">Detalle:</td>
                    <td style="padding: 9px 10px;">{!! nl2br(e($falla->descripcion)) !!}</td>
                </tr>
            </table>

            <p style="font-size: 12px; color: #64748B; margin-bottom: 0;">
                Se adjunta el comprobante formal en formato PDF institucional respaldado con verificación SHA-256 en el expediente digital.
            </p>
        </div>
        <div style="background-color: #F1F5F9; padding: 12px 20px; font-size: 11px; color: #64748B; text-align: center; border-top: 1px solid #E2E8F0;">
            Sistema de Pañol e Inventario &copy; {{ date('Y') }} INACAP Sede Temuco · Notificación automática.
        </div>
    </div>
</body>
</html>
