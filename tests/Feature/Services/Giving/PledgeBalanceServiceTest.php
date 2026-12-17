<?php

declare(strict_types=1);

use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Models\Pledge;
use App\Services\Giving\PledgeBalanceService;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\SampleLedger;

it('reports what was pledged, what was received, and what remains', function () {
    $ledger = SampleLedger::create();

    $balance = app(PledgeBalanceService::class)->for($ledger->pledge);

    expect($balance->pledgedCents)->toBe(500_000)
        ->and($balance->receivedCents)->toBe(100_000)
        ->and($balance->remainingCents)->toBe(400_000)
        ->and($balance->isFulfilled)->toBeFalse();
});

it('counts every posted installment that names the pledge', function () {
    $pledge = Pledge::factory()->create(['total_cents' => 120_000]);
    recordGift($pledge->constituent, 10_000, giftDate: '2026-01-15', pledge: $pledge);
    recordGift($pledge->constituent, 10_000, giftDate: '2026-02-15', pledge: $pledge);
    recordGift($pledge->constituent, 10_000, giftDate: '2026-03-15', pledge: $pledge);

    $balance = app(PledgeBalanceService::class)->for($pledge);

    expect($balance->receivedCents)->toBe(30_000)
        ->and($balance->remainingCents)->toBe(90_000);
});

it('leaves out gifts that do not name the pledge and installments still in draft', function () {
    $pledge = Pledge::factory()->create(['total_cents' => 120_000]);
    recordGift($pledge->constituent, 10_000, pledge: $pledge);
    recordGift($pledge->constituent, 25_000);
    recordGift($pledge->constituent, 40_000, pledge: $pledge, asDraft: true);

    $balance = app(PledgeBalanceService::class)->for($pledge);

    expect($balance->receivedCents)->toBe(10_000);
});

it('reopens the balance when an installment is refunded', function () {
    $pledge = Pledge::factory()->create(['total_cents' => 120_000]);
    recordGift($pledge->constituent, 10_000, pledge: $pledge);
    $returned = recordGift($pledge->constituent, 10_000, pledge: $pledge);
    app(ReverseGiftAction::class)->handle($returned, ReversalReason::ReturnedPayment);

    $balance = app(PledgeBalanceService::class)->for($pledge);

    expect($balance->receivedCents)->toBe(10_000)
        ->and($balance->remainingCents)->toBe(110_000);
});

it('gives the balance of each of many pledges in one query, as it gives one', function () {
    [$paid, $refunded, $untouched] = Pledge::factory()->count(3)->create(['total_cents' => 100_000])->all();
    recordGift($paid->constituent, 30_000, pledge: $paid);
    recordGift($paid->constituent, 20_000, pledge: $paid, asDraft: true);
    recordGift($refunded->constituent, 10_000, pledge: $refunded);
    app(ReverseGiftAction::class)->handle(recordGift($refunded->constituent, 15_000, pledge: $refunded), ReversalReason::ReturnedPayment);
    $service = app(PledgeBalanceService::class);

    DB::enableQueryLog();
    $balances = $service->forPledges([$paid, $refunded, $untouched]);
    $queries = count(DB::getQueryLog());

    expect($queries)->toBe(1)
        ->and(array_map(fn ($balance): array => [$balance->pledgeId, $balance->receivedCents, $balance->remainingCents], $balances))->toBe([
            $paid->id => [$paid->id, 30_000, 70_000],
            $refunded->id => [$refunded->id, 10_000, 90_000],
            $untouched->id => [$untouched->id, 0, 100_000],
        ])
        ->and($balances[$refunded->id])->toEqual($service->for($refunded))
        ->and($service->forPledges([]))->toBe([]);
});

it('treats a pledge as fulfilled once nothing remains', function (int $receivedCents, int $remainingCents, bool $isFulfilled) {
    $pledge = Pledge::factory()->create(['total_cents' => 50_000]);
    recordGift($pledge->constituent, $receivedCents, pledge: $pledge);

    $balance = app(PledgeBalanceService::class)->for($pledge);

    expect($balance->remainingCents)->toBe($remainingCents)
        ->and($balance->isFulfilled)->toBe($isFulfilled);
})->with([
    'one cent short' => [49_999, 1, false],
    'paid exactly' => [50_000, 0, true],
    'overpaid' => [60_000, -10_000, true],
]);
