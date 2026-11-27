<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSecureResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->debeForzarHttps($request)) {
            return redirect()->secure($request->getRequestUri());
        }

        $response = $next($request);

        if (app()->environment('production')) {
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

            if ($request->isSecure()) {
                $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
            }
        }

        return $response;
    }

    private function debeForzarHttps(Request $request): bool
    {
        return app()->environment('production')
            && (bool) config('app.force_https', true)
            && ! $request->isSecure();
    }
}
