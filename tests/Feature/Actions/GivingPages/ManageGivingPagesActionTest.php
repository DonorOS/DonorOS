<?php

declare(strict_types=1);

use App\Actions\Archiving\ArchiveRecordAction;
use App\Actions\GivingPages\Data\GivingPageData;
use App\Actions\GivingPages\ManageGivingPagesAction;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\GivingPage;

/**
 * A giving page as staff would set it up, with some values changed.
 */
function givingPageData(mixed ...$changes): GivingPageData
{
    return new GivingPageData(...[
        'title' => 'Spring Appeal',
        'slug' => 'spring-appeal',
        ...$changes,
    ]);
}

it('creates a draft page with the standard amounts', function () {
    $page = app(ManageGivingPagesAction::class)->create(givingPageData(title: '  Spring   Appeal ', slug: ' Spring-Appeal ', intro: "  Help us open the doors.\n "));

    expect($page->refresh())
        ->title->toBe('Spring Appeal')
        ->slug->toBe('spring-appeal')
        ->intro->toBe('Help us open the doors.')
        ->fund_id->toBeNull()
        ->preset_amounts->toBe([2_500, 5_000, 10_000, 25_000, 50_000])
        ->allow_recurring->toBeTrue()
        ->allow_fee_coverage->toBeTrue()
        ->is_published->toBeFalse()
        ->is_default->toBeFalse();
});

it('ties a page to a fund and a campaign, with its own amounts in order', function () {
    $fund = Fund::factory()->create();
    $campaign = Campaign::factory()->create();

    $page = app(ManageGivingPagesAction::class)->create(givingPageData(
        fund: $fund,
        campaign: $campaign,
        presetAmounts: [10_000, 1_000, 5_000, 1_000],
        allowRecurring: false,
        allowFeeCoverage: false,
        isPublished: true,
    ));

    expect($page->refresh())
        ->fund_id->toBe($fund->id)
        ->campaign_id->toBe($campaign->id)
        ->preset_amounts->toBe([1_000, 5_000, 10_000])
        ->allow_recurring->toBeFalse()
        ->allow_fee_coverage->toBeFalse()
        ->isOpen()->toBeTrue();
});

it('refuses a page that breaks a rule', function (Closure $changes, string $refusal) {
    GivingPage::factory()->create(['slug' => 'taken']);

    expect(fn () => app(ManageGivingPagesAction::class)->create(givingPageData(...$changes())))
        ->toThrow(InvariantViolationException::class, $refusal);

    $this->assertDatabaseCount('giving_pages', 1);
})->with([
    'no title' => [fn () => ['title' => '  '], 'Give the page a title.'],
    'an address with spaces' => [fn () => ['slug' => 'spring appeal'], 'The address may use lower-case letters, digits, and hyphens'],
    'an address that ends in a hyphen' => [fn () => ['slug' => 'spring-'], 'The address may use lower-case letters, digits, and hyphens'],
    'an address in use' => [fn () => ['slug' => 'taken'], 'Another giving page already uses the address taken.'],
    'an archived fund' => [fn () => ['fund' => Fund::factory()->archived()->create(['name' => 'Old Fund'])], 'Old Fund is archived.'],
    'an archived campaign' => [fn () => ['campaign' => Campaign::factory()->archived()->create(['name' => 'Old Appeal'])], 'Old Appeal is archived.'],
    'no amounts' => [fn () => ['presetAmounts' => []], 'Suggest between one and six amounts.'],
    'seven amounts' => [fn () => ['presetAmounts' => [100, 200, 300, 400, 500, 600, 700]], 'Suggest between one and six amounts.'],
    'an amount under a dollar' => [fn () => ['presetAmounts' => [99]], 'Each suggested amount must be between $1 and $999,999.99.'],
    'an amount that is not a number of cents' => [fn () => ['presetAmounts' => ['25.00']], 'Each suggested amount must be between $1 and $999,999.99.'],
    'a default that is not published' => [fn () => ['isDefault' => true], 'Publish the page before making it the default.'],
]);

it('keeps one default page, taking it from the page that had it', function () {
    $first = GivingPage::factory()->default()->create();

    $second = app(ManageGivingPagesAction::class)->create(givingPageData(isPublished: true, isDefault: true));

    expect($first->refresh()->is_default)->toBeFalse()
        ->and($second->refresh()->is_default)->toBeTrue()
        ->and(GivingPage::query()->where('is_default', true)->count())->toBe(1);
});

it('refuses a second default page at the database', function () {
    GivingPage::factory()->default()->create();

    expectDatabaseToRefuse(fn () => GivingPage::factory()->default()->create());
});

it('changes a page, and lets it keep its own address', function () {
    $page = GivingPage::factory()->create(['title' => 'Spring Appeal', 'slug' => 'spring-appeal']);

    app(ManageGivingPagesAction::class)->update($page, givingPageData(title: 'Spring Appeal 2027', isPublished: true));

    expect($page->refresh())
        ->title->toBe('Spring Appeal 2027')
        ->slug->toBe('spring-appeal');
});

it('archives a page, which stops being the default, and restores it', function () {
    $page = GivingPage::factory()->default()->create();

    app(ArchiveRecordAction::class)->archive($page);

    expect($page->refresh())
        ->isArchived()->toBeTrue()
        ->is_default->toBeFalse()
        ->isOpen()->toBeFalse();

    expect(fn () => app(ManageGivingPagesAction::class)->update($page, givingPageData()))
        ->toThrow(InvariantViolationException::class, 'This giving page is archived. Restore it before changing it.');

    app(ArchiveRecordAction::class)->restore($page);

    expect($page->refresh()->isOpen())->toBeTrue();
});
