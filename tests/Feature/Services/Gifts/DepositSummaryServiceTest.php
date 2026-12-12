<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Enums\PaymentMethod;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\GiftBatch;
use App\Services\Gifts\Data\DepositLine;
use App\Services\Gifts\Data\FundSubtotal;
use App\Services\Gifts\DepositSummaryService;

it('lists a batch as a deposit, in check-number order, with the total to each fund', function () {
    $general = Fund::factory()->create(['name' => 'General Fund']);
    $building = Fund::factory()->create(['name' => 'Building Fund']);
    $batch = GiftBatch::factory()->create(['name' => 'Monday mail', 'deposit_date' => '2026-12-14']);
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $grace = Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);

    recordGift($ada, 10_000, batch: $batch, checkNumber: '1042', giftDate: '2026-12-12', designations: [new DesignationData($general)]);
    recordGift($grace, 25_000, batch: $batch, checkNumber: '987', giftDate: '2026-12-11', designations: [
        new DesignationData($general, 15_000),
        new DesignationData($building, 10_000),
    ]);
    recordGift($grace, 5_000, batch: $batch, paymentMethod: PaymentMethod::Cash, giftDate: '2026-12-12', designations: [new DesignationData($building)]);

    $deposit = app(DepositSummaryService::class)->for($batch);

    expect($deposit->batchName)->toBe('Monday mail')
        ->and($deposit->depositDate?->toDateString())->toBe('2026-12-14')
        ->and($deposit->count)->toBe(3)
        ->and($deposit->totalCents)->toBe(40_000)
        ->and(array_map(fn (DepositLine $line): array => [$line->checkNumber, $line->donorName, $line->paymentMethod, $line->giftDate, $line->funds, $line->amountCents], $deposit->lines))->toBe([
            [null, 'Grace Hopper', 'Cash', '2026-12-12', 'Building Fund', 5_000],
            ['987', 'Grace Hopper', 'Check', '2026-12-11', 'General Fund, Building Fund', 25_000],
            ['1042', 'Ada Lovelace', 'Check', '2026-12-12', 'General Fund', 10_000],
        ])
        ->and(collect($deposit->funds)->mapWithKeys(fn (FundSubtotal $fund): array => [$fund->fundName => $fund->totalCents])->all())->toEqualCanonicalizing([
            'General Fund' => 25_000,
            'Building Fund' => 15_000,
        ]);
});

it('names a batch by its number when it has no name', function () {
    $batch = GiftBatch::factory()->create(['name' => null]);

    expect(app(DepositSummaryService::class)->for($batch)->batchName)->toBe("Batch {$batch->id}");
});
