<?php

declare(strict_types=1);

use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Givebutter\Api\GivebutterApi;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\BootsWithExtensionsDisabled;

uses(BootsWithExtensionsDisabled::class);

/*
 * Installed and not enabled: the extension is listed, and does nothing.
 */

it('is found with DonorOS and left off', function () {
    $registry = app(ExtensionRegistry::class);

    expect($registry->find('givebutter')?->name())->toBe('Givebutter')
        ->and($registry->isEnabled('givebutter'))->toBeFalse();
});

it('is listed under Settings → Extensions as inactive', function () {
    organizationReadyForReceipts();

    Livewire::actingAs(User::factory()->create())
        ->test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder(['Migration sources', 'turn one on for a migration', 'Givebutter', '0.1.0', 'Inactive', 'Brings your records over from Givebutter', 'To turn it on, add', 'givebutter']);
});

it('registers no source and asks Givebutter nothing, while Imports says how to turn it on', function () {
    Http::fake();
    config(['donoros-givebutter.api_key' => 'a key that is set']);

    expect(app(ImportSourceManager::class)->keys())->not->toContain('givebutter')
        ->and(app(ImportSourceManager::class)->find('givebutter'))->toBeNull();

    $this->actingAs(User::factory()->create())
        ->get('/settings/imports')
        ->assertOk()
        ->assertSeeInOrder(['Other systems', 'Givebutter', 'Turned off', 'To migrate from it, add', 'givebutter', 'Turn it off again once the migration is done.'])
        ->assertDontSee('Test connection');

    Http::assertNothingSent();
});

it('binds nothing of its own, and reads no setting', function () {
    expect(app()->bound(GivebutterApi::class))->toBeFalse()
        ->and(config('donoros-givebutter'))->toBeNull();
});
