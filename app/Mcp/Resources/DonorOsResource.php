<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\McpPrimitiveKind;
use App\Enums\McpTier;
use App\Mcp\Concerns\GuardsAccess;
use App\Mcp\Concerns\PresentsRecords;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Resource;

/**
 * A resource of the DonorOS server: something a client reads by its
 * address. Every resource only reads. It is offered only to a request
 * that may read it, and is recorded in the audit log.
 */
#[MimeType('application/json')]
abstract class DonorOsResource extends Resource
{
    use GuardsAccess, PresentsRecords;

    public function kind(): McpPrimitiveKind
    {
        return McpPrimitiveKind::Resource;
    }

    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    final public function handle(Request $request): Response
    {
        return $this->guarded($request, fn (): Response => $this->answer($request));
    }

    abstract protected function answer(Request $request): Response;
}
