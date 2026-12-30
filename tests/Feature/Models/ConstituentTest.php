<?php

declare(strict_types=1);

use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\PhoneNumber;
use App\Services\Giving\Data\Period;

it('finds constituents by name or email address', function (string $term, array $found) {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $credit = Constituent::factory()->organization()->create(['organization_name' => 'Summit Path Credit Union']);
    Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);
    EmailAddress::factory()->create(['constituent_id' => $ada->id, 'email' => 'countess@example.org']);

    $names = ['ada' => $ada->id, 'credit' => $credit->id];

    expect(Constituent::query()->search($term)->orderBy('id')->pluck('id')->all())
        ->toBe(array_map(fn (string $key): int => $names[$key], $found));
})->with([
    'part of a first name' => ['ada', ['ada']],
    'last name first, as lists sort it' => ['Lovelace, A', ['ada']],
    'an organization' => ['summit path', ['credit']],
    'an email address' => ['countess@', ['ada']],
    'surrounding spaces' => ['  Lovelace ', ['ada']],
    'no match' => ['Turing', []],
    'two letters of a name' => ['Lo', ['ada']],
    'two letters of a name as lists sort it' => ['e,', ['ada']],
    'one character of an email address' => ['@', ['ada']],
    'two letters that a name and an email address both hold' => ['un', ['ada', 'credit']],
    'two letters nobody has' => ['zq', []],
    'one character that is a wildcard in a pattern' => ['_', []],
]);

it('adds a constituent\'s net hard credit for a period', function () {
    [$donor, $nonDonor] = Constituent::factory()->count(2)->create()->all();
    recordGift($donor, 10_000, giftDate: '2025-06-01');
    recordGift($donor, 20_000, giftDate: '2026-06-01');
    recordGift($donor, 40_000, giftDate: '2026-06-01', asDraft: true);
    recordGift($donor, 80_000, giftDate: '2026-06-01', currency: 'CAD');
    app(ReverseGiftAction::class)->handle(recordGift($donor, 5_000, giftDate: '2026-07-01'), ReversalReason::Refund, amountCents: 2_000, reversedOn: '2026-07-02');

    $loaded = Constituent::query()
        ->select('constituents.*')
        ->withGiving('this_year_cents', Period::year(2026), 'USD')
        ->withGiving('lifetime_cents', Period::allTime(), 'USD')
        ->orderBy('id')
        ->get();

    expect($loaded->map(fn (Constituent $constituent): array => [
        (int) $constituent->getAttribute('this_year_cents'),
        (int) $constituent->getAttribute('lifetime_cents'),
    ])->all())->toBe([[23_000, 33_000], [0, 0]]);
});

it('keeps only the constituents who gave at least an amount in a period', function () {
    [$large, $small, $refunded, $earlier] = Constituent::factory()->count(4)->create()->all();
    recordGift($large, 60_000, giftDate: '2026-02-01');
    recordGift($large, 40_000, giftDate: '2026-09-01');
    recordGift($small, 2_500, giftDate: '2026-02-01');
    recordGift($earlier, 500_000, giftDate: '2025-02-01');
    app(ReverseGiftAction::class)->handle(recordGift($refunded, 2_500, giftDate: '2026-02-01'), ReversalReason::Refund, reversedOn: '2026-02-03');

    expect(Constituent::query()->whereGave(Period::year(2026), 'USD')->orderBy('id')->pluck('id')->all())->toBe([$large->id, $small->id])
        ->and(Constituent::query()->whereGave(Period::year(2026), 'USD', 100_000)->pluck('id')->all())->toBe([$large->id])
        ->and(Constituent::query()->whereGave(Period::year(2026), 'USD', 100_001)->count())->toBe(0);
});

it('dates a constituent\'s latest gift that still stands', function () {
    [$donor, $nonDonor] = Constituent::factory()->count(2)->create()->all();
    recordGift($donor, 10_000, giftDate: '2026-02-01');
    recordGift($donor, 10_000, giftDate: '2026-11-01', asDraft: true);
    app(ReverseGiftAction::class)->handle(recordGift($donor, 10_000, giftDate: '2026-09-01'), ReversalReason::Refund, reversedOn: '2026-09-02');

    $dates = Constituent::query()->select('constituents.*')->withLastGiftOn()->orderBy('id')->get()
        ->map(fn (Constituent $constituent): ?string => $constituent->getAttribute('last_gift_on') === null
            ? null
            : substr((string) $constituent->getAttribute('last_gift_on'), 0, 10));

    expect($dates->all())->toBe(['2026-02-01', null]);
});

it('reads the primary email address and phone number', function () {
    $person = Constituent::factory()->create();
    EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => 'old@example.org', 'is_primary' => false]);
    EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => 'main@example.org', 'is_primary' => true]);
    PhoneNumber::factory()->create(['constituent_id' => $person->id, 'number' => '+15035550100', 'is_primary' => true]);

    expect($person->primaryEmail?->email)->toBe('main@example.org')
        ->and($person->primaryPhone?->number)->toBe('+15035550100')
        ->and(Constituent::factory()->create()->primaryEmail)->toBeNull();
});
