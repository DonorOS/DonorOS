<?php

declare(strict_types=1);

use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\PledgeStatus;
use App\Enums\ReversalReason;
use App\Models\Constituent;
use App\Models\OrganizationSetting;
use App\Models\Pledge;
use App\Models\Receipt;
use App\Models\RecurringPlan;
use App\Services\Views\OperationalViewService;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('lists as LYBUNT the donors who gave last fiscal year and not this one', function () {
    $lapsed = Constituent::factory()->create();
    $renewed = Constituent::factory()->create();
    $newThisYear = Constituent::factory()->create();
    $longLapsed = Constituent::factory()->create();

    recordGift($lapsed, 12_500, giftDate: '2025-06-01');
    recordGift($renewed, 5_000, giftDate: '2025-06-01');
    recordGift($renewed, 5_000, giftDate: '2026-06-01');
    recordGift($newThisYear, 5_000, giftDate: '2026-06-01');
    recordGift($longLapsed, 5_000, giftDate: '2024-06-01');

    $view = app(OperationalViewService::class)->lybunt()->get();

    expect($view->modelKeys())->toBe([$lapsed->id])
        ->and((int) $view->sole()->getAttribute('period_cents'))->toBe(12_500)
        ->and((int) $view->sole()->getAttribute('lifetime_cents'))->toBe(12_500)
        ->and(substr((string) $view->sole()->getAttribute('last_gift_on'), 0, 10))->toBe('2025-06-01');
});

it('follows the fiscal year, not the calendar year', function () {
    OrganizationSetting::factory()->fiscalYearStartingIn(7)->create();
    $lapsed = Constituent::factory()->create();
    $renewed = Constituent::factory()->create();

    recordGift($lapsed, 5_000, giftDate: '2026-03-01');
    recordGift($renewed, 5_000, giftDate: '2026-03-01');
    recordGift($renewed, 5_000, giftDate: '2026-08-01');

    expect(app(OperationalViewService::class)->lybunt()->get()->modelKeys())->toBe([$lapsed->id]);
});

it('lists LYBUNT donors with a statement that is no larger for more of them', function () {
    $lapse = fn (int $donors) => Constituent::factory()->count($donors)->create()
        ->each(fn (Constituent $donor) => recordGift($donor, 5_000, giftDate: '2025-06-01'));

    // The parameters bound by the statement that reads the view.
    $bound = function (): int {
        DB::enableQueryLog();
        app(OperationalViewService::class)->lybunt()->get();
        $statements = collect(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return count($statements->sole(fn (array $statement): bool => str_contains($statement['query'], 'previous'))['bindings']);
    };

    $lapse(3);
    $forThree = $bound();
    $lapse(27);

    // One parameter for each lapsed donor would pass what PostgreSQL accepts in a statement at 65,535 donors.
    expect(app(OperationalViewService::class)->lybunt()->count())->toBe(30)
        ->and($bound())->toBe($forThree);
});

it('counts the LYBUNT view without loading it', function () {
    $lapsed = Constituent::factory()->count(2)->create();
    $archived = Constituent::factory()->archived()->create();
    $renewed = Constituent::factory()->create();
    $lapsed->each(fn (Constituent $donor) => recordGift($donor, 5_000, giftDate: '2025-06-01'));
    recordGift($archived, 5_000, giftDate: '2025-06-01');
    recordGift($renewed, 5_000, giftDate: '2025-06-01');
    recordGift($renewed, 5_000, giftDate: '2026-06-01');

    $views = app(OperationalViewService::class);

    expect($views->lybuntCount())->toBe(2)
        ->and($views->lybuntCount())->toBe($views->lybunt()->count());
});

it('leaves archived constituents out of the donor views', function () {
    $archived = Constituent::factory()->archived()->create();
    recordGift($archived, 500_000, giftDate: '2025-06-01');

    $views = app(OperationalViewService::class);

    expect($views->lybunt()->count())->toBe(0)
        ->and($views->activeDonors()->count())->toBe(0)
        ->and($views->majorDonors()->count())->toBe(0);
});

it('lists as active the donors who gave since the start of last fiscal year', function () {
    $recent = Constituent::factory()->create();
    $lastYear = Constituent::factory()->create();
    $older = Constituent::factory()->create();
    $refunded = Constituent::factory()->create();

    recordGift($recent, 2_500, giftDate: '2026-11-01');
    recordGift($lastYear, 2_500, giftDate: '2025-01-01');
    recordGift($older, 2_500, giftDate: '2024-12-31');
    app(ReverseGiftAction::class)->handle(recordGift($refunded, 2_500, giftDate: '2026-11-01'), ReversalReason::Refund, reversedOn: '2026-11-05');

    expect(app(OperationalViewService::class)->activeDonors()->orderBy('constituents.id')->get()->modelKeys())
        ->toBe([$recent->id, $lastYear->id]);
});

it('lists as major donors those who gave the threshold in the last twelve months', function () {
    $major = Constituent::factory()->create();
    $justShort = Constituent::factory()->create();
    $tooLongAgo = Constituent::factory()->create();

    recordGift($major, 60_000, giftDate: '2026-01-15');
    recordGift($major, 40_000, giftDate: '2026-10-01');
    recordGift($justShort, 99_999, giftDate: '2026-10-01');
    recordGift($tooLongAgo, 500_000, giftDate: '2025-12-12');

    $view = app(OperationalViewService::class)->majorDonors()->get();

    expect($view->modelKeys())->toBe([$major->id])
        ->and((int) $view->sole()->getAttribute('period_cents'))->toBe(100_000);
});

it('lists the recurring plans whose last charge failed', function () {
    $failed = RecurringPlan::factory()->failed()->create();
    $pastDue = RecurringPlan::factory()->pastDue()->create();
    RecurringPlan::factory()->create();
    RecurringPlan::factory()->canceled()->create();

    expect(app(OperationalViewService::class)->troubledRecurringPlans()->orderBy('id')->get()->modelKeys())
        ->toBe([$failed->id, $pastDue->id]);
});

it('lists standing gifts that no receipt in force acknowledges', function () {
    $donor = Constituent::factory()->create();

    $unacknowledged = recordGift($donor, 5_000);
    $voided = recordGift($donor, 6_000);
    $partlyReversed = recordGift($donor, 7_000);
    acknowledge(recordGift($donor, 8_000));
    Receipt::factory()->voided()->create(['constituent_id' => $donor->id])->gifts()->attach($voided);
    app(ReverseGiftAction::class)->handle($partlyReversed, ReversalReason::Refund, amountCents: 2_000);
    app(ReverseGiftAction::class)->handle(recordGift($donor, 9_000), ReversalReason::Refund);
    recordGift($donor, 10_000, asDraft: true);

    expect(app(OperationalViewService::class)->unacknowledgedGifts()->orderBy('gifts.id')->get()->modelKeys())
        ->toBe([$unacknowledged->id, $voided->id, $partlyReversed->id]);
});

it('lists the pledges that are still being paid', function () {
    $open = Pledge::factory()->create();
    Pledge::factory()->status(PledgeStatus::Fulfilled)->create();
    Pledge::factory()->status(PledgeStatus::Canceled)->create();
    Pledge::factory()->status(PledgeStatus::WrittenOff)->create();

    expect(app(OperationalViewService::class)->openPledges()->get()->modelKeys())->toBe([$open->id]);
});

/**
 * The ids the first-time donor view lists, in order.
 *
 * @return list<int>
 */
function firstTimeDonors(): array
{
    return app(OperationalViewService::class)->firstTimeDonorsNotReceipted()->orderBy('constituents.id')->pluck('constituents.id')->all();
}

it('lists as first-time donors those whose first gift came in the last twelve months and is on no receipt', function () {
    $new = Constituent::factory()->create();
    $gaveTwice = Constituent::factory()->create();
    $receipted = Constituent::factory()->create();
    $longTime = Constituent::factory()->create();
    $firstGiftLongAgo = Constituent::factory()->create();
    $archived = Constituent::factory()->archived()->create();
    $draftOnly = Constituent::factory()->create();
    recordGift($new, 5_000, giftDate: '2026-10-01');
    recordGift($gaveTwice, 2_500, giftDate: '2026-09-01');
    recordGift($gaveTwice, 2_500, giftDate: '2026-10-01');
    acknowledge(recordGift($receipted, 5_000, giftDate: '2026-10-01'));
    acknowledge(recordGift($longTime, 5_000, giftDate: '2023-10-01'));
    recordGift($longTime, 5_000, giftDate: '2026-10-01');
    recordGift($firstGiftLongAgo, 5_000, giftDate: '2024-10-01');
    recordGift($firstGiftLongAgo, 5_000, giftDate: '2026-10-01');
    recordGift($archived, 5_000, giftDate: '2026-10-01');
    recordGift($draftOnly, 5_000, giftDate: '2026-10-01', asDraft: true);

    $view = app(OperationalViewService::class)->firstTimeDonorsNotReceipted()->orderBy('constituents.id')->get();

    expect($view->modelKeys())->toBe([$new->id, $gaveTwice->id])
        ->and(substr((string) $view[1]->getAttribute('first_gift_on'), 0, 10))->toBe('2026-09-01')
        ->and((int) $view[1]->getAttribute('period_cents'))->toBe(5_000)
        ->and(substr((string) $view[1]->getAttribute('last_gift_on'), 0, 10))->toBe('2026-10-01')
        ->and(app(OperationalViewService::class)->firstTimeDonorsNotReceipted()->count())->toBe(2);
});

it('takes the next gift that stands as the first when the first was reversed in full', function () {
    $bounced = Constituent::factory()->create();
    $bouncedThenReceipted = Constituent::factory()->create();
    $partlyRefunded = Constituent::factory()->create();
    $onlyGiftReversed = Constituent::factory()->create();
    app(ReverseGiftAction::class)->handle(recordGift($bounced, 5_000, giftDate: '2023-09-01'), ReversalReason::Refund);
    recordGift($bounced, 5_000, giftDate: '2026-10-01');
    app(ReverseGiftAction::class)->handle(recordGift($bouncedThenReceipted, 5_000, giftDate: '2026-09-01'), ReversalReason::Refund);
    acknowledge(recordGift($bouncedThenReceipted, 5_000, giftDate: '2026-10-01'));
    app(ReverseGiftAction::class)->handle(recordGift($partlyRefunded, 5_000, giftDate: '2026-09-01'), ReversalReason::Refund, amountCents: 2_000);
    app(ReverseGiftAction::class)->handle(recordGift($onlyGiftReversed, 5_000, giftDate: '2026-09-01'), ReversalReason::Refund);

    $view = app(OperationalViewService::class)->firstTimeDonorsNotReceipted()->orderBy('constituents.id')->get();

    expect($view->modelKeys())->toBe([$bounced->id, $partlyRefunded->id])
        ->and(substr((string) $view[0]->getAttribute('first_gift_on'), 0, 10))->toBe('2026-10-01');
});

it('follows the receipt in force: a voided receipt lists the donor again, and a gift acknowledged elsewhere never does', function () {
    $voided = Constituent::factory()->create();
    $acknowledgedElsewhere = Constituent::factory()->create();
    Receipt::factory()->voided()->create(['constituent_id' => $voided->id])->gifts()->attach(recordGift($voided, 5_000, giftDate: '2026-10-01'));
    recordGift($acknowledgedElsewhere, 5_000, giftDate: '2026-10-01', acknowledgedElsewhere: true);

    expect(firstTimeDonors())->toBe([$voided->id]);

    acknowledge($voided->gifts()->sole());

    expect(firstTimeDonors())->toBe([]);
});

it('takes the gift entered first when two were given on one day', function () {
    $firstReceipted = Constituent::factory()->create();
    $secondReceipted = Constituent::factory()->create();
    acknowledge(recordGift($firstReceipted, 5_000, giftDate: '2026-10-01'));
    recordGift($firstReceipted, 5_000, giftDate: '2026-10-01');
    recordGift($secondReceipted, 5_000, giftDate: '2026-10-01');
    acknowledge(recordGift($secondReceipted, 5_000, giftDate: '2026-10-01'));

    expect(firstTimeDonors())->toBe([$secondReceipted->id]);
});

it('counts a first gift as recent for twelve months to the day', function () {
    $within = Constituent::factory()->create();
    $before = Constituent::factory()->create();
    recordGift($within, 5_000, giftDate: '2025-12-13');
    recordGift($before, 5_000, giftDate: '2025-12-12');

    expect(firstTimeDonors())->toBe([$within->id]);
});

it('lists once each donor whose recurring gifts need attention', function () {
    $twoPlans = Constituent::factory()->create();
    $onePlan = Constituent::factory()->create();
    RecurringPlan::factory()->failed()->create(['constituent_id' => $twoPlans->id]);
    RecurringPlan::factory()->pastDue()->create(['constituent_id' => $twoPlans->id]);
    RecurringPlan::factory()->pastDue()->create(['constituent_id' => $onePlan->id]);
    RecurringPlan::factory()->create();
    RecurringPlan::factory()->canceled()->create();
    recordGift($onePlan, 2_500, giftDate: '2026-11-01');

    $donors = app(OperationalViewService::class)->donorsOfTroubledRecurringPlans()->orderBy('constituents.id')->get();

    expect($donors->modelKeys())->toBe([$twoPlans->id, $onePlan->id])
        ->and((int) $donors[1]->getAttribute('period_cents'))->toBe(2_500);
});
