<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

class FacturaPdfFixture
{
    public static function texto(): string
    {
        return <<<'TXT'
TECNOLOGÍA DEL SUR SpA
Giro: Venta al por mayor y menor de equipos computacionales
RUT Emisor: 76.543.210-8
R.U.T.: 76.543.210-8
FACTURA ELECTRÓNICA
N° [000856]
S.I.I. - TEMUCO
Señor(es) / Institución: INACAP    Fecha de Emisión: 23/11/2026
R.U.T. Cliente: 76.255.244-9
N° Orden de Compra: [OC-2026]
Fecha Vencimiento: 24/11/2026
Código    Cant.
Descripción del Equipo / Producto
Precio Unit.    Total
NB-PRO14    5 Notebook HP 14" (Intel
Core i7, 16GB RAM,
512GB SSD)
$650.000 $ 3.250.000
TB-EDU11    10 Tablet Samsung S9 11"
Wi-Fi 128GB
$230.000 $ 2.300.000
Observaciones / Garantía:
Equipos nuevos con garantía oficial de 12 meses.
MONTO NETO    $ 5.550.000
DESCUENTO    $ 0
I.V.A. (19%)    $1.054.500
TOTAL A PAGAR    $ 6.604.500
TXT;
    }

    public static function archivo(?string $texto = null): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('factura.pdf', self::pdf($texto ?? self::texto()));
    }

    public static function pdf(string $texto): string
    {
        $stream = "BT /F1 10 Tf 40 790 Td 12 TL\n";
        foreach (explode("\n", $texto) as $linea) {
            $linea = iconv('UTF-8', 'Windows-1252//TRANSLIT', $linea);
            $stream .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $linea).") Tj T*\n";
        }
        $stream .= 'ET';
        $stream = gzcompress($stream);
        $objetos = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Length '.strlen($stream).' /Filter /FlateDecode >>'."\nstream\n".$stream."\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objetos as $i => $objeto) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$objeto."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf('%010d 00000 n ', $offset)."\n";
        }

        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
