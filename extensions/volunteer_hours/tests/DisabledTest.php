<?php

declare(strict_types=1);

use App\Filament\Pages\ViewsAndReports;
use App\Filament\Resources\Constituents\Pages\ViewConstituent;
use App\Mcp\Servers\DonorOsServer;
use App\Models\Constituent;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use DonorOS\VolunteerHours\Mcp\ListVolunteerHoursTool;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\BootsWithExtensionsDisabled;

uses(BootsWithExtensionsDisabled::class);

/*
 * Installed and not enabled: the extension is listed, and does nothing.
 */

it('is found with DonorOS and left off', function (): void {
    $registry = app(ExtensionRegistry::class);

    expect($registry->find('volunteer_hours')?->name())->toBe('Volunteer Hours')
        ->and($registry->isEnabled('volunteer_hours'))->toBeFalse()
        ->and(Schema::hasTable('ext_volunteer_hours_shifts'))->toBeTrue();
});

it('adds nothing to the workspace or to an AI connection', function (): void {
    organizationReadyForReceipts();
    $this->actingAs(User::factory()->create());

    $this->get('/reports/volunteer-hours')->assertNotFound();
    Livewire::test(ViewsAndReports::class)->assertOk()->assertDontSee('Volunteer Hours');
    Livewire::test(ViewConstituent::class, ['record' => Constituent::factory()->create()->id])
        ->assertOk()
        ->assertDontSee('Volunteer hours')
        ->assertActionDoesNotExist('ext_volunteer_hours_log');

    expect(DonorOsServer::everyTool())->not->toContain(ListVolunteerHoursTool::class);
});
