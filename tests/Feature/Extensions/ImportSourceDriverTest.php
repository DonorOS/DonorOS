<?php

declare(strict_types=1);

use App\Contracts\Imports\ImportSource;
use App\Enums\ImportType;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportSourceManager;
use Tests\Fixtures\FakeImportSource;

/*
 * A source from outside the core is registered by key. From there the core
 * reads its records as it reads an uploaded file's rows: they are staged,
 * checked, and imported through the workspace's actions.
 */

it('finds a registered source by its key, and none that was not registered', function () {
    $northwind = FakeImportSource::install();
    $sources = app(ImportSourceManager::class);

    expect($sources->keys())->toBe(['northwind'])
        ->and($sources->find('northwind'))->toBe($northwind)
        ->and($sources->find('contoso'))->toBeNull()
        ->and($sources->available())->toBe([$northwind]);
});

it('keeps a source\'s identifiers under a name of its own', function () {
    $northwind = FakeImportSource::install();
    $sources = app(ImportSourceManager::class);

    expect($sources->referenceSource($northwind))->toBe('legacy_import:northwind')
        ->and($sources->forReferenceSource('legacy_import:northwind'))->toBe($northwind)
        // An uploaded file's own name, and a system no extension reads, name no source.
        ->and($sources->forReferenceSource('legacy_import'))->toBeNull()
        ->and($sources->forReferenceSource('legacy_import:contoso'))->toBeNull();
});

it('refuses a key that is not one, and the key an uploaded file is recorded under', function (string $key, string $reason) {
    expect(fn () => app(ImportSourceManager::class)->extend($key, fn (): ImportSource => new FakeImportSource))
        ->toThrow(InvalidArgumentException::class, $reason);
})->with([
    'capital letters' => ['Northwind', 'holds up to 32 lowercase letters, digits, and underscores'],
    'a hyphen' => ['north-wind', 'holds up to 32 lowercase letters, digits, and underscores'],
    'a digit first' => ['1northwind', 'starts with a letter'],
    'more than 32 characters' => [str_repeat('n', 33), 'holds up to 32 lowercase letters'],
    'an uploaded file\'s' => ['csv', '[csv] is how an uploaded file is recorded.'],
]);

it('refuses a source that answers to another key than the one it was registered under', function () {
    app(ImportSourceManager::class)->extend('contoso', fn (): ImportSource => new FakeImportSource);

    expect(fn () => app(ImportSourceManager::class)->find('contoso'))
        ->toThrow(LogicException::class, 'The source registered as [contoso] answers to [northwind].');
});

it('builds a source only when it is asked for', function () {
    $built = 0;

    app(ImportSourceManager::class)->extend('northwind', function () use (&$built): ImportSource {
        $built++;

        return new FakeImportSource;
    });

    expect(app(ImportSourceManager::class)->keys())->toBe(['northwind'])
        ->and($built)->toBe(0);
});

/*
 * The keys of the fields an import reads are what a source names its values
 * by. They are part of the seam: within a major version one is added, and
 * none is renamed or removed.
 */

it('still reads every field it has promised a source', function () {
    $promised = require base_path('tests/Fixtures/Extensions/import-field-keys.php');
    $catalog = app(ImportFieldCatalog::class);
    $gone = [];

    foreach ($promised as $type => $keys) {
        foreach (array_diff($keys, $catalog->keys(ImportType::from($type))) as $key) {
            $gone[] = "{$type}: {$key}";
        }
    }

    expect($gone)->toBe([], 'A field\'s key is not renamed or removed within a major version.');
});

it('has every field an import reads on record', function () {
    $promised = require base_path('tests/Fixtures/Extensions/import-field-keys.php');
    $catalog = app(ImportFieldCatalog::class);
    $unrecorded = [];

    foreach (ImportType::cases() as $type) {
        foreach (array_diff($catalog->keys($type), $promised[$type->value] ?? []) as $key) {
            $unrecorded[] = "{$type->value}: {$key}";
        }
    }

    expect($unrecorded)->toBe([], 'An import reads a new field. Add its key to tests/Fixtures/Extensions/import-field-keys.php and to docs/migrating.md, so that it is promised from here on.');
});
