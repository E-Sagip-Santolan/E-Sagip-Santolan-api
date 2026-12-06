<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AddApiSecurityHeaders
{
    /**
     * Attach standard API hardening headers and prevent caching of sensitive payloads.
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if (! $request->is('api/*')) {
            return $response;
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        $existingCacheControl = strtolower((string) $response->headers->get('Cache-Control', ''));

        // Keep explicit public caching (such as GET /api/skills), while preventing proxy/browser caching elsewhere.
        if (! str_contains($existingCacheControl, 'public')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
