<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Enums\McpScope;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Server\Registrar;

/**
 * The MCP registrar, with DonorOS's own OAuth metadata (RFC 003, section 1).
 *
 * The package's metadata names one scope, `mcp:use`. DonorOS names its two,
 * `mcp:read` and `mcp:write`, so that a person chooses between reading and
 * drafting. It also says that the authorization response carries `iss`, and
 * that a public client needs no secret. Both metadata documents describe the
 * one server, at /mcp, whichever of their addresses is asked.
 */
final class McpRegistrar extends Registrar
{
    /**
     * Where the server is served.
     */
    public const string PATH = 'mcp';

    /**
     * What one address may ask of the server in a minute, with or without
     * a token: several people in one office, each at their own limit.
     */
    public const int MOST_REQUESTS_A_MINUTE_FROM_ONE_ADDRESS = 600;

    /**
     * @return array<string, array<int, string>|string|bool>
     */
    protected static function authorizationServerMetadata(string $oauthPrefix): array
    {
        return [
            'issuer' => self::issuer(),
            'authorization_endpoint' => route('passport.authorizations.authorize'),
            'token_endpoint' => route('passport.token'),
            ...Route::has('mcp.oauth.register') ? ['registration_endpoint' => route('mcp.oauth.register')] : [],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'scopes_supported' => self::scopes(),
            'authorization_response_iss_parameter_supported' => true,
        ];
    }

    /**
     * @return array<string, array<int, string>|string>
     */
    protected static function protectedResourceMetadata(string $path): array
    {
        return [
            'resource' => self::resource(),
            'resource_name' => 'DonorOS',
            'authorization_servers' => [self::issuer()],
            'scopes_supported' => self::scopes(),
            'bearer_methods_supported' => ['header'],
        ];
    }

    /**
     * The protected resource's metadata, at either of its addresses.
     *
     * @return array<string, array<int, string>|string>
     */
    public static function protectedResourceDocument(): array
    {
        return self::protectedResourceMetadata('');
    }

    /**
     * The authorization server's metadata, at either of its addresses.
     *
     * @return array<string, array<int, string>|string|bool>
     */
    public static function authorizationServerDocument(): array
    {
        return self::authorizationServerMetadata('oauth');
    }

    /**
     * The authorization server's identifier: the address DonorOS is reached at.
     */
    public static function issuer(): string
    {
        return rtrim(url('/'), '/');
    }

    /**
     * The address of the MCP server, which is the resource a token is for.
     */
    public static function resource(): string
    {
        return url('/'.self::PATH);
    }

    /**
     * @return list<string>
     */
    private static function scopes(): array
    {
        return array_map(fn (McpScope $scope): string => $scope->value, McpScope::cases());
    }
}
