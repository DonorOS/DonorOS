<?php

declare(strict_types=1);

/*
 * The hosts an AI client may send a person back to after they approve it,
 * and may call /mcp from in a browser (RFC 003, section 1). By default
 * these are Claude's, ChatGPT's, Grok Build's (which keeps Cursor's host),
 * and Visual Studio Code's. DONOROS_MCP_REDIRECT_DOMAINS replaces the list,
 * separated by commas.
 */
$trustedHosts = array_values(array_filter(array_map(
    trim(...),
    // Compose passes a setting left out of .env as an empty value, which
    // keeps the default.
    explode(',', (string) (env('DONOROS_MCP_REDIRECT_DOMAINS') ?: 'https://claude.ai,https://claude.com,https://chatgpt.com,https://www.cursor.com,https://vscode.dev')),
), fn (string $host): bool => $host !== ''));

/*
 * The settings laravel/mcp reads for DonorOS's MCP server.
 */
return [

    /*
     * Where a client that registers itself may send a person back. A
     * loopback address is allowed on any port, for desktop and
     * command-line clients.
     */
    'redirect_domains' => [
        ...$trustedHosts,
        'http://localhost',
        'http://127.0.0.1',
        'http://[::1]',
    ],

    /*
     * Desktop editors that receive the person back through their own scheme.
     */
    'custom_schemes' => ['cursor', 'vscode'],

    /*
     * A browser may call /mcp only from DonorOS's own address, a loopback
     * address, or a trusted host. AI services call it from their servers,
     * which send no Origin.
     */
    'allowed_origins' => $trustedHosts,

    /*
     * DonorOS is its own authorization server, at APP_URL.
     */
    'authorization_server' => null,

    'tool_search' => [
        'max_tool_calls' => 10,
        'max_output_bytes' => 65_536,
    ],

    /*
     * DonorOS calls no other MCP server.
     */
    'clients' => [],

];
