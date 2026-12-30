<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Enums\PledgeStatus;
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
use App\Livewire\ViewCount;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Fund;
use App\Models\PhoneNumber;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * A pinned view on 12 December 2026, opened by a signed-in member of staff.
 *
 * @param  class-string  $view
 */
function openView(string $view): Testable
{
    test()->travelTo('2026-12-12 10:00:00');

    return Livewire::actingAs(User::factory()->create())->test($view);
}

it('lists the pinned views, and counts the records in each once the page is drawn', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $user = User::factory()->create();
    [$lapsed, $major] = Constituent::factory()->count(2)->create()->all();
    recordGift($lapsed, 5_000, giftDate: '2025-06-01');
    recordGift($major, 150_000, giftDate: '2026-06-01');
    RecurringPlan::factory()->failed()->create();
    RecurringPlan::factory()->pastDue()->create();
    RecurringPlan::factory()->cardExpires('2026-12-31')->create();
    Pledge::factory()->count(3)->create();

    $this->actingAs($user)
        ->get('/reports')
        ->assertOk()
        ->assertSeeInOrder([
            'All Active Donors',
            'Major Donors',
            'First-Time Donors', 'Donors whose first gift came in the last twelve months and is not yet on a receipt.',
            'LYBUNT', 'Donors who gave last fiscal year but not yet this one.',
            'Failed &amp; Past-Due Recurring',
            'Expiring Cards', 'Active recurring gifts whose card has expired or expires within 60 days.',
            'Unacknowledged Gifts',
            'Open Pledges',
        ], false)
        ->assertSee('Counting')
        ->assertSee(Lybunt::getUrl())
        ->assertSee(OpenPledges::getUrl());

    $counts = array_map(
        fn (string $view): int => Livewire::actingAs($user)->withoutLazyLoading()->test(ViewCount::class, ['view' => $view])->get('count'),
        ViewsAndReports::VIEWS,
    );

    expect($counts)->toBe([2, 1, 1, 1, 2, 1, 2, 3]);

    Livewire::actingAs($user)->withoutLazyLoading()->test(ViewCount::class, ['view' => Lybunt::class])->assertSeeHtml('>1<');
});

it('reads a page of a view without counting it, and counts it above the table once the page is drawn', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $user = User::factory()->create();
    foreach (range(1, 27) as $gift) {
        recordGift(Constituent::factory()->create(), 5_000, giftDate: '2026-06-01');
    }

    DB::enableQueryLog();
    $this->actingAs($user)
        ->get('/reports/unacknowledged-gifts')
        ->assertOk()
        ->assertSeeInOrder(['Counting', 'in this view', 'Next'])
        ->assertDontSee('Showing 1 to');
    $counts = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'count(*) as aggregate from "gifts"'));
    DB::disableQueryLog();
    DB::flushQueryLog();

    expect($counts)->toBeEmpty();

    Livewire::actingAs($user)->withoutLazyLoading()->test(ViewCount::class, ['view' => UnacknowledgedGifts::class, 'inLine' => true])
        ->assertSeeHtml('>27<')
        ->assertDontSeeHtml('dos-figure');
    Livewire::actingAs($user)->withoutLazyLoading()->test(UnacknowledgedGifts::class)
        ->assertCountTableRecords(27)
        ->assertSeeInOrder(['27', 'in this view']);
});

it('counts only a pinned view, and only for someone signed in', function () {
    Livewire::withoutLazyLoading()->test(ViewCount::class, ['view' => Lybunt::class])->assertForbidden();

    Livewire::actingAs(User::factory()->create())->withoutLazyLoading()->test(ViewCount::class, ['view' => ViewsAndReports::class])->assertForbidden();
});

it('lists as LYBUNT the donors who gave last year and not this year, with what they gave', function () {
    $lapsed = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $renewed = Constituent::factory()->create();
    $newThisYear = Constituent::factory()->create();
    recordGift($lapsed, 12_500, giftDate: '2025-06-01');
    recordGift($lapsed, 7_500, giftDate: '2024-06-01');
    recordGift($renewed, 5_000, giftDate: '2025-06-01');
    recordGift($renewed, 5_000, giftDate: '2026-06-01');
    recordGift($newThisYear, 5_000, giftDate: '2026-06-01');

    openView(Lybunt::class)
        ->assertSee('Donors who gave last fiscal year but not yet this one.')
        ->assertCanSeeTableRecords([$lapsed])
        ->assertCanNotSeeTableRecords([$renewed, $newThisYear])
        ->assertCountTableRecords(1)
        ->assertTableColumnFormattedStateSet('period_cents', '$125.00', record: $lapsed)
        ->assertTableColumnFormattedStateSet('lifetime_cents', '$200.00', record: $lapsed)
        ->assertTableColumnFormattedStateSet('last_gift_on', 'Jun 1, 2025', record: $lapsed)
        ->assertSeeHtml(ConstituentResource::getUrl('view', ['record' => $lapsed]));
});

it('lists the first-time donors a receipt has not reached, whoever has waited longest first', function () {
    $october = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $september = Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);
    $receipted = Constituent::factory()->create();
    recordGift($october, 12_500, giftDate: '2026-10-01');
    recordGift($september, 5_000, giftDate: '2026-09-01');
    recordGift($september, 2_500, giftDate: '2026-11-15');
    acknowledge(recordGift($receipted, 5_000, giftDate: '2026-10-01'));

    openView(FirstTimeDonors::class)
        ->assertSee('Donors whose first gift came in the last twelve months and is not yet on a receipt.')
        ->assertCanSeeTableRecords([$september, $october], inOrder: true)
        ->assertCanNotSeeTableRecords([$receipted])
        ->assertTableColumnFormattedStateSet('first_gift_on', 'Sep 1, 2026', record: $september)
        ->assertTableColumnFormattedStateSet('period_cents', '$75.00', record: $september)
        ->assertTableColumnFormattedStateSet('last_gift_on', 'Nov 15, 2026', record: $september)
        ->assertExports('first-time-donors-2026-12-12.csv', implode("\n", [
            'Donor,Type,Email,Phone,"First gift","Last 12 months",Lifetime,"Last gift"',
            '"Grace Hopper",Individual,,,2026-09-01,75.00,75.00,2026-11-15',
            '"Ada Lovelace",Individual,,,2026-10-01,125.00,125.00,2026-10-01',
            '',
        ]));
});

it('says so when every first-time donor has a receipt', function () {
    acknowledge(recordGift(Constituent::factory()->create(), 5_000, giftDate: '2026-10-01'));

    openView(FirstTimeDonors::class)->assertCountTableRecords(0)->assertSee('Every first-time donor has a receipt');
});

it('exports LYBUNT as CSV with amounts as plain decimals', function () {
    $lapsed = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $organization = Constituent::factory()->organization()->create(['organization_name' => '=Summit, Inc.']);
    EmailAddress::factory()->create(['constituent_id' => $lapsed->id, 'email' => 'ada@example.org', 'is_primary' => true]);
    PhoneNumber::factory()->create(['constituent_id' => $lapsed->id, 'number' => '+15035550100', 'is_primary' => true]);
    recordGift($lapsed, 125_050, giftDate: '2025-06-01');
    recordGift($organization, 4_000, giftDate: '2025-07-04');

    openView(Lybunt::class)
        ->assertExports('lybunt-2026-12-12.csv', implode("\n", [
            'Donor,Type,Email,Phone,"Gave last year",Lifetime,"Last gift"',
            '"Ada Lovelace",Individual,ada@example.org,+15035550100,1250.50,1250.50,2025-06-01',
            '"\'=Summit, Inc.",Organization,,,40.00,40.00,2025-07-04',
            '',
        ]));
});

it('lists the gifts that no receipt in force acknowledges, oldest first', function () {
    $donor = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $fund = Fund::factory()->create(['name' => 'General Fund']);
    $newer = recordGift($donor, 5_000, giftDate: '2026-11-20', designations: [new DesignationData($fund)]);
    $older = recordGift($donor, 7_500, giftDate: '2026-10-05', checkNumber: '4410', designations: [new DesignationData($fund)]);
    $receipted = recordGift($donor, 9_900, giftDate: '2026-10-01');
    $draft = recordGift($donor, 1_100, giftDate: '2026-10-01', asDraft: true);
    acknowledge($receipted);

    openView(UnacknowledgedGifts::class)
        ->assertCanSeeTableRecords([$older, $newer], inOrder: true)
        ->assertCanNotSeeTableRecords([$receipted, $draft])
        ->assertTableColumnFormattedStateSet('amount_cents', '$75.00', record: $older)
        ->assertExports('unacknowledged-gifts-2026-12-12.csv', implode("\n", [
            '"Gift date",Donor,Amount,Tax-deductible,Currency,"Payment method","Check number",Funds',
            '2026-10-05,"Ada Lovelace",75.00,75.00,USD,Check,4410,"General Fund"',
            '2026-11-20,"Ada Lovelace",50.00,50.00,USD,Check,,"General Fund"',
            '',
        ]));
});

it('says so when every gift has been acknowledged', function () {
    acknowledge(recordGift(Constituent::factory()->create(), 5_000));

    openView(UnacknowledgedGifts::class)->assertCountTableRecords(0)->assertSee('Every gift has been acknowledged');
});

it('lists the recurring gifts whose last charge failed', function () {
    $louis = Constituent::factory()->create(['first_name' => 'Louis', 'last_name' => 'Calloway']);
    EmailAddress::factory()->create(['constituent_id' => $louis->id, 'email' => 'louis@example.org', 'is_primary' => true]);
    $failed = RecurringPlan::factory()->failed()->create([
        'constituent_id' => $louis->id,
        'amount_cents' => 2_500,
        'failure_count' => 4,
        'last_failure_reason' => 'expired_card',
        'last_failed_at' => '2026-12-01 08:00:00',
    ]);
    $pastDue = RecurringPlan::factory()->pastDue()->create(['last_failed_at' => '2026-12-05 08:00:00']);
    $active = RecurringPlan::factory()->create();
    $canceled = RecurringPlan::factory()->canceled()->create();

    openView(RecurringAttention::class)
        ->assertCanSeeTableRecords([$pastDue, $failed], inOrder: true)
        ->assertCanNotSeeTableRecords([$active, $canceled])
        ->assertTableColumnFormattedStateSet('amount_cents', '$25.00', record: $failed)
        ->assertTableColumnFormattedStateSet('status', 'Failed', record: $failed)
        ->assertTableColumnFormattedStateSet('status', 'Past due', record: $pastDue)
        ->assertTableColumnFormattedStateSet('last_failure_reason', 'Expired card', record: $failed)
        ->assertTableColumnStateSet('constituent.primaryEmail.email', 'louis@example.org', record: $failed);
});

it('exports the recurring gifts that need attention', function () {
    $louis = Constituent::factory()->create(['first_name' => 'Louis', 'last_name' => 'Calloway']);
    RecurringPlan::factory()->failed()->create([
        'constituent_id' => $louis->id,
        'amount_cents' => 2_500,
        'failure_count' => 4,
        'last_failure_reason' => 'expired_card',
        'last_failed_at' => '2026-12-01 08:00:00',
    ]);

    openView(RecurringAttention::class)
        ->assertExports('failed-past-due-recurring-2026-12-12.csv', implode("\n", [
            'Donor,Amount,Currency,Frequency,Status,Reason,Attempts,"Last failed",Email,Phone',
            '"Louis Calloway",25.00,USD,Monthly,Failed,expired_card,4,2026-12-01,,',
            '',
        ]));
});

it('lists the active recurring gifts whose card has expired or is about to, the soonest first', function () {
    $louis = Constituent::factory()->create(['first_name' => 'Louis', 'last_name' => 'Calloway']);
    EmailAddress::factory()->create(['constituent_id' => $louis->id, 'email' => 'louis@example.org', 'is_primary' => true]);
    $soon = RecurringPlan::factory()->cardExpires('2027-01-31')->create([
        'constituent_id' => $louis->id,
        'amount_cents' => 2_500,
        'next_charge_on' => '2027-01-05',
    ]);
    $expired = RecurringPlan::factory()->cardExpires('2026-11-30')->create();
    $later = RecurringPlan::factory()->cardExpires('2029-06-30')->create();
    $failed = RecurringPlan::factory()->cardExpires('2026-12-31')->failed()->create();
    $unknown = RecurringPlan::factory()->create();

    openView(ExpiringCards::class)
        ->assertCanSeeTableRecords([$expired, $soon], inOrder: true)
        ->assertCanNotSeeTableRecords([$later, $failed, $unknown])
        ->assertTableColumnFormattedStateSet('amount_cents', '$25.00', record: $soon)
        ->assertTableColumnFormattedStateSet('payment_method_expires_on', 'Jan 2027', record: $soon)
        ->assertTableColumnFormattedStateSet('payment_method_expires_on', 'Nov 2026', record: $expired)
        ->assertTableColumnFormattedStateSet('next_charge_on', 'Jan 5, 2027', record: $soon)
        ->assertTableColumnStateSet('constituent.primaryEmail.email', 'louis@example.org', record: $soon);
});

it('exports the recurring gifts whose card is expiring, with the month and nothing else of the card', function () {
    $louis = Constituent::factory()->create(['first_name' => 'Louis', 'last_name' => 'Calloway']);
    RecurringPlan::factory()->cardExpires('2027-01-31')->create([
        'constituent_id' => $louis->id,
        'amount_cents' => 2_500,
        'next_charge_on' => '2027-01-05',
    ]);

    openView(ExpiringCards::class)
        ->assertExports('expiring-cards-2026-12-12.csv', implode("\n", [
            'Donor,Amount,Currency,Frequency,"Card expires","Next charge",Email,Phone',
            '"Louis Calloway",25.00,USD,Monthly,2027-01,2027-01-05,,',
            '',
        ]));
});

it('lists as active the donors who gave since last fiscal year began', function () {
    $recent = Constituent::factory()->create();
    $lastYear = Constituent::factory()->create();
    $older = Constituent::factory()->create();
    $archived = Constituent::factory()->archived()->create();
    recordGift($recent, 2_500, giftDate: '2026-11-01');
    recordGift($recent, 1_000, giftDate: '2024-11-01');
    recordGift($lastYear, 4_000, giftDate: '2025-01-01');
    recordGift($older, 2_500, giftDate: '2024-12-31');
    recordGift($archived, 2_500, giftDate: '2026-11-01');

    openView(ActiveDonors::class)
        ->assertCanSeeTableRecords([$lastYear, $recent], inOrder: true)
        ->assertCanNotSeeTableRecords([$older, $archived])
        ->assertTableColumnFormattedStateSet('period_cents', '$25.00', record: $recent)
        ->assertTableColumnFormattedStateSet('lifetime_cents', '$35.00', record: $recent);
});

it('lists as major donors those who gave $1,000 or more in the last twelve months', function () {
    $major = Constituent::factory()->create();
    $justShort = Constituent::factory()->create();
    $longAgo = Constituent::factory()->create();
    recordGift($major, 60_000, giftDate: '2026-01-15');
    recordGift($major, 40_000, giftDate: '2026-10-01');
    recordGift($justShort, 99_999, giftDate: '2026-10-01');
    recordGift($longAgo, 500_000, giftDate: '2025-12-12');

    openView(MajorDonors::class)
        ->assertCanSeeTableRecords([$major])
        ->assertCanNotSeeTableRecords([$justShort, $longAgo])
        ->assertTableColumnFormattedStateSet('period_cents', '$1,000.00', record: $major);
});

it('lists open pledges with what has been paid and what remains', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $campaign = Campaign::factory()->create(['name' => 'Capital Campaign']);
    $open = Pledge::factory()->create(['constituent_id' => $ada->id, 'campaign_id' => $campaign->id, 'total_cents' => 120_000, 'pledged_on' => '2026-01-15']);
    $fulfilled = Pledge::factory()->status(PledgeStatus::Fulfilled)->create();
    $canceled = Pledge::factory()->status(PledgeStatus::Canceled)->create();
    recordGift($ada, 30_000, giftDate: '2026-02-01', pledge: $open);
    recordGift($ada, 15_000, giftDate: '2026-03-01', pledge: $open, asDraft: true);

    openView(OpenPledges::class)
        ->assertCanSeeTableRecords([$open])
        ->assertCanNotSeeTableRecords([$fulfilled, $canceled])
        ->assertTableColumnStateSet('campaign.name', 'Capital Campaign', record: $open)
        ->assertTableColumnFormattedStateSet('total_cents', '$1,200.00', record: $open)
        ->assertTableColumnFormattedStateSet('received', '$300.00', record: $open)
        ->assertTableColumnFormattedStateSet('remaining', '$900.00', record: $open)
        ->assertTableColumnStateSet('progress', 25, record: $open)
        ->assertExports('open-pledges-2026-12-12.csv', implode("\n", [
            'Donor,Campaign,Fund,Pledged,Paid,Remaining,Currency,"Pledged on","Due by"',
            '"Ada Lovelace","Capital Campaign",,1200.00,300.00,900.00,USD,2026-01-15,',
            '',
        ]));
});

it('searches a view by donor and exports what the search found, in the order shown', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $grace = Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);
    $mary = Constituent::factory()->create(['first_name' => 'Mary', 'last_name' => 'Hopper']);
    recordGift($ada, 5_000, giftDate: '2025-06-01');
    recordGift($grace, 5_000, giftDate: '2025-06-01');
    recordGift($mary, 9_000, giftDate: '2025-06-01');

    openView(Lybunt::class)
        ->searchTable('hopper')
        ->assertCanSeeTableRecords([$mary, $grace], inOrder: true)
        ->assertCanNotSeeTableRecords([$ada])
        ->sortTable('display_name')
        ->assertExports('lybunt-2026-12-12.csv', implode("\n", [
            'Donor,Type,Email,Phone,"Gave last year",Lifetime,"Last gift"',
            '"Grace Hopper",Individual,,,50.00,50.00,2025-06-01',
            '"Mary Hopper",Individual,,,90.00,90.00,2025-06-01',
            '',
        ]));
});
