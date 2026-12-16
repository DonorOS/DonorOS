<?php

declare(strict_types=1);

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
 * Two first-time donors, one lapsed donor, and three recurring gifts of two
 * donors that need attention.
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
}

it('counts each cue from the pinned view behind it', function () {
    donorsWorthALook();

    $cues = app(StewardshipCuesService::class)->cues();

    expect(array_map(fn (StewardshipCue $cue): array => [$cue->key, $cue->count, $cue->sentence], $cues))->toBe([
        ['first-time-donors', 2, '2 first-time donors from the last twelve months are not yet receipted'],
        ['lapsed-donors', 1, '1 donor gave last fiscal year and has not yet given this year'],
        ['recurring-attention', 3, '3 recurring gifts failed or are past due'],
    ]);
});

it('leaves out of what is waiting a cue that concerns no one', function () {
    $cues = app(StewardshipCuesService::class);

    expect($cues->waiting())->toBe([])
        ->and(array_column($cues->cues(), 'count'))->toBe([0, 0, 0]);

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
        ->and($cues->donors(StewardshipCueType::LapsedDonors)->sole()->getAttribute('period_cents'))->toEqual(5_000);
});

it('words a cue for one and for many', function (StewardshipCueType $type, string $one, string $many) {
    expect($type->sentence(1))->toBe($one)
        ->and($type->sentence(1_250))->toBe($many);
})->with([
    [StewardshipCueType::FirstTimeDonors, '1 first-time donor from the last twelve months is not yet receipted', '1,250 first-time donors from the last twelve months are not yet receipted'],
    [StewardshipCueType::LapsedDonors, '1 donor gave last fiscal year and has not yet given this year', '1,250 donors gave last fiscal year and have not yet given this year'],
    [StewardshipCueType::RecurringAttention, '1 recurring gift failed or is past due', '1,250 recurring gifts failed or are past due'],
]);

it('says of the first-time donor cue which gifts it covers, and that a receipt clears it and a call does not', function () {
    expect(StewardshipCueType::FirstTimeDonors->getLabel())->toBe('First-time donors not yet receipted')
        ->and(StewardshipCueType::FirstTimeDonors->explanation())
        ->toContain('Their first gift came in the last twelve months')
        ->toContain('A receipt or a year-end statement that lists the gift takes them off this list.')
        ->toContain('A call or a note does not.');
});

it('counts the cues with three statements, however many donors they concern', function () {
    donorsWorthALook();
    $cues = app(StewardshipCuesService::class);
    $cues->cues();

    DB::enableQueryLog();
    $cues->cues();
    $statements = DB::getQueryLog();
    DB::disableQueryLog();

    expect($statements)->toHaveCount(3);
});
