<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CorsMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $allowedOrigins = config('services.cors.allowed_origins', []);
        $origin = $request->headers->get('Origin');
        $allowOriginHeader = $this->resolveAllowedOrigin($origin, is_array($allowedOrigins) ? $allowedOrigins : []);

        if ($request->getMethod() === 'OPTIONS') {
            $response = response('', 204);
            if ($allowOriginHeader !== null) {
                $response->headers->set('Access-Control-Allow-Origin', $allowOriginHeader);
                $response->headers->set('Vary', 'Origin');
            }
            $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, Accept, ngrok-skip-browser-warning');
            $response->headers->set('Access-Control-Max-Age', '86400');

            return $response;
        }

        $response = $next($request);

        if ($allowOriginHeader !== null) {
            $response->headers->set('Access-Control-Allow-Origin', $allowOriginHeader);
            $response->headers->set('Vary', 'Origin');
            $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, Accept, ngrok-skip-browser-warning');
            $response->headers->set('Access-Control-Max-Age', '86400');
        }

        $response->headers->set('Cache-Control', 'no-cache, no-store, must-revalidate');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    }

    private function resolveAllowedOrigin(?string $origin, array $allowedOrigins): ?string
    {
        if (in_array('*', $allowedOrigins, true)) {
            return '*';
        }

        if (!$origin) {
            return null;
        }

        $normalizedOrigin = rtrim($origin, '/');
        foreach ($allowedOrigins as $allowed) {
            if (rtrim((string) $allowed, '/') === $normalizedOrigin) {
                return $origin;
            }
        }

        return null;
    }
}
