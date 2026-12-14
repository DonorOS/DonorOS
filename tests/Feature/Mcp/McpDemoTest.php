<?php

declare(strict_types=1);

use App\Actions\Mcp\CreateMcpTokenAction;
use App\Actions\Mcp\RevokeMcpAccessAction;
use App\Actions\Mcp\UpdateMcpSettingsAction;
use App\Enums\McpTier;
use App\Enums\McpTokenLifetime;
use App\Exceptions\InvariantViolationException;
use App\Mcp\Servers\DonorOsServer;
use App\Mcp\Tools\CreateDonorTool;
use App\Mcp\Tools\SearchDonorsTool;
use App\Models\OrganizationSetting;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Passport\Passport;
use Tests\Fixtures\Demo\BootsInDemoMode;

/*
 * On a public demo, anyone may connect. AI connections only read, a name a
 * stranger typed is never shown to the next visitor, and the switches stay
 * as they are until the demo resets.
 */

uses(BootsInDemoMode::class);

beforeEach(function (): void {
    OrganizationSetting::factory()->create();
});

it('keeps the name of an AI app it knows, and calls any other an AI app', function (string $given, string $shown): void {
    $this->postJson('/oauth/register', [
        'client_name' => $given,
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        'token_endpoint_auth_method' => 'none',
    ])
        ->assertCreated()
        ->assertJsonPath('client_name', $shown);
})->with([
    'a known app' => ['Claude', 'Claude'],
    'a known app in another case' => ['chatgpt', 'ChatGPT'],
    'Grok Build, which was Cursor' => ['Grok Build', 'Grok Build'],
    'anything else' => ['Visit my site now', 'AI app'],
]);

it('names a visitor\'s token after an app it knows, or not at all, and makes it read-only', function (): void {
    $user = User::factory()->create();

    $known = app(CreateMcpTokenAction::class)->handle($user, 'Claude Code', McpTier::Read, McpTokenLifetime::Month);
    $other = app(CreateMcpTokenAction::class)->handle($user, 'Something rude', McpTier::Read, McpTokenLifetime::Month);

    expect($known->getToken()?->name)->toBe('Claude Code')
        ->and($other->getToken()?->name)->toBe(CreateMcpTokenAction::DEMO_NAME)
        ->and(fn () => app(CreateMcpTokenAction::class)->handle($user, 'Claude Code', McpTier::Draft, McpTokenLifetime::Month))
        ->toThrow(InvariantViolationException::class, 'AI connections to the public demo are read-only.');
});

it('approves a connection for reading only, whatever was chosen', function (): void {
    $user = User::factory()->create();
    $clientId = $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        'token_endpoint_auth_method' => 'none',
    ])->json('client_id');
    $verifier = Str::random(64);

    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'state' => 'demo',
        'resource' => url('/mcp'),
    ]))->assertOk()->assertSee('Drafting is not offered. AI connections to the public demo are read-only.');

    $location = (string) $this->post('/oauth/authorize', ['auth_token' => session('authToken'), 'access' => 'draft'])->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $answer);

    $token = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'code_verifier' => $verifier,
        'code' => $answer['code'],
    ])->assertOk()->json();

    expect(Passport::token()->newQuery()->sole()->scopes)->toBe(['mcp:read'])
        ->and($token['access_token'])->toBeString();
});

it('offers no drafting even to a token that carries it', function (): void {
    Passport::actingAs(User::factory()->create(), ['mcp:read', 'mcp:write']);

    DonorOsServer::tools()
        ->assertRegistered(SearchDonorsTool::class)
        ->assertNotRegistered(CreateDonorTool::class);

    $response = app(CreateDonorTool::class)->handle(new Request(['first_name' => 'Pat']));

    expect((string) $response->content())->toBe('AI connections to the public demo are read-only.');
});

it('keeps the switches, and every visitor\'s connections, until the demo resets', function (): void {
    expect(fn () => app(UpdateMcpSettingsAction::class)->handle(enabled: false, readOnly: false))
        ->toThrow(InvariantViolationException::class, 'AI connections stay on and read-only')
        ->and(fn () => app(RevokeMcpAccessAction::class)->everyone())
        ->toThrow(InvariantViolationException::class, 'kept until the demo resets');
});

it('limits each visitor to twenty requests a minute', function (): void {
    Passport::actingAs(User::factory()->create(), ['mcp:read']);
    $call = fn () => $this->withHeaders(['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);

    foreach (range(1, 20) as $attempt) {
        $call()->assertOk();
    }

    $call()->assertTooManyRequests();
});
