<?php

declare(strict_types=1);

use App\Enums\GatewayMode;
use App\Enums\ImportRunStatus;
use App\Enums\UserRole;
use App\Filament\Pages\Home;
use App\Models\GiftBatch;
use App\Models\GivingPage;
use App\Models\ImportRun;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Setup\GettingStartedService;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The Getting Started list on the Home page of an organization that has
 * just been through setup.
 */

/**
 * The Home page, opened by someone with the role.
 */
function homeFor(UserRole $role = UserRole::Admin): Testable
{
    return Livewire::actingAs(User::factory()->role($role)->create())->test(Home::class);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts(setup_completed_at: now()->subHour());
});

it('shows an admin the four things to do first, each with where to do it', function () {
    homeFor()
        ->assertSeeInOrder([
            'Getting started',
            'Import existing donors', 'Bring constituents and past gifts in from a spreadsheet.',
            'Record your first check batch',
            'Set up a public giving page',
            'Connect Stripe',
        ])
        ->assertSeeHtml('href="'.url('/settings/imports').'"')
        ->assertSeeHtml('href="'.url('/gift-batches').'"')
        ->assertSeeHtml('href="'.url('/campaigns/giving-pages').'"')
        ->assertSeeHtml('href="'.url('/settings').'"')
        ->assertActionVisible('dismissGettingStarted');
});

it('names the gateway that was chosen in its last step', function () {
    chooseNorthwind(GatewayMode::NotConfigured);

    homeFor()
        ->assertSee('Connect Northwind Pay')
        ->assertDontSee('Stripe');
});

it('is shown to admins only', function (UserRole $role) {
    homeFor($role)->assertOk()->assertDontSee('Getting started')->assertActionHidden('dismissGettingStarted');
})->with([
    'development staff' => [UserRole::Development],
    'finance' => [UserRole::Finance],
    'a viewer' => [UserRole::Viewer],
]);

it('is not shown to an installation that was set up before there was a wizard', function () {
    OrganizationSetting::query()->sole()->forceFill(['setup_completed_at' => null])->save();

    homeFor()->assertOk()->assertDontSee('Getting started');
});

it('marks each step as it is done', function (Closure $work, string $step) {
    expect(app(GettingStartedService::class)->steps())->toBe(['import' => false, 'batch' => false, 'giving_page' => false, 'gateway' => false]);

    $work();

    expect(array_keys(array_filter(app(GettingStartedService::class)->steps())))->toBe([$step]);

    homeFor()->assertSee('Getting started')->assertSeeHtml('<span class="sr-only">Done</span>');
})->with([
    'an import that finished' => [fn () => ImportRun::factory()->status(ImportRunStatus::Finished)->create(), 'import'],
    'a batch that was posted' => [fn () => GiftBatch::factory()->posted()->create(), 'batch'],
    'a giving page that is published' => [fn () => GivingPage::factory()->create(), 'giving_page'],
    'a gateway that is connected' => [fn () => connectStripe(), 'gateway'],
]);

it('does not count work that is unfinished', function () {
    ImportRun::factory()->status(ImportRunStatus::Ready)->create();
    GiftBatch::factory()->create();
    GivingPage::factory()->unpublished()->create();
    GivingPage::factory()->archived()->create();

    expect(array_filter(app(GettingStartedService::class)->steps()))->toBe([]);
});

it('goes away once everything on it is done', function () {
    ImportRun::factory()->status(ImportRunStatus::Finished)->create();
    GiftBatch::factory()->posted()->create();
    GivingPage::factory()->create();
    connectStripe();

    homeFor()->assertOk()->assertDontSee('Getting started');

    expect(OrganizationSetting::query()->sole()->getting_started_dismissed_at)->toBeNull();
});

it('is put away for everyone when an admin dismisses it', function () {
    homeFor()
        ->callAction('dismissGettingStarted')
        ->assertDontSee('Getting started');

    expect(OrganizationSetting::query()->sole()->getting_started_dismissed_at?->toDateTimeString())->toBe('2026-12-12 10:00:00');

    homeFor()->assertOk()->assertDontSee('Getting started');
});

it('cannot be dismissed by someone it is not shown to', function () {
    homeFor(UserRole::Development)->call('mountAction', 'dismissGettingStarted')->assertActionNotMounted();

    expect(OrganizationSetting::query()->sole()->getting_started_dismissed_at)->toBeNull();
});
