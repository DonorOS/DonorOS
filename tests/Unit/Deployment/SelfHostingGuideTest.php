<?php

declare(strict_types=1);

use App\Services\Payments\StripePaymentGateway;

/*
 * docs/self-hosting.md repeats a few facts that the code decides. These
 * fail when the two part ways.
 */

/**
 * The self-hosting guide.
 */
function selfHostingGuide(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3).'/docs/self-hosting.md');
}

/**
 * The Compose file the guide describes.
 */
function composeFile(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3).'/docker-compose.yml');
}

/**
 * One numbered section of the guide, from its heading to the next.
 */
function selfHostingSection(string $heading): string
{
    preg_match('/^## '.preg_quote($heading, '/').'$(.*?)(?=^## )/ms', selfHostingGuide(), $section);

    return $section[1] ?? '';
}

it('lists every event Stripe should be set to send', function () {
    $stripe = new StripePaymentGateway(null, null, 290, 30);
    $section = selfHostingSection('4. Stripe');

    foreach ($stripe->handledEvents() as $event) {
        expect($section)->toContain("- `{$event}`");
    }

    expect(substr_count($section, "\n   - `"))->toBe(count($stripe->handledEvents()));
});

it('describes each service of the Compose stack', function (string $service) {
    expect(composeFile())->toContain("\n    {$service}:\n")
        ->and(selfHostingGuide())->toContain("| `{$service}` |");
})->with(['postgres', 'migrate', 'app', 'worker', 'scheduler']);

it('passes the settings of an extension of one\'s own to every container, when there are any', function () {
    // One file, optional, shared by the four services through the anchor each merges.
    expect(composeFile())->toContain("    env_file:\n        - path: .env.extensions\n          required: false\n")
        ->and(substr_count(composeFile(), '<<: *donoros'."\n"))->toBe(4)
        ->and(substr_count(composeFile(), 'env_file:'))->toBe(1)
        ->and(selfHostingGuide())->toContain('a file named `.env.extensions` beside `.env`')
        ->and((string) file_get_contents(dirname(__DIR__, 3).'/.gitignore'))->toContain("\n.env.extensions\n");
});

it('gives the worker the options the Compose stack runs it with', function (string $option) {
    expect(composeFile())->toContain("\"{$option}\"")
        ->and(selfHostingGuide())->toContain($option);
})->with(['--tries=3', '--backoff=30', '--timeout=60', '--max-time=3600']);

it('gives PostgreSQL the shared memory the guide says', function () {
    expect(composeFile())->toContain("\n        shm_size: 256mb\n")
        ->and(selfHostingGuide())->toContain('256 MB of shared memory');
});
