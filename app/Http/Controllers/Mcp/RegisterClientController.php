<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Enums\McpScope;
use App\Services\Demo\DemoMode;
use App\Services\Mcp\Data\McpConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Passport\ClientRepository;
use Throwable;

/**
 * Dynamic client registration (RFC 7591) for AI clients (RFC 003, section 1).
 *
 * A client is given a stateless identifier: its name and redirect addresses,
 * encrypted with the application key. Nothing is stored until a person
 * approves it, so a registration nobody uses leaves no row behind.
 *
 * A client may send a person back only to a trusted host, a loopback
 * address on any port, or a desktop editor's own scheme, so that a stranger
 * cannot register a client that carries an approval somewhere unexpected.
 */
final class RegisterClientController extends OAuthRegisterController
{
    /**
     * What a client is called on a public demo, unless it is an AI app the
     * demo knows by name.
     */
    public const string DEMO_NAME = 'AI app';

    public function __invoke(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'client_name' => ['nullable', 'string', 'min:1', 'max:255'],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:10'],
            'redirect_uris.*' => ['bail', 'required', 'string', 'max:1024', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! $this->isValidRedirectUri($value)) {
                    $fail('Each redirect address must be a valid URL.');

                    return;
                }

                if (! $this->isTrustedRedirect($value)) {
                    $fail('This DonorOS server does not send people to '.parse_url($value, PHP_URL_HOST).'. Ask its administrator to add it to DONOROS_MCP_REDIRECT_DOMAINS.');
                }
            }],
        ]);

        if ($validator->fails()) {
            $errors = $validator->errors();
            $redirectError = $errors->first('redirect_uris*');

            return response()->json([
                'error' => $redirectError !== '' ? 'invalid_redirect_uri' : 'invalid_client_metadata',
                'error_description' => $redirectError !== '' ? $redirectError : $errors->first(),
            ], 400);
        }

        /** @var array{client_name?: string|null, redirect_uris: list<string>} $validated */
        $validated = $validator->validated();
        $name = app(DemoMode::class)->isEnabled()
            ? McpConnection::forDemo($this->resolveClientName($validated), self::DEMO_NAME)
            : McpConnection::clean($this->resolveClientName($validated));

        try {
            $clientId = app(ClientRepository::class)->createStatelessAuthorizationCodeGrantClient($name, $validated['redirect_uris']);
        } catch (Throwable $throwable) {
            report($throwable);

            return response()->json([
                'error' => 'server_error',
                'error_description' => 'The client could not be registered.',
            ], 500);
        }

        return response()->json([
            'client_id' => $clientId,
            'client_id_issued_at' => Date::now()->getTimestamp(),
            'client_name' => $name,
            'redirect_uris' => $validated['redirect_uris'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => implode(' ', array_map(fn (McpScope $scope): string => $scope->value, McpScope::cases())),
        ], 201, ['Cache-Control' => 'no-store']);
    }

    /**
     * Whether a redirect address may receive an approval: a desktop
     * editor's scheme, a loopback address, or a trusted host.
     */
    private function isTrustedRedirect(string $uri): bool
    {
        if (! in_array(parse_url($uri, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return true;
        }

        if ($this->isLocalhostUrl($uri)) {
            return true;
        }

        return Str::startsWith($uri, array_filter(
            $this->allowedDomains(),
            fn (string $domain): bool => ! $this->isLocalhostUrl($domain),
        ));
    }
}
