<?php

declare(strict_types=1);

use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Bloomerang\Api\BloomerangApi;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\BootsWithExtensionsDisabled;

uses(BootsWithExtensionsDisabled::class);

/*
 * Installed and not enabled: the extension is listed, and does nothing.
 */

it('is found with DonorOS and left off', function () {
    $registry = app(ExtensionRegistry::class);

    expect($registry->find('bloomerang')?->name())->toBe('Bloomerang')
        ->and($registry->isEnabled('bloomerang'))->toBeFalse();
});

it('is listed under Settings → Extensions as inactive', function () {
    organizationReadyForReceipts();

    Livewire::actingAs(User::factory()->create())
        ->test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder(['Migration sources', 'turn one on for a migration', 'Bloomerang', '0.1.0', 'Inactive', 'Brings your records over from Bloomerang', 'To turn it on, add', 'bloomerang']);
});

it('registers no source and asks Bloomerang nothing, while Imports says how to turn it on', function () {
    Http::fake();
    config(['donoros-bloomerang.api_key' => 'a key that is set']);

    expect(app(ImportSourceManager::class)->keys())->not->toContain('bloomerang')
        ->and(app(ImportSourceManager::class)->find('bloomerang'))->toBeNull();

    $this->actingAs(User::factory()->create())
        ->get('/settings/imports')
        ->assertOk()
        ->assertSeeInOrder(['Other systems', 'Bloomerang', 'Turned off', 'To migrate from it, add', 'bloomerang', 'Turn it off again once the migration is done.'])
        ->assertDontSee('Test connection');

    Http::assertNothingSent();
});

it('binds nothing of its own, and reads no setting', function () {
    expect(app()->bound(BloomerangApi::class))->toBeFalse()
        ->and(config('donoros-bloomerang'))->toBeNull();
});
