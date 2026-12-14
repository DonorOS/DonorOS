<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\McpPrimitiveKind;
use App\Mcp\Concerns\GuardsAccess;
use App\Mcp\Concerns\PresentsRecords;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * A tool of the DonorOS server. It is offered only to a request that may
 * use it, checks again before it runs, and is recorded in the audit log.
 * Its work is in `answer()`.
 */
abstract class DonorOsTool extends Tool
{
    use GuardsAccess, PresentsRecords;

    public function kind(): McpPrimitiveKind
    {
        return McpPrimitiveKind::Tool;
    }

    final public function handle(Request $request): Response|ResponseFactory
    {
        return $this->guarded($request, fn (): Response|ResponseFactory => $this->answer($request));
    }

    abstract protected function answer(Request $request): Response|ResponseFactory;
}
