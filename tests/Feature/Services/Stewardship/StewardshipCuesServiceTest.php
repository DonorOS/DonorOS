<?php

declare(strict_types=1);

use App\Enums\PaymentMethod;
use App\Enums\RecurringPlanStatus;
use App\Enums\StewardshipCueType;
use App\Models\Constituent;
use App\Models\RecurringPlan;
use App\Services\Stewardship\Data\StewardshipCue;
use App\Services\Stewardship\StewardshipCuesService;
use Illuminate\Support\Facades\DB;

/*
 * The cues beside the stewardship queue: who is worth getting in touch
 * with now, counted from the pinned views.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

/**
 * Two first-time donors, one lapsed donor, three recurring gifts of two
 * donors that need attention, and two recurring gifts of one donor that are
 * paid by a card about to expire.
 */
function donorsWorthALook(): void
{
    recordGift(Constituent::factory()->create(), 5_000, giftDate: '2026-10-01');
    recordGift(Constituent::factory()->create(), 5_000, giftDate: '2026-11-01');
    acknowledge(recordGift(Constituent::factory()->create(), 5_000, giftDate: '2025-06-01'));

    $twoPlans = Constituent::factory()->create();
    RecurringPlan::factory()->failed()->create(['constituent_id' => $twoPlans->id]);
    RecurringPlan::factory()->pastDue()->create(['constituent_id' => $twoPlans->id]);
    RecurringPlan::factory()->pastDue()->create();

    $twoCards = Constituent::factory()->create();
    RecurringPlan::factory()->cardExpires('2026-12-31')->create(['constituent_id' => $twoCards->id]);
    RecurringPlan::factory()->cardExpires('2027-01-31')->create(['constituent_id' => $twoCards->id]);
    RecurringPlan::factory()->cardExpires('2029-06-30')->create();
}

it('counts each cue from the pinned view behind it', function () {
    donorsWorthALook();

    $cues = app(StewardshipCuesService::class)->cues();

    expect(array_map(fn (StewardshipCue $cue): array => [$cue->key, $cue->count, $cue->sentence], $cues))->toBe([
        ['first-time-donors', 2, '2 first-time donors from the last twelve months are not yet receipted'],
        ['lapsed-donors', 1, '1 donor gave last fiscal year and has not yet given this year'],
        ['recurring-attention', 3, '3 recurring gifts failed or are past due'],
        ['expiring-cards', 2, '2 recurring gifts are paid by cards that have expired or expire within 60 days'],
    ]);
});

it('leaves out of what is waiting a cue that concerns no one', function () {
    $cues = app(StewardshipCuesService::class);

    expect($cues->waiting())->toBe([])
        ->and(array_column($cues->cues(), 'count'))->toBe([0, 0, 0, 0]);

    RecurringPlan::factory()->failed()->create();

    expect(array_column($cues->waiting(), 'key'))->toBe(['recurring-attention']);
});

it('finds a cue by its key, and nothing for a key it does not know', function () {
    donorsWorthALook();
    $cues = app(StewardshipCuesService::class);

    expect($cues->find('lapsed-donors')?->count)->toBe(1)
        ->and($cues->find('lapsed-donors')?->label)->toBe('Gave last year, not yet this year')
        ->and($cues->find('thanked'))->toBeNull();
});

it('lists the donors behind each cue, each of them once', function () {
    donorsWorthALook();
    $cues = app(StewardshipCuesService::class);

    expect($cues->donors(StewardshipCueType::FirstTimeDonors)->count())->toBe(2)
        ->and($cues->donors(StewardshipCueType::LapsedDonors)->count())->toBe(1)
        ->and($cues->donors(StewardshipCueType::RecurringAttention)->count())->toBe(2)
        ->and($cues->donors(StewardshipCueType::ExpiringCards)->count())->toBe(1)
        ->and($cues->donors(StewardshipCueType::ExpiringCards)->sole()->getAttribute('expiring_cards_count'))->toBe(2)
        ->and($cues->donors(StewardshipCueType::LapsedDonors)->sole()->getAttribute('period_cents'))->toEqual(5_000);
});

it('words a cue for one and for many', function (StewardshipCueType $type, string $one, string $many) {
    expect($type->sentence(1))->toBe($one)
        ->and($type->sentence(1_250))->toBe($many);
})->with([
    [StewardshipCueType::FirstTimeDonors, '1 first-time donor from the last twelve months is not yet receipted', '1,250 first-time donors from the last twelve months are not yet receipted'],
    [StewardshipCueType::LapsedDonors, '1 donor gave last fiscal year and has not yet given this year', '1,250 donors gave last fiscal year and have not yet given this year'],
    [StewardshipCueType::RecurringAttention, '1 recurring gift failed or is past due', '1,250 recurring gifts failed or are past due'],
    [
        StewardshipCueType::ExpiringCards,
        '1 recurring gift is paid by a card that has expired or expires within 60 days',
        '1,250 recurring gifts are paid by cards that have expired or expire within 60 days',
    ],
]);

it('lists a recurring gift for its card while it is active, paid by card, and within sixty days of the card\'s last day', function (string $today, Closure $plan, int $listed) {
    $this->travelTo($today);
    $plan();

    expect(app(StewardshipCuesService::class)->find('expiring-cards')?->count)->toBe($listed);
})->with([
    'a card that expires this month' => ['2026-12-12 10:00:00', fn () => RecurringPlan::factory()->cardExpires('2026-12-31')->create(), 1],
    'a card that has expired' => ['2026-12-12 10:00:00', fn () => RecurringPlan::factory()->cardExpires('2026-11-30')->create(), 1],
    'a card whose last day is sixty days away' => ['2026-12-02 10:00:00', fn () => RecurringPlan::factory()->cardExpires('2027-01-31')->create(), 1],
    'a card whose last day is sixty-one days away' => ['2026-12-01 23:00:00', fn () => RecurringPlan::factory()->cardExpires('2027-01-31')->create(), 0],
    'a card with years left' => ['2026-12-12 10:00:00', fn () => RecurringPlan::factory()->cardExpires('2029-06-30')->create(), 0],
    'a card whose month the gateway has not given' => ['2026-12-12 10:00:00', fn () => RecurringPlan::factory()->create(), 0],
    'a gift paid from a bank account' => ['2026-12-12 10:00:00', fn () => RecurringPlan::factory()->create(['payment_method' => PaymentMethod::Ach]), 0],
    'a gift whose charge has failed, which the queue already lists' => ['2026-12-12 10:00:00', fn () => RecurringPlan::factory()->cardExpires('2026-12-31')->pastDue()->create(), 0],
    'a gift whose payment failed' => ['2026-12-12 10:00:00', fn () => RecurringPlan::factory()->cardExpires('2026-12-31')->failed()->create(), 0],
    'a gift that is paused' => ['2026-12-12 10:00:00', fn () => RecurringPlan::factory()->cardExpires('2026-12-31')->create(['status' => RecurringPlanStatus::Paused]), 0],
    'a gift that was canceled' => ['2026-12-12 10:00:00', fn () => RecurringPlan::factory()->cardExpires('2026-12-31')->canceled()->create(), 0],
]);

it('says of the expiring cards cue that the gateway reported the card, and what takes a gift off it', function () {
    expect(StewardshipCueType::ExpiringCards->getLabel())->toBe('Recurring gifts with a card that is expiring')
        ->and(StewardshipCueType::ExpiringCards->explanation())
        ->toContain('as the payment gateway last reported it')
        ->toContain('A newer card takes it off this list once the gateway reports it')
        ->toContain('A charge that fails moves it to the recurring gifts that failed.');
});

it('says of the first-time donor cue which gifts it covers, and that a receipt clears it and a call does not', function () {
    expect(StewardshipCueType::FirstTimeDonors->getLabel())->toBe('First-time donors not yet receipted')
        ->and(StewardshipCueType::FirstTimeDonors->explanation())
        ->toContain('Their first gift came in the last twelve months')
        ->toContain('A receipt or a year-end statement that lists the gift takes them off this list.')
        ->toContain('A call or a note does not.');
});

it('counts the cues with one statement each, however many donors they concern', function () {
    donorsWorthALook();
    $cues = app(StewardshipCuesService::class);
    $cues->cues();

    DB::enableQueryLog();
    $cues->cues();
    $statements = DB::getQueryLog();
    DB::disableQueryLog();

    expect($statements)->toHaveCount(4);
});
