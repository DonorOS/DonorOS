<?php

declare(strict_types=1);

use App\Enums\DomainEventType;
use App\Filament\Pages\Extensions;
use App\Models\Constituent;
use App\Models\User;
use DonorOS\Webhooks\Contracts\HostResolver;
use DonorOS\Webhooks\Enums\DeliveryStatus;
use DonorOS\Webhooks\Filament\Pages\WebhookDeliveries;
use DonorOS\Webhooks\Filament\Pages\Webhooks;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use DonorOS\Webhooks\WebhooksExtension;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Fixtures\Demo\BootsInDemoMode;

uses(BootsInDemoMode::class);

/*
 * On a public demo anyone may add an endpoint, so nothing is sent to one
 * and no host is looked up. The extension is still there to be tried: an
 * endpoint is saved, and each delivery is recorded as simulated.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    $this->actingAs(User::factory()->create());

    // Nothing leaves a demo: a request or a lookup fails the test.
    Http::fake();
    $this->mock(HostResolver::class)->shouldNotReceive('resolve');
});

it('stays listed and active under Settings → Extensions', function () {
    Livewire::test(Extensions::class)
        ->assertSeeInOrder(['Outbound Webhooks', 'Active', 'Configure']);
});

it('records an event for an endpoint as simulated, and sends no request', function () {
    $endpoint = WebhookEndpoint::factory()->create();

    recordGift(Constituent::factory()->create(), 5_000);

    $delivery = WebhookDelivery::query()->sole();

    expect($delivery)
        ->endpoint_id->toBe($endpoint->id)
        ->event->toBe(DomainEventType::GiftPosted->value)
        ->status->toBe(DeliveryStatus::Delivered)
        ->response_status->toBeNull()
        ->error->toBeNull()
        ->isSimulated()->toBeTrue()
        ->and($delivery->delivered_at?->toDateTimeString())->toBe('2026-12-12 10:00:00');
    Http::assertNothingSent();
});

it('saves an endpoint without looking its host up, and says that nothing is sent', function () {
    Livewire::test(Webhooks::class)
        ->assertSee('Nothing is sent from the public demo.')
        ->callAction('addEndpoint', data: [
            'name' => 'Automation',
            'url' => 'https://hooks.example.org/donoros',
            'events' => ['gift.posted'],
        ])
        ->assertHasNoFormErrors()
        ->assertSeeHtml('data-signing-secret');

    expect(WebhookEndpoint::query()->sole()->url)->toBe('https://hooks.example.org/donoros');
    Http::assertNothingSent();
});

it('still refuses an address that is written as a private one', function (string $url) {
    Livewire::test(Webhooks::class)
        ->callAction('addEndpoint', data: ['name' => 'Inside', 'url' => $url, 'events' => ['gift.posted']])
        ->assertNotified('That could not be saved');

    expect(WebhookEndpoint::query()->count())->toBe(0);
})->with([
    'a private network' => ['https://10.0.0.5/hook'],
    'this machine' => ['https://127.0.0.1/hook'],
    'the metadata address of a cloud host' => ['https://169.254.169.254/latest/meta-data'],
]);

it('simulates a test event and says so', function () {
    $endpoint = WebhookEndpoint::factory()->create();

    Livewire::test(Webhooks::class)
        ->callTableAction('sendTest', $endpoint)
        ->assertNotified('Test event simulated for Automation')
        ->assertSeeInOrder(['Automation', 'Active', 'Simulated']);

    expect(WebhookDelivery::query()->sole())
        ->is_test->toBeTrue()
        ->isSimulated()->toBeTrue();
    Http::assertNothingSent();
});

it('marks a simulated delivery in the log, and leaves a real one as it was', function () {
    $endpoint = WebhookEndpoint::factory()->create();
    $delivered = WebhookDelivery::factory()->delivered()->create(['endpoint_id' => $endpoint->id]);
    $simulated = WebhookDelivery::factory()->simulated()->create(['endpoint_id' => $endpoint->id]);

    Livewire::test(WebhookDeliveries::class, ['endpoint' => $endpoint->id])
        ->assertCanSeeTableRecords([$delivered, $simulated])
        ->assertSee([$delivered->uuid, 'Delivered', '200'])
        ->assertSee([$simulated->uuid, 'Simulated', 'The public demo sends no requests.'])
        ->assertTableActionHidden('retry', $simulated);

    expect($delivered->isSimulated())->toBeFalse();
});

it('gives the demo nonprofit a sample endpoint with one simulated test event', function () {
    seedDemoNonprofit();

    $endpoint = WebhookEndpoint::query()->sole();

    expect($endpoint)
        ->name->toBe('Sample receiver')
        ->url->toBe('https://example.org/hooks/donoros')
        ->events->toBe(['gift.posted', 'gift.reversed', 'receipt.issued', 'constituent.created'])
        ->is_active->toBeTrue()
        ->and(WebhookDelivery::query()->sole())
        ->is_test->toBeTrue()
        ->isSimulated()->toBeTrue();
    Http::assertNothingSent();
});

it('adds the sample endpoint once, however often it is asked', function () {
    $extension = app(WebhooksExtension::class);

    $extension->seedDemoData();
    $extension->seedDemoData();

    expect(WebhookEndpoint::query()->count())->toBe(1)
        ->and(WebhookDelivery::query()->count())->toBe(1);
});
