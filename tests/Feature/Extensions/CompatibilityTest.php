<?php

declare(strict_types=1);

use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionCompatibility;
use App\Services\Extensions\ExtensionDiscovery;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\ExtensionOnDisk;

/*
 * An extension may say which DonorOS it was built for. It runs on that
 * version and every later one of the same major version, which is as far
 * as the public seams are promised to hold.
 */

afterEach(fn () => ExtensionOnDisk::remove());

it('runs an extension on the DonorOS it asks for, and on a later one of the same major version', function (?string $requires, ?string $refusal) {
    config(['donoros.version' => '1.4.2-dev']);

    expect(app(ExtensionCompatibility::class)->refusal($requires))->toBe($refusal);
})->with([
    'says nothing' => [null, null],
    'this major version' => ['1', null],
    'an earlier minor version' => ['1.2', null],
    'this minor version' => ['1.4', null],
    'this very version' => ['1.4.2', null],
    'an earlier patch, with a caret' => ['^1.4.1', null],
    'a later patch' => ['1.4.3', 'It was built for DonorOS 1.4.3, and this is DonorOS 1.4.2.'],
    'a later minor version' => ['1.5', 'It was built for DonorOS 1.5, and this is DonorOS 1.4.2.'],
    'the next major version' => ['^2.0', 'It was built for DonorOS 2.0, and this is DonorOS 1.4.2.'],
    'an earlier major version' => ['0.9', 'It was built for DonorOS 0.9, and this is DonorOS 1.4.2.'],
    'no version at all' => ['latest', 'Its composer.json asks for DonorOS [latest], which is not a version such as 1.2.'],
    'a range' => ['>=1.2 <3', 'Its composer.json asks for DonorOS [>=1.2 <3], which is not a version such as 1.2.'],
]);

it('lists an extension built for a later DonorOS, and does not start it', function () {
    $root = ExtensionOnDisk::root();
    ExtensionOnDisk::named('later_seats', ['requires' => '9.0'], $root);
    config(['donoros.version' => '1.2.0', 'donoros.extensions.path' => $root, 'donoros.extensions.enabled' => ['later_seats']]);

    app(ExtensionDiscovery::class)->load(app());

    expect(app(ExtensionRegistry::class)->find('later_seats'))->not->toBeNull()
        ->and(app(ExtensionRegistry::class)->isEnabled('later_seats'))->toBeFalse()
        ->and(app(ExtensionProblems::class)->incompatibilities())->toBe(['later_seats' => 'It was built for DonorOS 9.0, and this is DonorOS 1.2.0.'])
        ->and(app()->bound('later_seats.registered'))->toBeFalse()
        ->and(app()->bound('later_seats.booted'))->toBeFalse()
        ->and(app('migrator')->paths())->not->toContain($root.'/later_seats/src/../database/migrations');

    organizationReadyForReceipts();
    $this->actingAs(User::factory()->create());

    Livewire::test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder(['LaterSeats', 'Not compatible', 'It was built for DonorOS 9.0, and this is DonorOS 1.2.0. It is not run.'])
        ->assertSee('This is DonorOS')
        ->assertDontSee('Could not start');
});

it('starts an extension built for this DonorOS', function () {
    $root = ExtensionOnDisk::root();
    ExtensionOnDisk::named('early_seats', ['requires' => '1.2'], $root);
    config(['donoros.version' => '1.2.0', 'donoros.extensions.path' => $root, 'donoros.extensions.enabled' => ['early_seats']]);

    app(ExtensionDiscovery::class)->load(app());

    expect(app(ExtensionRegistry::class)->isEnabled('early_seats'))->toBeTrue()
        ->and(app(ExtensionProblems::class)->incompatibilities())->toBe([])
        ->and(app()->bound('early_seats.booted'))->toBeTrue();
});

it('states the version the changelog is at', function () {
    $changelog = (string) file_get_contents(base_path('CHANGELOG.md'));
    preg_match_all('/^## \[([^\]]+)\]/m', $changelog, $headings);
    $version = (string) config('donoros.version');

    [$newest, $released] = [$headings[1][0], array_values(array_filter($headings[1], fn (string $heading): bool => $heading !== 'Unreleased'))[0]];

    if ($newest === 'Unreleased') {
        // Between releases: the version to come, marked as a build on the way to it.
        expect($version)->toEndWith('-dev')
            ->and(version_compare(substr($version, 0, -4), $released, '>'))->toBeTrue();
    } else {
        expect($version)->toBe($released);
    }
});
