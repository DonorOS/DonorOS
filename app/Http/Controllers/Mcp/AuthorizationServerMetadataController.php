<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Mcp\McpRegistrar;
use Illuminate\Http\JsonResponse;

/**
 * The authorization server's metadata (RFC 8414): where a client registers,
 * asks a person, and exchanges a code, and what DonorOS supports.
 *
 * Served by a controller for the reason ProtectedResourceMetadataController
 * gives: laravel/mcp's own route loses DonorOS's metadata once routes are
 * cached.
 */
final class AuthorizationServerMetadataController
{
    public function __invoke(): JsonResponse
    {
        return response()->json(McpRegistrar::authorizationServerDocument());
    }
}
