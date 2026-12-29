<?php

declare(strict_types=1);

use App\Contracts\Extensions\Data\ExtensionAbility;
use App\Contracts\Extensions\DeclaresAbilities;
use App\Contracts\Extensions\DonorOSExtension;
use App\Services\Extensions\ExtensionDiscovery;
use App\Services\Extensions\ExtensionRegistry;
use Filament\Contracts\Plugin;
use Illuminate\Support\Facades\Artisan;
use Tests\Fixtures\Extensions\ExtensionOnDisk;

/*
 * `donoros:extension:check` holds the extensions under `extensions/` to the
 * rules their files can be seen to keep, and fails when one does not.
 */

beforeEach(function () {
    $this->root = ExtensionOnDisk::root();
    config(['donoros.extensions.path' => $this->root]);
});

afterEach(fn () => ExtensionOnDisk::remove());

/**
 * A class of Event Tickets that reaches past the seams, and a migration
 * that adds a column to the ledger.
 *
 * @return array<string, string>
 */
function rulesBroken(): array
{
    return [
        'src/Matching.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Example\\Tickets;\n\nuse App\\Services\\Imports\\ImportMatcher;\n\nfinal class Matching {}\n",
        'database/migrations/2026_02_01_000000_add_seat_to_gifts.php' => "<?php\n\ndeclare(strict_types=1);\n\nuse Illuminate\\Support\\Facades\\DB;\n\nDB::statement('alter table gifts add column seat text');\n",
    ];
}

it('passes an extension that keeps every rule', function () {
    ExtensionOnDisk::write(root: $this->root);
    app(ExtensionDiscovery::class)->load(app());

    $this->artisan('donoros:extension:check')
        ->expectsOutputToContain('tickets')
        ->expectsOutputToContain('The extension keeps every rule the check can see.')
        ->assertSuccessful();
});

it('fails, and says where each rule is broken', function () {
    ExtensionOnDisk::write(root: $this->root);
    ExtensionOnDisk::write(rulesBroken(), slug: 'box_office', root: $this->root);
    app(ExtensionDiscovery::class)->load(app());

    $this->artisan('donoros:extension:check tickets')->assertSuccessful();

    $this->artisan('donoros:extension:check')
        ->expectsOutputToContain('src/Matching.php:7')
        ->expectsOutputToContain('[App\Services\Imports\ImportMatcher] is not a public seam.')
        ->expectsOutputToContain('database/migrations/2026_02_01_000000_add_seat_to_gifts.php:7')
        ->expectsOutputToContain("[gifts] is not the extension's table.")
        ->expectsOutputToContain('No installed extension answers to [box_office]. The directory is named for the slug its extension class returns.')
        ->expectsOutputToContain('in 1 extension. Each rule is explained in docs/rfcs/002-extensions.md.')
        ->assertFailed();
});

it('prints the findings as JSON for a tool to read', function () {
    ExtensionOnDisk::write(['src/Plain.php' => "<?php\n\nnamespace Example\\Tickets;\n\nfinal class Plain {}\n"], root: $this->root);
    app(ExtensionDiscovery::class)->load(app());

    $exit = Artisan::call('donoros:extension:check', ['slug' => 'tickets', '--json' => true]);

    expect($exit)->toBe(1)
        ->and(json_decode(Artisan::output(), true))->toBe([
            'passed' => false,
            'tests_checked' => true,
            'extensions' => [
                'tickets' => [[
                    'rule' => 'strict_types',
                    'file' => 'src/Plain.php',
                    'line' => 1,
                    'message' => 'The file does not begin with declare(strict_types=1).',
                ]],
            ],
        ]);
});

it('refuses a name that is no extension\'s directory', function (string $slug) {
    ExtensionOnDisk::write(root: $this->root);

    $this->artisan('donoros:extension:check', ['slug' => $slug])
        ->expectsOutputToContain("No extension has a directory named [{$slug}] under extensions/.")
        ->assertFailed();
})->with([
    'one that is not installed' => ['raffle'],
    'a path out of the folder' => ['../tickets'],
]);

it('says so when nothing is installed', function () {
    $this->artisan('donoros:extension:check')
        ->expectsOutputToContain('No extension has a directory under extensions/.')
        ->assertSuccessful();
});

it('fails for an ability that is not named for the extension, though the extension is turned off', function () {
    ExtensionOnDisk::write(root: $this->root);

    // Installed under the directory's name, and not enabled.
    app(ExtensionRegistry::class)->register(new class implements DeclaresAbilities, DonorOSExtension
    {
        public function slug(): string
        {
            return 'tickets';
        }

        public function name(): string
        {
            return 'Event Tickets';
        }

        public function version(): string
        {
            return '1.0.0';
        }

        public function description(): string
        {
            return 'Sells seats.';
        }

        public function settingsUrl(): ?string
        {
            return null;
        }

        public function filamentPlugin(): ?Plugin
        {
            return null;
        }

        public function abilities(): array
        {
            return [new ExtensionAbility('box_office.sell', 'Sell seats')];
        }
    });

    expect(app(ExtensionRegistry::class)->isEnabled('tickets'))->toBeFalse();

    $this->artisan('donoros:extension:check tickets')
        ->expectsOutputToContain('such as [tickets.manage]. [box_office.sell] is not.')
        ->assertFailed();
});
