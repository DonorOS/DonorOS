<?php

declare(strict_types=1);

use App\Enums\ReceiptChannel;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Services\DataHealth\Checks\CannotBeReceiptedCheck;
use App\Services\Giving\Data\Period;
use App\Services\Receipts\ReceiptDeliveryService;

/*
 * The check that lists donors a receipt could not reach is the delivery
 * rule written for the database. The two must give one answer for every
 * donor, or the list and the receipt run would disagree.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    emailIsSetUp();
});

/**
 * Whether the delivery rule would hold a donor's receipt back.
 */
function receiptIsHeldBack(Constituent $donor): bool
{
    return in_array(
        app(ReceiptDeliveryService::class)->planFor($donor->fresh())->channel,
        [ReceiptChannel::NotPermitted, ReceiptChannel::MissingAddress],
        true,
    );
}

it('agrees with the delivery rule for every way a donor can be reached or not', function () {
    $switches = ['email', 'second_email', 'do_not_email', 'do_not_mail', 'own_address', 'own_second_address', 'household_address', 'household_second_address'];
    $donors = [];

    // Every combination of what a person can have on file: 256 donors.
    foreach (range(0, (2 ** count($switches)) - 1) as $combination) {
        $has = array_combine($switches, array_map(fn (int $bit): bool => (bool) ($combination >> $bit & 1), array_keys($switches)));

        $donor = Constituent::factory()->create(['do_not_email' => $has['do_not_email'], 'do_not_mail' => $has['do_not_mail']]);

        if ($has['email']) {
            EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id]);
        }

        if ($has['second_email']) {
            EmailAddress::factory()->create(['constituent_id' => $donor->id]);
        }

        if ($has['own_address']) {
            Address::factory()->ownedBy($donor)->primary()->create();
        }

        if ($has['own_second_address']) {
            Address::factory()->ownedBy($donor)->create();
        }

        if ($has['household_address']) {
            Address::factory()->primary()->create(['household_id' => $donor->household_id]);
        }

        if ($has['household_second_address']) {
            Address::factory()->create(['household_id' => $donor->household_id]);
        }

        recordGift($donor, 2_500, giftDate: '2026-05-01');
        $donors[] = $donor;
    }

    // The installation sends email, or does not yet.
    foreach (['smtp', 'log'] as $mailer) {
        config(['mail.default' => $mailer]);
        $listed = app(CannotBeReceiptedCheck::class)->query()->pluck('constituents.id')->flip();

        foreach ($donors as $donor) {
            expect($listed->has($donor->id))->toBe(receiptIsHeldBack($donor), "Donor {$donor->id} is answered differently by the check and by the delivery rule, with the mailer {$mailer}.");
        }

        expect($listed)->not->toBeEmpty()
            ->and($listed->count())->toBeLessThan(count($donors));
    }
});

it('agrees with the delivery rule for an organization, which has no household', function () {
    $unreachable = Constituent::factory()->organization()->create();
    $mailed = Constituent::factory()->organization()->create();
    Address::factory()->ownedBy($mailed)->primary()->create();
    recordGift($unreachable, 2_500, giftDate: '2026-05-01');
    recordGift($mailed, 2_500, giftDate: '2026-05-01');

    expect(app(CannotBeReceiptedCheck::class)->query()->pluck('constituents.id')->all())->toBe([$unreachable->id])
        ->and(receiptIsHeldBack($unreachable))->toBeTrue()
        ->and(receiptIsHeldBack($mailed))->toBeFalse();
});

it('agrees with the delivery rule for every donor of the demo nonprofit', function () {
    seedDemoNonprofit();

    $listed = app(CannotBeReceiptedCheck::class)->query()->pluck('constituents.id')->flip();
    $donors = Constituent::query()->active()->whereGave(Period::year(2026), 'USD')->get();

    expect($donors->count())->toBeGreaterThan(20);

    foreach ($donors as $donor) {
        expect($listed->has($donor->id))->toBe(receiptIsHeldBack($donor), "{$donor->display_name} is answered differently by the check and by the delivery rule.");
    }

    expect($listed->keys()->diff($donors->modelKeys())->all())->toBe([]);
});
