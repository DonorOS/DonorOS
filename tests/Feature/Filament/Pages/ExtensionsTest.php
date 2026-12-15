<?php

declare(strict_types=1);

use App\Filament\Pages\Extensions;
use App\Filament\Pages\Settings;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use Livewire\Livewire;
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
