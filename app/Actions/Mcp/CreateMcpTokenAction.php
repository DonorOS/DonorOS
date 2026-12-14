<?php

declare(strict_types=1);

namespace App\Actions\Mcp;

use App\Enums\McpScope;
use App\Enums\McpTier;
use App\Enums\McpTokenLifetime;
use App\Exceptions\InvariantViolationException;
use App\Models\User;
use App\Services\Demo\DemoMode;
use App\Services\Mcp\Data\McpConnection;
use App\Services\Mcp\McpAccess;
use Carbon\CarbonInterval;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\PersonalAccessTokenResult;
use RuntimeException;

/**
 * Makes a personal access token for an AI client that is given a token by
 * hand: Claude Code, Grok Build, the stdio server, or a script (RFC 003,
 * section 1). The token is shown once, and acts as the person who made it.
 *
 * Drafting is given only when the person could draft something now.
 */
final class CreateMcpTokenAction
{
    /**
     * The name of the client that personal access tokens belong to.
     */
    public const string CLIENT_NAME = 'DonorOS personal access';

    /**
     * What a token is called on a public demo, unless it is named after an
     * AI app the demo knows.
     */
    public const string DEMO_NAME = 'Visitor\'s token';

    public function __construct(
        private readonly McpAccess $access,
        private readonly ClientRepository $clients,
        private readonly DemoMode $demo,
    ) {}

    /**
     * @return PersonalAccessTokenResult<mixed> Its `accessToken` is the token itself, shown once.
     *
     * @throws InvariantViolationException
     */
    public function handle(User $user, string $name, McpTier $tier, McpTokenLifetime $lifetime): PersonalAccessTokenResult
    {
        $name = trim($name);

        if ($name === '') {
            throw new InvariantViolationException('Name the token after where it will be used, such as "Claude Code on my laptop".');
        }

        $refusal = $this->access->refusalFor($user, [McpScope::Read], McpTier::Read)
            ?? ($tier === McpTier::Draft ? $this->access->draftRefusal($user) : null);

        if ($refusal !== null) {
            throw new InvariantViolationException($refusal);
        }

        return DB::transaction(function () use ($user, $name, $tier, $lifetime): PersonalAccessTokenResult {
            $this->ensurePersonalAccessClient();

            $default = Passport::personalAccessTokensExpireIn();
            Passport::personalAccessTokensExpireIn(CarbonInterval::days((int) $lifetime->value));

            try {
                return $user->createToken(
                    $this->demo->isEnabled() ? McpConnection::forDemo($name, self::DEMO_NAME) : McpConnection::clean($name),
                    array_map(fn (McpScope $scope): string => $scope->value, McpScope::forTier($tier)),
                );
            } finally {
                Passport::personalAccessTokensExpireIn($default);
            }
        });
    }

    /**
     * The client personal access tokens belong to, made the first time one
     * is needed.
     */
    private function ensurePersonalAccessClient(): void
    {
        try {
            $this->clients->personalAccessClient('users');
        } catch (RuntimeException) {
            $this->clients->createPersonalAccessGrantClient(self::CLIENT_NAME, 'users');
        }
    }
}
