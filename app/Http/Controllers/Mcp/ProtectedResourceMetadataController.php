<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Mcp\McpRegistrar;
use Illuminate\Http\JsonResponse;

/**
 * The protected resource's metadata (RFC 9728), which tells a client that
 * /mcp is DonorOS's and which server issues its tokens.
 *
 * It is served by a controller, not by the closure laravel/mcp draws. That
 * closure reads the metadata through `static::`, and once routes are cached,
 * as every container caches them on start, it is restored bound to the
 * package's class and serves its defaults in place of DonorOS's.
 */
final class ProtectedResourceMetadataController
{
    public function __invoke(): JsonResponse
    {
        return response()->json(McpRegistrar::protectedResourceDocument());
    }
}
