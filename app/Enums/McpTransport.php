<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How an AI reached the tools: over HTTP at /mcp, through the stdio server
 * started on the server itself, or from inside the workspace, as the
 * assistant does.
 */
enum McpTransport: string
{
    case Http = 'http';
    case Stdio = 'stdio';
    case App = 'app';
}
