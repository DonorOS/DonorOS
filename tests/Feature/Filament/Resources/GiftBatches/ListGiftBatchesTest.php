<?php

declare(strict_types=1);

use App\Enums\GiftBatchStatus;
use App\Enums\PaymentMethod;
use App\Filament\Resources\GiftBatches\GiftBatchResource;
use App\Filament\Resources\GiftBatches\Pages\ListGiftBatches;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\GiftBatch;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The list of batches, opened by a signed-in member of staff.
 */
function listBatches(?User $staff = null): Testable
{
    return Livewire::actingAs($staff ?? User::factory()->create())->test(ListGiftBatches::class);
}

it('lists batches with what has been entered against the control totals', function () {
    $batch = GiftBatch::factory()->expecting(3, 45_000)->create(['name' => 'Monday mail', 'deposit_date' => '2026-12-14']);
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 15_000, batch: $batch);
    $posted = GiftBatch::factory()->posted()->create(['name' => 'Gala checks']);

    listBatches()
        ->assertCanSeeTableRecords([$batch, $posted])
        ->assertTableColumnStateSet('gifts_count', 2, $batch)
        ->assertTableColumnFormattedStateSet('gifts_sum_amount_cents', '$250.00', $batch)
        ->assertTableColumnFormattedStateSet('expected_total_cents', '$450.00', $batch)
        ->assertTableColumnFormattedStateSet('gifts_sum_amount_cents', '$0.00', $posted)
        ->assertSee(['Monday mail', 'Dec 14, 2026', 'Gala checks']);
});

it('opens a batch as a saved record and goes straight to entry', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $staff = User::factory()->create();
    $fund = Fund::factory()->create();

    $page = listBatches($staff)
        ->mountAction('openBatch')
        ->assertSchemaStateSet(['deposit_date' => '2026-12-12', 'default_payment_method' => PaymentMethod::Check->value])
        ->fillForm([
            'name' => 'Monday mail',
            'default_fund_id' => $fund->id,
            'expected_count' => 50,
            'expected_total' => '12,500.00',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $batch = GiftBatch::query()->sole();

    $page->assertRedirect(GiftBatchResource::getUrl('enter', ['record' => $batch]));

    expect($batch->only(['name', 'currency', 'default_fund_id', 'expected_count', 'expected_total_cents', 'created_by']))->toBe([
        'name' => 'Monday mail',
        'currency' => 'USD',
        'default_fund_id' => $fund->id,
        'expected_count' => 50,
        'expected_total_cents' => 1_250_000,
        'created_by' => $staff->id,
    ])
        ->and([$batch->status, $batch->default_payment_method, $batch->deposit_date?->toDateString()])
        ->toBe([GiftBatchStatus::Open, PaymentMethod::Check, '2026-12-12']);
});

it('opens a batch without a name or control totals', function () {
    listBatches()->callAction('openBatch')->assertHasNoFormErrors();

    expect(GiftBatch::query()->sole()->only(['name', 'expected_count', 'expected_total_cents']))->toBe([
        'name' => null,
        'expected_count' => null,
        'expected_total_cents' => null,
    ]);
});

it('does not offer stock or in-kind as the payment method of a batch', function () {
    listBatches()
        ->callAction('openBatch', data: ['default_payment_method' => PaymentMethod::Stock->value])
        ->assertHasFormErrors(['default_payment_method']);

    $this->assertDatabaseCount('gift_batches', 0);
});

it('reaches batches from a tab on the gifts ledger, under the same sidebar item', function () {
    $this->actingAs(User::factory()->create());

    $this->get(GiftResource::getUrl())
        ->assertOk()
        ->assertSee(GiftBatchResource::getUrl(), escape: false);

    $this->get(GiftBatchResource::getUrl())
        ->assertOk()
        ->assertSeeInOrder(['Ledger', 'Batches'])
        ->assertSee('No batches yet')
        ->assertDontSee('fi-sidebar-item-active', escape: false);
});

it('marks a batch opened through an AI connection', function () {
    $prepared = GiftBatch::factory()->create(['name' => 'Mail received December 14', 'created_via' => 'Claude']);
    $keyed = GiftBatch::factory()->create(['name' => 'Gala checks']);

    listBatches()
        ->assertCanSeeTableRecords([$prepared, $keyed])
        ->assertTableColumnHasDescription('name', 'via Claude', $prepared)
        ->assertTableColumnDoesNotHaveDescription('name', 'via Claude', $keyed);
});
