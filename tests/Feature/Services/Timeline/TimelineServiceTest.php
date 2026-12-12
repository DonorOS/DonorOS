<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ProfileScope;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Enums\TimelineEntryType;
use App\Enums\TimelineFilter;
use App\Models\Constituent;
use App\Models\Interaction;
use App\Services\Timeline\Data\TimelineEntry;
use App\Services\Timeline\TimelineService;

/**
 * The timeline as `type amount-or-subject` strings, newest first.
 *
 * @return list<string>
 */
function timelineOf(Constituent $constituent, ProfileScope $scope = ProfileScope::Individual, TimelineFilter $filter = TimelineFilter::All): array
{
    return app(TimelineService::class)->for($constituent, $scope, $filter)->entries
        ->map(fn (TimelineEntry $entry): string => $entry->type->value.' '.match ($entry->type) {
            TimelineEntryType::Gift => $entry->gift?->amount_cents,
            TimelineEntryType::SoftCredit => $entry->creditedCents,
            TimelineEntryType::Interaction => $entry->interaction?->subject,
        })
        ->all();
}

it('merges a person\'s gifts, soft credits, and interactions, newest first', function () {
    $person = Constituent::factory()->create();
    $employer = Constituent::factory()->organization()->create();

    recordGift($person, 10_000, giftDate: '2026-02-01');
    recordGift($employer, 5_000, giftDate: '2026-03-01', softCredits: [new SoftCreditData($person, SoftCreditType::EmployerMatch)]);
    Interaction::factory()->create(['constituent_id' => $person->id, 'subject' => 'Thank-you call', 'occurred_at' => '2026-04-01 09:00:00']);

    expect(timelineOf($person))->toBe([
        'interaction Thank-you call',
        'soft_credit 5000',
        'gift 10000',
    ]);
});

it('leaves out drafts and other people\'s activity', function () {
    $person = Constituent::factory()->create();
    $stranger = Constituent::factory()->create();

    recordGift($person, 10_000, asDraft: true);
    recordGift($stranger, 7_500);
    Interaction::factory()->create(['constituent_id' => $stranger->id]);

    expect(timelineOf($person))->toBe([]);
});

it('shows a reversal as its own entry', function () {
    $person = Constituent::factory()->create();
    $gift = recordGift($person, 10_000, giftDate: '2026-02-01');

    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, reversedOn: '2026-02-10');

    expect(timelineOf($person))->toBe(['gift -10000', 'gift 10000']);
});

it('rolls up every member in the household view', function () {
    [$primary, $spouse] = couple();

    recordGift($primary, 10_000, giftDate: '2026-02-01');
    recordGift($spouse, 2_500, giftDate: '2026-03-01');
    Interaction::factory()->aboutHousehold($primary->household)->create(['subject' => 'Holiday card', 'occurred_at' => '2026-04-01 09:00:00']);

    expect(timelineOf($primary, ProfileScope::Household))->toBe(['interaction Holiday card', 'gift 2500', 'gift 10000'])
        ->and(timelineOf($primary))->toBe(['interaction Holiday card', 'gift 10000']);
});

it('shows a member\'s gift once in the household view, not again as a spouse\'s soft credit', function () {
    [$primary, $spouse] = couple();

    recordGift($primary, 10_000, softCredits: [new SoftCreditData($spouse, SoftCreditType::HouseholdMember)]);

    expect(timelineOf($primary, ProfileScope::Household))->toBe(['gift 10000'])
        ->and(timelineOf($spouse))->toBe(['soft_credit 10000']);
});

it('shows one soft credit entry for a gift that credits both members, capped at the gift', function () {
    [$primary, $spouse] = couple();
    $foundation = Constituent::factory()->organization()->create();

    recordGift($foundation, 10_000, softCredits: [
        new SoftCreditData($primary, SoftCreditType::DafAdvisor),
        new SoftCreditData($spouse, SoftCreditType::DafAdvisor),
    ]);

    expect(timelineOf($primary, ProfileScope::Household))->toBe(['soft_credit 10000']);
});

it('filters the timeline by kind', function (TimelineFilter $filter, array $expected) {
    $person = Constituent::factory()->create();
    $employer = Constituent::factory()->organization()->create();

    recordGift($person, 10_000, giftDate: '2026-02-01');
    recordGift($employer, 5_000, giftDate: '2026-03-01', softCredits: [new SoftCreditData($person, SoftCreditType::EmployerMatch)]);
    Interaction::factory()->create(['constituent_id' => $person->id, 'subject' => 'Thank-you call', 'occurred_at' => '2026-04-01 09:00:00']);

    expect(timelineOf($person, filter: $filter))->toBe($expected);
})->with([
    'gifts' => [TimelineFilter::Gifts, ['gift 10000']],
    'soft credits' => [TimelineFilter::SoftCredits, ['soft_credit 5000']],
    'notes and tasks' => [TimelineFilter::Interactions, ['interaction Thank-you call']],
]);

it('includes interactions about a gift the person made', function () {
    $person = Constituent::factory()->create();
    $gift = recordGift($person, 10_000, giftDate: '2026-02-01');

    Interaction::factory()->aboutGift($gift)->create(['subject' => 'Check bounced once', 'occurred_at' => '2026-02-05 09:00:00']);

    expect(timelineOf($person))->toBe(['interaction Check bounced once', 'gift 10000']);
});

it('returns a page and says when there is more', function () {
    $person = Constituent::factory()->create();

    foreach (range(1, 4) as $day) {
        recordGift($person, $day * 1_000, giftDate: "2026-02-0{$day}");
    }

    $firstPage = app(TimelineService::class)->for($person, limit: 3);
    $everything = app(TimelineService::class)->for($person, limit: 4);

    expect($firstPage->entries->map(fn (TimelineEntry $entry): ?int => $entry->gift?->amount_cents)->all())->toBe([4_000, 3_000, 2_000])
        ->and($firstPage->hasMore)->toBeTrue()
        ->and($everything->entries)->toHaveCount(4)
        ->and($everything->hasMore)->toBeFalse();
});
