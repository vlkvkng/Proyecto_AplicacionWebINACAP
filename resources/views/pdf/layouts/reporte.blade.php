<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>@yield('titulo', 'Reporte Institucional - Pañol INACAP Temuco')</title>
    <style>
        @page {
            size: letter portrait;
            margin: 39mm 14mm 20mm 14mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 9pt;
            line-height: 1.45;
            color: #1E293B;
            background-color: #FFFFFF;
        }

        .mono {
            font-family: 'DejaVu Sans Mono', monospace;
        }

        /* Cabecera institucional fija en todas las páginas */
        .pdf-header {
            position: fixed;
            top: -39mm;
            left: -14mm;
            right: -14mm;
            height: 29mm;
            background-color: #FFFFFF;
            border-top: 5px solid #CC0000;
            border-bottom: 1.5px solid #E2E8F0;
            padding: 3.5mm 14mm 2.5mm 14mm;
        }

        .pdf-header-table {
            width: 100%;
            border-collapse: collapse;
        }

        .pdf-header-table td {
            vertical-align: middle;
            padding: 0;
        }

        .brand-subtitle {
            margin-top: 3px;
            font-size: 6.4pt;
            font-weight: bold;
            letter-spacing: 0.25px;
            text-transform: uppercase;
            color: #475569;
        }

        .doc-meta-box {
            text-align: right;
        }

        .doc-title {
            font-size: 10.5pt;
            line-height: 1.2;
            font-weight: bold;
            color: #0F172A;
            margin: 0 0 2px 0;
            text-transform: uppercase;
            letter-spacing: 0.2px;
        }

        .doc-folio {
            font-size: 9pt;
            font-weight: bold;
            color: #CC0000;
            margin: 0 0 2px 0;
        }

        .doc-date {
            font-size: 7.5pt;
            color: #64748B;
            margin: 0;
        }

        /* Pie de página institucional fijo */
        .pdf-footer {
            position: fixed;
            bottom: -15mm;
            left: 0;
            right: 0;
            height: 11mm;
            border-top: 1px solid #E2E8F0;
            padding-top: 2.5mm;
            font-size: 7.2pt;
            color: #64748B;
        }

        .pdf-footer-table {
            width: 100%;
            border-collapse: collapse;
        }

        .pdf-footer-table td {
            vertical-align: top;
            padding: 0;
        }

        /* Utilidades estructurales */
        .section {
            margin-bottom: 11px;
        }

        .section-title {
            font-size: 8.2pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: #0F172A;
            border-left: 3.5px solid #CC0000;
            padding-left: 7px;
            margin: 0 0 6px 0;
        }

        .card {
            border: 1px solid #E2E8F0;
            border-radius: 5px;
            background-color: #FFFFFF;
            overflow: hidden;
        }

        .card-muted {
            border: 1px solid #E2E8F0;
            border-radius: 5px;
            background-color: #F8FAFC;
            overflow: hidden;
        }

        .avoid-break {
            page-break-inside: avoid;
        }

        /* Grillas y tablas */
        .grid-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        .grid-table td {
            vertical-align: top;
        }

        .kv-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        .kv-table td {
            padding: 6px 9px;
            border-bottom: 1px solid #E2E8F0;
            vertical-align: top;
            word-wrap: break-word;
        }

        .kv-table tr:last-child td {
            border-bottom: none;
        }

        .kv-label {
            font-size: 7pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #64748B;
            display: block;
            margin-bottom: 2px;
        }

        .kv-value {
            font-size: 8.8pt;
            font-weight: bold;
            color: #0F172A;
        }

        .kv-subvalue {
            font-size: 7.8pt;
            font-weight: normal;
            color: #475569;
        }

        /* Tablas de datos */
        .data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.2pt;
        }

        .data-table thead {
            display: table-header-group;
        }

        .data-table th {
            background-color: #0F172A;
            color: #FFFFFF;
            font-size: 7.3pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            text-align: left;
            padding: 6px 8px;
        }

        .data-table td {
            padding: 6px 8px;
            border-bottom: 1px solid #E2E8F0;
            color: #334155;
            vertical-align: middle;
        }

        .data-table tbody tr:nth-child(even) td {
            background-color: #F8FAFC;
        }

        .data-table tr {
            page-break-inside: avoid;
        }

        .text-right {
            text-align: right !important;
        }

        .text-center {
            text-align: center !important;
        }

        /* Badges semánticos */
        .badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 999px;
            font-size: 7.2pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            border: 1px solid transparent;
        }

        .badge-emerald {
            background-color: #ECFDF5;
            color: #065F46;
            border-color: #A7F3D0;
        }

        .badge-amber {
            background-color: #FFFBEB;
            color: #92400E;
            border-color: #FCD34D;
        }

        .badge-blue {
            background-color: #EFF6FF;
            color: #1E40AF;
            border-color: #BFDBFE;
        }

        .badge-purple {
            background-color: #F5F3FF;
            color: #5B21B6;
            border-color: #DDD6FE;
        }

        .badge-red {
            background-color: #FEF2F2;
            color: #991B1B;
            border-color: #FECACA;
        }

        .badge-slate {
            background-color: #F1F5F9;
            color: #334155;
            border-color: #CBD5E1;
        }

        /* Barra de KPIs resumen */
        .summary-strip {
            width: 100%;
            border-collapse: separate;
            border-spacing: 6px 0;
            margin: 0 -6px 12px -6px;
        }

        .summary-cell {
            background-color: #F8FAFC;
            border: 1px solid #E2E8F0;
            border-top: 2.5px solid #CC0000;
            border-radius: 4px;
            padding: 6px 8px;
            vertical-align: top;
        }

        .summary-label {
            font-size: 6.8pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #64748B;
            margin-bottom: 2px;
        }

        .summary-value {
            font-size: 8.8pt;
            font-weight: bold;
            color: #0F172A;
        }

        .summary-sub {
            font-size: 7.3pt;
            color: #475569;
            margin-top: 1px;
        }

        /* Caja de descripción destacada */
        .callout-box {
            border: 1px solid #E2E8F0;
            border-left: 4px solid #CC0000;
            border-radius: 4px;
            background-color: #F8FAFC;
            padding: 9px 11px;
            color: #1E293B;
            font-size: 8.9pt;
            line-height: 1.5;
            word-wrap: break-word;
        }

        /* Tarjetas de historial */
        .timeline-item {
            border: 1px solid #E2E8F0;
            border-radius: 4px;
            background-color: #FFFFFF;
            padding: 7px 10px;
            margin-bottom: 6px;
            page-break-inside: avoid;
        }

        .timeline-header {
            font-size: 7.8pt;
            font-weight: bold;
            color: #0F172A;
            margin-bottom: 3px;
        }

        .timeline-date {
            font-size: 7.2pt;
            font-weight: normal;
            color: #64748B;
        }

        .timeline-body {
            font-size: 8.3pt;
            color: #334155;
            word-wrap: break-word;
        }

        /* Barras de progreso */
        .progress-track {
            width: 100%;
            height: 7px;
            background-color: #E2E8F0;
            border-radius: 4px;
            overflow: hidden;
        }

        .progress-fill {
            height: 7px;
            border-radius: 4px;
        }
    </style>
    @stack('styles')
</head>
<body>
    <header class="pdf-header">
        <table class="pdf-header-table">
            <tr>
                <td style="width: 45%;">
                    @if(! empty($logoDataUri))
                        <img src="{{ $logoDataUri }}" alt="INACAP" style="width: 116px; height: 30px; display: block;">
                    @else
                        <div style="font-size: 14pt; font-weight: bold; color: #CC0000;">INACAP</div>
                    @endif
                    <div class="brand-subtitle">Sede Temuco · Sistema de Gestión de Pañol e Inventario</div>
                </td>
                <td style="width: 55%;" class="doc-meta-box">
                    <div class="doc-title">@yield('encabezado_titulo', 'REPORTE INSTITUCIONAL')</div>
                    @hasSection('encabezado_folio')
                        <div class="doc-folio mono">@yield('encabezado_folio')</div>
                    @endif
                    <div class="doc-date">@yield('encabezado_fecha')</div>
                    @hasSection('encabezado_badges')
                        <div style="margin-top: 3px;">@yield('encabezado_badges')</div>
                    @endif
                </td>
            </tr>
        </table>
    </header>

    <footer class="pdf-footer">
        <table class="pdf-footer-table">
            <tr>
                <td style="width: 78%;">
                    <div>INACAP Sede Temuco · Sistema Web de Pañol e Inventario · Uso interno institucional</div>
                    <div style="color: #94A3B8; font-size: 6.8pt;">@yield('pie_nota', 'Documento emitido electrónicamente conforme a trazabilidad operativa del Pañol.')</div>
                </td>
                <td style="width: 22%; text-align: right;">
                    {{-- Espacio reservado para numeración estampada por DomPDF (Página X de Y) --}}
                </td>
            </tr>
        </table>
    </footer>

    <main>
        @yield('contenido')
    </main>
</body>
</html>
