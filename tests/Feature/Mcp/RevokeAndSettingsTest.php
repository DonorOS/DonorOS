<?php

declare(strict_types=1);

use App\Actions\Mcp\CreateMcpTokenAction;
use App\Actions\Mcp\RevokeMcpAccessAction;
use App\Actions\Mcp\UpdateMcpSettingsAction;
use App\Actions\Users\DeactivateUserAction;
use App\Actions\Users\ResetPasswordAction;
use App\Enums\McpTier;
use App\Enums\McpTokenLifetime;
use App\Exceptions\InvariantViolationException;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Mcp\StdioAuthenticator;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\PersonalAccessTokenResult;

/*
 * Disconnecting AI connections, and the organization's two switches.
 */

/**
 * @return PersonalAccessTokenResult<mixed>
 */
function personalToken(User $user, string $name = 'Claude Code'): PersonalAccessTokenResult
{
    return app(CreateMcpTokenAction::class)->handle($user, $name, McpTier::Read, McpTokenLifetime::Quarter);
}

/**
 * An app's access token and the refresh token that renews it, as an
 * approved connection leaves them.
 *
 * @return array{client: string, token: string, refresh: string}
 */
function appConnection(User $user, string $name = 'Claude'): array
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient($name, ['https://claude.ai/api/mcp/auth_callback'], confidential: false);
    $token = Passport::token()->newQuery()->forceCreate([
        'id' => bin2hex(random_bytes(40)),
        'user_id' => $user->id,
        'client_id' => $client->id,
        'scopes' => ['mcp:read'],
        'revoked' => false,
        'expires_at' => now()->addHour(),
    ]);
    $refresh = Passport::refreshToken()->newQuery()->forceCreate([
        'id' => bin2hex(random_bytes(40)),
        'access_token_id' => $token->id,
        'revoked' => false,
        'expires_at' => now()->addDays(30),
    ]);

    return ['client' => (string) $client->id, 'token' => (string) $token->id, 'refresh' => (string) $refresh->id];
}

function isRevoked(string $tokenId): bool
{
    return (bool) Passport::token()->newQuery()->whereKey($tokenId)->value('revoked');
}

function isRefreshRevoked(string $refreshId): bool
{
    return (bool) Passport::refreshToken()->newQuery()->whereKey($refreshId)->value('revoked');
}

it('revokes one of a person\'s tokens, and the token stops working', function (): void {
    $user = User::factory()->create();
    $result = personalToken($user);
    $other = personalToken($user, 'Cursor');

    app(RevokeMcpAccessAction::class)->token($user, $result->accessTokenId);

    expect(isRevoked($result->accessTokenId))->toBeTrue()
        ->and(isRevoked($other->accessTokenId))->toBeFalse();

    $this->withToken($result->accessToken)
        ->withHeaders(['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized();
});

it('refuses to revoke someone else\'s token', function (): void {
    $owner = User::factory()->create();
    $result = personalToken($owner);

    expect(fn () => app(RevokeMcpAccessAction::class)->token(User::factory()->create(), $result->accessTokenId))
        ->toThrow(InvariantViolationException::class, 'That connection is not one of yours.');
    expect(isRevoked($result->accessTokenId))->toBeFalse();
});

it('disconnects an app, with the refresh tokens that would renew it', function (): void {
    $user = User::factory()->create();
    $claude = appConnection($user);
    $cursor = appConnection($user, 'Cursor');

    $revoked = app(RevokeMcpAccessAction::class)->client($user, $claude['client']);

    expect($revoked)->toBe(1)
        ->and(isRevoked($claude['token']))->toBeTrue()
        ->and(isRefreshRevoked($claude['refresh']))->toBeTrue()
        ->and(isRevoked($cursor['token']))->toBeFalse()
        ->and(isRefreshRevoked($cursor['refresh']))->toBeFalse();
});

it('disconnects everything a person has when they are deactivated', function (): void {
    User::factory()->create();
    $user = User::factory()->create();
    $token = personalToken($user);
    $app = appConnection($user);
    $colleague = personalToken(User::factory()->create());

    app(DeactivateUserAction::class)->deactivate($user);

    expect(isRevoked($token->accessTokenId))->toBeTrue()
        ->and(isRevoked($app['token']))->toBeTrue()
        ->and(isRefreshRevoked($app['refresh']))->toBeTrue()
        ->and(isRevoked($colleague->accessTokenId))->toBeFalse();
});

it('disconnects everything a person has when they choose a new password from a reset link', function (): void {
    $user = User::factory()->create();
    $token = personalToken($user);
    $app = appConnection($user);
    $colleague = personalToken(User::factory()->create());

    app(ResetPasswordAction::class)->handle($user, 'a new password of theirs');

    expect(isRevoked($token->accessTokenId))->toBeTrue()
        ->and(isRevoked($app['token']))->toBeTrue()
        ->and(isRefreshRevoked($app['refresh']))->toBeTrue()
        ->and(isRevoked($colleague->accessTokenId))->toBeFalse();
});

it('disconnects every person\'s connections at once', function (): void {
    $first = personalToken(User::factory()->create());
    $second = appConnection(User::factory()->create());

    expect(app(RevokeMcpAccessAction::class)->everyone())->toBe(2)
        ->and(isRevoked($first->accessTokenId))->toBeTrue()
        ->and(isRevoked($second['token']))->toBeTrue()
        ->and(isRefreshRevoked($second['refresh']))->toBeTrue();
});

it('checks a stdio token again for each message, so revoking it takes effect', function (): void {
    $user = User::factory()->create();
    $result = personalToken($user);
    $stdio = app(StdioAuthenticator::class);

    $stdio->authenticate($result->accessToken);
    app(RevokeMcpAccessAction::class)->token($user, $result->accessTokenId);

    expect(Auth::guard('api')->user()?->getAuthIdentifier())->toBe($user->id);

    $stdio->forget();

    expect(Auth::guard('api')->user())->toBeNull();
});

it('sets the organization\'s switches', function (): void {
    OrganizationSetting::factory()->create();

    $settings = app(UpdateMcpSettingsAction::class)->handle(enabled: true, readOnly: true);

    expect($settings->refresh())
        ->mcp_enabled->toBeTrue()
        ->mcp_read_only->toBeTrue();

    app(UpdateMcpSettingsAction::class)->handle(enabled: false, readOnly: false);

    expect(OrganizationSetting::query()->sole())
        ->mcp_enabled->toBeFalse()
        ->mcp_read_only->toBeFalse();
});

it('waits for setup before it sets a switch', function (): void {
    expect(fn () => app(UpdateMcpSettingsAction::class)->handle(enabled: false, readOnly: false))
        ->toThrow(InvariantViolationException::class, 'Finish setting up DonorOS');
});
