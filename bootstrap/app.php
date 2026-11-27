<?php

use App\Http\Middleware\EnsureSecureResponses;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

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
                    $status = method_exists($e, 'getStatusCode') ? $e->getStatusCode() : 500;

                    return response()->json([
                        'error' => true,
                        'message' => $status === 500 ? 'Incidencia técnica interna controlada en servidor.' : $e->getMessage(),
                    ], $status);
                }
            }

            return null;
        });
    })->create();
