<?php

declare(strict_types=1);

use App\Models\Constituent;
use App\Models\User;
use App\Services\Extensions\ExtensionDiscovery;
use App\Services\Extensions\ExtensionInspector;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\ExtensionOnDisk;

/*
 * make:extension starts a new extension in a directory of its own. What it
 * writes keeps every rule as it stands, is found without a change to any
 * other file, and does nothing until it is enabled.
 *
 * PHP keeps a class for the life of the run, so each test that loads what
 * was written gives its extension a slug of its own.
 */

beforeEach(function () {
    $this->root = ExtensionOnDisk::root();
    config(['donoros.extensions.path' => $this->root, 'donoros.extensions.enabled' => []]);
});

afterEach(fn () => ExtensionOnDisk::remove());

/**
 * Every file under a directory, from that directory.
 *
 * @return list<string>
 */
function filesWrittenTo(string $directory): array
{
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = substr((string) $file, strlen($directory) + 1);
    }

    sort($files);

    return $files;
}

it('writes an extension that keeps every rule the check can see', function () {
    $this->travelTo('2026-12-15 09:30:00');

    $this->artisan('make:extension usher_rota')
        ->expectsOutputToContain('The extension is in extensions/usher_rota.')
        ->expectsOutputToContain('vendor/bin/pest extensions/usher_rota/tests')
        ->assertSuccessful();

    $package = json_decode((string) file_get_contents("{$this->root}/usher_rota/composer.json"), true, flags: JSON_THROW_ON_ERROR);

    expect(filesWrittenTo("{$this->root}/usher_rota"))->toBe([
        'AGENTS.md',
        'CLAUDE.md',
        'README.md',
        'composer.json',
        'database/migrations/2026_12_15_093000_create_ext_usher_rota_entries_table.php',
        'resources/views/settings.blade.php',
        'src/Actions/AddEntryAction.php',
        'src/Filament/Pages/UsherRotaSettings.php',
        'src/Models/Entry.php',
        'src/UsherRotaExtension.php',
        'src/UsherRotaPlugin.php',
        'src/UsherRotaServiceProvider.php',
        'tests/DisabledTest.php',
        'tests/GuardrailsTest.php',
        'tests/SettingsPageTest.php',
    ])
        ->and(app(ExtensionInspector::class)->inspect("{$this->root}/usher_rota"))->toBe([])
        ->and($package['name'])->toBe('extensions/donoros-usher-rota')
        ->and($package['autoload']['psr-4'])->toBe(['Extensions\\UsherRota\\' => 'src/'])
        ->and($package['extra']['laravel']['providers'])->toBe(['Extensions\\UsherRota\\UsherRotaServiceProvider'])
        // Built for the DonorOS that wrote it, and for every later one of its major version.
        ->and($package['extra']['donoros']['requires'])->toBe(implode('.', array_slice(explode('.', (string) config('donoros.version')), 0, 2)));

    // Nothing is left for a person to fill in before the files can be read.
    foreach (filesWrittenTo("{$this->root}/usher_rota") as $file) {
        expect((string) file_get_contents("{$this->root}/usher_rota/{$file}"))->not->toMatch('/\{\{ [a-zA-Z]+ \}\}/');
    }
});

it('writes an extension that starts once it is enabled, and writes only to its own table', function () {
    organizationReadyForReceipts();
    $this->artisan('make:extension cloak_tags')->assertSuccessful();
    config(['donoros.extensions.enabled' => ['cloak_tags']]);

    app(ExtensionDiscovery::class)->load(app());
    $this->artisan('migrate')->assertSuccessful();

    $extension = app(ExtensionRegistry::class)->find('cloak_tags');

    expect($extension?->name())->toBe('Cloak Tags')
        ->and($extension?->version())->toBe('0.1.0')
        ->and(app(ExtensionRegistry::class)->isEnabled('cloak_tags'))->toBeTrue()
        ->and(app(ExtensionProblems::class)->failures())->toBe([])
        ->and(app(ExtensionProblems::class)->unloaded())->toBe([])
        ->and($extension?->filamentPlugin()?->getId())->toBe('ext_cloak_tags')
        ->and(Schema::hasTable('ext_cloak_tags_entries'))->toBeTrue();

    $constituent = Constituent::factory()->create();

    $written = expectWritesOnlyTo('ext_cloak_tags_', function () use ($constituent): void {
        app('Extensions\CloakTags\Actions\AddEntryAction')->handle($constituent, 'Left a scarf behind.');
    });

    expect($written)->toBe(['ext_cloak_tags_entries']);

    $this->actingAs(User::factory()->create());

    Livewire::test('Extensions\CloakTags\Filament\Pages\CloakTagsSettings')
        ->assertOk()
        ->assertSeeInOrder(['Settings', 'Extensions', 'Cloak Tags', 'The extension is running.', 'Entries on file:', '1']);
});

it('writes an extension that does nothing until it is enabled', function () {
    $this->artisan('make:extension lost_gloves')->assertSuccessful();

    app(ExtensionDiscovery::class)->load(app());

    expect(app(ExtensionRegistry::class)->find('lost_gloves')?->name())->toBe('Lost Gloves')
        ->and(app(ExtensionRegistry::class)->isEnabled('lost_gloves'))->toBeFalse()
        ->and(view()->exists('ext_lost_gloves::settings'))->toBeFalse()
        ->and(app('migrator')->paths())->toContain("{$this->root}/lost_gloves/src/../database/migrations");
});

it('gives the extension the name and namespace asked for', function () {
    $this->artisan('make:extension', ['slug' => 'auxiliary', '--name' => "Women's Auxiliary", '--namespace' => 'Acme\\Auxiliary'])->assertSuccessful();

    $directory = "{$this->root}/auxiliary";
    $action = (string) file_get_contents("{$directory}/src/Actions/AddEntryAction.php");

    app(ExtensionDiscovery::class)->load(app());

    expect(app(ExtensionRegistry::class)->find('auxiliary')?->name())->toBe("Women's Auxiliary")
        ->and(app(ExtensionRegistry::class)->find('auxiliary'))->toBeInstanceOf('Acme\Auxiliary\AuxiliaryExtension')
        ->and(json_decode((string) file_get_contents("{$directory}/composer.json"), true)['name'])->toBe('acme/donoros-auxiliary')
        ->and(json_decode((string) file_get_contents("{$directory}/composer.json"), true)['description'])->toBe("Women's Auxiliary for DonorOS.")
        ->and((string) file_get_contents("{$directory}/README.md"))->toStartWith("# Women's Auxiliary\n")
        // Imports stay in the order the formatter keeps, wherever the namespace falls.
        ->and(strpos($action, 'use Acme\Auxiliary\Models\Entry;'))->toBeLessThan(strpos($action, 'use App\Exceptions\InvariantViolationException;'))
        ->and(app(ExtensionInspector::class)->inspect($directory))->toBe([]);
});

it('names an official extension\'s package as the others are named', function () {
    $this->artisan('make:extension', ['slug' => 'pew_cards', '--namespace' => 'DonorOS\\PewCards'])->assertSuccessful();

    expect(json_decode((string) file_get_contents("{$this->root}/pew_cards/composer.json"), true)['name'])->toBe('donoros/extension-pew-cards');
});

it('refuses what it cannot write as asked, and writes nothing', function (array $arguments, string $reason) {
    mkdir("{$this->root}/taken");

    $this->artisan('make:extension', $arguments)
        ->expectsOutputToContain($reason)
        ->assertFailed();

    expect(filesWrittenTo($this->root))->toBe([]);
})->with([
    'a slug with capitals and a hyphen' => [['slug' => 'Seat-Planner'], '[Seat-Planner] cannot be a slug.'],
    'a slug that starts with a digit' => [['slug' => '9lives'], '[9lives] cannot be a slug.'],
    'a slug that would leave its directory' => [['slug' => '../outside'], '[../outside] cannot be a slug.'],
    'a slug too long for a table name' => [['slug' => 'a_very_long_name_for_a_slug'], 'Keep it to 24 characters'],
    'a directory that is already there' => [['slug' => 'taken'], 'There is already a directory named [taken] under extensions/.'],
    'a slug that is already installed' => [['slug' => 'webhooks'], 'An extension with the slug [webhooks] is already installed.'],
    'a name that could end a comment' => [['slug' => 'raffle', '--name' => 'Raffle */ echo 1;'], 'cannot be a name.'],
    'a namespace in lowercase' => [['slug' => 'raffle', '--namespace' => 'acme\\raffle'], '[acme\raffle] cannot be a namespace.'],
    'a namespace of the application\'s own' => [['slug' => 'raffle', '--namespace' => 'App\\Raffle'], "[App\\Raffle] is in a namespace of DonorOS's own."],
]);
