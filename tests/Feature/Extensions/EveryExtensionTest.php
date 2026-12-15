<?php

declare(strict_types=1);

use App\Services\Extensions\Data\InspectionFinding;
use App\Services\Extensions\ExtensionInspector;

/*
 * Every extension that ships in `extensions/`, and any an organization has
 * put there, is held to the same check: the rules of RFC 002 that can be
 * read from its files.
 */

it('keeps every rule the check can see', function (string $slug) {
    $findings = app(ExtensionInspector::class)->inspect(base_path("extensions/{$slug}"));

    expect(array_map(fn (InspectionFinding $finding): string => "{$finding->location()} {$finding->message}", $findings))->toBe([]);
})->with(array_map(basename(...), glob(dirname(__DIR__, 3).'/extensions/*', GLOB_ONLYDIR) ?: []));
