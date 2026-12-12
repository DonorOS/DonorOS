<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\Data\TributeData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Actions\Gifts\UpdateGiftAttributionAction;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Enums\TributeType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\User;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;

it('changes the recognition on a posted gift without touching the ledger', function () {
    [$donor, $spouse] = Constituent::factory()->count(2)->create()->all();
    $staff = User::factory()->create();
    $gift = recordGift($donor, 25_000, memo: 'Mailed check');
    $ledger = $gift->only(['amount_cents', 'tax_deductible_cents', 'gift_date', 'donor_id', 'status', 'posted_at']);

    $updated = app(UpdateGiftAttributionAction::class)->handle(
        $gift,
        [new SoftCreditData($spouse, SoftCreditType::HouseholdMember, 10_000)],
        new TributeData(TributeType::InMemoryOf, 'Rosa Marsh', notifyeeName: 'Dana Marsh', notifyeeEmail: 'dana@example.org'),
        '  In memory of Rosa ',
        true,
        $staff,
    );

    expect($updated->only(array_keys($ledger)))->toEqual($ledger)
        ->and($updated->memo)->toBe('In memory of Rosa')
        ->and($updated->is_anonymous)->toBeTrue()
        ->and($updated->softCredits()->sole()->only(['constituent_id', 'type', 'amount_cents', 'created_by']))->toBe([
            'constituent_id' => $spouse->id,
            'type' => SoftCreditType::HouseholdMember,
            'amount_cents' => 10_000,
            'created_by' => $staff->id,
        ])
        ->and($updated->tribute()->sole()->only(['type', 'honoree_name', 'notifyee_name', 'notifyee_email']))->toBe([
            'type' => TributeType::InMemoryOf,
            'honoree_name' => 'Rosa Marsh',
            'notifyee_name' => 'Dana Marsh',
            'notifyee_email' => 'dana@example.org',
        ])
        ->and(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(25_000);
});

it('treats the soft credits it is given as the complete set', function () {
    [$donor, $kept, $removed, $added] = Constituent::factory()->count(4)->create()->all();
    $gift = recordGift($donor, 25_000, softCredits: [
        new SoftCreditData($kept, SoftCreditType::Solicitor),
        new SoftCreditData($removed, SoftCreditType::HouseholdMember),
    ]);
    $keptId = $gift->softCredits()->where('constituent_id', $kept->id)->sole()->id;

    app(UpdateGiftAttributionAction::class)->handle($gift, [
        new SoftCreditData($kept, SoftCreditType::Solicitor, 5_000),
        new SoftCreditData($added, SoftCreditType::DafAdvisor),
    ], null, null, false);

    expect($gift->softCredits()->orderBy('id')->get()->map->only(['id', 'constituent_id', 'amount_cents'])->all())->toBe([
        ['id' => $keptId, 'constituent_id' => $kept->id, 'amount_cents' => 5_000],
        ['id' => $keptId + 2, 'constituent_id' => $added->id, 'amount_cents' => 25_000],
    ]);
});

it('removes the tribute and clears the memo when they are left out', function () {
    $donor = Constituent::factory()->create();
    $gift = recordGift($donor, 25_000, memo: 'Mailed check', isAnonymous: true, tribute: new TributeData(TributeType::InHonorOf, 'Grace Hopper'));

    $updated = app(UpdateGiftAttributionAction::class)->handle($gift, [], null, '  ', false);

    expect($updated->tribute()->count())->toBe(0)
        ->and($updated->memo)->toBeNull()
        ->and($updated->is_anonymous)->toBeFalse();
});

it('refuses a soft credit that breaks a rule', function (Closure $softCredits, string $message) {
    $donor = Constituent::factory()->create();
    $gift = recordGift($donor, 25_000, memo: 'Mailed check');

    expect(fn () => app(UpdateGiftAttributionAction::class)->handle($gift, $softCredits($donor), null, 'Changed', true))
        ->toThrow(InvariantViolationException::class, $message);

    expect($gift->refresh()->memo)->toBe('Mailed check')
        ->and($gift->softCredits()->count())->toBe(0);
})->with([
    'to the donor' => [
        fn (Constituent $donor) => [new SoftCreditData($donor, SoftCreditType::Solicitor)],
        'A donor cannot be soft-credited on their own gift.',
    ],
    'twice to one constituent' => [
        function () {
            $credited = Constituent::factory()->create();

            return [new SoftCreditData($credited, SoftCreditType::Solicitor, 5_000), new SoftCreditData($credited, SoftCreditType::DafAdvisor, 5_000)];
        },
        'A constituent can hold only one soft credit on a gift.',
    ],
    'for more than the gift' => [
        fn () => [new SoftCreditData(Constituent::factory()->create(), SoftCreditType::Solicitor, 25_001)],
        'A soft credit must have the same sign as the gift and be no larger than the gift amount.',
    ],
    'for nothing' => [
        fn () => [new SoftCreditData(Constituent::factory()->create(), SoftCreditType::Solicitor, 0)],
        'A soft credit must have the same sign as the gift and be no larger than the gift amount.',
    ],
]);

it('refuses to change a reversal', function () {
    $gift = recordGift(Constituent::factory()->create(), 25_000);
    $reversal = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, memo: 'Refunded at the donor\'s request');

    expect(fn () => app(UpdateGiftAttributionAction::class)->handle($reversal, [], null, 'Rewritten', false))
        ->toThrow(InvariantViolationException::class, 'A reversal is part of a correction and cannot be changed.');

    expect($reversal->refresh()->memo)->toBe('Refunded at the donor\'s request');
});
