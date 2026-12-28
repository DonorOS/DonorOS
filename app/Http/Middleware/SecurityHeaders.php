<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The headers that tell a browser how far to trust a page of DonorOS. They
 * are set on every answer, whatever serves DonorOS in front, and a page
 * that has set a stricter one of its own keeps it.
 *
 * - Another site cannot draw the workspace in a frame, to trick a person
 *   who is signed in into pressing something.
 * - A file is read as the type DonorOS says it is.
 * - Another site is told the address a person came from, never the page.
 * - A page asks for no camera, microphone, or location.
 * - A browser that reached DonorOS over HTTPS keeps to HTTPS for a year.
 */
final class SecurityHeaders
{
    private const array HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Content-Security-Policy' => "base-uri 'self'; frame-ancestors 'self'; object-src 'none'",
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(), geolocation=(), microphone=()',
    ];

    private const string HTTPS_ONLY = 'max-age=31536000';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        if ($request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', self::HTTPS_ONLY);
        }

        return $response;
    }
}
