<?php

declare(strict_types=1);

use App\Enums\McpOutcome;
use App\Enums\McpPrimitiveKind;
use App\Enums\McpTier;
use App\Enums\McpTransport;
use App\Mcp\Resources\DonorResource;
use App\Mcp\Resources\OrganizationResource;
use App\Mcp\Servers\DonorOsServer;
use App\Models\McpAuditLog;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Mcp\McpAccess;
use App\Services\Mcp\McpArgumentRedactor;
use Laravel\Mcp\Request;
use Laravel\Passport\Passport;

/*
 * Every request an AI connection makes is recorded with who made it,
 * through which connection, what it was, and how it ended.
 */

it('records a request, as the person and connection that made it', function (): void {
    $user = User::factory()->create();
    Passport::actingAs($user, ['mcp:read']);

    DonorOsServer::resource(OrganizationResource::class)->assertOk();

    $entry = McpAuditLog::query()->sole();

    expect($entry->user_id)->toBe($user->id)
        ->and($entry->connection_name)->toBe('AI connection')
        ->and($entry->transport)->toBe(McpTransport::Http)
        ->and($entry->kind)->toBe(McpPrimitiveKind::Resource)
        ->and($entry->name)->toBe('organization')
        ->and($entry->tier)->toBe(McpTier::Read)
        ->and($entry->outcome)->toBe(McpOutcome::Succeeded)
        ->and($entry->duration_ms)->toBeGreaterThanOrEqual(0);
});

it('offers nothing to a person who owes the organization a second step, until they set one up', function (): void {
    OrganizationSetting::factory()->create(['requires_two_step_sign_in' => true]);
    Passport::actingAs(User::factory()->create(), ['mcp:read']);

    DonorOsServer::resources()->assertNotRegistered(OrganizationResource::class);

    $response = app(OrganizationResource::class)->handle(new Request);

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toBe(McpAccess::OWES_SECOND_STEP)
        ->and(McpAuditLog::query()->sole()->outcome)->toBe(McpOutcome::Denied);

    Passport::actingAs(User::factory()->withAuthenticatorApp()->create(), ['mcp:read']);

    DonorOsServer::resource(OrganizationResource::class)->assertOk();
});

it('offers nothing while AI connections are off, and says why if it is reached', function (): void {
    OrganizationSetting::factory()->create(['mcp_enabled' => false]);
    Passport::actingAs(User::factory()->create(), ['mcp:read']);

    DonorOsServer::resources()->assertNotRegistered(OrganizationResource::class);

    $resource = app(OrganizationResource::class);
    $response = $resource->handle(new Request);

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toBe('An admin has turned AI connections off.')
        ->and(McpAuditLog::query()->sole()->outcome)->toBe(McpOutcome::Denied);
});

it('offers nothing to a token without a scope it knows', function (): void {
    Passport::actingAs(User::factory()->create(), ['mcp:use']);

    DonorOsServer::resources()->assertNotRegistered(OrganizationResource::class);
});

it('names the stdio server as such', function (): void {
    Passport::actingAs(User::factory()->create(), ['mcp:read']);
    app(McpAccess::class)->servingOverStdio();

    DonorOsServer::resource(OrganizationResource::class)->assertOk();

    expect(McpAuditLog::query()->sole())
        ->transport->toBe(McpTransport::Stdio)
        ->connection_name->toBe('Local server');
});

it('keeps ids, amounts, and choices, and only the shape of anything a person typed', function (): void {
    $redacted = app(McpArgumentRedactor::class)->redact([
        'constituent_id' => 12,
        'min_amount' => '500.00',
        'status' => 'open',
        'query' => 'Avery Brooks',
        'email' => 'avery@example.org',
        'raw_text' => "Check 1042 from Avery Brooks\n$250",
        'notes' => ['one', 'two'],
        'address' => ['line1' => '1 Main St', 'city' => 'Springfield'],
        'flag' => true,
        'phone' => 5550100,
    ], ['constituent_id', 'min_amount', 'status']);

    expect($redacted)->toBe([
        'address' => '[object, 2 fields]',
        'constituent_id' => 12,
        'email' => '[text, 17 characters]',
        'flag' => '[yes or no]',
        'min_amount' => '500.00',
        'notes' => '[list, 2 items]',
        'phone' => '[number]',
        'query' => '[text, 12 characters]',
        'raw_text' => '[text, 33 characters]',
        'status' => 'open',
    ]);
});

it('keeps only the shape of a name or an address put where an id, a date, or a choice belongs', function (mixed $given, mixed $kept): void {
    expect(app(McpArgumentRedactor::class)->redact(['donor_id' => $given], ['donor_id']))->toBe(['donor_id' => $kept]);
})->with([
    'a name' => ['Margaret Chen', '[text, 13 characters]'],
    'an email address' => ['jane@example.org', '[text, 16 characters]'],
    'a name among ids' => [[12, 'Margaret Chen'], '[list, 2 items]'],
    'a sentence that starts like a choice' => ["posted\nand her address is 12 Mill St", '[text, 36 characters]'],
    'an id sent as text' => ['12', '12'],
    'a date' => ['2026-07-01', '2026-07-01'],
    'a choice' => ['first-time-donors', 'first-time-donors'],
]);

it('does not repeat in the log what a resource was asked for', function (): void {
    Passport::actingAs(User::factory()->create(), ['mcp:read']);

    DonorOsServer::resource(DonorResource::class, ['id' => 'jane@example.org'])->assertHasErrors(['No constituent has that id.']);

    expect(json_encode(McpAuditLog::query()->sole()->only(['arguments', 'message'])))->not->toContain('jane');
});

it('keeps an entry a year, and removes it after', function (): void {
    $this->travelTo('2026-12-14 12:00:00');
    $user = User::factory()->create();

    McpAuditLog::factory()->for($user)->create(['created_at' => now()->subDays(366)]);
    $kept = McpAuditLog::factory()->for($user)->create(['created_at' => now()->subDays(364)]);

    $this->artisan('donoros:mcp-prune-activity')
        ->expectsOutputToContain('1 entry older than 365 days was removed.')
        ->assertSuccessful();

    expect(McpAuditLog::query()->pluck('id')->all())->toBe([$kept->id]);
});
