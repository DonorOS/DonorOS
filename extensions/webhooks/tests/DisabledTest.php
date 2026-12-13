<?php

declare(strict_types=1);

use App\Filament\Pages\Extensions;
use App\Models\Constituent;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use DonorOS\Webhooks\Contracts\HostResolver;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\BootsWithExtensionsDisabled;

uses(BootsWithExtensionsDisabled::class);

/*
 * Installed and not enabled: the extension is listed, and does nothing.
 */

beforeEach(function () {
    organizationReadyForReceipts();
    $this->actingAs(User::factory()->create());
});

it('is found with DonorOS and left off', function () {
    $registry = app(ExtensionRegistry::class);

    expect($registry->find('webhooks')?->name())->toBe('Outbound Webhooks')
        ->and($registry->isEnabled('webhooks'))->toBeFalse()
        ->and($registry->enabled())->toBe([]);
});

it('is listed under Settings → Extensions as inactive, with no link', function () {
    Livewire::test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder(['Outbound Webhooks', '1.0.0', 'Inactive', 'To turn it on, add', 'webhooks'])
        ->assertDontSee('Configure')
        ->assertDontSeeHtml('settings/extensions/webhooks');
});

it('adds no route and no screen', function () {
    expect(Route::has('filament.app.pages.settings.extensions.webhooks'))->toBeFalse()
        ->and(collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_contains($route->uri(), 'extensions/webhooks')))->toBeEmpty();

    $this->get('/settings/extensions/webhooks')->assertNotFound();
    $this->get('/settings/extensions/webhooks/1')->assertNotFound();
});

it('hears no event and sends nothing, even with an endpoint on file', function () {
    Queue::fake();
    Http::fake();
    WebhookEndpoint::factory()->create();

    recordGift(Constituent::factory()->create(), 5_000);

    Queue::assertNothingPushed();
    Http::assertNothingSent();
    expect(WebhookDelivery::query()->count())->toBe(0);
});

it('binds nothing of its own', function () {
    expect(app()->bound(HostResolver::class))->toBeFalse()
        ->and(config('donoros-webhooks'))->toBeNull();
});

it('keeps its tables, so that turning it on needs no further step', function () {
    expect(Schema::hasTable('ext_webhooks_endpoints'))->toBeTrue()
        ->and(Schema::hasTable('ext_webhooks_deliveries'))->toBeTrue();
});
