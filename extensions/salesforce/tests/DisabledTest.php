<?php

declare(strict_types=1);

use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Salesforce\Api\SalesforceApi;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\BootsWithExtensionsDisabled;

uses(BootsWithExtensionsDisabled::class);

/*
 * Installed and not enabled: the extension is listed, and does nothing.
 */

it('is found with DonorOS and left off', function () {
    $registry = app(ExtensionRegistry::class);

    expect($registry->find('salesforce')?->name())->toBe('Salesforce (Nonprofit Success Pack)')
        ->and($registry->isEnabled('salesforce'))->toBeFalse();
});

it('is listed under Settings → Extensions as inactive', function () {
    organizationReadyForReceipts();

    Livewire::actingAs(User::factory()->create())
        ->test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder(['Migration sources', 'turn one on for a migration', 'Salesforce', '0.1.0', 'Inactive', 'Brings your records over from Salesforce', 'To turn it on, add', 'salesforce']);
});

it('registers no source and asks Salesforce nothing, while Imports says how to turn it on', function () {
    Http::fake();
    config(['donoros-salesforce.client_secret' => 'a secret that is set']);

    expect(app(ImportSourceManager::class)->keys())->not->toContain('salesforce')
        ->and(app(ImportSourceManager::class)->find('salesforce'))->toBeNull();

    $this->actingAs(User::factory()->create())
        ->get('/settings/imports')
        ->assertOk()
        ->assertSeeInOrder(['Other systems', 'Salesforce', 'Turned off', 'To migrate from it, add', 'salesforce', 'Turn it off again once the migration is done.'])
        ->assertDontSee('Test connection');

    Http::assertNothingSent();
});

it('binds nothing of its own, and reads no setting', function () {
    expect(app()->bound(SalesforceApi::class))->toBeFalse()
        ->and(config('donoros-salesforce'))->toBeNull();
});
