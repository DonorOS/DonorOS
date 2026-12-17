<?php

declare(strict_types=1);

use App\Exceptions\ExtensionFailedException;
use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionDiscovery;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\ExtensionOnDisk;

/*
 * An extension placed in a directory under `extensions/` is found when
 * the application starts, with no entry in the application's own
 * `composer.json`. Here the application is already running, and the
 * directories are loaded as its first provider loads them.
 */

beforeEach(function () {
    $this->root = ExtensionOnDisk::root();
    config(['donoros.extensions.path' => $this->root, 'donoros.extensions.enabled' => []]);
});

afterEach(fn () => ExtensionOnDisk::remove());

it('finds an extension by its directory, and leaves it off until it is enabled', function () {
    ExtensionOnDisk::named('seat_map', root: $this->root);

    app(ExtensionDiscovery::class)->load(app());

    $extension = app(ExtensionRegistry::class)->find('seat_map');

    expect($extension)->not->toBeNull()
        ->and($extension::class)->toBe('Example\SeatMap\SeatMapExtension')
        ->and(app(ExtensionRegistry::class)->isEnabled('seat_map'))->toBeFalse()
        ->and(app()->bound('seat_map.registered'))->toBeFalse()
        ->and(app()->bound('seat_map.booted'))->toBeFalse()
        ->and(app(ExtensionProblems::class)->unloaded())->toBe([]);
});

it('starts an extension found by its directory once it is enabled, and loads its migrations either way', function (string $slug, bool $enabled) {
    ExtensionOnDisk::named($slug, root: $this->root);
    config(['donoros.extensions.enabled' => $enabled ? [$slug] : []]);

    app(ExtensionDiscovery::class)->load(app());

    expect(app(ExtensionRegistry::class)->isEnabled($slug))->toBe($enabled)
        ->and(app()->bound("{$slug}.registered"))->toBe($enabled)
        ->and(app()->bound("{$slug}.booted"))->toBe($enabled)
        ->and(app('migrator')->paths())->toContain("{$this->root}/{$slug}/src/../database/migrations");
})->with([
    'enabled' => ['coat_check', true],
    'not enabled' => ['bag_check', false],
]);

it('adds one autoloader to a process, however often the application starts in it', function () {
    // The application loads the directories each time it starts, as it does once for each test.
    ExtensionOnDisk::named('cue_card', root: $this->root);
    app(ExtensionDiscovery::class)->load(app());
    $autoloaders = count(spl_autoload_functions());

    ExtensionOnDisk::named('prompt_book', root: $this->root);
    app(ExtensionDiscovery::class)->load(app());
    app(ExtensionDiscovery::class)->load(app());

    expect(count(spl_autoload_functions()))->toBe($autoloaders)
        ->and(app(ExtensionRegistry::class)->find('prompt_book'))->toBeInstanceOf('Example\PromptBook\PromptBookExtension');
});

it('leaves alone an extension that Composer installed', function () {
    // Outbound Webhooks is installed by Composer. A directory that claims its package is not loaded a second time.
    ExtensionOnDisk::named('webhooks_copy', ['files' => [
        'composer.json' => '{"name": "donoros/extension-webhooks", "autoload": {"psr-4": {"Example\\\\WebhooksCopy\\\\": "src/"}}, "extra": {"laravel": {"providers": ["Example\\\\WebhooksCopy\\\\WebhooksCopyServiceProvider"]}}}',
    ]], $this->root);

    app(ExtensionDiscovery::class)->load(app());

    expect(app(ExtensionRegistry::class)->find('webhooks_copy'))->toBeNull()
        ->and(class_exists('Example\WebhooksCopy\WebhooksCopyServiceProvider'))->toBeFalse()
        ->and(app(ExtensionProblems::class)->unloaded())->toBe([]);
});

it('names a directory it cannot load, with the reason, and loads the rest', function (string $slug, array $with, string $reason) {
    ExtensionOnDisk::named($slug, $with, $this->root);
    ExtensionOnDisk::named('cloakroom', root: $this->root);

    app(ExtensionDiscovery::class)->load(app());

    expect(app(ExtensionProblems::class)->unloaded())->toBe([$slug => $reason])
        ->and(app(ExtensionRegistry::class)->find($slug))->toBeNull()
        ->and(app(ExtensionRegistry::class)->find('cloakroom'))->not->toBeNull();
})->with([
    'no package file' => ['no_manifest', ['files' => ['composer.json' => null]], 'The extension has no composer.json.'],
    'a package file that is not JSON' => ['bad_json', ['files' => ['composer.json' => '{"name": ']], 'composer.json could not be read as JSON.'],
    'a name that is not a slug' => ['Bad-Name', [], 'Its directory is not named for a slug: lowercase letters, digits, and underscores, starting with a letter.'],
    'no namespace' => ['no_namespace', ['files' => ['composer.json' => '{"extra": {"laravel": {"providers": ["Example\\\\NoNamespace\\\\NoNamespaceServiceProvider"]}}}']], 'Its composer.json maps no namespace under autoload.psr-4.'],
    'no provider' => ['no_provider', ['files' => ['composer.json' => '{"autoload": {"psr-4": {"Example\\\\NoProvider\\\\": "src/"}}}']], 'Its composer.json names no service provider under extra.laravel.providers.'],
    'a provider that has no file' => ['lost_provider', ['files' => ['src/LostProviderServiceProvider.php' => null]], 'Its provider [Example\LostProvider\LostProviderServiceProvider] is in no file under the namespaces its composer.json maps.'],
]);

it('does not run a provider that is not an extension\'s', function () {
    ExtensionOnDisk::named('side_door', ['extends' => '\Illuminate\Support\ServiceProvider'], $this->root);
    config(['donoros.extensions.enabled' => ['side_door']]);

    app(ExtensionDiscovery::class)->load(app());

    expect(app()->bound('side_door.registered'))->toBeFalse()
        ->and(app(ExtensionRegistry::class)->find('side_door'))->toBeNull()
        ->and(app(ExtensionProblems::class)->unloaded())->toBe([
            'side_door' => 'Its provider [Example\SideDoor\SideDoorServiceProvider] does not extend ExtensionServiceProvider, so it was not loaded.',
        ]);
});

it('reports a directory whose code cannot be read, and carries on', function () {
    Exceptions::fake();
    ExtensionOnDisk::named('torn_ticket', ['files' => ['src/TornTicketServiceProvider.php' => "<?php\n\nnamespace Example\\TornTicket;\n\nfinal class TornTicketServiceProvider extends {\n"]], $this->root);
    ExtensionOnDisk::named('usher', root: $this->root);

    app(ExtensionDiscovery::class)->load(app());

    expect(array_keys(app(ExtensionProblems::class)->unloaded()))->toBe(['torn_ticket'])
        ->and(app(ExtensionProblems::class)->unloaded()['torn_ticket'])->toStartWith('ParseError: ')
        ->and(app(ExtensionRegistry::class)->find('usher'))->not->toBeNull();

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'torn_ticket' && $exception->getPrevious() instanceof ParseError);
});

it('leaves out an extension whose slug is not its directory\'s, and says so', function () {
    Exceptions::fake();
    ExtensionOnDisk::named('ticket_stub', ['answers' => 'Ticket Stub'], $this->root);

    app(ExtensionDiscovery::class)->load(app());

    expect(app(ExtensionRegistry::class)->all())->each(fn ($extension) => $extension->slug()->not->toBe('Ticket Stub'))
        ->and(app(ExtensionProblems::class)->unloaded())->toHaveKey('Example\TicketStub\TicketStubServiceProvider')
        ->and(app(ExtensionProblems::class)->unloaded()['Example\TicketStub\TicketStubServiceProvider'])->toContain('[Ticket Stub] does not.');
});

it('lists what could not be loaded in Settings', function () {
    ExtensionOnDisk::named('stage_door', ['extends' => '\Illuminate\Support\ServiceProvider'], $this->root);
    app(ExtensionDiscovery::class)->load(app());

    organizationReadyForReceipts();
    $this->actingAs(User::factory()->create());

    Livewire::test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder(['Could not be loaded', 'stage_door', 'does not extend ExtensionServiceProvider, so it was not loaded.'])
        ->assertSeeHtml('data-unloaded-extensions');
});

it('finds nothing where there is no folder of extensions', function () {
    config(['donoros.extensions.path' => $this->root.'/nowhere']);

    app(ExtensionDiscovery::class)->load(app());

    expect(app(ExtensionDiscovery::class)->directories())->toBe([])
        ->and(app(ExtensionProblems::class)->unloaded())->toBe([]);
});
