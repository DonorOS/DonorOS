<?php

declare(strict_types=1);

use App\Enums\DomainEventType;
use App\Enums\UserRole;
use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use DonorOS\Webhooks\Enums\DeliveryStatus;
use DonorOS\Webhooks\Filament\Pages\WebhookDeliveries;
use DonorOS\Webhooks\Filament\Pages\Webhooks;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use DonorOS\Webhooks\Testing\FakeHostResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/*
 * The extension's two screens under Settings → Extensions: the endpoints,
 * and what was sent to one of them.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    $this->hosts = FakeHostResolver::install();
    organizationReadyForReceipts();
    $this->actingAs(User::factory()->create());
});

it('is found with DonorOS and enabled by its slug', function () {
    $registry = app(ExtensionRegistry::class);

    $package = json_decode((string) file_get_contents(__DIR__.'/../composer.json'), true);

    expect($registry->find('webhooks'))
        ->name()->toBe('Outbound Webhooks')
        ->version()->toBe($package['version'])
        ->and($registry->isEnabled('webhooks'))->toBeTrue();
});

it('is listed under Settings → Extensions as active, with a link to its settings', function () {
    Livewire::test(Extensions::class)
        ->assertSeeInOrder(['Outbound Webhooks', '1.0.0', 'Active', 'Sends a signed request to an address you choose', 'Configure'])
        ->assertSeeHtml('href="'.Webhooks::getUrl().'"');

    expect(Webhooks::getUrl())->toEndWith('/settings/extensions/webhooks');
});

it('sits beneath Settings → Extensions', function () {
    $endpoint = WebhookEndpoint::factory()->create();

    expect(Livewire::test(Webhooks::class)->instance()->getBreadcrumbs())->toBe([
        url('/settings') => 'Settings',
        url('/settings/extensions') => 'Extensions',
        '#' => 'Outbound Webhooks',
    ])->and(Livewire::test(WebhookDeliveries::class, ['endpoint' => $endpoint->id])->instance()->getBreadcrumbs())->toBe([
        url('/settings') => 'Settings',
        url('/settings/extensions') => 'Extensions',
        url('/settings/extensions/webhooks') => 'Outbound Webhooks',
        '#' => 'Automation',
    ]);
});

it('opens its screens to an admin and to no one else', function (UserRole $role, int $status) {
    $endpoint = WebhookEndpoint::factory()->create();
    $this->actingAs(User::factory()->role($role)->create());

    $this->get('/settings/extensions/webhooks')->assertStatus($status);
    $this->get("/settings/extensions/webhooks/{$endpoint->id}")->assertStatus($status);
})->with([
    'admin' => [UserRole::Admin, 200],
    'development' => [UserRole::Development, 403],
    'finance' => [UserRole::Finance, 403],
    'viewer' => [UserRole::Viewer, 403],
]);

it('sends a visitor who has not signed in to sign in', function () {
    auth()->logout();

    $this->get('/settings/extensions/webhooks')->assertRedirect('/login');
});

it('lists the endpoints with their events, whether each is active, and how the last delivery went', function () {
    $automation = WebhookEndpoint::factory()->subscribedTo([DomainEventType::GiftPosted, DomainEventType::GiftReversed])->create();
    $chat = WebhookEndpoint::factory()->paused()->create(['name' => 'Chat', 'url' => 'https://chat.example.org/incoming']);
    WebhookDelivery::factory()->delivered()->create(['endpoint_id' => $automation->id]);
    WebhookDelivery::factory()->failed()->create(['endpoint_id' => $automation->id]);

    Livewire::test(Webhooks::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$automation, $chat])
        ->assertSeeInOrder(['Automation', 'https://hooks.example.org/donoros', '2 events', 'Active', 'Failed'])
        ->assertSeeInOrder(['Chat', 'https://chat.example.org/incoming', '1 event', 'Paused', 'None yet'])
        ->assertDontSeeHtml('data-signing-secret')
        ->assertDontSee('whs_');
});

it('adds an endpoint and shows its signing secret once', function () {
    $page = Livewire::test(Webhooks::class)
        ->callAction('addEndpoint', data: [
            'name' => 'Automation',
            'url' => 'https://hooks.example.org/donoros',
            'events' => ['gift.posted', 'receipt.issued'],
            'includes_contact' => true,
        ])
        ->assertHasNoFormErrors();

    $endpoint = WebhookEndpoint::query()->sole();

    expect($endpoint)
        ->name->toBe('Automation')
        ->url->toBe('https://hooks.example.org/donoros')
        ->events->toBe(['gift.posted', 'receipt.issued'])
        ->includes_contact->toBeTrue()
        ->is_active->toBeTrue();

    $page->assertSeeHtml('data-signing-secret')
        ->assertSee('Signing secret for Automation')
        ->assertSee($endpoint->secret);

    $page->call('dismissSecret')
        ->assertDontSeeHtml('data-signing-secret')
        ->assertDontSee($endpoint->secret);

    Livewire::test(Webhooks::class)->assertSee('Automation')->assertDontSee($endpoint->secret);
});

it('offers every domain event to subscribe to', function () {
    $page = Livewire::test(Webhooks::class)->mountAction('addEndpoint');

    foreach (DomainEventType::cases() as $event) {
        $page->assertMountedActionModalSee($event->getLabel());
    }

    $page->setActionData([
        'name' => 'Everything',
        'url' => 'https://hooks.example.org/donoros',
        'events' => array_map(fn (DomainEventType $event): string => $event->value, DomainEventType::cases()),
    ])->callMountedAction()->assertHasNoFormErrors();

    expect(WebhookEndpoint::query()->sole()->events)->toHaveCount(count(DomainEventType::cases()));
});

it('takes no event that DonorOS does not raise', function () {
    Livewire::test(Webhooks::class)
        ->callAction('addEndpoint', data: [
            'name' => 'Automation',
            'url' => 'https://hooks.example.org/donoros',
            'events' => ['gift.posted', 'gift.deleted'],
        ])
        ->assertHasFormErrors();

    expect(WebhookEndpoint::query()->count())->toBe(0);
});

it('asks for a name, an address, and at least one event', function () {
    Livewire::test(Webhooks::class)
        ->callAction('addEndpoint', data: ['name' => '', 'url' => '', 'events' => []])
        ->assertHasFormErrors(['name' => 'required', 'url' => 'required', 'events' => 'required']);

    expect(WebhookEndpoint::query()->count())->toBe(0);
});

it('says why an address is refused, and saves nothing', function () {
    $this->hosts->point('intranet.example.org', ['10.0.0.5']);

    Livewire::test(Webhooks::class)
        ->callAction('addEndpoint', data: [
            'name' => 'Intranet',
            'url' => 'https://intranet.example.org/hook',
            'events' => ['gift.posted'],
        ])
        ->assertNotified('That could not be saved')
        ->assertDontSeeHtml('data-signing-secret');

    expect(WebhookEndpoint::query()->count())->toBe(0);
});

it('changes an endpoint without showing or changing its secret', function () {
    $endpoint = WebhookEndpoint::factory()->create();
    $secret = $endpoint->secret;

    Livewire::test(Webhooks::class)
        ->mountTableAction('edit', $endpoint)
        ->assertTableActionDataSet([
            'name' => 'Automation',
            'url' => 'https://hooks.example.org/donoros',
            'events' => ['gift.posted'],
            'includes_contact' => false,
        ])
        ->setTableActionData([
            'name' => 'Chat',
            'url' => 'https://chat.example.org/incoming',
            'events' => ['constituent.created', 'constituent.merged'],
            'includes_contact' => true,
        ])
        ->callMountedTableAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Chat saved')
        ->assertDontSeeHtml('data-signing-secret');

    expect($endpoint->refresh())
        ->name->toBe('Chat')
        ->url->toBe('https://chat.example.org/incoming')
        ->events->toBe(['constituent.created', 'constituent.merged'])
        ->includes_contact->toBeTrue()
        ->secret->toBe($secret);
});

it('pauses an endpoint and resumes it', function () {
    $endpoint = WebhookEndpoint::factory()->create();

    $page = Livewire::test(Webhooks::class)
        ->assertTableActionHidden('resume', $endpoint)
        ->callTableAction('pause', $endpoint)
        ->assertNotified('Automation is paused');

    expect($endpoint->refresh()->is_active)->toBeFalse();

    $page->assertTableActionHidden('pause', $endpoint)
        ->callTableAction('resume', $endpoint)
        ->assertNotified('Automation is active again');

    expect($endpoint->refresh()->is_active)->toBeTrue();
});

it('rotates a secret and shows the new one once', function () {
    $endpoint = WebhookEndpoint::factory()->create();
    $before = $endpoint->secret;

    $page = Livewire::test(Webhooks::class)->callTableAction('rotateSecret', $endpoint);

    $after = $endpoint->refresh()->secret;

    expect($after)->not->toBe($before);

    $page->assertSeeHtml('data-signing-secret')->assertSee($after)->assertDontSee($before);
});

it('deletes an endpoint with its delivery log', function () {
    $endpoint = WebhookEndpoint::factory()->create();
    WebhookDelivery::factory()->delivered()->create(['endpoint_id' => $endpoint->id]);

    Livewire::test(Webhooks::class)
        ->callTableAction('delete', $endpoint)
        ->assertNotified('Automation deleted');

    expect(WebhookEndpoint::query()->count())->toBe(0)
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

it('sends a test event from the list', function () {
    Http::fake();
    $endpoint = WebhookEndpoint::factory()->create();

    Livewire::test(Webhooks::class)
        ->callTableAction('sendTest', $endpoint)
        ->assertNotified('Test event sent to Automation');

    Http::assertSent(fn (Request $request): bool => $request->header('X-DonorOS-Event') === ['webhook.test']);

    expect(WebhookDelivery::query()->sole())
        ->endpoint_id->toBe($endpoint->id)
        ->is_test->toBeTrue()
        ->status->toBe(DeliveryStatus::Delivered);
});

it('shows what was sent to an endpoint and what became of each request', function () {
    $endpoint = WebhookEndpoint::factory()->create();
    $delivered = WebhookDelivery::factory()->delivered()->create(['endpoint_id' => $endpoint->id]);
    $failed = WebhookDelivery::factory()->failed()->create(['endpoint_id' => $endpoint->id]);
    $waiting = WebhookDelivery::factory()->create(['endpoint_id' => $endpoint->id]);
    $elsewhere = WebhookDelivery::factory()->delivered()->create();

    Livewire::test(WebhookDeliveries::class, ['endpoint' => $endpoint->id])
        ->assertOk()
        ->assertSee('Deliveries to https://hooks.example.org/donoros')
        ->assertCanSeeTableRecords([$delivered, $failed, $waiting])
        ->assertCanNotSeeTableRecords([$elsewhere])
        ->assertSee([$delivered->uuid, 'gift.posted', 'Delivered', '200', '120 ms'])
        ->assertSee([$failed->uuid, 'Failed', '500', '80 ms', 'The receiver answered 500.'])
        ->assertSee('Pending')
        ->assertTableActionVisible('retry', $failed)
        ->assertTableActionHidden('retry', $delivered)
        ->assertTableActionHidden('retry', $waiting);
});

it('sends a failed delivery again from the log', function () {
    Http::fake();
    $failed = WebhookDelivery::factory()->failed()->create();

    Livewire::test(WebhookDeliveries::class, ['endpoint' => $failed->endpoint_id])
        ->callTableAction('retry', $failed)
        ->assertNotified('Delivery sent again');

    Http::assertSent(fn (Request $request): bool => $request->header('X-DonorOS-Delivery') === [$failed->uuid]);

    expect($failed->refresh())->status->toBe(DeliveryStatus::Delivered)->attempts->toBe(7);
});

it('sends a test event from the log', function () {
    Http::fake();
    $endpoint = WebhookEndpoint::factory()->create();

    Livewire::test(WebhookDeliveries::class, ['endpoint' => $endpoint->id])
        ->callAction('sendTest')
        ->assertNotified('Test event sent');

    expect(WebhookDelivery::query()->sole())->is_test->toBeTrue()->status->toBe(DeliveryStatus::Delivered);
});

it('answers not found for an endpoint that does not exist', function () {
    $this->get('/settings/extensions/webhooks/999999')->assertNotFound();
});

it('answers not found for an address whose endpoint key cannot be an id', function (string $key) {
    $this->get('/settings/extensions/webhooks/'.$key)->assertNotFound();
})->with([
    'a word' => 'deliveries',
    'a number too large to be an id' => '99999999999999999999',
]);
