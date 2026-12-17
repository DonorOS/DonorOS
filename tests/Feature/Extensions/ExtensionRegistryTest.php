<?php

declare(strict_types=1);

use App\Contracts\Extensions\ContributesToHome;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\ExtensionKind;
use App\Exceptions\ExtensionFailedException;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Support\Facades\Exceptions;
use Tests\Fixtures\Extensions\FaultyExtension;
use Tests\Fixtures\Extensions\KindedExtension;
use Tests\Fixtures\Extensions\OtherExtension;
use Tests\Fixtures\Extensions\SampleExtension;
use Tests\Fixtures\Extensions\SampleExtensionServiceProvider;

/*
 * The registry knows every installed extension. Which of them are enabled
 * is the operator's choice, made in configuration.
 */

/**
 * A registry that holds nothing yet.
 */
function emptyRegistry(): ExtensionRegistry
{
    return new ExtensionRegistry(config());
}

/**
 * The slugs of the given extensions.
 *
 * @param  list<DonorOSExtension>  $extensions
 * @return list<string>
 */
function slugs(array $extensions): array
{
    return array_map(fn (DonorOSExtension $extension): string => $extension->slug(), $extensions);
}

it('lists what is installed by name, enabled or not', function () {
    config(['donoros.extensions.enabled' => []]);
    $registry = emptyRegistry();

    $registry->register(new SampleExtension);
    $registry->register(new OtherExtension);

    expect(slugs($registry->all()))->toBe(['other', 'sample'])
        ->and($registry->find('sample'))->toBeInstanceOf(SampleExtension::class)
        ->and($registry->find('tickets'))->toBeNull()
        ->and($registry->enabled())->toBe([]);
});

it('lists the installed extensions of a kind, enabled or not, by name', function () {
    config(['donoros.extensions.enabled' => ['harbor']]);
    $registry = emptyRegistry();

    $registry->register(new KindedExtension('willow', 'Willow Records', ExtensionKind::MigrationSource));
    $registry->register(new KindedExtension('harbor', 'Harbor Data', ExtensionKind::MigrationSource));
    $registry->register(new KindedExtension('northpay', 'North Pay', ExtensionKind::PaymentGateway));
    $registry->register(new OtherExtension);

    expect(slugs($registry->ofKind(ExtensionKind::MigrationSource)))->toBe(['harbor', 'willow'])
        ->and(slugs($registry->ofKind(ExtensionKind::PaymentGateway)))->toBe(['northpay']);
});

it('enables only what the configuration names', function () {
    $registry = emptyRegistry();
    $registry->register(new SampleExtension);
    $registry->register(new OtherExtension);

    config(['donoros.extensions.enabled' => ['sample']]);

    expect($registry->isEnabled('sample'))->toBeTrue()
        ->and($registry->isEnabled('other'))->toBeFalse()
        ->and(slugs($registry->enabled()))->toBe(['sample']);

    config(['donoros.extensions.enabled' => []]);

    expect($registry->isEnabled('sample'))->toBeFalse()
        ->and($registry->enabled())->toBe([]);
});

it('names a slug that is enabled and matches nothing installed', function () {
    config(['donoros.extensions.enabled' => ['sample', 'tickets', 'tickets', '']]);
    $registry = emptyRegistry();
    $registry->register(new SampleExtension);

    expect($registry->missing())->toBe(['tickets'])
        ->and($registry->isEnabled('tickets'))->toBeFalse();
});

it('gives a hook only the enabled extensions that take part in it', function () {
    $registry = emptyRegistry();
    $registry->register(new SampleExtension);
    $registry->register(new OtherExtension);

    config(['donoros.extensions.enabled' => ['sample', 'other']]);

    expect(slugs($registry->implementing(ContributesToHome::class)))->toBe(['sample'])
        ->and(slugs($registry->implementing(DonorOSExtension::class)))->toBe(['other', 'sample']);

    config(['donoros.extensions.enabled' => ['other']]);

    expect($registry->implementing(ContributesToHome::class))->toBe([]);
});

it('gathers what each enabled extension that takes part in a hook answers', function () {
    $registry = emptyRegistry();
    $registry->register(new SampleExtension);
    $registry->register(new SampleExtension('seats'));
    $registry->register(new OtherExtension);
    config(['donoros.extensions.enabled' => ['sample', 'other']]);

    expect($registry->gather(ContributesToHome::class, fn (ContributesToHome $extension): int => count($extension->homeWidgets())))->toBe(['sample' => 1])
        ->and($registry->gather(DonorOSExtension::class, fn (DonorOSExtension $extension): string => $extension->version()))->toBe(['other' => '0.3.0', 'sample' => '2.4.1']);
});

it('sets aside an extension that throws when asked, and still asks the rest', function () {
    Exceptions::fake();
    $problems = new ExtensionProblems;
    $registry = new ExtensionRegistry(config(), $problems);
    $registry->register(new FaultyExtension);
    $registry->register(new SampleExtension);
    config(['donoros.extensions.enabled' => ['faulty', 'sample']]);

    expect($registry->gather(ContributesToHome::class, fn (ContributesToHome $extension): int => count($extension->homeWidgets())))->toBe(['sample' => 1])
        ->and($registry->isEnabled('faulty'))->toBeFalse()
        ->and(slugs($registry->enabled()))->toBe(['sample'])
        ->and(slugs($registry->implementing(ContributesToHome::class)))->toBe(['sample'])
        ->and(slugs($registry->all()))->toBe(['faulty', 'sample'])
        ->and($problems->failures())->toBe(['faulty' => 'RuntimeException: The raffle drum is empty.']);

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'faulty');
});

it('does not count an extension built for another DonorOS as enabled', function () {
    $problems = new ExtensionProblems;
    $registry = new ExtensionRegistry(config(), $problems);
    $registry->register(new SampleExtension);
    config(['donoros.extensions.enabled' => ['sample']]);

    $problems->incompatible('sample', 'It was built for DonorOS 2.0, and this is DonorOS 1.2.0.');

    expect($registry->isEnabled('sample'))->toBeFalse()
        ->and($registry->enabled())->toBe([])
        ->and($registry->missing())->toBe([]);
});

it('refuses a slug that could not prefix a table', function (string $slug) {
    expect(fn () => emptyRegistry()->register(new SampleExtension($slug)))
        ->toThrow(InvalidArgumentException::class, "[{$slug}] does not.");
})->with([
    'capitals' => ['Webhooks'],
    'a leading digit' => ['9lives'],
    'a hyphen' => ['web-hooks'],
    'a space' => ['web hooks'],
    'nothing' => [''],
]);

it('refuses two extensions under one slug', function () {
    $registry = emptyRegistry();
    $registry->register(new SampleExtension('shared'));

    expect(fn () => $registry->register(new OtherExtension('shared')))
        ->toThrow(LogicException::class, 'Two extensions are named [shared]');
});

it('keeps one registry for the application', function () {
    expect(app(ExtensionRegistry::class))->toBe(app(ExtensionRegistry::class));
});

it('reads the slugs to enable from the environment', function (string $value, array $expected) {
    $before = $_ENV['DONOROS_ENABLED_EXTENSIONS'] ?? null;
    $_ENV['DONOROS_ENABLED_EXTENSIONS'] = $value;

    try {
        $config = require config_path('donoros.php');
    } finally {
        if ($before === null) {
            unset($_ENV['DONOROS_ENABLED_EXTENSIONS']);
        } else {
            $_ENV['DONOROS_ENABLED_EXTENSIONS'] = $before;
        }
    }

    expect($config['extensions']['enabled'])->toBe($expected);
})->with([
    'one' => ['webhooks', ['webhooks']],
    'several, with spaces' => [' webhooks , tickets,accounting ', ['webhooks', 'tickets', 'accounting']],
    'stray commas' => [',webhooks,,', ['webhooks']],
    'nothing' => ['', []],
]);

it('registers a disabled extension and runs none of it', function () {
    config(['donoros.extensions.enabled' => []]);

    $this->app->register(SampleExtensionServiceProvider::class);

    expect(app(ExtensionRegistry::class)->find('sample'))->toBeInstanceOf(SampleExtension::class)
        ->and(app(ExtensionRegistry::class)->isEnabled('sample'))->toBeFalse()
        ->and($this->app->bound('sample-extension.registered'))->toBeFalse()
        ->and($this->app->bound('sample-extension.booted'))->toBeFalse();
});

it('registers and boots an enabled extension', function () {
    config(['donoros.extensions.enabled' => ['sample']]);

    $this->app->register(SampleExtensionServiceProvider::class);

    expect(app(ExtensionRegistry::class)->isEnabled('sample'))->toBeTrue()
        ->and($this->app->bound('sample-extension.registered'))->toBeTrue()
        ->and($this->app->bound('sample-extension.booted'))->toBeTrue();
});
