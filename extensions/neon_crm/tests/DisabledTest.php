<?php

declare(strict_types=1);

use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportSourceManager;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\BootsWithExtensionsDisabled;

uses(BootsWithExtensionsDisabled::class);

/*
 * Installed and not enabled: the extension is listed, and does nothing.
 */

it('is found with DonorOS and left off', function () {
    $registry = app(ExtensionRegistry::class);

    expect($registry->find('neon_crm')?->name())->toBe('Neon CRM')
        ->and($registry->isEnabled('neon_crm'))->toBeFalse();
});

it('is listed under Settings → Extensions as inactive', function () {
    organizationReadyForReceipts();

    Livewire::actingAs(User::factory()->create())
        ->test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder(['Migration sources', 'turn one on for a migration', 'Neon CRM', '0.1.0', 'Inactive', 'Brings your records over from Neon CRM', 'To turn it on, add', 'neon_crm']);
});

it('registers no source and asks Neon CRM nothing, while Imports says how to turn it on', function () {
    Http::fake();
    config(['donoros-neon-crm.org_id' => 'an ID that is set', 'donoros-neon-crm.api_key' => 'a key that is set']);

    expect(app(ImportSourceManager::class)->keys())->not->toContain('neon_crm')
        ->and(app(ImportSourceManager::class)->find('neon_crm'))->toBeNull();

    $this->actingAs(User::factory()->create())
        ->get('/settings/imports')
        ->assertOk()
        ->assertSeeInOrder(['Other systems', 'Neon CRM', 'Turned off', 'To migrate from it, add', 'neon_crm', 'Turn it off again once the migration is done.'])
        ->assertDontSee('Test connection');

    Http::assertNothingSent();
});

it('binds nothing of its own, and reads no setting', function () {
    expect(app()->bound(NeonCrmApi::class))->toBeFalse()
        ->and(config('donoros-neon-crm'))->toBeNull();
});
