<?php

declare(strict_types=1);

use App\Actions\Mcp\CreateMcpTokenAction;
use App\Enums\McpTier;
use App\Enums\McpTokenLifetime;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/*
 * Nightly, DonorOS removes the AI clients nobody uses any more and the
 * tokens that can no longer be used. It removes nothing that still works.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-14 03:30:00');
});

function registeredClient(string $createdAt): Client
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback'], false);
    $client->forceFill(['created_at' => $createdAt])->save();

    return $client;
}

function accessToken(Client $client, User $user, array $attributes): Token
{
    return Passport::token()->forceFill([
        'id' => Str::random(80),
        'user_id' => $user->id,
        'client_id' => $client->getKey(),
        'name' => null,
        'scopes' => ['mcp:read'],
        'revoked' => false,
        ...$attributes,
    ]);
}

function refreshToken(Token $token, array $attributes): RefreshToken
{
    $refresh = Passport::refreshToken()->forceFill([
        'id' => Str::random(80),
        'access_token_id' => $token->getKey(),
        'revoked' => false,
        ...$attributes,
    ]);
    $refresh->save();

    return $refresh;
}

it('removes a client that has gone unused, and everything of its own', function (): void {
    $user = User::factory()->create();
    $client = registeredClient('2026-06-01');
    $token = accessToken($client, $user, ['created_at' => '2026-08-01', 'updated_at' => '2026-08-01', 'expires_at' => '2026-08-01 01:00:00']);
    $token->save();
    refreshToken($token, ['expires_at' => '2026-08-31']);

    $this->artisan('donoros:mcp-prune-clients')
        ->expectsOutputToContain('1 unused client')
        ->assertSuccessful();

    expect(Client::query()->count())->toBe(0)
        ->and(Token::query()->count())->toBe(0)
        ->and(RefreshToken::query()->count())->toBe(0);
});

it('keeps a client while one of its refresh tokens can still be used', function (): void {
    $user = User::factory()->create();
    $client = registeredClient('2026-06-01');
    $token = accessToken($client, $user, ['created_at' => '2026-08-01', 'updated_at' => '2026-08-01', 'expires_at' => '2026-08-01 01:00:00']);
    $token->save();
    refreshToken($token, ['expires_at' => '2027-01-10']);

    $this->artisan('donoros:mcp-prune-clients')->assertSuccessful();

    expect(Client::query()->count())->toBe(1)
        ->and(Token::query()->count())->toBe(1)
        ->and(RefreshToken::query()->count())->toBe(1);
});

it('keeps a client that was given a token in the last 90 days', function (): void {
    $user = User::factory()->create();
    $client = registeredClient('2026-06-01');
    accessToken($client, $user, ['created_at' => '2026-10-01', 'updated_at' => '2026-10-01', 'expires_at' => '2026-10-01 01:00:00'])->save();

    $this->artisan('donoros:mcp-prune-clients')->assertSuccessful();

    expect(Client::query()->count())->toBe(1);
});

it('removes a token a week after it expired or was revoked, and keeps the rest', function (): void {
    $user = User::factory()->create();
    app(CreateMcpTokenAction::class)->handle($user, 'Working', McpTier::Read, McpTokenLifetime::Quarter);
    $client = Client::query()->sole();

    $lapsed = accessToken($client, $user, ['created_at' => '2026-11-01', 'updated_at' => '2026-11-01', 'expires_at' => '2026-12-01']);
    $lapsed->save();
    $revoked = accessToken($client, $user, ['created_at' => '2026-11-01', 'updated_at' => '2026-12-01', 'expires_at' => '2027-03-01', 'revoked' => true]);
    $revoked->save();
    $recent = accessToken($client, $user, ['created_at' => '2026-11-01', 'updated_at' => '2026-12-12', 'expires_at' => '2027-03-01', 'revoked' => true]);
    $recent->save();

    $this->artisan('donoros:mcp-prune-clients')->assertSuccessful();

    expect(Token::query()->pluck('name', 'id')->keys()->all())
        ->not->toContain($lapsed->getKey())
        ->not->toContain($revoked->getKey())
        ->toContain($recent->getKey())
        ->and(Token::query()->where('name', 'Working')->exists())->toBeTrue()
        ->and(Client::query()->count())->toBe(1);
});
