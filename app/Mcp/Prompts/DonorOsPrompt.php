<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use App\Enums\McpPrimitiveKind;
use App\Mcp\Concerns\GuardsAccess;
use App\Mcp\Concerns\PresentsRecords;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;

/**
 * A prompt of the DonorOS server: a fundraising task a person starts by
 * name. It is offered only to a request whose tools can carry it out, and
 * is recorded in the audit log. Its message is written in `answer()`.
 */
abstract class DonorOsPrompt extends Prompt
{
    use GuardsAccess, PresentsRecords;

    public function kind(): McpPrimitiveKind
    {
        return McpPrimitiveKind::Prompt;
    }

    /**
     * What the prompt reads or drafts, as the workspace's playbook says it.
     */
    abstract public function touches(): string;

    /**
     * An example of the message a person sends, for the workspace's playbook.
     */
    abstract public function example(): string;

    /**
     * @return Response|list<Response>
     */
    final public function handle(Request $request): Response|array
    {
        return $this->guarded($request, fn (): Response|array => $this->answer($request));
    }

    /**
     * @return Response|list<Response>
     */
    abstract protected function answer(Request $request): Response|array;
}
