<?php

declare(strict_types=1);

use App\Exceptions\ExtensionFailedException;
use App\Filament\Pages\Extensions;
use App\Filament\Pages\Home;
use App\Filament\Resources\Constituents\Pages\ViewConstituent;
use App\Models\Constituent;
use App\Models\User;
use App\Services\Extensions\ExtensionDiscovery;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\ExtensionOnDisk;
use Tests\Fixtures\Extensions\FaultyExtension;
use Tests\Fixtures\Extensions\FaultyExtensionServiceProvider;
use Tests\Fixtures\Extensions\SampleExtension;

/*
 * An extension is code the core did not write. One that throws is
 * reported and set aside, and the workspace carries on without it.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
});

it('sets aside an extension that throws while it starts', function (string $stage, bool $registered) {
    Exceptions::fake();
    config(['donoros.extensions.enabled' => ['faulty']]);

    app()->register(new FaultyExtensionServiceProvider(app(), $stage));

    expect(app(ExtensionRegistry::class)->find('faulty'))->toBeInstanceOf(FaultyExtension::class)
        ->and(app(ExtensionRegistry::class)->isEnabled('faulty'))->toBeFalse()
        ->and(app(ExtensionRegistry::class)->enabled())->toBe([])
        ->and(app(ExtensionProblems::class)->failures())->toBe(['faulty' => 'RuntimeException: The raffle drum is empty.'])
        ->and(app()->bound('faulty.registered'))->toBe($registered)
        ->and(app()->bound('faulty.booted'))->toBeFalse();

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'faulty'
        && $exception->getPrevious() instanceof RuntimeException
        && $exception->context() === ['extension' => 'faulty']);
    Exceptions::assertReportedCount(1);
})->with([
    'while it is registered' => ['registerExtension', false],
    'while its migrations are found' => ['migrations', true],
    'while it is booted' => ['bootExtension', true],
]);

it('still loads the migrations of an extension that could not be registered', function () {
    Exceptions::fake();
    $root = ExtensionOnDisk::root();
    ExtensionOnDisk::named('lost_and_found', ['register' => "throw new \\RuntimeException('The shelf is full.');"], $root);
    config(['donoros.extensions.path' => $root, 'donoros.extensions.enabled' => ['lost_and_found']]);

    app(ExtensionDiscovery::class)->load(app());

    expect(app(ExtensionProblems::class)->failures())->toBe(['lost_and_found' => 'RuntimeException: The shelf is full.'])
        ->and(app(ExtensionRegistry::class)->isEnabled('lost_and_found'))->toBeFalse()
        ->and(app()->bound('lost_and_found.booted'))->toBeFalse()
        ->and(app('migrator')->paths())->toContain($root.'/lost_and_found/src/../database/migrations');

    ExtensionOnDisk::remove();
});

it('reports a failing extension once a minute, however often it fails', function () {
    Exceptions::fake();

    report(new ExtensionFailedException('raffle', new RuntimeException('The raffle drum is empty.')));
    report(new ExtensionFailedException('raffle', new RuntimeException('The raffle drum is empty.')));
    report(new ExtensionFailedException('tombola', new RuntimeException('No tickets were sold.')));

    Exceptions::assertReportedCount(2);

    $this->travel(61)->seconds();
    report(new ExtensionFailedException('raffle', new RuntimeException('The raffle drum is empty.')));

    Exceptions::assertReportedCount(3);
});

it('reports an extension that fails as the application starts once a minute, not once a start', function () {
    $root = ExtensionOnDisk::root();
    $kept = ExtensionOnDisk::root();
    ExtensionOnDisk::named('safety_curtain', ['register' => "throw new \\RuntimeException('The curtain is down.');"], $root);

    // Each request and each command starts the application again. What they share is the cache and the log.
    $bootstrap = base_path('bootstrap/app.php');
    $start = function () use ($bootstrap, $root, $kept): void {
        $application = require $bootstrap;
        $application->afterBootstrapping(LoadConfiguration::class, fn (Application $application) => $application->make('config')->set([
            'donoros.extensions.path' => $root,
            'donoros.extensions.enabled' => ['safety_curtain'],
            'cache.default' => 'file',
            'cache.stores.file.path' => $kept.'/cache',
            'logging.default' => 'single',
            'logging.channels.single.path' => $kept.'/application.log',
        ]));
        $application->make(Kernel::class)->bootstrap();

        expect($application->make(ExtensionProblems::class)->failures())->toBe(['safety_curtain' => 'RuntimeException: The curtain is down.']);
    };
    $reports = fn (): int => substr_count(File::get($kept.'/application.log'), '.ERROR: The extension [safety_curtain] was set aside');

    try {
        $start();
        $start();
        $start();

        expect($reports())->toBe(1);

        $this->travel(61)->seconds();
        $start();

        expect($reports())->toBe(2);
    } finally {
        Container::setInstance($this->app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        Model::setConnectionResolver($this->app->make('db'));
        Model::setEventDispatcher($this->app->make('events'));
        ExtensionOnDisk::remove();
    }
});

it('leaves out an extension that cannot say what it is', function () {
    Exceptions::fake();
    config(['donoros.extensions.enabled' => ['faulty']]);

    app()->register(new FaultyExtensionServiceProvider(app(), 'makeExtension'));

    expect(app(ExtensionRegistry::class)->find('faulty'))->toBeNull()
        ->and(app(ExtensionProblems::class)->unloaded())->toBe([FaultyExtensionServiceProvider::class => 'RuntimeException: The raffle drum is empty.'])
        ->and(app()->bound('faulty.registered'))->toBeFalse()
        ->and(app()->bound('faulty.booted'))->toBeFalse();

    Exceptions::assertReported(ExtensionFailedException::class);
});

it('asks nothing of an extension that is not enabled, so it cannot fail', function () {
    Exceptions::fake();
    config(['donoros.extensions.enabled' => []]);

    app()->register(new FaultyExtensionServiceProvider(app(), 'registerExtension'));

    expect(app(ExtensionRegistry::class)->find('faulty'))->toBeInstanceOf(FaultyExtension::class)
        ->and(app(ExtensionProblems::class)->failures())->toBe([]);

    Exceptions::assertNothingReported();
});

it('starts an extension that throws nowhere', function () {
    config(['donoros.extensions.enabled' => ['faulty']]);

    app()->register(new FaultyExtensionServiceProvider(app()));

    expect(app(ExtensionRegistry::class)->isEnabled('faulty'))->toBeTrue()
        ->and(app()->bound('faulty.registered'))->toBeTrue()
        ->and(app()->bound('faulty.booted'))->toBeTrue();
});

it('shows Home without an extension whose widgets cannot be had, and with the others\'', function () {
    Exceptions::fake();
    app(ExtensionRegistry::class)->register(new FaultyExtension);
    app(ExtensionRegistry::class)->register(new SampleExtension);
    config(['donoros.extensions.enabled' => ['faulty', 'sample']]);
    $this->actingAs(User::factory()->create());

    Livewire::test(Home::class)->assertOk()->assertSee('Seats sold this week: 42');
    Livewire::test(Home::class)->assertOk()->assertSee('Seats sold this week: 42');

    expect(app(ExtensionRegistry::class)->isEnabled('faulty'))->toBeFalse()
        ->and(app(ExtensionRegistry::class)->isEnabled('sample'))->toBeTrue();

    // Once it is set aside it is not asked again, so it is reported once.
    Exceptions::assertReportedCount(1);
});

it('shows a profile without an extension that throws, and with the others\' sections and actions', function (string $hook) {
    Exceptions::fake();
    app(ExtensionRegistry::class)->register(new FaultyExtension([$hook]));
    app(ExtensionRegistry::class)->register(new SampleExtension);
    config(['donoros.extensions.enabled' => ['faulty', 'sample']]);
    $person = Constituent::factory()->create();
    $this->actingAs(User::factory()->create());

    Livewire::test(ViewConstituent::class, ['record' => $person->id])
        ->assertOk()
        ->assertSee('Attendance')
        ->assertActionVisible('ext_sample_check_in');

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'faulty');
})->with(['profileSections', 'profileActions']);

it('seeds the demo nonprofit without an extension that cannot make its sample data', function () {
    Exceptions::fake();
    app(ExtensionRegistry::class)->register(new FaultyExtension(['seedDemoData']));
    config(['donoros.extensions.enabled' => ['faulty', 'webhooks']]);

    seedDemoNonprofit();

    expect(Constituent::query()->count())->toBeGreaterThan(100)
        ->and(app(ExtensionProblems::class)->failures())->toBe(['faulty' => 'RuntimeException: The raffle drum is empty.'])
        ->and(app(ExtensionRegistry::class)->isEnabled('webhooks'))->toBeTrue();

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'faulty');
});

it('names the extension in Settings, with what went wrong', function () {
    Exceptions::fake();
    app(ExtensionRegistry::class)->register(new FaultyExtension);
    app(ExtensionRegistry::class)->register(new SampleExtension);
    config(['donoros.extensions.enabled' => ['faulty', 'sample']]);
    $this->actingAs(User::factory()->create());

    Livewire::test(Extensions::class)
        ->assertOk()
        ->assertSeeInOrder([
            'Raffle Tickets',
            'Could not start',
            'It was set aside, and the rest of DonorOS carries on without it.',
            'RuntimeException: The raffle drum is empty.',
            'Sample Extension',
            'Active',
            'Configure',
        ])
        ->assertDontSee('Not compatible');
});
