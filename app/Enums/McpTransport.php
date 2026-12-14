<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How an AI client reached the server: over HTTP at /mcp, or through the
 * stdio server started on the server itself.
 */
enum McpTransport: string
{
    case Http = 'http';
    case Stdio = 'stdio';
}
