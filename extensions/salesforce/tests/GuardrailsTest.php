<?php

declare(strict_types=1);

use App\Contracts\Imports\Data\SourcePage;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Salesforce\Api\SalesforceApi;
use DonorOS\Salesforce\SalesforceSource;
use DonorOS\Salesforce\Testing\SalesforceRecords;

/*
 * The rules of RFC 002 the extension is held to: it keeps no table and
 * writes to none, it only reads Salesforce, and it reaches the core only
 * through the public seams.
 */

it('writes to no table, whatever it reads', function () {
    $salesforce = SalesforceRecords::install();

    $written = expectWritesOnlyTo('ext_salesforce_', function (): void {
        // Everything the extension does: test the connection, and read every kind to the end.
        $source = app(ImportSourceManager::class)->find(SalesforceSource::KEY);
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
        ->and(count($salesforce->sent))->toBeGreaterThan(10);

    // Each is a request the source is allowed, and only the one for a token is not a GET.
    foreach ($salesforce->sent as $request) {
        SalesforceApi::mustRead(...explode(' ', $request, 2));
    }

    expect(array_values(array_filter($salesforce->sent, fn (string $request): bool => ! str_starts_with($request, 'GET '))))->toBe(['POST /services/oauth2/token']);
});

it('keeps no table of its own', function () {
    expect(glob(__DIR__.'/../database/migrations/*.php') ?: [])->toBe([]);
});

it('passes the check DonorOS runs on every extension', function () {
    $this->artisan('donoros:extension:check salesforce')->assertSuccessful();
});

/*
 * The extension is found by its directory, not installed by Composer, so
 * its classes are read from its own files here.
 */

/**
 * @return array<string, string> Each file under src, by the class it holds.
 */
function salesforceClassFiles(): array
{
    $root = (string) realpath(__DIR__.'/../src');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $classes = [];

    foreach ($files as $file) {
        $relative = substr((string) $file, strlen($root) + 1, -strlen('.php'));
        $classes['DonorOS\\Salesforce\\'.str_replace('/', '\\', $relative)] = (string) $file;
    }

    ksort($classes);

    return $classes;
}

it('makes every class final', function () {
    $open = array_filter(array_keys(salesforceClassFiles()), fn (string $class): bool => ! (new ReflectionClass($class))->isFinal());

    expect(salesforceClassFiles())->not->toBeEmpty()
        ->and(array_values($open))->toBe([]);
});

it('reads the environment only in its configuration', function () {
    $reads = array_filter(salesforceClassFiles(), fn (string $file): bool => preg_match('/\b(?:env|getenv)\s*\(/', (string) file_get_contents($file)) === 1);

    expect(array_keys($reads))->toBe([]);
});
