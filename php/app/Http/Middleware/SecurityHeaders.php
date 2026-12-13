<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser-side defences for every page and API response. The Content Security Policy is
 * production-only, because Vite's dev server serves scripts from another origin.
 *
 * Narrower than the original's policy: Google login is a server-side redirect now, so no
 * Google script, frame or style has to be allowed.
 */
class SecurityHeaders
{
    private const CSP = [
        "default-src 'self'",
        "base-uri 'self'",
        "form-action 'self'",
        "frame-ancestors 'self'",
        "object-src 'none'",
        "script-src 'self'",
        // React sets style attributes (e.g. card colours).
        "style-src 'self' 'unsafe-inline'",
        "font-src 'self' https: data:",
        // Favicons of saved pages come from anywhere.
        "img-src 'self' data: https: http:",
        "connect-src 'self'",
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (app()->isProduction()) {
            // Only over https: on plain http the browser would rewrite our own redirects to
            // https and fail. Behind a TLS proxy, TRUSTED_PROXIES makes the request count as secure.
            $csp = $request->secure() ? [...self::CSP, 'upgrade-insecure-requests'] : self::CSP;
            $response->headers->set('Content-Security-Policy', implode('; ', $csp));
        }
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        return $response;
    }
}
