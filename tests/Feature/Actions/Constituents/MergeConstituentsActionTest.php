<?php

declare(strict_types=1);

use App\Actions\Constituents\MergeConstituentsAction;
use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\AffiliationRole;
use App\Enums\ConnectionType;
use App\Enums\GiftEntryType;
use App\Enums\HouseholdRole;
use App\Enums\InteractionType;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Exceptions\InvariantViolationException;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\EmailAddress;
use App\Models\ExternalReference;
use App\Models\Fund;
use App\Models\Interaction;
use App\Models\PhoneNumber;
use App\Models\Pledge;
use App\Models\Receipt;
use App\Models\RecurringPlan;
use App\Models\Tag;
use App\Models\User;
use App\Services\Giving\Data\Period;
use App\Services\Giving\GivingSummaryService;
use App\Services\Giving\RevenueService;

it('rebooks the duplicate\'s posted gifts under the surviving record without changing any total', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    $fund = Fund::factory()->create();
    $staff = User::factory()->create();
    $gift = recordGift($duplicate, 25_000, giftDate: '2026-02-10', designations: [new DesignationData($fund)]);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate, $staff);

    $this->assertDatabaseHas('gifts', ['id' => $gift->id, 'donor_id' => $duplicate->id, 'amount_cents' => 25_000]);
    $this->assertDatabaseHas('gifts', [
        'entry_type' => GiftEntryType::Reversal,
        'reverses_gift_id' => $gift->id,
        'reversal_reason' => ReversalReason::EntryError,
        'donor_id' => $duplicate->id,
        'amount_cents' => -25_000,
        'gift_date' => '2026-02-10',
        'posted_by' => $staff->id,
    ]);
    $this->assertDatabaseHas('gifts', [
        'entry_type' => GiftEntryType::Gift,
        'replaces_gift_id' => $gift->id,
        'donor_id' => $survivor->id,
        'amount_cents' => 25_000,
        'gift_date' => '2026-02-10',
    ]);
    $summaries = app(GivingSummaryService::class);
    $revenue = app(RevenueService::class);
    expect($summaries->forConstituent($survivor)->get('USD')->hardCreditCents)->toBe(25_000)
        ->and($summaries->forConstituent($duplicate)->get('USD')->hardCreditCents)->toBe(0)
        ->and($revenue->total(Period::allTime())->all())->toBe(['USD' => 25_000])
        ->and($revenue->byFund(Period::allTime())->pluck('revenueCents', 'fundId')->all())->toBe([$fund->id => 25_000])
        ->and($revenue->giftCount(Period::allTime()))->toBe(1);
});

it('rebooks only what remains of a gift the duplicate was partly refunded', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    $refunded = recordGift($duplicate, 10_000);
    app(ReverseGiftAction::class)->handle($refunded, ReversalReason::Refund, 4_000);
    $returned = recordGift($duplicate, 9_000);
    app(ReverseGiftAction::class)->handle($returned, ReversalReason::ReturnedPayment);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    $this->assertDatabaseHas('gifts', ['replaces_gift_id' => $refunded->id, 'donor_id' => $survivor->id, 'amount_cents' => 6_000]);
    $this->assertDatabaseMissing('gifts', ['replaces_gift_id' => $returned->id]);
    expect(app(GivingSummaryService::class)->forConstituent($survivor)->get('USD')->hardCreditCents)->toBe(6_000)
        ->and(app(RevenueService::class)->total(Period::allTime())->all())->toBe(['USD' => 6_000]);
});

it('archives a duplicate that leaves ledger entries behind', function () {
    $this->freezeTime();
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    recordGift($duplicate, 25_000);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    $this->assertDatabaseHas('constituents', ['id' => $duplicate->id, 'archived_at' => now()]);
    expect(Constituent::query()->active()->pluck('id')->all())->toBe([$survivor->id]);
});

it('deletes a duplicate that has no ledger entries, with the household it lived in alone', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    $emptyHousehold = $duplicate->household;

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    $this->assertModelMissing($duplicate);
    $this->assertModelMissing($emptyHousehold);
    $this->assertModelExists($survivor->household);
});

it('reassigns the duplicate\'s draft gifts without a correction', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    $draft = recordGift($duplicate, 10_000, asDraft: true);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    $this->assertDatabaseHas('gifts', ['id' => $draft->id, 'donor_id' => $survivor->id]);
    $this->assertDatabaseCount('gifts', 1);
    $this->assertModelMissing($duplicate);
});

it('keeps the receipts already sent for a gift with its replacement', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    $gift = recordGift($duplicate, 25_000);
    $receipt = Receipt::factory()->create(['constituent_id' => $duplicate->id]);
    $receipt->gifts()->attach($gift);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    $replacement = $gift->replacement()->sole();
    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'constituent_id' => $survivor->id]);
    $this->assertDatabaseHas('gift_receipt', ['receipt_id' => $receipt->id, 'gift_id' => $replacement->id]);
    $this->assertDatabaseHas('gift_receipt', ['receipt_id' => $receipt->id, 'gift_id' => $gift->id]);
});

it('moves contact points and keeps the surviving record\'s primary choices', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $survivor->id, 'email' => 'elena@example.org']);
    PhoneNumber::factory()->create(['constituent_id' => $survivor->id, 'number' => '+15035550100']);
    EmailAddress::factory()->create(['constituent_id' => $duplicate->id, 'email' => 'elena@example.org']);
    EmailAddress::factory()->primary()->create(['constituent_id' => $duplicate->id, 'email' => 'e.morales@example.org']);
    PhoneNumber::factory()->primary()->create(['constituent_id' => $duplicate->id, 'number' => '+15035550199']);
    PhoneNumber::factory()->create(['constituent_id' => $duplicate->id, 'number' => '+15035550100']);
    Address::factory()->primary()->ownedBy($duplicate)->create(['line1' => 'PO Box 9']);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    expect($survivor->emailAddresses()->pluck('is_primary', 'email')->all())->toEqual([
        'elena@example.org' => true,
        'e.morales@example.org' => false,
    ]);
    expect($survivor->phoneNumbers()->pluck('is_primary', 'number')->all())->toEqual([
        '+15035550100' => false,
        '+15035550199' => true,
    ]);
    $this->assertDatabaseHas('addresses', ['constituent_id' => $survivor->id, 'line1' => 'PO Box 9', 'is_primary' => true]);
    $this->assertDatabaseCount('email_addresses', 2);
    $this->assertDatabaseCount('phone_numbers', 2);
});

it('moves the duplicate\'s soft credits and drops the ones that would repeat', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    $sponsor = Constituent::factory()->organization()->create();
    $moved = recordGift($sponsor, 50_000, softCredits: [new SoftCreditData($duplicate, SoftCreditType::DafAdvisor)]);
    $alreadyCredited = recordGift($sponsor, 20_000, softCredits: [
        new SoftCreditData($survivor, SoftCreditType::DafAdvisor),
        new SoftCreditData($duplicate, SoftCreditType::Solicitor),
    ]);
    $ownGift = recordGift($survivor, 10_000, softCredits: [new SoftCreditData($duplicate, SoftCreditType::HouseholdMember)]);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    $this->assertDatabaseHas('soft_credits', ['gift_id' => $moved->id, 'constituent_id' => $survivor->id, 'amount_cents' => 50_000]);
    $this->assertDatabaseHas('soft_credits', ['gift_id' => $alreadyCredited->id, 'constituent_id' => $survivor->id, 'type' => SoftCreditType::DafAdvisor]);
    $this->assertDatabaseMissing('soft_credits', ['constituent_id' => $duplicate->id]);
    $this->assertDatabaseMissing('soft_credits', ['gift_id' => $ownGift->id]);
    $summary = app(GivingSummaryService::class)->forConstituent($survivor)->get('USD');
    expect($summary->softCreditCents)->toBe(70_000)
        ->and($summary->hardCreditCents)->toBe(10_000);
});

it('moves pledges, recurring plans, receipts, interactions, tags, external references, and affiliations', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    $employer = Constituent::factory()->organization()->create();
    $pledge = Pledge::factory()->create(['constituent_id' => $duplicate->id]);
    $plan = RecurringPlan::factory()->create(['constituent_id' => $duplicate->id]);
    $receipt = Receipt::factory()->create(['constituent_id' => $duplicate->id]);
    $call = Interaction::factory()->create(['constituent_id' => $duplicate->id, 'type' => InteractionType::Call]);
    $sharedTag = Tag::factory()->create();
    $duplicateTag = Tag::factory()->create();
    $survivor->tags()->attach($sharedTag);
    $duplicate->tags()->attach([$sharedTag->id, $duplicateTag->id]);
    $reference = ExternalReference::factory()->create(['referenceable_id' => $duplicate->id, 'external_id' => 'A-1042']);
    Affiliation::factory()->create(['constituent_id' => $survivor->id, 'organization_id' => $employer->id]);
    Affiliation::factory()->create(['constituent_id' => $duplicate->id, 'organization_id' => $employer->id]);
    Affiliation::factory()->role(AffiliationRole::BoardMember)->create(['constituent_id' => $duplicate->id, 'organization_id' => $employer->id]);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    $this->assertDatabaseHas('pledges', ['id' => $pledge->id, 'constituent_id' => $survivor->id]);
    $this->assertDatabaseHas('recurring_plans', ['id' => $plan->id, 'constituent_id' => $survivor->id]);
    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'constituent_id' => $survivor->id]);
    $this->assertDatabaseHas('interactions', ['id' => $call->id, 'constituent_id' => $survivor->id]);
    $this->assertDatabaseHas('external_references', ['id' => $reference->id, 'referenceable_type' => 'constituent', 'referenceable_id' => $survivor->id]);
    expect($survivor->tags()->orderBy('tags.id')->pluck('tags.id')->all())->toBe([$sharedTag->id, $duplicateTag->id])
        ->and($survivor->affiliations()->orderBy('id')->pluck('role')->all())->toBe([AffiliationRole::Employee, AffiliationRole::BoardMember]);
    $this->assertDatabaseCount('taggables', 2);
    $this->assertDatabaseCount('affiliations', 2);
});

it('keeps a title, a start, and the primary contact that only the duplicate\'s role held', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    $employer = Constituent::factory()->organization()->create();
    $kept = Affiliation::factory()->create(['constituent_id' => $survivor->id, 'organization_id' => $employer->id]);
    Affiliation::factory()->create(['constituent_id' => $duplicate->id, 'organization_id' => $employer->id, 'title' => 'Controller', 'started_on' => '2019-06-01', 'is_primary_contact' => true]);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    expect(Affiliation::query()->sole()->only(['id', 'title', 'is_primary_contact']))->toBe(['id' => $kept->id, 'title' => 'Controller', 'is_primary_contact' => true])
        ->and($kept->refresh()->started_on?->toDateString())->toBe('2019-06-01');
});

it('keeps the survivor\'s own words about a role, and a role that ended beside one that is current', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    $board = Constituent::factory()->organization()->create();
    $role = ['organization_id' => $board->id, 'role' => AffiliationRole::BoardMember];
    $current = Affiliation::factory()->create([...$role, 'constituent_id' => $survivor->id, 'title' => 'Chair', 'started_on' => '2025-01-01']);
    $same = Affiliation::factory()->create([...$role, 'constituent_id' => $survivor->id, 'started_on' => '2016-01-01', 'ended_on' => '2020-12-31']);
    Affiliation::factory()->create([...$role, 'constituent_id' => $duplicate->id, 'title' => 'Trustee', 'started_on' => '2024-01-01']);
    Affiliation::factory()->create([...$role, 'constituent_id' => $duplicate->id, 'title' => 'Treasurer', 'started_on' => '2016-01-01', 'ended_on' => '2020-12-31']);
    $earlier = Affiliation::factory()->create([...$role, 'constituent_id' => $duplicate->id, 'started_on' => '2010-01-01', 'ended_on' => '2012-12-31']);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    expect($survivor->affiliations()->orderBy('id')->get()->map(fn (Affiliation $held): array => [$held->id, $held->title, $held->started_on?->toDateString()])->all())->toBe([
        [$current->id, 'Chair', '2025-01-01'],
        [$same->id, 'Treasurer', '2016-01-01'],
        [$earlier->id, null, '2010-01-01'],
    ]);
});

it('leaves a merged organization one primary contact, the survivor\'s if it had one', function (bool $survivorHasOne) {
    $survivor = Constituent::factory()->organization()->create();
    $duplicate = Constituent::factory()->organization()->create();
    $first = Affiliation::factory()->create(['organization_id' => $survivor->id, 'is_primary_contact' => $survivorHasOne]);
    $second = Affiliation::factory()->create(['organization_id' => $duplicate->id, 'is_primary_contact' => true]);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    expect($survivor->affiliates()->count())->toBe(2)
        ->and([$first->refresh()->is_primary_contact, $second->refresh()->is_primary_contact])->toBe([$survivorHasOne, ! $survivorHasOne]);
})->with(['the survivor had one' => true, 'only the duplicate had one' => false]);

it('moves connections, keeps one of each kind, and drops the one between the two records', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    [$parent, $friend, $introduced] = Constituent::factory()->count(3)->create()->all();
    ConstituentConnection::factory()->between($survivor, $duplicate)->type(ConnectionType::Sibling)->create();
    $moved = ConstituentConnection::factory()->between($parent, $duplicate)->type(ConnectionType::ParentChild)->create();
    $kept = ConstituentConnection::factory()->between($friend, $survivor)->create();
    ConstituentConnection::factory()->between($duplicate, $friend)->create(['description' => 'From the choir']);
    $made = ConstituentConnection::factory()->between($duplicate, $introduced)->type(ConnectionType::Introduction)->create();

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    expect(ConstituentConnection::query()->orderBy('id')->get()->map(fn (ConstituentConnection $held): array => [$held->id, $held->from_constituent_id, $held->to_constituent_id, $held->description])->all())->toBe([
        [$moved->id, $parent->id, $survivor->id, null],
        [$kept->id, $friend->id, $survivor->id, 'From the choir'],
        [$made->id, $survivor->id, $introduced->id, null],
    ]);
});

it('honors every contact restriction either record carried and fills gaps in the name', function () {
    $survivor = Constituent::factory()->create(['first_name' => 'Samuel', 'last_name' => 'Okafor', 'do_not_call' => true]);
    $duplicate = Constituent::factory()->create([
        'first_name' => 'Sam',
        'last_name' => 'Okafor',
        'suffix' => 'Jr.',
        'preferred_name' => 'Sam',
        'do_not_mail' => true,
        'custom_fields' => ['volunteer' => true, 'shirt_size' => 'M'],
    ]);
    $survivor->update(['custom_fields' => ['shirt_size' => 'L']]);

    $merged = app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    expect($merged->first_name)->toBe('Samuel')
        ->and($merged->suffix)->toBe('Jr.')
        ->and($merged->preferred_name)->toBe('Sam')
        ->and($merged->display_name)->toBe('Samuel Okafor Jr.')
        ->and($merged->do_not_call)->toBeTrue()
        ->and($merged->do_not_mail)->toBeTrue()
        ->and($merged->do_not_email)->toBeFalse()
        ->and($merged->custom_fields)->toEqualCanonicalizing(['volunteer' => true, 'shirt_size' => 'L']);
    $this->assertDatabaseHas('households', ['id' => $merged->household_id, 'formal_salutation' => 'Samuel Okafor Jr.', 'informal_salutation' => 'Sam']);
});

it('hands the primary role on when the duplicate led a shared household', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $spouse = Constituent::factory()->inHousehold($duplicate->household, HouseholdRole::Spouse)->create(['first_name' => 'David', 'last_name' => 'Morales']);
    recordGift($duplicate, 10_000);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    expect($spouse->refresh()->household_role)->toBe(HouseholdRole::Primary)
        ->and($duplicate->refresh()->household_role)->toBe(HouseholdRole::Spouse)
        ->and($duplicate->isArchived())->toBeTrue();
    $this->assertDatabaseHas('households', ['id' => $spouse->household_id, 'formal_salutation' => 'David Morales']);
});

it('leaves a note of the merge on the surviving record', function () {
    $staff = User::factory()->create();
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate, $staff);

    $this->assertDatabaseHas('interactions', [
        'constituent_id' => $survivor->id,
        'type' => InteractionType::Note,
        'subject' => 'Merged a duplicate record',
        'body' => "Elena Morales (record {$duplicate->id}) was merged into this record.",
        'created_by' => $staff->id,
    ]);
});

it('merges two organizations', function () {
    $survivor = Constituent::factory()->organization()->create(['organization_name' => 'Northfield Manufacturing']);
    $duplicate = Constituent::factory()->organization()->create(['organization_name' => 'Northfield Mfg.']);
    $employee = Constituent::factory()->create();
    Affiliation::factory()->create(['constituent_id' => $employee->id, 'organization_id' => $duplicate->id]);
    recordGift($duplicate, 25_000);

    $merged = app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    expect($merged->display_name)->toBe('Northfield Manufacturing')
        ->and(app(GivingSummaryService::class)->forConstituent($merged)->get('USD')->hardCreditCents)->toBe(25_000);
    $this->assertDatabaseHas('affiliations', ['constituent_id' => $employee->id, 'organization_id' => $survivor->id]);
});

it('refuses a merge that makes no sense', function (Closure $pair, string $message) {
    [$survivor, $duplicate] = $pair();

    $merge = fn () => app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    expect($merge)->toThrow(InvariantViolationException::class, $message);
})->with([
    'a record with itself' => [
        function () {
            $constituent = Constituent::factory()->create();

            return [$constituent, $constituent];
        },
        'A constituent cannot be merged into itself.',
    ],
    'an individual with an organization' => [
        fn () => [Constituent::factory()->create(), Constituent::factory()->organization()->create()],
        'An individual and an organization cannot be merged.',
    ],
]);
