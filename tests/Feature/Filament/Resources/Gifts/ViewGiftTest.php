<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\GiftEntryType;
use App\Enums\GiftStatus;
use App\Enums\LedgerStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Enums\TributeType;
use App\Filament\Resources\Gifts\GiftResource;
use App\Filament\Resources\Gifts\Pages\ViewGift;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\User;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;
use Filament\Forms\Components\Repeater;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The page for one ledger entry, opened by a signed-in member of staff.
 */
function viewGift(Gift $gift, ?User $staff = null): Testable
{
    Repeater::fake();

    return Livewire::actingAs($staff ?? User::factory()->create())
        ->test(ViewGift::class, ['record' => $gift->getRouteKey()]);
}

/**
 * The ledger columns of a gift, to show that an action left them alone.
 *
 * @return array<string, mixed>
 */
function ledgerColumns(Gift $gift): array
{
    return $gift->refresh()->only([
        'donor_id', 'amount_cents', 'tax_deductible_cents', 'fair_market_value_cents', 'currency',
        'gift_date', 'payment_method', 'check_number', 'status', 'posted_at', 'posted_by', 'entry_type',
    ]);
}

it('locks a posted gift: it offers corrections and attribution, not editing', function () {
    $gift = recordGift(Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), 25_000);

    viewGift($gift)
        ->assertSee('$250.00 from Ada Lovelace')
        ->assertSee('Posted. The amount, date, and funds are locked; correct them by reversing or adjusting.')
        ->assertActionHidden('post')
        ->assertActionHidden('editDraft')
        ->assertActionHidden('discard')
        ->assertActionVisible('editAttribution')
        ->assertActionVisible('adjust')
        ->assertActionVisible('reverse');
});

it('leaves the accounting fields out of the attribution form', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000);

    viewGift($gift)
        ->mountAction('editAttribution')
        ->assertFormFieldExists('memo')
        ->assertFormFieldExists('has_soft_credits')
        ->assertFormFieldExists('has_tribute')
        ->assertFormFieldExists('is_anonymous')
        ->assertFormFieldDoesNotExist('amount')
        ->assertFormFieldDoesNotExist('gift_date')
        ->assertFormFieldDoesNotExist('donor_id')
        ->assertFormFieldDoesNotExist('fund_id')
        ->assertFormFieldDoesNotExist('payment_method');
});

it('edits the attribution of a posted gift without adding to or changing the ledger', function () {
    [$donor, $spouse] = Constituent::factory()->count(2)->create()->all();
    $staff = User::factory()->create();
    $gift = recordGift($donor, 25_000, memo: 'Mailed check');
    $before = ledgerColumns($gift);

    viewGift($gift, $staff)
        ->mountAction('editAttribution')
        ->assertSchemaStateSet(['memo' => 'Mailed check', 'has_soft_credits' => false, 'has_tribute' => false, 'is_anonymous' => false])
        ->fillForm([
            'has_soft_credits' => true,
            'soft_credits' => [['constituent_id' => $spouse->id, 'type' => SoftCreditType::HouseholdMember->value, 'amount' => '100.00']],
            'has_tribute' => true,
            'tribute_type' => TributeType::InHonorOf->value,
            'honoree_name' => 'Grace Hopper',
            'is_anonymous' => true,
            'memo' => 'For Grace\'s retirement',
        ])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Attribution updated')
        ->assertRedirect(GiftResource::getUrl('view', ['record' => $gift]));

    expect(ledgerColumns($gift))->toEqual($before)
        ->and(Gift::query()->count())->toBe(1)
        ->and($gift->memo)->toBe('For Grace\'s retirement')
        ->and($gift->is_anonymous)->toBeTrue()
        ->and($gift->softCredits()->sole()->only(['constituent_id', 'type', 'amount_cents', 'created_by']))->toBe([
            'constituent_id' => $spouse->id,
            'type' => SoftCreditType::HouseholdMember,
            'amount_cents' => 10_000,
            'created_by' => $staff->id,
        ])
        ->and($gift->tribute()->sole()->only(['type', 'honoree_name']))->toBe(['type' => TributeType::InHonorOf, 'honoree_name' => 'Grace Hopper']);
});

it('fills the attribution form from the gift and removes what is switched off', function () {
    [$donor, $solicitor] = Constituent::factory()->count(2)->create()->all();
    $gift = recordGift($donor, 25_000, softCredits: [new SoftCreditData($solicitor, SoftCreditType::Solicitor, 5_000)]);

    viewGift($gift)
        ->mountAction('editAttribution')
        ->assertSchemaStateSet(['has_soft_credits' => true])
        ->fillForm(['has_soft_credits' => false])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect($gift->softCredits()->count())->toBe(0);
});

it('reverses a posted gift in full with a new negative entry', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $staff = User::factory()->create();
    $gift = recordGift(Constituent::factory()->create(), 25_000);
    $before = ledgerColumns($gift);

    viewGift($gift, $staff)
        ->mountAction('reverse')
        ->assertSchemaStateSet(['reversed_on' => '2026-12-12'])
        ->assertMountedActionModalSee('Leave blank to reverse $250.00.')
        ->fillForm(['reason' => ReversalReason::ReturnedPayment->value, 'memo' => 'The bank returned the check'])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Gift reversed')
        ->assertRedirect(GiftResource::getUrl('view', ['record' => $gift]));

    $reversal = Gift::query()->where('entry_type', GiftEntryType::Reversal)->sole();

    expect(ledgerColumns($gift))->toEqual($before)
        ->and($reversal->only(['reverses_gift_id', 'amount_cents', 'tax_deductible_cents', 'reversal_reason', 'status', 'memo', 'created_by']))->toBe([
            'reverses_gift_id' => $gift->id,
            'amount_cents' => -25_000,
            'tax_deductible_cents' => -25_000,
            'reversal_reason' => ReversalReason::ReturnedPayment,
            'status' => GiftStatus::Posted,
            'memo' => 'The bank returned the check',
            'created_by' => $staff->id,
        ])
        ->and($reversal->gift_date->toDateString())->toBe('2026-12-12')
        ->and($gift->ledgerStatus())->toBe(LedgerStatus::Reversed)
        ->and(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(0);
});

it('reverses part of a posted gift and leaves the rest standing', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000);

    viewGift($gift)
        ->callAction('reverse', data: ['reason' => ReversalReason::Refund->value, 'amount' => '40.50', 'reversed_on' => '2026-12-05'])
        ->assertHasNoErrors()
        ->assertNotified('Gift reversed');

    expect(Gift::query()->where('reverses_gift_id', $gift->id)->sole()->amount_cents)->toBe(-4_050)
        ->and($gift->refresh()->ledgerStatus())->toBe(LedgerStatus::PartlyReversed)
        ->and($gift->standingCents())->toBe(20_950)
        ->and(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(20_950);

    viewGift($gift)
        ->assertActionVisible('reverse')
        ->mountAction('reverse')
        ->assertMountedActionModalSee('Leave blank to reverse $209.50.');
});

it('refuses to reverse more than still stands', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000);

    viewGift($gift)
        ->callAction('reverse', data: ['reason' => ReversalReason::Refund->value, 'amount' => '250.01', 'reversed_on' => '2026-12-05'])
        ->assertNotified('That could not be saved')
        ->assertActionHalted('reverse')
        ->assertNoRedirect();

    expect(Gift::query()->count())->toBe(1)
        ->and($gift->refresh()->ledgerStatus())->toBe(LedgerStatus::Posted);
});

it('needs a reason for a reversal', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000);

    viewGift($gift)
        ->callAction('reverse', data: ['reversed_on' => '2026-12-05'])
        ->assertHasFormErrors(['reason' => 'required']);

    expect(Gift::query()->count())->toBe(1);
});

it('offers no corrections once a gift is reversed in full', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000);
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund);

    viewGift($gift)
        ->assertSee('Posted and reversed in full.')
        ->assertActionHidden('reverse')
        ->assertActionHidden('adjust')
        ->assertActionVisible('editAttribution');
});

it('offers nothing on a reversal entry', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000);
    $reversal = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund);

    viewGift($reversal)
        ->assertSee('A reversal. It cannot be changed.')
        ->assertActionHidden('post')
        ->assertActionHidden('editDraft')
        ->assertActionHidden('discard')
        ->assertActionHidden('editAttribution')
        ->assertActionHidden('adjust')
        ->assertActionHidden('reverse');
});

it('adjusts a posted gift by reversing it and recording a corrected entry', function () {
    $staff = User::factory()->create();
    $donor = Constituent::factory()->create();
    [$wrongFund, $rightFund] = Fund::factory()->count(2)->create()->all();
    $gift = recordGift($donor, 25_000, giftDate: '2026-11-03', checkNumber: '4410', designations: [new DesignationData($wrongFund)]);
    $before = ledgerColumns($gift);

    $page = viewGift($gift, $staff)
        ->mountAction('adjust')
        ->assertSchemaStateSet([
            'donor_id' => $donor->id,
            'amount' => '250.00',
            'gift_date' => '2026-11-03',
            'payment_method' => PaymentMethod::Check,
            'check_number' => '4410',
            'fund_id' => $wrongFund->id,
            'split' => false,
        ])
        ->fillForm(['amount' => '275.00', 'fund_id' => $rightFund->id, 'adjustment_memo' => 'Keyed as 250 and to the wrong fund'])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Gift adjusted');

    $reversal = Gift::query()->where('reverses_gift_id', $gift->id)->sole();
    $replacement = Gift::query()->where('replaces_gift_id', $gift->id)->sole();

    $page->assertRedirect(GiftResource::getUrl('view', ['record' => $replacement]));

    expect(ledgerColumns($gift))->toEqual($before)
        ->and($reversal->amount_cents)->toBe(-25_000)
        ->and($replacement->only(['donor_id', 'amount_cents', 'tax_deductible_cents', 'status', 'entry_type', 'check_number', 'created_by']))->toBe([
            'donor_id' => $donor->id,
            'amount_cents' => 27_500,
            'tax_deductible_cents' => 27_500,
            'status' => GiftStatus::Posted,
            'entry_type' => GiftEntryType::Gift,
            'check_number' => '4410',
            'created_by' => $staff->id,
        ])
        ->and($replacement->gift_date->toDateString())->toBe('2026-11-03')
        ->and($replacement->designations()->sole()->only(['fund_id', 'amount_cents']))->toBe(['fund_id' => $rightFund->id, 'amount_cents' => 27_500])
        ->and(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(27_500)
        ->and(app(RevenueService::class)->byFund(Period::allTime())->pluck('revenueCents', 'fundId')->all())->toBe([$wrongFund->id => 0, $rightFund->id => 27_500]);
});

it('adjusts a gift into a split across funds', function () {
    [$building, $general] = Fund::factory()->count(2)->create()->all();
    $gift = recordGift(Constituent::factory()->create(), 100_000, designations: [new DesignationData($general)]);

    viewGift($gift)
        ->mountAction('adjust')
        ->fillForm([
            'split' => true,
            'designations' => [
                ['fund_id' => $building->id, 'amount' => '750.00'],
                ['fund_id' => $general->id, 'amount' => '250.00'],
            ],
            'adjustment_memo' => 'The donor asked for a split',
        ])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(Gift::query()->where('replaces_gift_id', $gift->id)->sole()->designations()->orderBy('id')->pluck('amount_cents', 'fund_id')->all())
        ->toBe([$building->id => 75_000, $general->id => 25_000]);
});

it('needs a reason for an adjustment and a split that adds up', function () {
    [$building, $general] = Fund::factory()->count(2)->create()->all();
    $gift = recordGift(Constituent::factory()->create(), 100_000);

    viewGift($gift)
        ->mountAction('adjust')
        ->fillForm([
            'split' => true,
            'designations' => [
                ['fund_id' => $building->id, 'amount' => '750.00'],
                ['fund_id' => $general->id, 'amount' => '200.00'],
            ],
        ])
        ->callMountedAction()
        ->assertHasFormErrors([
            'adjustment_memo' => 'required',
            'designations' => 'The designations total $950.00, but the gift is $1,000.00.',
        ]);

    expect(Gift::query()->count())->toBe(1);
});

it('does not offer to adjust a gift that was already replaced', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000);

    viewGift($gift)->callAction('adjust', data: ['amount' => '300', 'adjustment_memo' => 'Keyed wrong']);

    viewGift($gift)->assertActionHidden('adjust')->assertActionHidden('reverse');
});

it('lets a draft be edited, posted, or discarded, and nothing else', function () {
    $draft = recordGift(Constituent::factory()->create(), 25_000, asDraft: true);

    viewGift($draft)
        ->assertSee('Draft. Not yet in the ledger.')
        ->assertActionVisible('post')
        ->assertActionVisible('editDraft')
        ->assertActionVisible('discard')
        ->assertActionHidden('editAttribution')
        ->assertActionHidden('adjust')
        ->assertActionHidden('reverse');
});

it('edits a draft in place', function () {
    $fund = Fund::factory()->create();
    $draft = recordGift(Constituent::factory()->create(), 25_000, asDraft: true, designations: [new DesignationData($fund)]);

    viewGift($draft)
        ->mountAction('editDraft')
        ->assertSchemaStateSet(['amount' => '250.00', 'fund_id' => $fund->id])
        ->fillForm(['amount' => '310.10', 'payment_method' => PaymentMethod::Cash->value, 'memo' => 'Recounted'])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Draft saved');

    expect(Gift::query()->sole()->only(['id', 'amount_cents', 'payment_method', 'memo', 'status']))->toBe([
        'id' => $draft->id,
        'amount_cents' => 31_010,
        'payment_method' => PaymentMethod::Cash,
        'memo' => 'Recounted',
        'status' => GiftStatus::Draft,
    ])->and($draft->designations()->sole()->only(['fund_id', 'amount_cents']))->toBe(['fund_id' => $fund->id, 'amount_cents' => 31_010]);
});

it('posts a draft', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $staff = User::factory()->create();
    $draft = recordGift(Constituent::factory()->create(), 25_000, asDraft: true);

    viewGift($draft, $staff)
        ->callAction('post')
        ->assertNotified('Gift posted')
        ->assertRedirect(GiftResource::getUrl('view', ['record' => $draft]));

    expect($draft->refresh()->only(['status', 'posted_by']))->toBe(['status' => GiftStatus::Posted, 'posted_by' => $staff->id])
        ->and($draft->posted_at?->toDateTimeString())->toBe('2026-12-12 10:00:00')
        ->and(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(25_000);
});

it('leaves a draft that belongs to a batch to be posted with its batch', function () {
    $draft = Gift::factory()->designatedTo(Fund::factory()->create())->create(['batch_id' => GiftBatch::factory()]);

    viewGift($draft)->assertActionHidden('post')->assertActionVisible('editDraft');
});

it('discards a draft', function () {
    $draft = recordGift(Constituent::factory()->create(), 25_000, asDraft: true);

    viewGift($draft)
        ->callAction('discard')
        ->assertNotified('Draft discarded')
        ->assertRedirect(GiftResource::getUrl());

    $this->assertDatabaseCount('gifts', 0);
});

it('shows the gift, its designations, soft credits, and receipt', function () {
    $donor = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $spouse = Constituent::factory()->create(['first_name' => 'William', 'last_name' => 'King']);
    $fund = Fund::factory()->create(['name' => 'Building Fund']);
    $gift = recordGift(
        $donor,
        25_000,
        giftDate: '2026-11-03',
        checkNumber: '4410',
        fairMarketValueCents: 8_500,
        memo: 'Gala table',
        designations: [new DesignationData($fund)],
        softCredits: [new SoftCreditData($spouse, SoftCreditType::HouseholdMember)],
    );
    acknowledge($gift)->update(['receipt_number' => 1042]);

    $this->actingAs(User::factory()->create())
        ->get(GiftResource::getUrl('view', ['record' => $gift]))
        ->assertOk()
        ->assertSeeInOrder(['$250.00', '$165.00', '$85.00', 'Ada Lovelace', 'November 3, 2026', 'Check', '4410'])
        ->assertSeeInOrder(['Designations', 'Building Fund', '$250.00'])
        ->assertSeeInOrder(['Soft credits', 'William King', 'Household member', '$250.00'])
        ->assertSee('#1042')
        ->assertSee('Gala table');
});
