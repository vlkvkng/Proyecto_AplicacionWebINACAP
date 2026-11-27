<?php

use App\Http\Middleware\EnsureSecureResponses;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Logging\RedactSensitiveDataProcessor;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
        ]);

        $middleware->web(append: [
            EnsureUserIsActive::class,
            EnsureSecureResponses::class,
        ]);

        $hosts = array_values(array_filter(array_map('trim', explode(',', (string) env('APP_TRUSTED_HOSTS', '')))));

        if ($hosts !== []) {
            $middleware->trustHosts(at: $hosts);
        }

        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))));

        if ($proxies !== []) {
            $middleware->trustProxies(
                at: $proxies,
                headers: Request::HEADER_X_FORWARDED_FOR
                    | Request::HEADER_X_FORWARDED_HOST
                    | Request::HEADER_X_FORWARDED_PORT
                    | Request::HEADER_X_FORWARDED_PROTO,
            );
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                if (! config('app.debug')) {
                    $status = method_exists($e, 'getStatusCode')
                        ? $e->getStatusCode()
                        : (property_exists($e, 'status') && is_numeric($e->status) ? (int) $e->status : 500);
                    $respuesta = [
                        'error' => true,
                        'message' => $status === 500
                            ? 'Incidencia técnica interna controlada en servidor.'
                            : RedactSensitiveDataProcessor::redactarTexto($e->getMessage()),
                    ];

                    if ($e instanceof ValidationException) {
                        $respuesta['errors'] = array_map(
                            fn (array $mensajes): array => array_map(
                                fn (string $mensaje): string => RedactSensitiveDataProcessor::redactarTexto($mensaje),
                                $mensajes
                            ),
                            $e->errors()
                        );
                    }

                    return response()->json($respuesta, $status);
                }
            }

            return null;
        });
    })->create();
