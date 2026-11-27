<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class ArchivoSeguro
{
    public const LIMITE_DOCUMENTOS_KB = 10240;

    public const LIMITE_FOTOS_KB = 5120;

    public const LIMITE_CSV_KB = 5120;

    private const MIME_POR_EXTENSION = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'txt' => ['text/plain'],
        'json' => ['application/json', 'text/plain'],
        'csv' => ['text/csv', 'text/plain', 'text/html', 'application/csv', 'application/vnd.ms-excel'],
    ];

    private const MIME_GENERICO = ['application/x-empty', 'application/octet-stream', 'text/plain'];

    public static function validar(UploadedFile $archivo, array $extensiones, int $limiteKb, string $campo): void
    {
        if (! $archivo->isValid()) {
            throw ValidationException::withMessages([$campo => 'El archivo recibido no es válido.']);
        }

        $extension = strtolower((string) $archivo->getClientOriginalExtension());
        if (! in_array($extension, $extensiones, true)) {
            throw ValidationException::withMessages([$campo => 'Extensión de archivo no permitida.']);
        }

        if ($archivo->getSize() > $limiteKb * 1024) {
            throw ValidationException::withMessages([$campo => "El archivo no debe superar {$limiteKb} KB (".intdiv($limiteKb, 1024).' MB).',
            ]);
        }

        $mimes = self::mimesPara($extensiones);
        $rutaReal = $archivo->getRealPath() ?: $archivo->path();
        $mimeReal = ($rutaReal && is_file($rutaReal))
            ? (string) (mime_content_type($rutaReal) ?: '')
            : '';
        $mimeReal = $mimeReal ?: (string) ($archivo->getMimeType() ?: $archivo->getClientMimeType());
        if (! in_array($mimeReal, $mimes, true) && ! in_array($mimeReal, self::MIME_GENERICO, true)) {
            throw ValidationException::withMessages([$campo => 'El contenido del archivo no coincide con una extensión permitida.']);
        }
    }

    public static function validarRuta(string $ruta, array $extensiones, int $limiteKb, string $campo): void
    {
        if (! is_file($ruta) || ! is_readable($ruta)) {
            throw ValidationException::withMessages([$campo => 'El archivo recibido no es válido.']);
        }

        if (filesize($ruta) > $limiteKb * 1024) {
            throw ValidationException::withMessages([$campo => "El archivo no debe superar {$limiteKb} KB (".intdiv($limiteKb, 1024).' MB).',
            ]);
        }

        $mimeReal = (string) (mime_content_type($ruta) ?: 'application/octet-stream');
        if (! in_array($mimeReal, self::mimesPara($extensiones), true)) {
            throw ValidationException::withMessages([$campo => 'El contenido del archivo no coincide con una extensión permitida.']);
        }
    }

    public static function nombreSeguro(?string $nombre): string
    {
        $nombre = str_replace(['\\', '/'], '', (string) $nombre);
        $nombre = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $nombre);
        $nombre = (string) preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', $nombre);
        $nombre = ltrim(trim($nombre), '. ');

        return substr($nombre !== '' ? $nombre : 'documento', 0, 180);
    }

    private static function mimesPara(array $extensiones): array
    {
        $mimes = [];
        foreach ($extensiones as $extension) {
            $mimes = array_merge($mimes, self::MIME_POR_EXTENSION[$extension] ?? []);
        }

        return array_values(array_unique($mimes));
    }
}
