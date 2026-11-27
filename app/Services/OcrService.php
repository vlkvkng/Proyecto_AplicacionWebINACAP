<?php

namespace App\Services;

use App\Exceptions\DocumentoDuplicadoException;
use App\Models\Compra;
use App\Models\Documento;
use App\Models\Proveedor;
use Illuminate\Http\UploadedFile;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

class OcrService
{
    /**
     * Calcula el hash SHA-256 de un archivo físico o subido (CP-10).
     */
    public function calcularHash(UploadedFile|string $archivo): string
    {
        $path = $archivo instanceof UploadedFile ? $archivo->getRealPath() : $archivo;

        if (! file_exists($path)) {
            // Si es un contenido binario o de texto crudo en string
            return hash('sha256', $path);
        }

        return hash_file('sha256', $path);
    }

    /**
     * Valida que el documento no haya sido previamente procesado en el sistema (CP-10).
     * Detección por hash criptográfico SHA-256 y por par emisor (proveedor) + número de documento.
     *
     * @throws DocumentoDuplicadoException
     */
    public function validarNoDuplicado(
        string $hashSha256,
        ?int $proveedorId = null,
        ?string $numeroDocumento = null
    ): void {
        // Detección 1: Duplicidad por huella digital del archivo
        $documentoExistente = Documento::where('documentable_type', Compra::class)->where('hash_sha256', $hashSha256)->first();
        if ($documentoExistente) {
            throw new DocumentoDuplicadoException(
                "Documento duplicado: El archivo ya fue registrado previamente en el sistema (ID Documento: #{$documentoExistente->id}, Tipo: {$documentoExistente->tipo}, Nombre: {$documentoExistente->nombre_original}). Se bloquea el reingreso para evitar duplicación de costos."
            );
        }

        // Detección 2: Duplicidad por folio fiscal y emisor
        if ($proveedorId && $numeroDocumento) {
            $compraExistente = Compra::where('proveedor_id', $proveedorId)
                ->where(function ($query) use ($numeroDocumento) {
                    $numero = trim($numeroDocumento);
                    $query->whereRaw('UPPER(TRIM(numero_documento)) = ?', [mb_strtoupper($numero)]);
                    if (ctype_digit($numero)) {
                        $query->orWhereRaw("LTRIM(TRIM(numero_documento), '0') = ?", [ltrim($numero, '0')]);
                    }
                })
                ->first();

            if ($compraExistente) {
                $proveedor = Proveedor::find($proveedorId);
                $emisor = $proveedor ? $proveedor->razon_social : "Proveedor #{$proveedorId}";
                throw new DocumentoDuplicadoException(
                    "Compra ya registrada: El documento N° {$numeroDocumento} del emisor '{$emisor}' ya existe en el sistema (Compra #{$compraExistente->id}). Se evita registrar dos veces la misma adquisición."
                );
            }
        }
    }

    /**
     * Adaptador para extracción documental mediante OCR (CP-08).
     * Procesa texto plano, JSON o documentos simulados extrayendo metadatos y líneas de detalle.
     * En caso de falla o calidad deficiente, maneja el incidente de forma controlada (PI-05, SLA-04).
     *
     * @return array{
     *     ocr_exitoso: bool,
     *     confianza: float,
     *     error: ?string,
     *     numero_documento: ?string,
     *     proveedor_rut: ?string,
     *     proveedor_nombre: ?string,
     *     fecha: ?string,
     *     monto_total: ?float,
     *     items: array<int, array{
     *         descripcion: string,
     *         cantidad: float,
     *         costo_unitario: float,
     *         impuesto: float
     *     }>
     * }
     */
    public function extraerDatos(UploadedFile|string $archivo): array
    {
        try {
            $contenido = '';
            if ($archivo instanceof UploadedFile) {
                $contenido = file_get_contents($archivo->getRealPath());
            } elseif (file_exists($archivo)) {
                $contenido = file_get_contents($archivo);
            } else {
                $contenido = (string) $archivo;
            }

            if (strlen($contenido) > 10 * 1024 * 1024) {
                return $this->fallo('El documento supera el máximo de 10 MB.');
            }
            if (str_starts_with(ltrim($contenido), '%PDF-')) {
                $config = new Config;
                $config->setDecodeMemoryLimit(50 * 1024 * 1024);
                $documento = (new Parser([], $config))->parseContent($contenido);
                if (count($documento->getPages()) > 30) {
                    return $this->fallo('El documento supera las 30 páginas admitidas para lectura automática.');
                }
                $contenido = $documento->getText();
                if (trim($contenido) === '') {
                    return $this->fallo('El PDF no contiene texto seleccionable. Si es un escaneo, complete los datos manualmente; este lector no reconoce imágenes.');
                }
            } elseif (str_starts_with($contenido, "\x89PNG") || str_starts_with($contenido, "\xFF\xD8")) {
                return $this->fallo('La imagen necesita reconocimiento OCR de imágenes. Puede completar los datos manualmente.');
            }
            // También admite texto estructurado recibido de adaptadores de extracción.
            if (str_starts_with(trim($contenido), '{')) {
                $json = json_decode($contenido, true);
                if (is_array($json) && isset($json['numero_documento'])) {
                    return [
                        'ocr_exitoso' => true,
                        'confianza' => (float) ($json['confianza'] ?? 0.95),
                        'error' => null,
                        'numero_documento' => (string) $json['numero_documento'],
                        'proveedor_rut' => $json['proveedor_rut'] ?? null,
                        'proveedor_nombre' => $json['proveedor_nombre'] ?? null,
                        'fecha' => $json['fecha'] ?? date('Y-m-d'),
                        'monto_total' => isset($json['monto_total']) ? (float) $json['monto_total'] : null,
                        'monto_iva' => isset($json['monto_iva']) ? (float) $json['monto_iva'] : array_sum(array_column($json['items'] ?? [], 'impuesto')),
                        'monto_neto' => $json['monto_neto'] ?? null,
                        'descuento' => (float) ($json['descuento'] ?? 0),
                        'advertencias' => [],
                        'items' => $this->normalizarItems($json['items'] ?? []),
                    ];
                }
            }

            // Extracción heurística mediante expresiones regulares sobre el texto escaneado
            return $this->parsearTextoEscaneado($contenido);
        } catch (Throwable $e) {
            // Tolerancia a fallas: notificación de incidente sin caída del sistema (PI-05)
            return $this->fallo('No fue posible leer el documento. Verifique que el PDF sea válido y no esté protegido; puede completar los datos manualmente.');
        }
    }

    /**
     * Parsea texto libre escaneado de facturas u órdenes de compra chilenas.
     *
     * @return array{
     *     ocr_exitoso: bool,
     *     confianza: float,
     *     error: ?string,
     *     numero_documento: ?string,
     *     proveedor_rut: ?string,
     *     proveedor_nombre: ?string,
     *     fecha: ?string,
     *     monto_total: ?float,
     *     items: array<int, array{
     *         descripcion: string,
     *         cantidad: float,
     *         costo_unitario: float,
     *         impuesto: float
     *     }>
     * }
     */
    protected function parsearTextoEscaneado(string $texto): array
    {
        $texto = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $texto);
        $texto = mb_substr($texto, 0, 2000000);
        $numeroDocumento = null;
        $proveedorRut = null;
        $proveedorNombre = null;
        $fecha = null;
        $montoTotal = null;
        $items = [];
        $advertencias = [];

        // Detección de Folio / Número de Factura u Orden de Compra
        if (preg_match('/FACTURA[\s\S]{0,100}?(?:N[°ºo]|Nro\.?)\s*[:#\-]?\s*\[?([0-9][A-Za-z0-9\-]*)/iu', $texto, $m)
            || preg_match('/(?:FOLIO|DOCUMENTO|FACTURA|ORDEN\s+DE\s+COMPRA)\s*[:#\-]\s*\[?([A-Za-z0-9\-]+)/iu', $texto, $m)) {
            $numeroDocumento = trim($m[1]);
        }

        // Detección de RUT chileno (ej: 76.123.456-7 o 76123456-7)
        if (preg_match('/R\.?\s*U\.?\s*T\.?\s*(?:EMISOR|PROVEEDOR)\s*[:\.]?\s*(\d{1,2}\.?\d{3}\.?\d{3}\s*-\s*[\dkK])/iu', $texto, $m)
            || preg_match('/(?:RUT|R\.U\.T\.)\s*[:\.]?\s*(\d{1,2}\.?\d{3}\.?\d{3}\s*-\s*[\dkK])/iu', $texto, $m)) {
            $proveedorRut = FormatoHelper::formatearRut($m[1]);
        }
        $primera = trim(explode("\n", trim($texto))[0] ?? '');
        if ($primera !== '' && ! preg_match('/FACTURA|ORDEN\s+DE|FOLIO|DOCUMENTO|RUT|R\.U\.T|FECHA|EMISI[ÓO]N/iu', $primera)) {
            $proveedorNombre = $primera;
        }

        // Detección de Fecha (YYYY-MM-DD o DD/MM/YYYY)
        if (preg_match('/(?:FECHA(?:\s+DE\s+EMISI[ÓO]N)?|EMISI[ÓO]N)\s*[:\.]?\s*(\d{4}-\d{2}-\d{2})/iu', $texto, $m)) {
            $fecha = $m[1];
        } elseif (preg_match('/(?:FECHA(?:\s+DE\s+EMISI[ÓO]N)?|EMISI[ÓO]N)\s*[:\.]?\s*(\d{2})[\/\-](\d{2})[\/\-](\d{4})/iu', $texto, $m)) {
            $fecha = "{$m[3]}-{$m[2]}-{$m[1]}";
        }

        // Detección de Monto Total
        $montoTotal = $this->montoEtiquetado($texto, 'TOTAL\s+A\s+PAGAR|MONTO\s+TOTAL|TOTAL\s+FACTURA|TOTAL');
        $neto = $this->montoEtiquetado($texto, 'MONTO\s+NETO|NETO');
        $iva = $this->montoEtiquetado($texto, 'I\.?\s*V\.?\s*A\.?');
        $descuento = $this->montoEtiquetado($texto, 'DESCUENTO') ?? 0.0;

        // Detección de líneas de ítem: formato típico "ITEM | CANT | PRECIO" o "DESCRIPCION x CANTIDAD $PRECIO"
        $lineas = explode("\n", $texto);
        foreach ($lineas as $linea) {
            $linea = trim($linea);
            if (preg_match('/^([\p{L}\p{N}\s\.\-_\"\/()]+?)\s*[,;\t|]\s*(\d+(?:[.,]\d+)?)\s*[,;\t|]\s*\$?\s*([\d\.,]+)/u', $linea, $m)) {
                $desc = trim($m[1]);
                $cant = (float) str_replace(',', '.', $m[2]);
                $precio = $this->monto($m[3]);
                if ($cant > 0 && $precio > 0) {
                    $items[] = [
                        'descripcion' => $desc,
                        'cantidad' => $cant,
                        'costo_unitario' => (float) round($precio),
                        'impuesto' => 0.0,
                    ];
                }
            }
        }
        if ($items === []) {
            $tabla = preg_split('/\n\s*(?:Observaciones|Acuse\s+de|MONTO\s+NETO|TOTAL\s+A\s+PAGAR)/iu', $texto)[0];
            preg_match_all('/^([\p{L}\p{N}][\p{L}\p{N}._\/-]{1,40})[ \t]+(\d+(?:[.,]\d+)?)[ \t]+([^\n]+)/mu', $tabla, $filas, PREG_OFFSET_CAPTURE);
            foreach ($filas[0] as $i => $fila) {
                $fin = $filas[0][$i + 1][1] ?? strlen($tabla);
                $bloque = substr($tabla, $fila[1], $fin - $fila[1]);
                if (! preg_match('/\$\s*([\d.,]+)[ \t\r\n]+\$\s*([\d.,]+)/u', $bloque, $precios, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                $descripcion = substr($bloque, strlen($filas[1][$i][0]) + strspn(substr($bloque, strlen($filas[1][$i][0])), " \t"));
                $descripcion = preg_replace('/^\d+(?:[.,]\d+)?\s+/', '', $descripcion);
                $descripcion = preg_split('/\$/', $descripcion, 2)[0];
                $cantidad = (float) str_replace(',', '.', $filas[2][$i][0]);
                $precio = $this->monto($precios[1][0]);
                if ($cantidad <= 0) {
                    continue;
                }
                if (abs(round($cantidad * $precio) - $this->monto($precios[2][0])) > 1) {
                    $advertencias[] = 'Revise la cantidad y el precio de '.$filas[1][$i][0].': no coinciden con el total de su línea.';
                }
                $items[] = ['codigo_proveedor' => $filas[1][$i][0], 'descripcion' => trim(preg_replace('/\s+/u', ' ', $descripcion)), 'cantidad' => $cantidad, 'costo_unitario' => $precio, 'impuesto' => 0.0, 'descuento_porcentaje' => 0.0];
            }
        }
        $subtotal = array_sum(array_map(fn ($item) => round($item['cantidad'] * $item['costo_unitario']), $items));
        if ($iva !== null && $subtotal > 0 && $items !== []) {
            $pendiente = $iva;
            foreach ($items as $i => &$item) {
                $item['impuesto'] = $i === array_key_last($items) ? $pendiente : round($iva * ($item['cantidad'] * $item['costo_unitario']) / $subtotal);
                $pendiente -= $item['impuesto'];
            }
            unset($item);
        }
        if ($montoTotal !== null && $items !== [] && abs($subtotal + ($iva ?? 0) - $descuento - $montoTotal) > 1) {
            $advertencias[] = 'El total de las líneas no coincide con el total del documento. Revise precios, impuestos y descuento.';
        }
        if ($items === []) {
            $advertencias[] = 'No se detectaron líneas de productos. Complételas manualmente.';
        }

        $exitoso = ($numeroDocumento !== null);

        return [
            'ocr_exitoso' => $exitoso,
            'confianza' => $exitoso ? min(0.95, 0.55 + ($proveedorRut ? 0.1 : 0) + ($fecha ? 0.1 : 0) + ($items ? 0.1 : 0) + ($montoTotal !== null ? 0.1 : 0)) : 0.40,
            'error' => $exitoso ? null : 'Calidad de imagen o formato insuficiente para extraer número de documento.',
            'numero_documento' => $numeroDocumento,
            'proveedor_rut' => $proveedorRut,
            'proveedor_nombre' => $proveedorNombre,
            'fecha' => $fecha ?? date('Y-m-d'),
            'monto_total' => $montoTotal,
            'monto_neto' => $neto,
            'monto_iva' => $iva,
            'descuento' => $descuento,
            'advertencias' => $advertencias,
            'items' => $items,
        ];
    }

    private function monto(string $valor): float
    {
        $valor = preg_replace('/[^\d.,]/', '', $valor);
        if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?$/', $valor)) {
            $valor = str_replace('.', '', $valor);
        }

        return (float) round((float) str_replace(',', '.', $valor));
    }

    private function montoEtiquetado(string $texto, string $etiqueta): ?float
    {
        return preg_match('/(?:^|\n)\s*(?:'.$etiqueta.')\s*(?:\([^\n)]*\))?\s*[:\t ]*\$?\s*([\d][\d.,]*)/imu', $texto, $m) ? $this->monto($m[1]) : null;
    }

    private function fallo(string $mensaje): array
    {
        return ['ocr_exitoso' => false, 'confianza' => 0.0, 'error' => $mensaje, 'numero_documento' => null, 'proveedor_rut' => null, 'proveedor_nombre' => null, 'fecha' => now()->toDateString(), 'monto_total' => null, 'monto_neto' => null, 'monto_iva' => null, 'descuento' => 0.0, 'advertencias' => [], 'items' => []];
    }

    /**
     * @param  array<int, mixed>  $rawItems
     * @return array<int, array{descripcion: string, cantidad: float, costo_unitario: float, impuesto: float, descuento_porcentaje: float}>
     */
    protected function normalizarItems(array $rawItems): array
    {
        $items = [];
        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $items[] = [
                'descripcion' => (string) ($item['descripcion'] ?? 'Ítem sin descripción'),
                'cantidad' => max(0.01, (float) ($item['cantidad'] ?? 1)),
                'costo_unitario' => max(0.0, (float) ($item['costo_unitario'] ?? 0)),
                'impuesto' => max(0.0, (float) ($item['impuesto'] ?? 0)),
                'descuento_porcentaje' => min(100.0, max(0.0, (float) ($item['descuento_porcentaje'] ?? 0))),
            ];
        }

        return $items;
    }
}
