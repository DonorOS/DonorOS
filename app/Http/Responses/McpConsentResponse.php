<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Enums\McpTier;
use App\Models\User;
use App\Services\Mcp\Data\McpConnection;
use App\Services\Mcp\McpAccess;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The consent screen an AI client sends a person to (RFC 003, section 1).
 * It names the client as it named itself, where it will return, and the
 * person approving, and lets them choose between reading, and reading and
 * drafting. Drafting is offered only when the person could draft something.
 */
final class McpConsentResponse implements AuthorizationViewResponse
{
    /**
     * @var array<string, mixed>
     */
    private array $parameters = [];

    public function __construct(
        private readonly McpAccess $access,
        private readonly OrganizationSettingsService $organization,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function withParameters(array $parameters = []): static
    {
        $this->parameters = $parameters;

        return $this;
    }

    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        $client = $this->parameters['client'] ?? null;
        $user = $this->parameters['user'] ?? null;

        abort_unless($client instanceof Client && $user instanceof User, 400);

        $draftRefusal = $this->access->draftRefusal($user);

        return response()->view('mcp.authorize', [
            'organization' => $this->organization->current()->name,
            'clientName' => McpConnection::clean($client->name),
            'returnsTo' => self::describeRedirect($request->query('redirect_uri')),
            'user' => $user,
            'authToken' => (string) ($this->parameters['authToken'] ?? ''),
            'tiers' => $draftRefusal === null ? [McpTier::Read, McpTier::Draft] : [McpTier::Read],
            'draftRefusal' => $draftRefusal,
        ], headers: [
            // The screen approves access to a person's records: it is never
            // framed by another site, nor kept by a cache.
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "frame-ancestors 'none'",
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Where the client will send the person: its scheme and host, and a
     * port for an address on the person's own computer.
     */
    public static function describeRedirect(mixed $redirectUri): ?string
    {
        if (! is_string($redirectUri)) {
            return null;
        }

        $parts = parse_url($redirectUri);

        if ($parts === false || ! isset($parts['host'])) {
            return null;
        }

        $host = $parts['host'];

        if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return 'an app on your computer';
        }

        $scheme = $parts['scheme'] ?? 'https';

        return $scheme === 'https' ? $host : "{$scheme}://{$host}";
    }
}
