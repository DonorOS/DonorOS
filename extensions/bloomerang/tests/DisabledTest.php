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
        ->assertSeeInOrder(['Bloomerang', '0.1.0', 'Inactive', 'To turn it on, add', 'bloomerang']);
});

it('offers no source to migrate from, and asks Bloomerang nothing', function () {
    Http::fake();
    config(['donoros-bloomerang.api_key' => 'a key that is set']);

    expect(app(ImportSourceManager::class)->keys())->not->toContain('bloomerang')
        ->and(app(ImportSourceManager::class)->find('bloomerang'))->toBeNull();

    $this->actingAs(User::factory()->create())
        ->get('/settings/imports')
        ->assertOk()
        ->assertDontSee('Bloomerang');

    Http::assertNothingSent();
});

it('binds nothing of its own, and reads no setting', function () {
    expect(app()->bound(BloomerangApi::class))->toBeFalse()
        ->and(config('donoros-bloomerang'))->toBeNull();
});
