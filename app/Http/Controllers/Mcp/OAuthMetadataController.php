<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Mcp\McpRegistrar;
use Illuminate\Http\JsonResponse;

/**
 * The two metadata documents a client reads to find how to sign in: the
 * protected resource's (RFC 9728) and the authorization server's (RFC 8414).
 *
 * They are served by a controller, not by the closures laravel/mcp draws.
 * Those closures read the metadata through `static::`, and once routes are
 * cached, as every container caches them on start, a closure is restored
 * bound to the package's class and serves its defaults in place of
 * DonorOS's.
 */
final class OAuthMetadataController
{
    public function protectedResource(): JsonResponse
    {
        return response()->json(McpRegistrar::protectedResourceDocument());
    }

    public function authorizationServer(): JsonResponse
    {
        return response()->json(McpRegistrar::authorizationServerDocument());
    }
}
