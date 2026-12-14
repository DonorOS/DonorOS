<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Mcp\McpRegistrar;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where an AI client sends a person to approve a connection (RFC 003,
 * section 1). Passport checks the request and signs the person in first.
 *
 * A person is asked every time: an earlier approval never approves a new
 * connection silently. A request for any resource but this server is
 * refused, and so is every request while AI connections are off.
 */
final class AuthorizeController extends AuthorizationController
{
    public function __invoke(
        ServerRequestInterface $psrRequest,
        Request $request,
        ResponseInterface $psrResponse,
        AuthorizationViewResponse $viewResponse,
    ): Response|AuthorizationViewResponse {
        if (! app(OrganizationSettingsService::class)->current()->mcp_enabled) {
            return $this->refuse('AI connections are turned off', 'An admin has turned off AI connections for this organization. Nothing has been shared.', 403);
        }

        $resource = $request->query('resource');

        if ($resource !== null && ! self::namesThisServer($resource)) {
            return $this->refuse('This connection asks for another server', 'The app asked to connect to an address that is not this DonorOS server. Nothing has been shared.', 400);
        }

        return $this->authorize($psrRequest, $request, $psrResponse, $viewResponse);
    }

    /**
     * Whether a `resource` parameter (RFC 8707) names this server's /mcp
     * address. A trailing slash makes no difference.
     */
    private static function namesThisServer(mixed $resource): bool
    {
        return is_string($resource) && rtrim($resource, '/') === rtrim(McpRegistrar::resource(), '/');
    }

    /**
     * @param  array<int, mixed>  $scopes
     */
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }

    private function refuse(string $heading, string $message, int $status): Response
    {
        return response()->view('mcp.authorize-refused', [
            'heading' => $heading,
            'message' => $message,
        ], $status, ['Cache-Control' => 'no-store']);
    }
}
