<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Filament\Resources\Gifts\GiftResource;
use App\Filament\Resources\Gifts\Pages\ListGifts;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The gift ledger, opened by a signed-in member of staff.
 */
function listGifts(): Testable
{
    return Livewire::actingAs(User::factory()->create())->test(ListGifts::class);
}

it('lists every ledger entry, newest first, with its status', function () {
    $donor = Constituent::factory()->create();
    $posted = recordGift($donor, 10_000, giftDate: '2026-01-10');
    $draft = recordGift($donor, 20_000, giftDate: '2026-02-10', asDraft: true);
    $partlyReversed = recordGift($donor, 30_000, giftDate: '2026-03-10');
    $reversed = recordGift($donor, 40_000, giftDate: '2026-04-10');
    $partial = app(ReverseGiftAction::class)->handle($partlyReversed, ReversalReason::Refund, amountCents: 5_000, reversedOn: '2026-05-10');
    $full = app(ReverseGiftAction::class)->handle($reversed, ReversalReason::ReturnedPayment, reversedOn: '2026-06-10');

    listGifts()
        ->assertCanSeeTableRecords([$full, $partial, $reversed, $partlyReversed, $draft, $posted], inOrder: true)
        ->assertTableColumnFormattedStateSet('ledger_status', 'Posted', record: $posted)
        ->assertTableColumnFormattedStateSet('ledger_status', 'Draft', record: $draft)
        ->assertTableColumnFormattedStateSet('ledger_status', 'Partly reversed', record: $partlyReversed)
        ->assertTableColumnFormattedStateSet('ledger_status', 'Reversed', record: $reversed)
        ->assertTableColumnFormattedStateSet('ledger_status', 'Reversal', record: $full)
        ->assertTableColumnFormattedStateSet('amount_cents', '-$400.00', record: $full)
        ->assertTableColumnFormattedStateSet('amount_cents', '$300.00', record: $partlyReversed);
});

it('shows the amount, the deductible amount, the method, and the split', function () {
    [$building, $general] = [Fund::factory()->create(['name' => 'Building Fund']), Fund::factory()->create(['name' => 'General Fund'])];
    $campaign = Campaign::factory()->create(['name' => 'Spring Gala']);
    $gift = recordGift(
        Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']),
        100_000,
        giftDate: '2026-05-02',
        checkNumber: '4410',
        fairMarketValueCents: 8_500,
        designations: [new DesignationData($building, 60_000, $campaign), new DesignationData($general, 40_000)],
    );

    listGifts()
        ->assertTableColumnFormattedStateSet('gift_date', 'May 2, 2026', record: $gift->getKey())
        ->assertTableColumnStateSet('donor.display_name', 'Ada Lovelace', record: $gift->getKey())
        ->assertTableColumnFormattedStateSet('amount_cents', '$1,000.00', record: $gift->getKey())
        ->assertTableColumnFormattedStateSet('tax_deductible_cents', '$915.00', record: $gift->getKey())
        ->assertTableColumnFormattedStateSet('payment_method', 'Check', record: $gift->getKey())
        ->assertTableColumnHasDescription('payment_method', 'No. 4410', $gift->getKey())
        ->assertTableColumnStateSet('designations.fund.name', ['Building Fund', 'General Fund'], record: $gift->getKey())
        ->assertTableColumnStateSet('designations.campaign.name', ['Spring Gala'], record: $gift->getKey());
});

it('shows the receipt number of an acknowledged gift and flags a standing gift without one', function () {
    $donor = Constituent::factory()->create();
    $waiting = recordGift($donor, 10_000);
    $receipted = recordGift($donor, 10_000);
    $draft = recordGift($donor, 10_000, asDraft: true);
    $reversed = recordGift($donor, 10_000);
    Receipt::factory()->create(['constituent_id' => $donor->id, 'receipt_number' => 1042])->gifts()->attach($receipted);
    $reversal = app(ReverseGiftAction::class)->handle($reversed, ReversalReason::Refund);

    listGifts()
        ->assertTableColumnStateSet('acknowledgment', 'Unacknowledged', record: $waiting)
        ->assertTableColumnStateSet('acknowledgment', '#1042', record: $receipted)
        ->assertTableColumnStateSet('acknowledgment', null, record: $draft)
        ->assertTableColumnStateSet('acknowledgment', null, record: $reversed)
        ->assertTableColumnStateSet('acknowledgment', null, record: $reversal);
});

it('filters to the gifts waiting to be acknowledged, as the Home page links to', function () {
    $donor = Constituent::factory()->create();
    $waiting = recordGift($donor, 11_100);
    $receipted = recordGift($donor, 22_200);
    $draft = recordGift($donor, 33_300, asDraft: true);
    acknowledge($receipted);

    listGifts()
        ->filterTable('acknowledgment', 'unacknowledged')
        ->assertCanSeeTableRecords([$waiting])
        ->assertCanNotSeeTableRecords([$receipted, $draft])
        ->filterTable('acknowledgment', 'acknowledged')
        ->assertCanSeeTableRecords([$receipted])
        ->assertCanNotSeeTableRecords([$waiting, $draft]);

    $this->actingAs(User::factory()->create())
        ->get(GiftResource::getUrl('index', ['filters' => ['acknowledgment' => ['value' => 'unacknowledged']]]))
        ->assertOk()
        ->assertSee('$111.00')
        ->assertDontSee('$222.00')
        ->assertDontSee('$333.00');
});

it('counts the ledger, and reads a page of the gifts waiting or acknowledged without counting them', function () {
    $donor = Constituent::factory()->create();
    foreach (range(1, 27) as $gift) {
        recordGift($donor, 5_000);
    }
    $this->actingAs(User::factory()->create());

    $this->get(GiftResource::getUrl('index'))->assertOk()->assertSee('Showing 1 to 25 of 27 results');

    DB::enableQueryLog();
    $this->get(GiftResource::getUrl('index', ['filters' => ['acknowledgment' => ['value' => 'unacknowledged']]]))
        ->assertOk()
        ->assertSee('Next')
        ->assertDontSee('Showing 1 to');
    $counts = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'count(*) as aggregate from "gifts"'));
    DB::disableQueryLog();
    DB::flushQueryLog();

    expect($counts)->toBeEmpty();
});

it('filters by draft or posted and by payment method', function () {
    $donor = Constituent::factory()->create();
    $check = recordGift($donor, 10_000);
    $cash = recordGift($donor, 10_000, paymentMethod: PaymentMethod::Cash);
    $draft = recordGift($donor, 10_000, asDraft: true);

    listGifts()
        ->filterTable('status', GiftStatus::Draft->value)
        ->assertCanSeeTableRecords([$draft])
        ->assertCanNotSeeTableRecords([$check, $cash])
        ->resetTableFilters()
        ->filterTable('payment_method', PaymentMethod::Cash->value)
        ->assertCanSeeTableRecords([$cash])
        ->assertCanNotSeeTableRecords([$check, $draft]);
});

it('searches by donor, check number, or the gateway\'s payment id', function (string $search, string $found) {
    $gifts = [
        'ada' => recordGift(Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), 10_000, checkNumber: '4410'),
        'grace' => recordGift(Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']), 10_000, paymentMethod: PaymentMethod::Card, processor: 'stripe', processorPaymentId: 'pi_3QxYz81'),
    ];

    listGifts()
        ->searchTable($search)
        ->assertCanSeeTableRecords([$gifts[$found]])
        ->assertCanNotSeeTableRecords(collect($gifts)->except($found));
})->with([
    'a donor name' => ['Lovelace', 'ada'],
    'a check number' => ['4410', 'ada'],
    'a payment id' => ['pi_3QxYz81', 'grace'],
]);

it('opens a gift from its row and records new gifts only through Quick Gift', function () {
    $gift = recordGift(Constituent::factory()->create(), 10_000);

    listGifts()
        ->assertActionDoesNotExist('create')
        ->assertSeeHtml(GiftResource::getUrl('view', ['record' => $gift]));

    expect(Gift::query()->count())->toBe(1);
});
