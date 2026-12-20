<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every API response. The API serves JSON and file
 * downloads, never pages, so nothing it returns may be framed, sniffed into
 * another type, or run scripts.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        $response->headers->remove('X-Powered-By');
        if (function_exists('header_remove') && !headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }
}
