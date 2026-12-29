<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Enums\SoftCreditType;
use App\Filament\Pages\Home;
use App\Filament\Pages\Reports\ActiveDonors;
use App\Filament\Pages\Reports\ExpiringCards;
use App\Filament\Pages\Reports\FirstTimeDonors;
use App\Filament\Pages\Reports\Lybunt;
use App\Filament\Pages\Reports\MajorDonors;
use App\Filament\Pages\Reports\OpenPledges;
use App\Filament\Pages\Reports\RecurringAttention;
use App\Filament\Pages\Reports\UnacknowledgedGifts;
use App\Filament\Pages\ViewsAndReports;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Interaction;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
 * A page that runs a query for each row it shows slows down as the records
 * grow, so each page here must run as many queries for fifty of what it
 * lists as for five. The lists hold 25 rows a page, so fifty fill a page.
 */

/**
 * Add `$count` of everything the pages list, on 12 December 2026: donors
 * who lapsed, first-time and major donors whose gifts are unacknowledged,
 * recurring gifts that failed or whose card expires, open pledges with an
 * installment, open tasks, and gifts, notes, and soft credits on one
 * donor's profile.
 */
function addRecordsToList(Constituent $profile, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        $lapsed = Constituent::factory()->create();
        recordGift($lapsed, 5_000, giftDate: '2025-06-01');

        $first = Constituent::factory()->create();
        EmailAddress::factory()->primary()->create(['constituent_id' => $first->id]);
        recordGift($first, 150_000, giftDate: '2026-06-01', softCredits: [new SoftCreditData($profile, SoftCreditType::Solicitor)]);

        RecurringPlan::factory()->failed()->create();
        RecurringPlan::factory()->cardExpires('2026-12-31')->create();

        $pledge = Pledge::factory()->create(['total_cents' => 100_000]);
        recordGift($pledge->constituent, 10_000, giftDate: '2026-05-01', pledge: $pledge);

        Interaction::factory()->task()->create(['constituent_id' => $profile->id]);
        recordGift($profile, 2_500, giftDate: '2026-02-15');
    }
}

/**
 * How many queries opening the page runs, after it has been opened once.
 */
function queriesToOpen(string $url): int
{
    test()->get($url)->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get($url)->assertOk();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('runs as many queries for fifty records as for five', function (Closure $url) {
    $this->travelTo('2026-12-12 10:00:00');
    $this->actingAs(User::factory()->create());
    $profile = Constituent::factory()->create();

    addRecordsToList($profile, 5);
    $withFive = queriesToOpen($url($profile));

    addRecordsToList($profile, 45);
    $withFifty = queriesToOpen($url($profile));

    expect($withFifty)->toBe($withFive);
})->with([
    'Home' => [fn (): string => Home::getUrl()],
    'People & Households' => [fn (): string => ConstituentResource::getUrl('index')],
    'People & Households, by lifetime giving' => [fn (): string => ConstituentResource::getUrl('index', ['sort' => 'lifetime_cents:desc'])],
    'the gift ledger' => [fn (): string => GiftResource::getUrl('index')],
    'the gift ledger, unacknowledged gifts' => [fn (): string => GiftResource::getUrl('index', ['filters' => ['acknowledgment' => ['value' => 'unacknowledged']]])],
    'Views & Reports' => [fn (): string => ViewsAndReports::getUrl()],
    'All Active Donors' => [fn (): string => ActiveDonors::getUrl()],
    'Major Donors' => [fn (): string => MajorDonors::getUrl()],
    'First-Time Donors' => [fn (): string => FirstTimeDonors::getUrl()],
    'LYBUNT' => [fn (): string => Lybunt::getUrl()],
    'Failed & Past-Due Recurring' => [fn (): string => RecurringAttention::getUrl()],
    'Expiring Cards' => [fn (): string => ExpiringCards::getUrl()],
    'Unacknowledged Gifts' => [fn (): string => UnacknowledgedGifts::getUrl()],
    'Open Pledges' => [fn (): string => OpenPledges::getUrl()],
    'a donor\'s profile' => [fn (Constituent $profile): string => ConstituentResource::getUrl('view', ['record' => $profile])],
]);

it('adds the same few queries to a page for the assistant, however much is on file', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $this->actingAs(User::factory()->create());
    organizationReadyForReceipts();
    $profile = Constituent::factory()->create();
    addRecordsToList($profile, 5);
    $url = ConstituentResource::getUrl('view', ['record' => $profile]);
    $without = queriesToOpen($url);

    scriptAssistant();
    $with = queriesToOpen($url);

    expect($with)->toBeGreaterThanOrEqual($without)
        ->and($with - $without)->toBeLessThanOrEqual(3);
});
