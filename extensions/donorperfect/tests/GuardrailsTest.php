<?php

declare(strict_types=1);

use App\Contracts\Imports\Data\SourcePage;
use App\Services\Imports\ImportSourceManager;
use DonorOS\DonorPerfect\Api\DonorPerfectApi;
use DonorOS\DonorPerfect\DonorPerfectSource;
use DonorOS\DonorPerfect\Testing\DonorPerfectRecords;

/*
 * The rules of RFC 002 the extension is held to: it keeps no table and
 * writes to none, it only reads DonorPerfect, and it reaches the core only
 * through the public seams.
 */

it('writes to no table, whatever it reads', function () {
    $donorperfect = DonorPerfectRecords::install();

    $written = expectWritesOnlyTo('ext_donorperfect_', function (): void {
        // Everything the extension does: test the connection, and read every kind to the end.
        $source = app(ImportSourceManager::class)->find(DonorPerfectSource::KEY);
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
        ->and(count($donorperfect->sent))->toBeGreaterThan(10)
        ->and(array_values(array_filter($donorperfect->sent, fn (string $statement): bool => ! str_starts_with($statement, 'SELECT '))))->toBe([]);
});

it('writes to no table and to no file when it reads exported files', function () {
    $folder = DonorPerfectRecords::folder();
    DonorPerfectRecords::export($folder);
    $before = array_map(md5_file(...), glob("{$folder}/*") ?: []);

    $written = expectWritesOnlyTo('ext_donorperfect_', function (): void {
        $source = app(ImportSourceManager::class)->find(DonorPerfectSource::KEY);

        foreach ($source?->recordTypes() ?? [] as $type) {
            $source?->page($type, null);
        }
    });

    expect($written)->toBe([])
        ->and($before)->toHaveCount(6)
        ->and(array_map(md5_file(...), glob("{$folder}/*") ?: []))->toBe($before);
});

it('sends DonorPerfect nothing but a SELECT from the tables it reads', function (string $statement) {
    expect(fn () => DonorPerfectApi::mustRead($statement))->toThrow(LogicException::class);
})->with([
    'a procedure' => 'dp_savegift',
    'a procedure with values' => "dp_savedonor @donor_id=0, @first_name='Marcus'",
    'an update' => "UPDATE dp SET last_name = 'Vale'",
    'a deletion' => 'DELETE FROM dpgift',
    'a second statement' => 'SELECT TOP 1 * FROM dp; DELETE FROM dpgift',
    'a comment' => 'SELECT TOP 1 * FROM dp -- WHERE donor_id = 1',
    'a copy into a table' => 'SELECT * INTO dp2 FROM dp',
    'a table it does not read' => 'SELECT TOP 1 * FROM dpusermultivalues',
    'a procedure after a quoted value' => "SELECT code FROM dpcodes WHERE code = 'it''s' EXEC dp_savecode",
    'no table at all' => 'SELECT 1',
    'nothing' => '',
]);

it('takes what stands between quotes for a value, whatever it says', function () {
    DonorPerfectApi::mustRead('SELECT TOP 5 code FROM dpcodes WHERE code = '.DonorPerfectApi::quote("O'Brien; DROP TABLE dp -- delete").' ORDER BY code');
})->throwsNoExceptions();

it('keeps no table of its own', function () {
    expect(glob(__DIR__.'/../database/migrations/*.php') ?: [])->toBe([]);
});

it('passes the check DonorOS runs on every extension', function () {
    $this->artisan('donoros:extension:check donorperfect')->assertSuccessful();
});

/*
 * The extension is found by its directory, not installed by Composer, so
 * its classes are read from its own files here.
 */

/**
 * @return array<string, string> Each file under src, by the class it holds.
 */
function donorperfectClassFiles(): array
{
    $root = (string) realpath(__DIR__.'/../src');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $classes = [];

    foreach ($files as $file) {
        $relative = substr((string) $file, strlen($root) + 1, -strlen('.php'));
        $classes['DonorOS\\DonorPerfect\\'.str_replace('/', '\\', $relative)] = (string) $file;
    }

    ksort($classes);

    return $classes;
}

it('makes every class final', function () {
    $open = array_filter(array_keys(donorperfectClassFiles()), fn (string $class): bool => ! (new ReflectionClass($class))->isFinal() && ! interface_exists($class));

    expect(donorperfectClassFiles())->not->toBeEmpty()
        ->and(array_values($open))->toBe([]);
});

it('reads the environment only in its configuration', function () {
    $reads = array_filter(donorperfectClassFiles(), fn (string $file): bool => preg_match('/\b(?:env|getenv)\s*\(/', (string) file_get_contents($file)) === 1);

    expect(array_keys($reads))->toBe([]);
});
