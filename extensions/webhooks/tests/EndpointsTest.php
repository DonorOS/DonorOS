<?php

declare(strict_types=1);

use App\Enums\DomainEventType;
use App\Exceptions\InvariantViolationException;
use DonorOS\Webhooks\Actions\Data\EndpointData;
use DonorOS\Webhooks\Actions\ManageEndpointsAction;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use DonorOS\Webhooks\Testing\FakeHostResolver;
use DonorOS\Webhooks\WebhooksExtension;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->hosts = FakeHostResolver::install();
});

/*
 * Endpoints: where events are sent, which events, and the secret each
 * request is signed with.
 */

/**
 * What is entered for an endpoint, with anything a test wants to change.
 */
function webhookEndpointData(mixed ...$changes): EndpointData
{
    return new EndpointData(...[
        'name' => 'Automation',
        'url' => 'https://hooks.example.org/donoros',
        'events' => [DomainEventType::GiftPosted, DomainEventType::ReceiptIssued],
        ...$changes,
    ]);
}

it('creates an active endpoint with a signing secret of its own, stored encrypted', function () {
    $endpoints = app(ManageEndpointsAction::class);

    $endpoint = $endpoints->create(webhookEndpointData(name: '  Automation  ', url: ' https://hooks.example.org/donoros '));
    $another = $endpoints->create(webhookEndpointData(name: 'Chat', includesContact: true));

    expect($endpoint->refresh())
        ->name->toBe('Automation')
        ->url->toBe('https://hooks.example.org/donoros')
        ->events->toBe(['gift.posted', 'receipt.issued'])
        ->includes_contact->toBeFalse()
        ->is_active->toBeTrue()
        ->secret->toMatch('/^whs_[0-9a-f]{48}$/')
        ->and($another->refresh())
        ->includes_contact->toBeTrue()
        ->secret->toMatch('/^whs_[0-9a-f]{48}$/')
        ->secret->not->toBe($endpoint->secret);

    expect(DB::table('ext_webhooks_endpoints')->where('id', $endpoint->id)->value('secret'))
        ->not->toContain($endpoint->secret)
        ->not->toContain('whs_');
});

it('never gives the secret away with the endpoint', function () {
    $endpoint = app(ManageEndpointsAction::class)->create(webhookEndpointData());

    expect($endpoint->toArray())->not->toHaveKey('secret')
        ->and($endpoint->toJson())->not->toContain($endpoint->secret);
});

it('keeps each event once', function () {
    $endpoint = app(ManageEndpointsAction::class)->create(webhookEndpointData(
        events: [DomainEventType::GiftPosted, DomainEventType::GiftReversed, DomainEventType::GiftPosted],
    ));

    expect($endpoint->refresh()->events)->toBe(['gift.posted', 'gift.reversed']);
});

it('changes an endpoint and leaves its secret as it was', function () {
    $endpoint = WebhookEndpoint::factory()->create();
    $secret = $endpoint->secret;

    app(ManageEndpointsAction::class)->update($endpoint, webhookEndpointData(
        name: 'Chat',
        url: 'https://chat.example.org/incoming',
        events: [DomainEventType::ConstituentCreated],
        includesContact: true,
    ));

    expect($endpoint->refresh())
        ->name->toBe('Chat')
        ->url->toBe('https://chat.example.org/incoming')
        ->events->toBe(['constituent.created'])
        ->includes_contact->toBeTrue()
        ->secret->toBe($secret);
});

it('refuses what cannot be an endpoint', function (array $changes, string $reason) {
    $this->hosts->point('intranet.example.org', ['192.168.1.20']);
    $endpoint = WebhookEndpoint::factory()->create();
    $endpoints = app(ManageEndpointsAction::class);

    expect(fn () => $endpoints->create(webhookEndpointData(...$changes)))
        ->toThrow(InvariantViolationException::class, $reason)
        ->and(fn () => $endpoints->update($endpoint, webhookEndpointData(...$changes)))
        ->toThrow(InvariantViolationException::class, $reason);

    expect(WebhookEndpoint::query()->count())->toBe(1)
        ->and($endpoint->refresh())->name->toBe('Automation')->url->toBe('https://hooks.example.org/donoros');
})->with([
    'no name' => [['name' => '   '], 'Give the endpoint a name.'],
    'a name too long to keep' => [['name' => str_repeat('a', 101)], 'The name can be at most 100 characters.'],
    'an address too long to keep' => [['url' => 'https://hooks.example.org/'.str_repeat('a', 2_048)], 'The address can be at most 2,048 characters.'],
    'no events' => [['events' => []], 'Choose at least one event to send.'],
    'an address on a private network' => [['url' => 'https://intranet.example.org/hook'], 'private or reserved network'],
    'an address with a password' => [['url' => 'https://admin:secret@hooks.example.org/hook'], 'cannot carry a user name or password'],
]);

it('rotates the secret, so the one before it no longer signs', function () {
    $endpoint = WebhookEndpoint::factory()->create();
    $before = $endpoint->secret;

    $rotated = app(ManageEndpointsAction::class)->rotateSecret($endpoint);

    expect($rotated->secret)->toMatch('/^whs_[0-9a-f]{48}$/')->not->toBe($before)
        ->and($endpoint->refresh()->secret)->toBe($rotated->secret);
});

it('pauses an endpoint and resumes it', function () {
    $endpoint = WebhookEndpoint::factory()->create();
    $endpoints = app(ManageEndpointsAction::class);

    $endpoints->pause($endpoint);
    expect($endpoint->refresh()->is_active)->toBeFalse();

    $endpoints->resume($endpoint);
    expect($endpoint->refresh()->is_active)->toBeTrue();
});

it('leaves an endpoint paused when its address has come to lead somewhere private', function () {
    $endpoint = WebhookEndpoint::factory()->paused()->create();
    $this->hosts->point('hooks.example.org', ['127.0.0.1']);

    expect(fn () => app(ManageEndpointsAction::class)->resume($endpoint))
        ->toThrow(InvariantViolationException::class, 'private or reserved network');

    expect($endpoint->refresh()->is_active)->toBeFalse();
});

it('deletes an endpoint with its delivery log, and no other', function () {
    $endpoint = WebhookEndpoint::factory()->create();
    $other = WebhookEndpoint::factory()->create(['name' => 'Chat']);
    WebhookDelivery::factory()->delivered()->count(2)->create(['endpoint_id' => $endpoint->id]);
    $kept = WebhookDelivery::factory()->delivered()->create(['endpoint_id' => $other->id]);

    app(ManageEndpointsAction::class)->delete($endpoint);

    expect(WebhookEndpoint::query()->pluck('id')->all())->toBe([$other->id])
        ->and(WebhookDelivery::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('adds no sample endpoint to an installation that is not a public demo', function () {
    app(WebhooksExtension::class)->seedDemoData();

    expect(WebhookEndpoint::query()->count())->toBe(0)
        ->and(WebhookDelivery::query()->count())->toBe(0);
});
