<?php

declare(strict_types=1);

use App\Actions\Mcp\CreateMcpTokenAction;
use App\Enums\McpTier;
use App\Enums\McpTokenLifetime;
use App\Exceptions\InvariantViolationException;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Mcp\StdioAuthenticator;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Token;

/*
 * A person makes a personal access token for a client they set up by
 * hand. The token acts as them, for as long as they chose.
 */

function makeToken(User $user, McpTier $tier = McpTier::Read, McpTokenLifetime $lifetime = McpTokenLifetime::Quarter): string
{
    return app(CreateMcpTokenAction::class)->handle($user, 'Claude Code on my laptop', $tier, $lifetime)->accessToken;
}

it('makes a token with the access and lifetime the person chose', function (McpTier $tier, array $scopes, McpTokenLifetime $lifetime, int $days): void {
    $user = User::factory()->create();

    // Passport stamps a token from the server's own clock, which a test cannot move.
    $earliest = new DateTimeImmutable("+{$days} days");
    makeToken($user, $tier, $lifetime);
    $latest = new DateTimeImmutable("+{$days} days");

    $token = Token::query()->sole();

    expect($token->user_id)->toBe($user->id)
        ->and($token->name)->toBe('Claude Code on my laptop')
        ->and($token->scopes)->toBe($scopes)
        ->and($token->expires_at->getTimestamp())->toBeBetween($earliest->getTimestamp(), $latest->getTimestamp());
})->with([
    'read only, for 30 days' => [McpTier::Read, ['mcp:read'], McpTokenLifetime::Month, 30],
    'read and draft, for a year' => [McpTier::Draft, ['mcp:read', 'mcp:write'], McpTokenLifetime::Year, 365],
]);

it('refuses drafting to a role that cannot draft', function (): void {
    makeToken(User::factory()->viewer()->create(), McpTier::Draft);
})->throws(InvariantViolationException::class, 'Your role, Viewer, can read but not draft.');

it('refuses drafting while AI connections are limited to reading', function (): void {
    OrganizationSetting::factory()->create(['mcp_read_only' => true]);

    makeToken(User::factory()->create(), McpTier::Draft);
})->throws(InvariantViolationException::class, 'An admin has limited AI connections to reading.');

it('makes no token while AI connections are off', function (): void {
    OrganizationSetting::factory()->create(['mcp_enabled' => false]);

    makeToken(User::factory()->create());
})->throws(InvariantViolationException::class, 'An admin has turned AI connections off.');

it('signs the stdio server in as the person whose token it is', function (): void {
    $user = User::factory()->create();
    $token = makeToken($user);

    app(StdioAuthenticator::class)->authenticate($token);

    expect(Auth::user()?->is($user))->toBeTrue()
        ->and(Auth::user()?->tokenCan('mcp:read'))->toBeTrue()
        ->and(Auth::user()?->tokenCan('mcp:write'))->toBeFalse();
});

it('does not start the stdio server without a valid token', function (?string $token, string $message): void {
    putenv(StdioAuthenticator::TOKEN_VARIABLE);

    expect(fn () => app(StdioAuthenticator::class)->authenticate($token))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'no token' => [null, 'Set DONOROS_MCP_TOKEN to a personal access token'],
    'not a token' => ['not-a-token', 'DONOROS_MCP_TOKEN is not a valid token.'],
]);
