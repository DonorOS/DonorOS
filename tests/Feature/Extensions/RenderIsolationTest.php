<?php

declare(strict_types=1);

use App\Contracts\Extensions\Data\GiftSection;
use App\Contracts\Extensions\Data\ProfileSection;
use App\Exceptions\ExtensionFailedException;
use App\Filament\Extensions\ExtensionParts;
use App\Filament\Pages\Home;
use App\Filament\Resources\Constituents\Pages\ViewConstituent;
use App\Filament\Resources\Gifts\Pages\ViewGift;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\User;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\FaultyExtension;
use Tests\Fixtures\Extensions\FaultyGiftSection;
use Tests\Fixtures\Extensions\FaultyHomeWidget;
use Tests\Fixtures\Extensions\FaultyProfileSection;
use Tests\Fixtures\Extensions\SampleExtension;

/*
 * A widget or a profile section is an extension's own code, run while a
 * page of the core is drawn. One that throws is reported, a notice stands
 * in its place, and the rest of the page is drawn.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();

    FaultyHomeWidget::$throwsIn = 'nowhere';
    FaultyProfileSection::$throwsIn = 'nowhere';
    FaultyGiftSection::$throwsIn = 'nowhere';

    app(ExtensionRegistry::class)->register(new SampleExtension);
    app(ExtensionRegistry::class)->register(new FaultyExtension(
        throwsIn: [],
        widgets: [FaultyHomeWidget::class],
        sections: [new ProfileSection('draw', 'Raffle draw', FaultyProfileSection::class)],
        giftSections: [new GiftSection('tickets', 'Raffle tickets', FaultyGiftSection::class)],
    ));
    // Whatever the environment a run has, the notice is the one people see in production.
    config(['donoros.extensions.enabled' => ['sample', 'faulty'], 'app.debug' => false]);

    Exceptions::fake();
    $this->actingAs(User::factory()->create());
});

/**
 * What a part draws on a later request of its own, as the browser asks for
 * it: to load it lazily, to refresh it, or to run one of its actions.
 *
 * @param  string  $drawn  What it drew before, which carries its snapshot.
 */
function partDrawnLater(string $drawn, string $call = '$refresh'): string
{
    preg_match('/wire:snapshot="([^"]*)"/', $drawn, $snapshot);
    preg_match('/x-intersect="([^"]*)"/', $drawn, $placeholder);

    $calls = [['method' => $call, 'params' => [], 'metadata' => []]];

    if (preg_match("/__lazyLoad\('([^']+)'\)/", html_entity_decode($placeholder[1] ?? '', ENT_QUOTES), $lazy) === 1) {
        $calls = [['method' => '__lazyLoad', 'params' => [$lazy[1]], 'metadata' => []]];
    }

    [, $effects] = app('livewire')->update(json_decode(html_entity_decode($snapshot[1], ENT_QUOTES), true), [], $calls);

    return $effects['html'] ?? '';
}

it('draws an extension\'s widget and section when nothing throws', function () {
    $person = Constituent::factory()->create();

    Livewire::test(Home::class)
        ->assertOk()
        ->assertSee('Raffle tickets sold: 7')
        ->assertDontSeeHtml('data-extension-part-failed');

    Livewire::test(ViewConstituent::class, ['record' => $person->id])
        ->assertOk()
        ->assertSeeInOrder(['Raffle draw', "Raffle entries for constituent {$person->id}: 3"])
        ->assertDontSeeHtml('data-extension-part-failed');

    Exceptions::assertNothingReported();
});

it('shows Home with a notice in place of a widget that throws while it is drawn', function (string $where) {
    FaultyHomeWidget::$throwsIn = $where;

    Livewire::test(Home::class)
        ->assertOk()
        ->assertSeeHtml('data-extension-part-failed="faulty"')
        ->assertSee('Raffle Tickets could not show this.')
        ->assertDontSee('Raffle tickets sold')
        ->assertDontSee('The raffle drum is empty')
        // The core's own figures, and another extension's widget.
        ->assertSee('Donor retention')
        ->assertSee('Seats sold this week: 42');

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'faulty');
    Exceptions::assertReportedCount(1);
})->with([
    'in mount()' => ['mount'],
    'in render()' => ['render'],
    'in its template' => ['template'],
]);

it('serves the whole Home page around a widget that throws', function () {
    FaultyHomeWidget::$throwsIn = 'template';

    $this->get('/')
        ->assertOk()
        ->assertSeeInOrder(['Donor retention', 'Raffle Tickets could not show this.', 'Seats sold this week: 42'])
        // The layout is the workspace's own, with nothing of the failed widget left open in it.
        ->assertSee('Quick Gift')
        ->assertSee('</html>', escape: false);
});

it('shows a widget to no one when it cannot say who may see it', function () {
    FaultyHomeWidget::$throwsIn = 'canView';

    Livewire::test(Home::class)
        ->assertOk()
        ->assertDontSee('Raffle tickets sold')
        ->assertDontSeeHtml('data-extension-part-failed')
        ->assertSee('Seats sold this week: 42');

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'faulty');
});

it('shows a profile with a notice in place of a section that throws while it is drawn', function (string $where) {
    FaultyProfileSection::$throwsIn = $where;
    $person = Constituent::factory()->create();

    Livewire::test(ViewConstituent::class, ['record' => $person->id])
        ->assertOk()
        // The section keeps its card and heading, and the notice is inside it.
        ->assertSeeHtml('data-extension-section="faulty-draw"')
        ->assertSeeInOrder(['Raffle draw', 'Raffle Tickets could not show this.'])
        ->assertDontSee('Raffle entries for constituent')
        // Another extension's sections, and the core's own.
        ->assertSee("Sample section for constituent {$person->id}")
        ->assertSee('Receipts and statements');

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'faulty');
    Exceptions::assertReportedCount(1);
})->with([
    'in mount()' => ['mount'],
    'in render()' => ['render'],
    'in its template' => ['template'],
]);

it('shows a gift with a notice in place of a section that throws while it is drawn', function (string $where) {
    FaultyGiftSection::$throwsIn = $where;
    $gift = Gift::factory()->create();

    Livewire::test(ViewGift::class, ['record' => $gift->id])
        ->assertOk()
        ->assertSeeHtml('data-extension-section="faulty-tickets"')
        ->assertSeeInOrder(['Raffle tickets', 'Raffle Tickets could not show this.'])
        ->assertDontSee('Raffle tickets for gift')
        // Another extension's section, and the gift itself.
        ->assertSee("Sample section for gift {$gift->id}")
        ->assertSee($gift->donor->display_name);

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'faulty');
    Exceptions::assertReportedCount(1);

    expect(app(ExtensionRegistry::class)->isEnabled('faulty'))->toBeTrue();
})->with([
    'in mount()' => ['mount'],
    'in render()' => ['render'],
    'in its template' => ['template'],
]);

it('shows a gift without the actions of an extension that cannot say what they are', function () {
    app(ExtensionRegistry::class)->register(new FaultyExtension(throwsIn: ['giftActions']));
    $gift = Gift::factory()->create();

    Livewire::test(ViewGift::class, ['record' => $gift->id])
        ->assertOk()
        ->assertSee($gift->donor->display_name)
        ->assertActionVisible('ext_sample_seat');

    expect(app(ExtensionRegistry::class)->isEnabled('faulty'))->toBeFalse();
});

it('stands the notice in for a widget that throws when it loads lazily', function (string $where) {
    $placeholder = app(ExtensionParts::class)->draw('faulty', FaultyHomeWidget::class, ['lazy' => true], 'raffle')->toHtml();

    expect($placeholder)->toContain('__lazyLoad')->not->toContain('Raffle tickets sold');

    FaultyHomeWidget::$throwsIn = $where;

    expect(partDrawnLater($placeholder))
        ->toContain('data-extension-part-failed="faulty"')
        ->toContain('Raffle Tickets could not show this.')
        ->not->toContain('Raffle tickets sold');

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'faulty');
})->with([
    'in mount()' => ['mount'],
    'in render()' => ['render'],
    'in its template' => ['template'],
]);

it('loads a lazy widget that throws nowhere', function () {
    $placeholder = app(ExtensionParts::class)->draw('faulty', FaultyHomeWidget::class, ['lazy' => true], 'raffle')->toHtml();

    expect(partDrawnLater($placeholder))->toContain('Raffle tickets sold: 7');

    Exceptions::assertNothingReported();
});

it('stands the notice in for a part that drew once and throws when it refreshes', function (string $where) {
    $drawn = app(ExtensionParts::class)->draw('faulty', FaultyHomeWidget::class, [], 'raffle')->toHtml();

    expect($drawn)->toContain('Raffle tickets sold: 7');

    FaultyHomeWidget::$throwsIn = $where;

    expect(partDrawnLater($drawn))
        ->toContain('Raffle Tickets could not show this.')
        ->not->toContain('Raffle tickets sold');

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->slug === 'faulty');
})->with([
    'in render()' => ['render'],
    'in its template' => ['template'],
]);

it('lets an action that throws in a part fail as any other does', function () {
    $drawn = app(ExtensionParts::class)->draw('faulty', FaultyHomeWidget::class, [], 'raffle')->toHtml();

    FaultyHomeWidget::$throwsIn = 'action';

    expect(fn () => partDrawnLater($drawn, call: 'drawWinner'))->toThrow(RuntimeException::class, 'The raffle drum is empty.');

    Exceptions::assertNothingReported();
});

it('leaves a component alone where the extension draws it itself', function (string $where) {
    // The same class has been drawn as a part of Home in this request.
    app(ExtensionParts::class)->draw('faulty', FaultyHomeWidget::class, [], 'raffle');

    FaultyHomeWidget::$throwsIn = $where;

    expect(fn () => Livewire::test(FaultyHomeWidget::class))->toThrow(Exception::class, 'The raffle drum is empty.');

    Exceptions::assertNotReported(ExtensionFailedException::class);
})->with([
    'in mount()' => ['mount'],
    'in render()' => ['render'],
    'in its template' => ['template'],
]);

it('says what went wrong in the notice only where the application is being debugged', function () {
    FaultyHomeWidget::$throwsIn = 'mount';
    FaultyProfileSection::$throwsIn = 'mount';
    config(['app.debug' => true]);

    Livewire::test(Home::class)
        ->assertOk()
        ->assertSee('Raffle Tickets could not show this.')
        ->assertSee('RuntimeException: The raffle drum is empty.');

    // Each notice gives its own part's reason, not the extension's first.
    $section = app(ExtensionParts::class)->draw('faulty', FaultyProfileSection::class, ['constituentId' => 1], 'entries')->toHtml();

    expect($section)->toContain('RuntimeException: The entry list is locked.')->not->toContain('The raffle drum is empty.');
});

it('keeps an extension\'s sections in place when the profile itself is updated', function () {
    FaultyProfileSection::$throwsIn = 'template';
    $person = Constituent::factory()->create();

    $profile = Livewire::test(ViewConstituent::class, ['record' => $person->id])
        ->assertSee('Raffle Tickets could not show this.');

    // Long enough that a second failure would be reported.
    $this->travel(2)->minutes();

    $profile->call('$refresh')
        ->assertOk()
        ->assertSeeHtml('data-extension-section="faulty-draw"')
        ->assertSeeHtml('data-extension-section="sample-attendance"');

    // A section already on the page is left to the browser, and is not mounted again.
    Exceptions::assertReportedCount(1);
});

it('keeps the extension enabled when one of its parts cannot be drawn', function () {
    FaultyHomeWidget::$throwsIn = 'mount';

    Livewire::test(Home::class)->assertSee('Raffle Tickets could not show this.');

    expect(app(ExtensionRegistry::class)->isEnabled('faulty'))->toBeTrue()
        ->and(app(ExtensionProblems::class)->failures())->toBe([]);

    Exceptions::assertReported(fn (ExtensionFailedException $exception): bool => $exception->getMessage() === 'The extension [faulty] could not draw what it adds to a page: The raffle drum is empty.');
});

it('reports a part that keeps failing once a minute, not once a page', function () {
    FaultyHomeWidget::$throwsIn = 'template';

    // As pages are served: a Livewire test reports without the handler's limits.
    $this->get('/')->assertOk()->assertSee('Raffle Tickets could not show this.');
    $this->get('/')->assertOk()->assertSee('Raffle Tickets could not show this.');

    Exceptions::assertReportedCount(1);

    $this->travel(61)->seconds();

    $this->get('/')->assertOk()->assertSee('Raffle Tickets could not show this.');

    Exceptions::assertReportedCount(2);
});
