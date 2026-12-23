<?php

declare(strict_types=1);

use App\Contracts\Imports\Data\SourcePage;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Givebutter\Api\GivebutterApi;
use DonorOS\Givebutter\GivebutterSource;
use DonorOS\Givebutter\Testing\GivebutterRecords;

/*
 * The rules of RFC 002 the extension is held to: it keeps no table and
 * writes to none, it only reads Givebutter, and it reaches the core only
 * through the public seams.
 */

it('writes to no table, whatever it reads', function () {
    $givebutter = GivebutterRecords::install();

    $written = expectWritesOnlyTo('ext_givebutter_', function (): void {
        // Everything the extension does: test the connection, and read every kind to the end.
        $source = app(ImportSourceManager::class)->find(GivebutterSource::KEY);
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
        ->and(count($givebutter->sent))->toBeGreaterThan(5)
        ->and(array_diff($givebutter->sent, GivebutterApi::READS))->toBe([]);
});

it('keeps no table of its own', function () {
    expect(glob(__DIR__.'/../database/migrations/*.php') ?: [])->toBe([]);
});

it('passes the check DonorOS runs on every extension', function () {
    $this->artisan('donoros:extension:check givebutter')->assertSuccessful();
});

/*
 * The extension is found by its directory, not installed by Composer, so
 * its classes are read from its own files here.
 */

/**
 * @return array<string, string> Each file under src, by the class it holds.
 */
function givebutterClassFiles(): array
{
    $root = (string) realpath(__DIR__.'/../src');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $classes = [];

    foreach ($files as $file) {
        $relative = substr((string) $file, strlen($root) + 1, -strlen('.php'));
        $classes['DonorOS\\Givebutter\\'.str_replace('/', '\\', $relative)] = (string) $file;
    }

    ksort($classes);

    return $classes;
}

it('makes every class final', function () {
    $open = array_filter(array_keys(givebutterClassFiles()), fn (string $class): bool => ! (new ReflectionClass($class))->isFinal());

    expect(givebutterClassFiles())->not->toBeEmpty()
        ->and(array_values($open))->toBe([]);
});

it('reads the environment only in its configuration', function () {
    $reads = array_filter(givebutterClassFiles(), fn (string $file): bool => preg_match('/\b(?:env|getenv)\s*\(/', (string) file_get_contents($file)) === 1);

    expect(array_keys($reads))->toBe([]);
});
