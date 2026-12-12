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
