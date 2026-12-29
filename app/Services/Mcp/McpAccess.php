<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\Ability;
use App\Enums\McpScope;
use App\Enums\McpTier;
use App\Models\User;
use App\Services\Auth\TwoStepSignIn;
use App\Services\Demo\DemoMode;
use App\Services\Extensions\ExtensionAbilities;
use App\Services\Mcp\Data\McpConnection;
use App\Services\Organization\OrganizationSettingsService;
use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Client;
use Laravel\Passport\Contracts\ScopeAuthorizable;
use Laravel\Passport\Passport;
use Laravel\Passport\TransientToken;

/**
 * Decides what an AI connection may do (RFC 003, section 2).
 *
 * A tool, a prompt, or a resource is open to a request only while AI
 * connections are on, the user is active, the token carries the scope the
 * tier needs, and the user's role has every ability it needs. Drafting also
 * needs the organization to allow more than reading, and an installation
 * that is not a public demo. A scope can only narrow a role.
 *
 * Every primitive asks here twice: when the server lists what it offers,
 * and again inside its handler before it does anything.
 */
final class McpAccess
{
    /**
     * Whether this process is the stdio server, which acts for the person
     * whose token it was started with.
     */
    public private(set) bool $stdio = false;

    /**
     * The person the workspace's own assistant is working for now.
     */
    private ?User $assisted = null;

    /**
     * What a connection is told while its person owes the organization a
     * second step of signing in. A connection made earlier works again
     * once they have set one up.
     */
    public const string OWES_SECOND_STEP = 'Your organization asks everyone for two-step sign-in. Set it up in DonorOS under Sign-in security, and this connection will work again.';

    public function __construct(
        private readonly AuthFactory $auth,
        private readonly OrganizationSettingsService $organization,
        private readonly DemoMode $demo,
        private readonly TwoStepSignIn $twoStep,
        private readonly ExtensionAbilities $extensionAbilities,
    ) {}

    /**
     * Mark this process as the stdio server.
     */
    public function servingOverStdio(): void
    {
        $this->stdio = true;
    }

    /**
     * Do the work of the workspace's own assistant, for the person signed
     * in (RFC 004, section 3). While it runs, a tool is asked for as that
     * person, may read and draft as far as their role goes, and is recorded
     * as the assistant's. The assistant has a switch of its own, which
     * takes the place of the one for AI connections. Every other rule here
     * holds for both.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    public function assisting(User $user, Closure $work): mixed
    {
        $before = $this->assisted;
        $this->assisted = $user;

        try {
            return $work();
        } finally {
            $this->assisted = $before;
        }
    }

    /**
     * The person the request acts for, if it is authenticated as one.
     */
    public function user(): ?User
    {
        if ($this->assisted !== null) {
            return $this->assisted;
        }

        $user = $this->auth->guard()->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * The scopes of the request's token. A transient token, which Passport
     * gives a browser that holds its cookie, counts for nothing here.
     *
     * @return list<McpScope>
     */
    public function scopes(?User $user = null): array
    {
        if ($this->assisted !== null) {
            return McpScope::cases();
        }

        $token = ($user ?? $this->user())?->token();

        if (! $token instanceof ScopeAuthorizable || $token instanceof TransientToken) {
            return [];
        }

        return array_values(array_filter(McpScope::cases(), fn (McpScope $scope): bool => $token->can($scope->value)));
    }

    /**
     * Whether the request may use something of this tier that needs these
     * abilities.
     *
     * @param  list<Ability|string>  $abilities  Abilities of the core, and the names of abilities an extension declares.
     */
    public function permits(McpTier $tier, array $abilities = []): bool
    {
        return $this->refusal($tier, $abilities) === null;
    }

    /**
     * Why the request may not use something of this tier that needs these
     * abilities, or null when it may.
     *
     * @param  list<Ability|string>  $abilities  Abilities of the core, and the names of abilities an extension declares.
     */
    public function refusal(McpTier $tier, array $abilities = []): ?string
    {
        $user = $this->user();

        return $this->refusalFor($user, $user === null ? [] : $this->scopes($user), $tier, $abilities);
    }

    /**
     * Why a person holding a token with these scopes may not use something
     * of this tier that needs these abilities, or null when they may. The
     * workspace asks this to show each person what their AI can do.
     *
     * @param  list<McpScope>  $scopes
     * @param  list<Ability|string>  $abilities  Abilities of the core, and the names of abilities an extension declares.
     */
    public function refusalFor(?User $user, array $scopes, McpTier $tier, array $abilities = []): ?string
    {
        $settings = $this->organization->current();

        if ($this->assisted === null && ! $settings->mcp_enabled) {
            return 'An admin has turned AI connections off.';
        }

        if ($this->assisted !== null && ! $settings->assistant_enabled && ! $this->demo->isEnabled()) {
            return 'An admin has turned the assistant off.';
        }

        if ($user === null || ! $user->isActive()) {
            return 'This connection is not signed in as an active user.';
        }

        if ($this->twoStep->mustSetUp($user)) {
            return self::OWES_SECOND_STEP;
        }

        if (! in_array($tier->scope(), $scopes, true)) {
            return $tier === McpTier::Read
                ? 'This connection was not given access to read.'
                : 'This connection was given read-only access.';
        }

        if ($tier === McpTier::Draft && $this->demo->isEnabled()) {
            return 'AI connections to the public demo are read-only.';
        }

        if ($tier === McpTier::Draft && $settings->mcp_read_only) {
            return 'An admin has limited AI connections to reading.';
        }

        foreach ($abilities as $ability) {
            $held = $ability instanceof Ability
                ? $user->allows($ability)
                : $this->extensionAbilities->allows($user, $ability);

            if (! $held) {
                return "Your role, {$user->role->getLabel()}, does not include this.";
            }
        }

        return null;
    }

    /**
     * Whether a person could draft anything at all through a connection,
     * which decides whether the consent screen and the token form offer
     * drafting.
     */
    public function canDraft(User $user): bool
    {
        return $this->draftRefusal($user) === null;
    }

    /**
     * Why a person could draft nothing through a connection, or null when
     * they could draft something.
     */
    public function draftRefusal(User $user): ?string
    {
        $both = [McpScope::Read, McpScope::Write];

        $refusal = $this->refusalFor($user, $both, McpTier::Draft);

        if ($refusal !== null) {
            return $refusal;
        }

        foreach ([Ability::ManageConstituents, Ability::ManageGifts] as $ability) {
            if ($this->refusalFor($user, $both, McpTier::Draft, [$ability]) === null) {
                return null;
            }
        }

        return "Your role, {$user->role->getLabel()}, can read but not draft.";
    }

    /**
     * The connection the request came through: its name, its client, and
     * its token.
     */
    public function connection(): McpConnection
    {
        if ($this->assisted !== null) {
            return McpConnection::assistant();
        }

        $token = $this->user()?->token();

        $attributes = $token instanceof AccessToken ? $token->toArray() : [];
        $clientId = $attributes['oauth_client_id'] ?? null;
        $tokenId = $attributes['oauth_access_token_id'] ?? null;

        $client = is_string($clientId) ? Passport::client()->newQuery()->find($clientId) : null;
        $personal = $client instanceof Client && $client->hasGrantType('personal_access');
        $tokenName = $personal && is_string($tokenId)
            ? Passport::token()->newQuery()->whereKey($tokenId)->value('name')
            : null;

        $name = match (true) {
            is_string($tokenName) && $tokenName !== '' => $tokenName,
            $client instanceof Client && ! $personal => $client->name,
            default => $this->stdio ? 'Local server' : 'AI connection',
        };

        return new McpConnection(
            name: McpConnection::clean($name),
            clientId: is_string($clientId) ? $clientId : null,
            tokenId: is_string($tokenId) ? $tokenId : null,
            personal: $personal,
            stdio: $this->stdio,
        );
    }
}
