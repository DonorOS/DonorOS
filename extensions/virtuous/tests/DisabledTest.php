<?php

declare(strict_types=1);

use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Virtuous\Api\VirtuousApi;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\BootsWithExtensionsDisabled;

uses(BootsWithExtensionsDisabled::class);

/*
 * Installed and not enabled: the extension is listed, and does nothing.
 */

it('is found with DonorOS and left off', function () {
    $registry = app(ExtensionRegistry::class);

    expect($registry->find('virtuous')?->name())->toBe('Virtuous')
        ->and($registry->isEnabled('virtuous'))->toBeFalse();
});

it('is listed under Settings → Extensions as inactive', function () {
    organizationReadyForReceipts();

    Livewire::actingAs(User::factory()->create())
        ->test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder(['Migration sources', 'turn one on for a migration', 'Virtuous', '0.1.0', 'Inactive', 'Brings your records over from Virtuous', 'To turn it on, add', 'virtuous']);
});

it('registers no source and asks Virtuous nothing, while Imports says how to turn it on', function () {
    Http::fake();
    config(['donoros-virtuous.api_key' => 'a key that is set']);

    expect(app(ImportSourceManager::class)->keys())->not->toContain('virtuous')
        ->and(app(ImportSourceManager::class)->find('virtuous'))->toBeNull();

    $this->actingAs(User::factory()->create())
        ->get('/settings/imports')
        ->assertOk()
        ->assertSeeInOrder(['Other systems', 'Virtuous', 'Turned off', 'To migrate from it, add', 'virtuous', 'Turn it off again once the migration is done.'])
        ->assertDontSee('Test connection');

    Http::assertNothingSent();
});

it('binds nothing of its own, and reads no setting', function () {
    expect(app()->bound(VirtuousApi::class))->toBeFalse()
        ->and(config('donoros-virtuous'))->toBeNull();
});
