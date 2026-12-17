<?php

declare(strict_types=1);

use App\Contracts\Imports\Data\SourcePage;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Virtuous\Api\VirtuousApi;
use DonorOS\Virtuous\Testing\VirtuousRecords;
use DonorOS\Virtuous\VirtuousSource;

/*
 * The rules of RFC 002 the extension is held to: it keeps no table and
 * writes to none, it only reads Virtuous, and it reaches the core only
 * through the public seams.
 */

it('writes to no table, whatever it reads', function () {
    $virtuous = VirtuousRecords::install();

    $written = expectWritesOnlyTo('ext_virtuous_', function (): void {
        // Everything the extension does: test the connection, and read every kind to the end.
        $source = app(ImportSourceManager::class)->find(VirtuousSource::KEY);
        expect($source?->testConnection()->ok)->toBeTrue();

        foreach ($source?->recordTypes() ?? [] as $type) {
            $cursor = null;

            do {
                $page = $source?->page($type, $cursor);
                expect($page)->toBeInstanceOf(SourcePage::class);
                $cursor = $page?->next;
            } while ($cursor !== null);
        }
    });

    expect($written)->toBe([])
        ->and(count($virtuous->sent))->toBeGreaterThan(5)
        ->and(array_diff(array_map(fn (string $request): string => (string) preg_replace('#/\d+$#', '/{id}', $request), $virtuous->sent), VirtuousApi::READS))->toBe([]);
});

it('keeps no table of its own', function () {
    expect(glob(__DIR__.'/../database/migrations/*.php') ?: [])->toBe([]);
});

it('passes the check DonorOS runs on every extension', function () {
    $this->artisan('donoros:extension:check virtuous')->assertSuccessful();
});

/*
 * The extension is found by its directory, not installed by Composer, so
 * its classes are read from its own files here.
 */

/**
 * @return array<string, string> Each file under src, by the class it holds.
 */
function virtuousClassFiles(): array
{
    $root = (string) realpath(__DIR__.'/../src');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $classes = [];

    foreach ($files as $file) {
        $relative = substr((string) $file, strlen($root) + 1, -strlen('.php'));
        $classes['DonorOS\\Virtuous\\'.str_replace('/', '\\', $relative)] = (string) $file;
    }

    ksort($classes);

    return $classes;
}

it('makes every class final', function () {
    $open = array_filter(array_keys(virtuousClassFiles()), fn (string $class): bool => ! (new ReflectionClass($class))->isFinal());

    expect(virtuousClassFiles())->not->toBeEmpty()
        ->and(array_values($open))->toBe([]);
});

it('reads the environment only in its configuration', function () {
    $reads = array_filter(virtuousClassFiles(), fn (string $file): bool => preg_match('/\b(?:env|getenv)\s*\(/', (string) file_get_contents($file)) === 1);

    expect(array_keys($reads))->toBe([]);
});
