<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Mcp\McpRegistrar;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Signs the stdio server in as the person whose personal access token it
 * was started with (RFC 003, section 1).
 *
 * The token comes from DONOROS_MCP_TOKEN in the environment the server was
 * started in, as an AI client on the server passes it, and is checked as
 * a token on /mcp is. The server then acts for that person, with their
 * role and the token's scopes, and its work is recorded as theirs.
 */
final class StdioAuthenticator
{
    /**
     * The environment variable that holds the token.
     */
    public const string TOKEN_VARIABLE = 'DONOROS_MCP_TOKEN';

    public function __construct(
        private readonly AuthFactory $auth,
    ) {}

    /**
     * @throws RuntimeException When there is no token, or it is not a valid one.
     */
    public function authenticate(?string $token = null): void
    {
        $token ??= $this->tokenFromEnvironment();

        if ($token === null) {
            throw new RuntimeException('Set '.self::TOKEN_VARIABLE.' to a personal access token from AI Connections in DonorOS. The stdio server acts for the person whose token it is.');
        }

        $guard = $this->auth->guard('api');

        if (! method_exists($guard, 'setRequest')) {
            throw new RuntimeException('The api guard cannot check a token.');
        }

        $guard->setRequest(Request::create('/'.McpRegistrar::PATH, 'POST', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]));

        if ($guard->user() === null) {
            throw new RuntimeException(self::TOKEN_VARIABLE.' is not a valid token. It may have expired or been revoked. Make a new one in AI Connections.');
        }

        $this->auth->shouldUse('api');
    }

    /**
     * Forget who the token belongs to, so the next message checks it again.
     * The stdio server lives as long as its client, and a token revoked or
     * expired meanwhile, or a person deactivated, then reaches nothing.
     */
    public function forget(): void
    {
        $guard = $this->auth->guard('api');

        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }
    }

    private function tokenFromEnvironment(): ?string
    {
        $token = getenv(self::TOKEN_VARIABLE);

        return is_string($token) && trim($token) !== '' ? trim($token) : null;
    }
}
