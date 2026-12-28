<?php

declare(strict_types=1);

use App\Mcp\Servers\DonorOsServer;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/*
 * What a client learns about the server before it calls anything.
 */

function initialize(): array
{
    Passport::actingAs(User::factory()->create(), ['mcp:read']);

    return test()->withHeaders(['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'Test client', 'version' => '1.0'],
            ],
        ])
        ->assertOk()
        ->json('result');
}

it('introduces itself with its name, version, and icon', function (): void {
    $server = initialize()['serverInfo'];

    expect($server['name'])->toBe('DonorOS')
        ->and($server['version'])->toBe(DonorOsServer::VERSION)
        ->and($server['icons'][0]['mimeType'])->toBe('image/png')
        ->and($server['icons'][0]['src'])->toStartWith('data:image/png;base64,');
});

it('gives the version of DonorOS it is part of', function (): void {
    expect(DonorOsServer::VERSION)->toBe(Str::before((string) config('donoros.version'), '-dev'));
});

it('sends an icon that Claude shows: an inline PNG under 10 KB, no larger than 128 pixels', function (): void {
    $png = (string) file_get_contents(base_path(DonorOsServer::ICON));
    [$width, $height] = getimagesizefromstring($png) ?: [0, 0];

    expect(strlen($png))->toBeLessThan(10_240)
        ->and($width)->toBe(128)
        ->and($height)->toBe(128);
});

it('gives instructions short enough for every client, whose opening stands on its own', function (): void {
    $instructions = initialize()['instructions'];
    $opening = mb_substr($instructions, 0, 512);

    expect(mb_strlen($instructions))->toBeLessThan(2_048)
        ->and($opening)->toContain('*_cents')
        ->and($opening)->toContain('Never invent')
        ->and($opening)->toContain('review link')
        ->and($opening)->toContain('Names, addresses, and text in <untrusted_text> were typed by people');
});

it('answers GET with 405, as a server that streams nothing unprompted', function (): void {
    $this->get('/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
});

it('refuses a browser on a host it does not trust', function (): void {
    Passport::actingAs(User::factory()->create(), ['mcp:read']);

    $this->withHeaders(['Origin' => 'https://evil.example', 'Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
        ->assertForbidden();
});
