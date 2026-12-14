<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Enums\McpScope;
use App\Enums\McpTier;
use App\Http\Controllers\Mcp\Concerns\RedirectsWithIssuer;
use App\Models\User;
use App\Services\Mcp\McpAccess;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Http\Request;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person approves a connection on the consent screen.
 *
 * What they chose decides the token's scopes, whatever the client asked
 * for. Drafting is given only when the person could draft something now:
 * a choice sent for a role that cannot draft, or while AI connections are
 * limited to reading, is approved as reading.
 */
final class ApproveController extends ApproveAuthorizationController
{
    use RedirectsWithIssuer;

    public function __invoke(Request $request, ResponseInterface $psrResponse): Response
    {
        $authRequest = $this->getAuthRequestFromSession($request);
        $user = $request->user();
        $access = app(McpAccess::class);

        $allowed = $user instanceof User
            && $user->isActive()
            && app(OrganizationSettingsService::class)->current()->mcp_enabled;

        if ($allowed) {
            $tier = McpTier::tryFrom($request->string('access')->toString()) ?? McpTier::Read;

            if ($tier === McpTier::Draft && ! $access->canDraft($user)) {
                $tier = McpTier::Read;
            }

            $authRequest->setScopes(array_map(
                fn (McpScope $scope): Scope => new Scope($scope->value),
                McpScope::forTier($tier),
            ));
        }

        $authRequest->setAuthorizationApproved($allowed);

        return $this->answerWithIssuer(fn (): Response => $this->withErrorHandling(fn (): Response => $this->convertResponse(
            $this->server->completeAuthorizationRequest($authRequest, $psrResponse)
        )));
    }
}
