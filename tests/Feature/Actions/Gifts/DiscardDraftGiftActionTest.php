<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\DiscardDraftGiftAction;
use App\Enums\SoftCreditType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;

it('deletes a draft with its designations and soft credits', function () {
    [$donor, $credited] = Constituent::factory()->count(2)->create()->all();
    $draft = recordGift($donor, 10_000, asDraft: true, softCredits: [new SoftCreditData($credited, SoftCreditType::Solicitor)]);

    app(DiscardDraftGiftAction::class)->handle($draft);

    $this->assertDatabaseCount('gifts', 0);
    $this->assertDatabaseCount('gift_designations', 0);
    $this->assertDatabaseCount('soft_credits', 0);
});

it('refuses to delete a posted gift', function () {
    $gift = recordGift(Constituent::factory()->create(), 10_000);

    expect(fn () => app(DiscardDraftGiftAction::class)->handle($gift))
        ->toThrow(InvariantViolationException::class, "Gift {$gift->id} is posted. Reverse it instead.");

    $this->assertDatabaseHas('gifts', ['id' => $gift->id, 'amount_cents' => 10_000]);
});
