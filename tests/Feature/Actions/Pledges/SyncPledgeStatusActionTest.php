<?php

declare(strict_types=1);

use App\Actions\Pledges\SyncPledgeStatusAction;
use App\Enums\PledgeStatus;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\Pledge;

/**
 * A posted installment recorded without the posting action, so that the
 * pledge's status is left for the test to bring up to date.
 */
function postedInstallment(Pledge $pledge, int $amountCents): Gift
{
    return Gift::factory()->designatedTo(Fund::factory()->create())->posted()->create([
        'donor_id' => $pledge->constituent_id,
        'amount_cents' => $amountCents,
        'pledge_id' => $pledge->id,
    ]);
}

it('brings a pledge\'s status in line with what has been received', function (PledgeStatus $from, int $receivedCents, PledgeStatus $expected) {
    $pledge = Pledge::factory()->status($from)->create(['total_cents' => 50_000]);
    postedInstallment($pledge, $receivedCents);

    $synced = app(SyncPledgeStatusAction::class)->handle($pledge);

    expect($synced->status)->toBe($expected);
    $this->assertDatabaseHas('pledges', ['id' => $pledge->id, 'status' => $expected]);
})->with([
    'active and paid in full' => [PledgeStatus::Active, 50_000, PledgeStatus::Fulfilled],
    'active with a balance' => [PledgeStatus::Active, 49_999, PledgeStatus::Active],
    'fulfilled and still paid in full' => [PledgeStatus::Fulfilled, 50_000, PledgeStatus::Fulfilled],
    'fulfilled with a balance reopened' => [PledgeStatus::Fulfilled, 30_000, PledgeStatus::Active],
    'written off, though paid in full' => [PledgeStatus::WrittenOff, 50_000, PledgeStatus::WrittenOff],
    'canceled, though paid in full' => [PledgeStatus::Canceled, 50_000, PledgeStatus::Canceled],
]);
