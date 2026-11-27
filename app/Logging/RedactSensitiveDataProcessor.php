<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class RedactSensitiveDataProcessor implements ProcessorInterface
{
    private const CLAVES_SENSIBLES = [
        'password',
        'passwd',
        'secret',
        'token',
        'api_key',
        'apikey',
        'authorization',
        'cookie',
        'session',
        'access_key',
        'private_key',
        'clave',
        'contrasena',
        'contraseña',
        'rut',
    ];

    private const PATRONES = [
        '/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i' => 'Bearer [REDACTED]',
        '/\b(password|passwd|secret|token|api[_-]?key|authorization|cookie|clave|contrasena|contraseña)\b\s*[:=]\s*["\']?[^"\'\s,;}]+/iu' => '$1=[REDACTED]',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::redactarTexto($record->message),
            context: self::redactar($record->context),
            extra: self::redactar($record->extra),
        );
    }

    public static function redactar(mixed $valor): mixed
    {
        if (is_array($valor)) {
            $resultado = [];
            foreach ($valor as $clave => $item) {
                $resultado[$clave] = self::esClaveSensible((string) $clave)
                    ? '[REDACTED]'
                    : self::redactar($item);
            }

            return $resultado;
        }

        return is_string($valor) ? self::redactarTexto($valor) : $valor;
    }

    public static function redactarTexto(string $texto): string
    {
        foreach (self::PATRONES as $patron => $reemplazo) {
            $texto = (string) preg_replace($patron, $reemplazo, $texto);
        }

        return $texto;
    }

    private static function esClaveSensible(string $clave): bool
    {
        $clave = strtolower(str_replace(['ñ', ' '], ['n', '_'], $clave));

        foreach (self::CLAVES_SENSIBLES as $sensible) {
            if (str_contains($clave, $sensible)) {
                return true;
            }
        }

        return false;
    }
}
