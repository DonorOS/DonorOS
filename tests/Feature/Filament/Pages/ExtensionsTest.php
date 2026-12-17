<?php

declare(strict_types=1);

use App\Enums\ExtensionKind;
use App\Filament\Pages\Extensions;
use App\Filament\Pages\Imports;
use App\Filament\Pages\Settings;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\KindedExtension;
use Tests\Fixtures\Extensions\OtherExtension;
use Tests\Fixtures\Extensions\SampleExtension;

/*
 * Settings → Extensions: what is installed, and what is turned on. The page
 * reads and changes nothing.
 */

beforeEach(function () {
    organizationReadyForReceipts();
    $this->actingAs(User::factory()->create());

    // A registry of its own, so the page shows only what the test installs.
    $this->registry = new ExtensionRegistry(config());
    $this->app->instance(ExtensionRegistry::class, $this->registry);
});

it('lists each installed extension with its version, what it adds, and whether it is active', function () {
    $this->registry->register(new SampleExtension);
    $this->registry->register(new OtherExtension);
    config(['donoros.extensions.enabled' => ['sample']]);

    Livewire::test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder([
            'Accounting Export',
            '0.3.0',
            'Inactive',
            'Sends posted gifts to the general ledger.',
            'To turn it on, add',
            'other',
            'Sample Extension',
            '2.4.1',
            'Active',
            'Shows how an extension takes part in the workspace.',
            'Configure',
        ])
        ->assertSeeHtml('href="https://donoros.test/settings/extensions/sample"')
        ->assertDontSeeHtml('data-missing-extensions');
});

it('lists payment gateways and migration sources apart from the rest, each under a heading that says what it is for', function () {
    $this->registry->register(new OtherExtension);
    $this->registry->register(new KindedExtension('willow', 'Willow Records', ExtensionKind::MigrationSource, 'Brings your records over from Willow Records.'));
    $this->registry->register(new KindedExtension('harbor', 'Harbor Data', ExtensionKind::MigrationSource));
    $this->registry->register(new KindedExtension('northpay', 'North Pay', ExtensionKind::PaymentGateway));

    Livewire::test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder([
            'Features',
            'Accounting Export',
            'Payment gateways',
            'Each takes gifts on the giving pages through a payment provider.',
            'North Pay',
            'Migration sources',
            'None keeps the two systems in step: turn one on for a migration, and off once the migration is done.',
            'A migration starts under',
            'Imports',
            'Harbor Data',
            'Willow Records',
            'Brings your records over from Willow Records.',
        ])
        ->assertSeeHtml('href="'.Imports::getUrl().'"');
});

it('puts no heading over the rest while no gateway or source is installed', function () {
    $this->registry->register(new SampleExtension);
    $this->registry->register(new OtherExtension);

    Livewire::test(Extensions::class)
        ->assertSeeInOrder(['Accounting Export', 'Sample Extension'])
        ->assertDontSee('Features')
        ->assertDontSee('Migration sources')
        ->assertDontSeeHtml('data-migration-sources-note');
});

it('keeps the heading over a kind that is all that is installed', function () {
    $this->registry->register(new KindedExtension('willow', 'Willow Records', ExtensionKind::MigrationSource));

    Livewire::test(Extensions::class)
        ->assertSeeInOrder(['Migration sources', 'turn one on for a migration', 'Willow Records'])
        ->assertDontSee('Features');
});

it('links to an extension\'s settings only while the extension is active', function () {
    $this->registry->register(new SampleExtension);
    config(['donoros.extensions.enabled' => []]);

    Livewire::test(Extensions::class)
        ->assertSee('Inactive')
        ->assertDontSee('Configure')
        ->assertDontSeeHtml('https://donoros.test/settings/extensions/sample');
});

it('offers no link for an active extension that has no settings', function () {
    $this->registry->register(new OtherExtension);
    config(['donoros.extensions.enabled' => ['other']]);

    Livewire::test(Extensions::class)
        ->assertSee('Active')
        ->assertDontSee('Configure')
        ->assertDontSee('To turn it on');
});

it('names a slug in the environment that matches nothing installed', function () {
    $this->registry->register(new SampleExtension);
    config(['donoros.extensions.enabled' => ['sample', 'tickets']]);

    Livewire::test(Extensions::class)
        ->assertSeeHtml('data-missing-extensions')
        ->assertSeeInOrder(['names', 'tickets', 'which is not installed.']);
});

it('says so when nothing is installed', function () {
    Livewire::test(Extensions::class)
        ->assertSee('No extensions are installed.')
        ->assertSee('placed in a directory of its own under')
        ->assertSee('turned on in the environment with')
        ->assertDontSeeHtml('data-unloaded-extensions');
});

it('joins the Settings tabs', function () {
    $this->get('/settings/extensions')
        ->assertOk()
        ->assertSeeInOrder(['Organization', 'Team &amp; Access', 'Imports', 'Extensions'], false);

    $this->get('/settings')->assertOk()->assertSee(url('/settings/extensions'), false);
});

it('gives a page beneath it the breadcrumbs that lead there', function () {
    expect(Extensions::breadcrumbsTo(['https://donoros.test/settings/extensions/sample' => 'Sample Extension', '#' => 'Rules']))->toBe([
        Settings::getUrl() => 'Settings',
        Extensions::getUrl() => 'Extensions',
        'https://donoros.test/settings/extensions/sample' => 'Sample Extension',
        '#' => 'Rules',
    ]);
});
