<?php

declare(strict_types=1);

use App\Enums\DomainEventType;
use App\Services\Extensions\ExtensionScaffold;
use App\Services\Extensions\PublicSeams;

/*
 * docs/building-extensions.md is what someone reads before they build an
 * extension. These keep what it promises to what the code allows.
 */

function buildingExtensionsGuide(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3).'/docs/building-extensions.md');
}

/**
 * The first cell of each row under the guide's last heading: everything an
 * extension may use.
 *
 * @return list<string>
 */
function seamsInGuide(): array
{
    $section = substr(buildingExtensionsGuide(), (int) strpos(buildingExtensionsGuide(), '## Everything an extension may use'));
    preg_match_all('/^\| `([^`]+)` \|/m', $section, $rows);

    return $rows[1];
}

it('lists every public seam, and nothing that is not one', function () {
    $seams = [...PublicSeams::NAMESPACES, ...PublicSeams::OPEN_NAMESPACES, ...PublicSeams::CLASSES];

    expect(array_values(array_diff($seams, seamsInGuide())))->toBe([])
        ->and(array_values(array_diff(seamsInGuide(), $seams)))->toBe([]);
});

it('points an extension at nothing in DonorOS that is not a seam', function () {
    preg_match_all('/App\\\\[A-Z][A-Za-z\\\\]*[A-Za-z]/', buildingExtensionsGuide(), $named);

    $internal = array_values(array_unique(array_filter($named[0], fn (string $name): bool => ! PublicSeams::allows($name))));

    expect($named[0])->not->toBeEmpty()
        ->and($internal)->toBe([]);
});

it('lists every domain event by its class and its name', function () {
    preg_match_all('/^\| `([A-Za-z]+)` \| `([a-z_.]+)` \|/m', buildingExtensionsGuide(), $rows);

    $events = [];

    foreach (DomainEventType::cases() as $type) {
        $events[substr((string) strrchr($type->eventClass(), '\\'), 1)] = $type->value;
    }

    expect(array_combine($rows[1], $rows[2]))->toBe($events);
});

it('gives the longest slug that make:extension accepts', function () {
    expect(buildingExtensionsGuide())->toContain('at most '.ExtensionScaffold::LONGEST_SLUG.' characters');
});

it('names the two commands, and the file of rules, that make:extension writes of', function () {
    $rules = (string) file_get_contents(dirname(__DIR__, 3).'/stubs/extension/AGENTS.md.stub');

    expect(buildingExtensionsGuide())
        ->toContain('php artisan donoros:extension:check')
        ->toContain('vendor/bin/pest extensions/')
        ->toContain('`AGENTS.md`')
        ->and($rules)->toContain('docs/building-extensions.md')
        ->toContain('php artisan donoros:extension:check {{ slug }}')
        ->toContain('vendor/bin/pest extensions/{{ slug }}/tests');
});

it('sends a reader to the example first, and the example to files that are there', function () {
    $example = dirname(__DIR__, 3).'/extensions/volunteer_hours';
    preg_match_all('/^\| \d+ \| `([^`]+)` \|/m', (string) file_get_contents("{$example}/README.md"), $rows);

    expect(buildingExtensionsGuide())->toContain('../extensions/volunteer_hours/README.md')
        ->and($rows[1])->toHaveCount(12)
        ->and(array_values(array_filter($rows[1], fn (string $path): bool => ! file_exists("{$example}/{$path}"))))->toBe([]);
});
