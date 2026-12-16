<?php

declare(strict_types=1);

use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\GiftStatus;
use App\Enums\ImportType;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\GiftDesignation;
use App\Models\GiftTribute;
use App\Models\GivingPage;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Models\SoftCredit;
use Illuminate\Support\Facades\DB;

/*
 * These tests write to the tables directly, past the actions, to show that
 * PostgreSQL holds the ledger rules on its own.
 */

it('refuses a gift that is inserted already posted', function () {
    expectDatabaseToRefuse(
        fn () => Gift::factory()->create(['status' => GiftStatus::Posted, 'posted_at' => now()]),
        'gifts are inserted as drafts and posted by update',
    );

    $this->assertDatabaseCount('gifts', 0);
});

it('refuses to post a gift whose designations do not total its amount', function (array $amounts, int $designatedCents) {
    $gift = Gift::factory()->create(['amount_cents' => 10_000]);
    foreach ($amounts as $amountCents) {
        GiftDesignation::factory()->create(['gift_id' => $gift->id, 'amount_cents' => $amountCents]);
    }

    expectDatabaseToRefuse(
        fn () => DB::table('gifts')->where('id', $gift->id)->update(['status' => 'posted', 'posted_at' => now()]),
        "gift {$gift->id} cannot be posted: designations total {$designatedCents} but the gift amount is 10000",
    );

    $this->assertDatabaseHas('gifts', ['id' => $gift->id, 'status' => GiftStatus::Draft]);
})->with([
    'one cent short' => [[9_999], 9_999],
    'one cent over' => [[6_000, 4_001], 10_001],
    'no designations' => [[], 0],
    'the right total with a negative part' => [[15_000, -5_000], 10_000],
]);

it('posts a gift whose designations total its amount', function () {
    $gift = Gift::factory()->create(['amount_cents' => 10_000]);
    GiftDesignation::factory()->create(['gift_id' => $gift->id, 'amount_cents' => 6_000]);
    GiftDesignation::factory()->create(['gift_id' => $gift->id, 'amount_cents' => 4_000]);

    DB::table('gifts')->where('id', $gift->id)->update(['status' => 'posted', 'posted_at' => now()]);

    $this->assertDatabaseHas('gifts', ['id' => $gift->id, 'status' => GiftStatus::Posted]);
});

it('refuses a change to the accounting values of a posted gift', function (Closure $change) {
    $gift = Gift::factory()->posted()->create(['amount_cents' => 10_000, 'gift_date' => '2026-03-15']);
    $before = (array) DB::table('gifts')->where('id', $gift->id)->first();

    expectDatabaseToRefuse(
        fn () => DB::table('gifts')->where('id', $gift->id)->update($change()),
        "posted gift {$gift->id} is immutable; record a reversal instead",
    );

    expect((array) DB::table('gifts')->where('id', $gift->id)->first())->toBe($before);
})->with([
    'the amount' => [fn () => ['amount_cents' => 9_000, 'tax_deductible_cents' => 9_000]],
    'the donor' => [fn () => ['donor_id' => Constituent::factory()->create()->id]],
    'the gift date' => [fn () => ['gift_date' => '2026-03-16']],
    'the currency' => [fn () => ['currency' => 'CAD']],
    'the benefit value' => [fn () => ['fair_market_value_cents' => 2_000, 'tax_deductible_cents' => 8_000]],
    'the deductible amount' => [fn () => ['tax_deductible_cents' => 0]],
    'the payment method' => [fn () => ['payment_method' => 'cash']],
    'the check number' => [fn () => ['check_number' => '1042']],
    'the processor identifiers' => [fn () => ['processor' => 'stripe', 'processor_payment_id' => 'pi_example_2']],
    'the description of what was given' => [fn () => ['asset_description' => 'A painting']],
    'the batch' => [fn () => ['batch_id' => GiftBatch::factory()->posted()->create()->id]],
    'the giving page it was made on' => [fn () => ['giving_page_id' => GivingPage::factory()->create()->id]],
    'whether it was acknowledged before it was imported' => [fn () => ['acknowledged_elsewhere' => true]],
    'the kind of entry' => [fn () => ['entry_type' => 'reversal']],
    'back to a draft' => [fn () => ['status' => 'draft', 'posted_at' => null]],
    'the time it was posted' => [fn () => ['posted_at' => '2020-01-01 00:00:00+00']],
]);

it('lets fundraising attribution on a posted gift be edited', function (Closure $change) {
    $gift = Gift::factory()->posted()->create();
    $change = $change($gift);

    DB::table('gifts')->where('id', $gift->id)->update($change);

    $this->assertDatabaseHas('gifts', ['id' => $gift->id, ...$change]);
})->with([
    'the pledge it pays' => [fn (Gift $gift) => ['pledge_id' => Pledge::factory()->create(['constituent_id' => $gift->donor_id])->id]],
    'the recurring plan it came from' => [fn (Gift $gift) => ['recurring_plan_id' => RecurringPlan::factory()->create(['constituent_id' => $gift->donor_id])->id]],
    'whether it is anonymous' => [fn () => ['is_anonymous' => true]],
    'its memo' => [fn () => ['memo' => 'Changed after posting']],
]);

it('keeps the memo of a posted reversal frozen', function () {
    $gift = recordGift(Constituent::factory()->create(), 10_000);
    $reversal = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, memo: 'Refunded at the request of the donor');

    expectDatabaseToRefuse(
        fn () => DB::table('gifts')->where('id', $reversal->id)->update(['memo' => 'Rewritten later']),
        "posted gift {$reversal->id} is immutable; record a reversal instead",
    );

    $this->assertDatabaseHas('gifts', ['id' => $reversal->id, 'memo' => 'Refunded at the request of the donor']);
});

it('freezes a gift and a refund that an import recorded, as it freezes any other', function () {
    defaultFund('General Operating Fund');
    $building = Fund::factory()->create(['name' => 'Building Fund']);
    importedDonor('C-1');

    // One gift from two rows, to two funds, and a part refund of it.
    runImport(checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Fund,Refund Of\nC-1,G-1,100,3/15/2024,Building Fund,\nC-1,G-1,50,3/15/2024,,\n,R-1,-30,4/1/2024,,G-1\n"));

    [$gift, $refund] = Gift::query()->orderBy('id')->get()->all();
    $before = DB::table('gift_designations')->orderBy('id')->get(['gift_id', 'fund_id', 'amount_cents'])->map(fn (object $line): array => (array) $line)->all();

    expect([$gift->amount_cents, $refund->amount_cents, $refund->reverses_gift_id])->toBe([15_000, -3_000, $gift->id]);

    expectDatabaseToRefuse(
        fn () => DB::table('gifts')->where('id', $gift->id)->update(['amount_cents' => 14_000, 'tax_deductible_cents' => 14_000]),
        "posted gift {$gift->id} is immutable; record a reversal instead",
    );
    expectDatabaseToRefuse(
        fn () => DB::table('gifts')->where('id', $refund->id)->update(['gift_date' => '2024-05-01']),
        "posted gift {$refund->id} is immutable; record a reversal instead",
    );
    expectDatabaseToRefuse(
        fn () => DB::table('gift_designations')->where('gift_id', $gift->id)->where('fund_id', $building->id)->update(['amount_cents' => 9_000]),
        "designations of posted gift {$gift->id} are immutable",
    );
    expectDatabaseToRefuse(
        fn () => DB::table('gift_designations')->where('gift_id', $refund->id)->delete(),
        "designations of posted gift {$refund->id} are immutable",
    );
    expectDatabaseToRefuse(fn () => DB::table('gifts')->where('id', $refund->id)->delete(), "posted gift {$refund->id} cannot be deleted");

    expect(DB::table('gift_designations')->orderBy('id')->get(['gift_id', 'fund_id', 'amount_cents'])->map(fn (object $line): array => (array) $line)->all())->toBe($before)
        ->and((int) DB::table('gifts')->sum('amount_cents'))->toBe(12_000);
});

it('lets custom fields on a posted gift be edited', function () {
    $gift = Gift::factory()->posted()->create();

    $gift->update(['custom_fields' => ['appeal_code' => 'SPRING-26']]);

    expect($gift->refresh()->custom_fields)->toBe(['appeal_code' => 'SPRING-26'])
        ->and($gift->isPosted())->toBeTrue();
});

it('refuses to delete a posted gift', function () {
    $gift = Gift::factory()->posted()->create();

    expectDatabaseToRefuse(fn () => $gift->delete(), "posted gift {$gift->id} cannot be deleted");

    $this->assertModelExists($gift);
});

it('refuses a change to the designations of a posted gift', function (Closure $change) {
    $gift = Gift::factory()->posted()->create(['amount_cents' => 10_000]);
    $designation = $gift->designations()->sole();

    expectDatabaseToRefuse(fn () => $change($designation), "designations of posted gift {$gift->id} are immutable");

    $this->assertDatabaseCount('gift_designations', 1);
    $this->assertDatabaseHas('gift_designations', [
        'id' => $designation->id,
        'gift_id' => $gift->id,
        'fund_id' => $designation->fund_id,
        'amount_cents' => 10_000,
    ]);
})->with([
    'its amount' => [fn (GiftDesignation $row) => DB::table('gift_designations')->where('id', $row->id)->update(['amount_cents' => 9_000])],
    'its fund' => [fn (GiftDesignation $row) => DB::table('gift_designations')->where('id', $row->id)->update(['fund_id' => Fund::factory()->create()->id])],
    'the gift it belongs to' => [fn (GiftDesignation $row) => DB::table('gift_designations')->where('id', $row->id)->update(['gift_id' => Gift::factory()->create()->id])],
    'removing it' => [fn (GiftDesignation $row) => DB::table('gift_designations')->where('id', $row->id)->delete()],
    'adding another' => [fn (GiftDesignation $row) => DB::table('gift_designations')->insert([
        'gift_id' => $row->gift_id,
        'fund_id' => $row->fund_id,
        'amount_cents' => 500,
    ])],
]);

it('refuses to move a draft\'s designation onto a posted gift', function () {
    $posted = Gift::factory()->posted()->create();
    $stray = GiftDesignation::factory()->create();

    expectDatabaseToRefuse(
        fn () => DB::table('gift_designations')->where('id', $stray->id)->update(['gift_id' => $posted->id]),
        "designations of posted gift {$posted->id} are immutable",
    );
});

it('lets the campaign of a posted gift\'s designation be changed', function () {
    $gift = Gift::factory()->posted()->create();
    $designation = $gift->designations()->sole();
    $appeal = Campaign::factory()->create();

    $designation->update(['campaign_id' => $appeal->id]);

    $this->assertDatabaseHas('gift_designations', ['id' => $designation->id, 'campaign_id' => $appeal->id]);
});

it('lets recognition on a posted gift be added and changed', function () {
    $gift = Gift::factory()->posted()->create(['amount_cents' => 10_000]);

    $softCredit = SoftCredit::factory()->type(SoftCreditType::Solicitor)->create(['gift_id' => $gift->id]);
    $softCredit->update(['amount_cents' => 4_000]);
    $tribute = GiftTribute::factory()->create(['gift_id' => $gift->id]);
    $tribute->update(['honoree_name' => 'Rosa Morales']);

    $this->assertDatabaseHas('soft_credits', ['id' => $softCredit->id, 'amount_cents' => 4_000]);
    $this->assertDatabaseHas('gift_tributes', ['id' => $tribute->id, 'honoree_name' => 'Rosa Morales']);
});

it('leaves a draft and its designations free to change and to delete', function () {
    $draft = Gift::factory()->create(['amount_cents' => 10_000]);
    $designation = GiftDesignation::factory()->create(['gift_id' => $draft->id, 'amount_cents' => 10_000]);

    DB::table('gifts')->where('id', $draft->id)->update(['amount_cents' => 12_000, 'tax_deductible_cents' => 12_000]);
    $designation->update(['amount_cents' => 12_000, 'fund_id' => Fund::factory()->create()->id]);
    $draft->delete();

    $this->assertModelMissing($draft);
    $this->assertModelMissing($designation);
});
