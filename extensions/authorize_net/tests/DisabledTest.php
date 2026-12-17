<?php

declare(strict_types=1);

use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Payments\PaymentGatewayManager;
use DonorOS\AuthorizeNet\Data\Credentials;
use DonorOS\AuthorizeNet\Testing\AuthorizeNetEvents;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\BootsWithExtensionsDisabled;

uses(BootsWithExtensionsDisabled::class);

/*
 * Installed and not enabled: the extension is listed, and does nothing.
 */

it('is found with DonorOS and left off', function () {
    $registry = app(ExtensionRegistry::class);

    expect($registry->find('authorize_net')?->name())->toBe('Authorize.net')
        ->and($registry->isEnabled('authorize_net'))->toBeFalse();
});

it('is listed under Settings → Extensions as inactive', function () {
    organizationReadyForReceipts();

    Livewire::actingAs(User::factory()->create())
        ->test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder(['Payment gateways', 'Authorize.net', '0.1.0', 'Inactive', 'To turn it on, add', 'authorize_net']);
});

it('registers no gateway, so its webhook address answers as an unknown gateway\'s does', function () {
    Http::fake();
    $body = AuthorizeNetEvents::body(AuthorizeNetEvents::payment('net.authorize.payment.authcapture.created', '60123456789'));

    expect(app(PaymentGatewayManager::class)->providers())->not->toContain('authorize_net');

    $this->call('POST', '/webhooks/authorize_net', content: $body, server: ['HTTP_X_ANET_SIGNATURE' => AuthorizeNetEvents::signature($body)])
        ->assertNotFound();

    $this->assertDatabaseCount('payment_webhook_events', 0);
    Http::assertNothingSent();
});

it('adds no route, no command, and no schedule', function () {
    expect(Route::has('authorize-net.checkout'))->toBeFalse()
        ->and(array_keys(Artisan::all()))->not->toContain('authorize-net:prune')
        ->and(collect(app(Schedule::class)->events())->filter(fn (ScheduledTask $task): bool => str_contains((string) $task->command, 'authorize-net')))->toBeEmpty();

    $this->get('/authorize-net/checkout/'.str_repeat('a', 20))->assertNotFound();
});

it('binds nothing of its own, and reads no credential', function () {
    expect(app()->bound(Credentials::class))->toBeFalse()
        ->and(config('donoros-authorize-net'))->toBeNull();
});

it('keeps its table, so that turning it on needs no further step', function () {
    expect(Schema::hasTable('ext_authorize_net_checkouts'))->toBeTrue();
});
