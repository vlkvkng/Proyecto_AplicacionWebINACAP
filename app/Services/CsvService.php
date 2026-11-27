<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CsvService
{
    public const MAX_FILAS = 1000;

    public function descargar(string $nombre, array $columnas, iterable $filas): StreamedResponse
    {
        return response()->streamDownload(function () use ($columnas, $filas) {
            $salida = fopen('php://output', 'wb');
            fwrite($salida, "\xEF\xBB\xBF");
            fputcsv($salida, $columnas, ';', '"', '', "\r\n");
            foreach ($filas as $fila) {
                $valores = array_map(fn ($columna) => $this->protegerCelda($fila[$columna] ?? ''), $columnas);
                fputcsv($salida, $valores, ';', '"', '', "\r\n");
            }
            fclose($salida);
        }, $nombre, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function leer(string $ruta, string $modulo): array
    {
        if (filesize($ruta) > 5 * 1024 * 1024) {
            throw ValidationException::withMessages(['archivo' => 'El archivo supera el máximo de 5 MB.']);
        }
        $archivo = fopen($ruta, 'rb');
        if ($archivo === false) {
            throw ValidationException::withMessages(['archivo' => 'No se pudo leer el archivo CSV.']);
        }
        try {
            $cabecera = fgetcsv($archivo, 0, ';', '"', '');
            if (! is_array($cabecera)) {
                throw ValidationException::withMessages(['archivo' => 'El archivo está vacío.']);
            }
            $cabecera[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cabecera[0]);
            if ($cabecera === ['sep=', '']) {
                $cabecera = fgetcsv($archivo, 0, ';', '"', '') ?: [];
            }
            $cabecera = array_map(fn ($valor) => mb_strtolower(trim((string) $valor)), $cabecera);
            if (count($cabecera) > 32 || collect($cabecera)->contains(fn ($columna) => mb_strlen($columna) > 64)) {
                throw ValidationException::withMessages(['archivo' => 'La cabecera no coincide con la plantilla de este módulo.']);
            }
            $faltantes = array_diff(EsquemaCsv::COLUMNAS[$modulo], $cabecera);
            $sobrantes = array_diff($cabecera, EsquemaCsv::columnas($modulo));
            if ($faltantes || $sobrantes || count($cabecera) !== count(array_unique($cabecera))) {
                throw ValidationException::withMessages(['archivo' => 'La cabecera no coincide con la plantilla. Use punto y coma (;). Faltan: '.implode(', ', $faltantes).'. No admitidas o repetidas: '.implode(', ', $sobrantes).'.']);
            }
            $filas = [];
            $numero = 1;
            while (true) {
                $inicio = ftell($archivo);
                $valores = fgetcsv($archivo, 0, ';', '"', '');
                if ($valores === false) {
                    break;
                }
                $numero++;
                $fin = ftell($archivo);
                fseek($archivo, $inicio);
                $original = fread($archivo, $fin - $inicio);
                if (substr_count($original, '"') % 2 !== 0) {
                    throw ValidationException::withMessages(['archivo' => "La fila {$numero} contiene comillas sin cerrar."]);
                }
                if (count($valores) === 1 && trim((string) $valores[0]) === '') {
                    continue;
                }
                if (count($valores) !== count($cabecera)) {
                    throw ValidationException::withMessages(['archivo' => "La fila {$numero} tiene un número de columnas incorrecto."]);
                }
                foreach ($valores as &$valor) {
                    $valor = (string) $valor;
                    if (! mb_check_encoding($valor, 'UTF-8') || str_contains($valor, "\0")) {
                        throw ValidationException::withMessages(['archivo' => "La fila {$numero} contiene texto inválido; guarde el CSV como UTF-8."]);
                    }
                    $valor = trim($valor);
                    if (str_starts_with($valor, "'") && (str_starts_with(substr($valor, 1), "'") || preg_match('/^[\s\x00-\x1f]*[=+\-@]/u', substr($valor, 1)))) {
                        $valor = substr($valor, 1);
                    }
                }
                unset($valor);
                $filas[] = ['linea' => $numero, 'datos' => array_combine($cabecera, $valores)];
                if (count($filas) > self::MAX_FILAS) {
                    throw ValidationException::withMessages(['archivo' => 'El máximo es '.self::MAX_FILAS.' registros por archivo.']);
                }
            }
            if ($filas === []) {
                throw ValidationException::withMessages(['archivo' => 'Agregue al menos un registro debajo de la cabecera.']);
            }

            return $filas;
        } finally {
            fclose($archivo);
        }
    }

    public function unirLista(array $valores): string
    {
        if ($valores === []) {
            return '';
        }
        $salida = fopen('php://temp', 'w+');
        fputcsv($salida, $valores, '|', '"', '');
        rewind($salida);
        $texto = rtrim(stream_get_contents($salida), "\r\n");
        fclose($salida);

        return $texto;
    }

    public function separarLista(string $valor): array
    {
        return $valor === '' ? [] : array_values(array_filter(array_map('trim', str_getcsv($valor, '|', '"', '')), fn ($item) => $item !== ''));
    }

    private function protegerCelda(mixed $valor): string
    {
        if (is_bool($valor)) {
            return $valor ? '1' : '0';
        }
        if (is_int($valor) || is_float($valor)) {
            return (string) $valor;
        }
        $texto = (string) $valor;

        return str_starts_with($texto, "'") || preg_match('/^[\s\x00-\x1f]*[=+\-@]/u', $texto) ? "'".$texto : $texto;
    }
}
