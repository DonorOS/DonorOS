<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\Pages\SignInSecurity;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

const CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

/**
 * Register a client as Claude does, and return its identifier.
 */
function registerClient(string $redirect = CLAUDE_CALLBACK, string $name = 'Claude'): string
{
    return test()->postJson('/oauth/register', [
        'client_name' => $name,
        'redirect_uris' => [$redirect],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');
}

/**
 * @return array{verifier: string, query: array<string, string>}
 */
function authorizationRequest(string $clientId, string $redirect = CLAUDE_CALLBACK, array $overrides = []): array
{
    $verifier = Str::random(64);

    return [
        'verifier' => $verifier,
        'query' => [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-123',
            'scope' => 'mcp:use',
            'resource' => url('/mcp'),
            ...$overrides,
        ],
    ];
}

/**
 * Sign in, approve the client with the access chosen, and exchange the
 * code for tokens.
 *
 * @return array<string, mixed>
 */
function connect(User $user, string $access = 'draft', string $redirect = CLAUDE_CALLBACK): array
{
    $clientId = registerClient($redirect);
    $request = authorizationRequest($clientId, $redirect);

    test()->actingAs($user)->get('/oauth/authorize?'.http_build_query($request['query']))->assertOk();

    $location = test()->post('/oauth/authorize', ['auth_token' => session('authToken'), 'access' => $access])
        ->assertRedirect()
        ->headers->get('Location');

    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $answer);

    return test()->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => $redirect,
        'code_verifier' => $request['verifier'],
        'code' => $answer['code'],
    ])->assertOk()->json();
}

/**
 * Send one JSON-RPC request to /mcp and return the answer, which may be an
 * error.
 *
 * @return array<string, mixed>
 */
function mcpCall(string $method, array $params = [], ?string $token = null): array
{
    $request = test()->withHeaders(['Accept' => 'application/json, text/event-stream']);

    if ($token !== null) {
        $request = $request->withToken($token);
    }

    return $request->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])->json();
}

describe('metadata', function (): void {
    it('describes the server as a protected resource at both addresses', function (string $path): void {
        $this->getJson($path)
            ->assertOk()
            ->assertJson([
                'resource' => url('/mcp'),
                'authorization_servers' => [url('/')],
                'scopes_supported' => ['mcp:read', 'mcp:write'],
            ]);
    })->with([
        '/.well-known/oauth-protected-resource',
        '/.well-known/oauth-protected-resource/mcp',
    ]);

    it('describes DonorOS as an authorization server that requires PKCE and returns its issuer', function (): void {
        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJson([
                'issuer' => url('/'),
                'authorization_endpoint' => url('/oauth/authorize'),
                'token_endpoint' => url('/oauth/token'),
                'registration_endpoint' => url('/oauth/register'),
                'code_challenge_methods_supported' => ['S256'],
                'grant_types_supported' => ['authorization_code', 'refresh_token'],
                'scopes_supported' => ['mcp:read', 'mcp:write'],
                'authorization_response_iss_parameter_supported' => true,
            ])
            ->assertJsonPath('token_endpoint_auth_methods_supported.0', 'none');
    });

    it('tells a client without a token where to sign in', function (): void {
        $this->withHeaders(['Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
    });
});

describe('registration', function (): void {
    it('registers a client without storing anything until a person approves it', function (): void {
        $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => [CLAUDE_CALLBACK],
        ])
            ->assertCreated()
            ->assertJson([
                'client_name' => 'Claude',
                'redirect_uris' => [CLAUDE_CALLBACK],
                'token_endpoint_auth_method' => 'none',
                'grant_types' => ['authorization_code', 'refresh_token'],
            ])
            ->assertJsonPath('client_id', fn (string $id): bool => str_starts_with($id, 'passport_sc_'));

        expect(Client::query()->count())->toBe(0);
    });

    it('accepts a loopback address on any port, and an editor\'s own scheme', function (string $redirect): void {
        $this->postJson('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => [$redirect]])->assertCreated();
    })->with([
        'http://localhost:53682/callback',
        'http://127.0.0.1:9000/callback',
        'cursor://anysphere.cursor-retrieval/oauth/callback',
    ]);

    it('accepts the addresses each AI app it trusts returns to', function (array $redirects): void {
        $this->postJson('/oauth/register', ['client_name' => 'AI app', 'redirect_uris' => $redirects])->assertCreated();
    })->with([
        'ChatGPT' => [['https://chatgpt.com/connector_platform_oauth_redirect']],
        'Grok Build' => [['https://www.cursor.com/agents/mcp/oauth/callback', 'http://localhost:8787/callback']],
        'Visual Studio Code' => [['http://127.0.0.1:33418/', 'https://vscode.dev/redirect']],
    ]);

    it('refuses to send a person anywhere but a trusted host', function (string $redirect): void {
        $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$redirect]])
            ->assertStatus(400)
            ->assertJson(['error' => 'invalid_redirect_uri']);
    })->with([
        'https://claude.ai.example.com/callback',
        'https://example.com/callback',
        'javascript://alert(1)',
        'https://user:secret@claude.ai/callback',
    ]);

    it('limits how often one address may register', function (): void {
        foreach (range(1, 10) as $attempt) {
            $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [CLAUDE_CALLBACK]])->assertCreated();
        }

        $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [CLAUDE_CALLBACK]])->assertTooManyRequests();
    });
});

describe('consent', function (): void {
    it('sends a person who is not signed in to sign in first', function (): void {
        $request = authorizationRequest(registerClient());

        $this->get('/oauth/authorize?'.http_build_query($request['query']))
            ->assertRedirect(route('filament.app.auth.login'));
    });

    it('refuses a code challenge that was not made with S256', function (?string $method): void {
        $request = authorizationRequest(registerClient(), overrides: ['code_challenge_method' => $method]);

        $this->actingAs(User::factory()->create())
            ->get('/oauth/authorize?'.http_build_query(array_filter($request['query'], fn (?string $value): bool => $value !== null)))
            ->assertBadRequest()
            ->assertSee('Nothing has been shared');

        expect(session('authRequest'))->toBeNull();
    })->with([
        'sent in the clear' => ['plain'],
        'with no method named, which the library reads as in the clear' => [null],
    ]);

    it('keeps a person signed in when the request asks for them to be signed out', function (): void {
        $user = User::factory()->create();
        $request = authorizationRequest(registerClient(), overrides: ['prompt' => 'login consent']);

        $this->actingAs($user)
            ->get('/oauth/authorize?'.http_build_query($request['query']))
            ->assertOk();

        $this->assertAuthenticatedAs($user);
    });

    it('names the client, the person, and what they may choose', function (): void {
        $request = authorizationRequest(registerClient(name: 'Claude'));

        $this->actingAs(User::factory()->create(['name' => 'Avery Brooks']))
            ->get('/oauth/authorize?'.http_build_query($request['query']))
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertSee('Connect Claude to')
            ->assertSee('Avery Brooks')
            ->assertSee('Read only')
            ->assertSee('Read and draft')
            ->assertSee('Afterward you will return to claude.ai.');
    });

    it('offers only reading to a role that cannot draft, and says why', function (): void {
        $request = authorizationRequest(registerClient());

        $this->actingAs(User::factory()->viewer()->create())
            ->get('/oauth/authorize?'.http_build_query($request['query']))
            ->assertOk()
            ->assertSee('Read only')
            ->assertDontSee('Read and draft')
            ->assertSee('Your role, Viewer, can read but not draft.');
    });

    it('offers only reading while AI connections are limited to reading', function (): void {
        OrganizationSetting::factory()->create(['mcp_read_only' => true]);
        $request = authorizationRequest(registerClient());

        $this->actingAs(User::factory()->create())
            ->get('/oauth/authorize?'.http_build_query($request['query']))
            ->assertOk()
            ->assertDontSee('Read and draft')
            ->assertSee('An admin has limited AI connections to reading.');
    });

    it('sends a person who owes the organization a second step to set it up before they approve anything', function (): void {
        OrganizationSetting::factory()->create(['requires_two_step_sign_in' => true]);
        $request = authorizationRequest(registerClient());
        $address = '/oauth/authorize?'.http_build_query($request['query']);

        $this->actingAs(User::factory()->create())->get($address)->assertRedirect(SignInSecurity::getUrl());
        $this->post('/oauth/authorize', ['access' => 'read'])->assertRedirect(SignInSecurity::getUrl());

        $this->actingAs(User::factory()->withAuthenticatorApp()->create())->get($address)->assertOk();
    });

    it('approves nothing while AI connections are off', function (): void {
        OrganizationSetting::factory()->create(['mcp_enabled' => false]);
        $request = authorizationRequest(registerClient());

        $this->actingAs(User::factory()->create())
            ->get('/oauth/authorize?'.http_build_query($request['query']))
            ->assertForbidden()
            ->assertSee('AI connections are turned off');
    });

    it('refuses a request for another server', function (): void {
        $request = authorizationRequest(registerClient(), overrides: ['resource' => 'https://elsewhere.example/mcp']);

        $this->actingAs(User::factory()->create())
            ->get('/oauth/authorize?'.http_build_query($request['query']))
            ->assertStatus(400)
            ->assertSee('This connection asks for another server');
    });

    it('asks again, rather than approving silently, when the client returns', function (): void {
        $user = User::factory()->create();
        connect($user);

        $client = Client::query()->sole();
        $request = authorizationRequest($client->getKey(), overrides: ['scope' => 'mcp:read mcp:write']);

        $this->actingAs($user)
            ->get('/oauth/authorize?'.http_build_query($request['query']))
            ->assertOk()
            ->assertSee('Read and draft');
    });

    it('tells the client a person declined, and gives it nothing', function (): void {
        $request = authorizationRequest(registerClient());

        $this->actingAs(User::factory()->create())->get('/oauth/authorize?'.http_build_query($request['query']))->assertOk();

        $location = $this->delete('/oauth/authorize', ['auth_token' => session('authToken')])
            ->assertRedirect()
            ->headers->get('Location');

        expect($location)
            ->toStartWith(CLAUDE_CALLBACK.'?')
            ->toContain('error=access_denied')
            ->toContain('state=state-123')
            ->toContain('iss='.urlencode(url('/')));

        expect(Client::query()->count())->toBe(0)
            ->and(Token::query()->count())->toBe(0);
    });
});

describe('tokens', function (): void {
    it('issues tokens for what the person chose, whatever the client asked for', function (string $access, array $scopes): void {
        $user = User::factory()->create();

        $tokens = connect($user, $access);

        expect($tokens)->toHaveKeys(['access_token', 'refresh_token', 'expires_in'])
            ->and($tokens['expires_in'])->toBeLessThanOrEqual(3600);

        $token = Token::query()->sole();

        expect($token->scopes)->toBe($scopes)
            ->and($token->user_id)->toBe($user->id)
            ->and(Client::query()->sole()->name)->toBe('Claude');
    })->with([
        'read only' => ['read', ['mcp:read']],
        'read and draft' => ['draft', ['mcp:read', 'mcp:write']],
    ]);

    it('gives a role that cannot draft a read-only token, whatever was sent', function (): void {
        connect(User::factory()->role(UserRole::Viewer)->create(), 'draft');

        expect(Token::query()->sole()->scopes)->toBe(['mcp:read']);
    });

    it('returns the issuer with the code', function (): void {
        $request = authorizationRequest(registerClient());

        $this->actingAs(User::factory()->create())->get('/oauth/authorize?'.http_build_query($request['query']));

        $location = $this->post('/oauth/authorize', ['auth_token' => session('authToken'), 'access' => 'read'])
            ->headers->get('Location');

        expect($location)
            ->toStartWith(CLAUDE_CALLBACK.'?')
            ->toContain('code=')
            ->toContain('state=state-123')
            ->toContain('iss='.urlencode(url('/')));
    });

    it('lets a token reach the server, as the person who approved it', function (): void {
        $tokens = connect(User::factory()->create(['name' => 'Avery Brooks']), 'read');

        $answer = mcpCall('resources/read', ['uri' => 'donoros://organization'], $tokens['access_token']);

        $organization = json_decode($answer['result']['contents'][0]['text'], true);

        expect($organization['you']['name'])->toBe('Avery Brooks')
            ->and($organization['this_connection'])->toBe([
                'may_read' => true,
                'may_draft' => false,
                'read_only_for_everyone' => false,
            ]);
    });

    it('replaces the refresh token each time it is used', function (): void {
        $tokens = connect(User::factory()->create(), 'read');
        $clientId = Client::query()->sole()->getKey();

        $refreshed = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertOk()->json();

        expect($refreshed['refresh_token'])->not->toBe($tokens['refresh_token']);

        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertStatus(400);
    });

    it('cannot renew a connection once the signing key is replaced', function (): void {
        // The key DonorOS makes and stores for itself, which is the one it can replace.
        config(['passport.private_key' => null, 'passport.public_key' => null]);

        $tokens = connect(User::factory()->create(), 'read');
        $clientId = Client::query()->sole()->getKey();

        $this->artisan('donoros:oauth-keys', ['--rotate' => true, '--force' => true])->assertSuccessful();

        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertStatus(400);
    });

    it('stops answering a person once they are deactivated', function (): void {
        $user = User::factory()->create();
        $tokens = connect($user, 'read');

        $user->forceFill(['deactivated_at' => now()])->save();
        app(OrganizationSettingsService::class)->forget();

        $answer = mcpCall('resources/read', ['uri' => 'donoros://organization'], $tokens['access_token']);

        expect($answer)->toHaveKey('error')
            ->and($answer['error']['message'])->toContain('not found');
    });

    it('leaves out the grants AI connections do not use', function (): void {
        expect(Passport::$deviceCodeGrantEnabled)->toBeFalse()
            ->and(Passport::$passwordGrantEnabled)->toBeFalse()
            ->and(Passport::$implicitGrantEnabled)->toBeFalse();

        $this->get('/oauth/device')->assertNotFound();
    });
});

it('keeps the trusted hosts when the setting arrives empty, as Compose passes one left out of .env', function (): void {
    putenv('DONOROS_MCP_REDIRECT_DOMAINS=');

    try {
        $config = require config_path('mcp.php');
    } finally {
        putenv('DONOROS_MCP_REDIRECT_DOMAINS');
    }

    expect($config['redirect_domains'])->toContain('https://claude.ai', 'https://chatgpt.com', 'https://vscode.dev', 'http://127.0.0.1');
});

it('keeps its own metadata once routes are cached, as every container caches them', function (string $address): void {
    $router = app('router');
    $routes = $router->getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }

    $router->setCompiledRoutes($routes->compile());

    $this->getJson($address)
        ->assertOk()
        ->assertJsonPath('scopes_supported', ['mcp:read', 'mcp:write']);
})->with([
    '/.well-known/oauth-protected-resource',
    '/.well-known/oauth-protected-resource/mcp',
    '/.well-known/oauth-authorization-server',
    '/.well-known/oauth-authorization-server/mcp',
]);
