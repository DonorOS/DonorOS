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

it('lists every event Stripe should be set to send', function () {
    $stripe = new StripePaymentGateway(null, null, 290, 30);

    foreach ($stripe->handledEvents() as $event) {
        expect(selfHostingGuide())->toContain("- `{$event}`");
    }

    expect(substr_count(selfHostingGuide(), "\n   - `"))->toBe(count($stripe->handledEvents()));
});

it('describes each service of the Compose stack', function (string $service) {
    expect(composeFile())->toContain("\n    {$service}:\n")
        ->and(selfHostingGuide())->toContain("| `{$service}` |");
})->with(['postgres', 'migrate', 'app', 'worker', 'scheduler']);

it('gives the worker the options the Compose stack runs it with', function (string $option) {
    expect(composeFile())->toContain("\"{$option}\"")
        ->and(selfHostingGuide())->toContain($option);
})->with(['--tries=3', '--backoff=30', '--timeout=60', '--max-time=3600']);
