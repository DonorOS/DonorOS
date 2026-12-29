<?php

declare(strict_types=1);

use App\Actions\Constituents\MergeConstituentsAction;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Events\GiftPosted;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\User;
use DonorOS\MatchingGifts\Actions\CloseMatchAction;
use DonorOS\MatchingGifts\Actions\Data\MatchReceipt;
use DonorOS\MatchingGifts\Actions\ExpectMatchAction;
use DonorOS\MatchingGifts\Actions\MarkMatchSubmittedAction;
use DonorOS\MatchingGifts\Actions\RecordMatchReceivedAction;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Models\GiftMatch;
use DonorOS\MatchingGifts\Services\MatchService;
use Illuminate\Support\Facades\Event;

/*
 * The life of a match: expected, submitted, and then received or found
 * not to be coming.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    $this->donor = Constituent::factory()->create();
    $this->employer = Constituent::factory()->organization()->create(['organization_name' => 'Halden Tool Works']);
    $this->gift = recordGift($this->donor, 10_000);
});

it('expects a match of all that stands of a gift, in its currency, and adds nothing to the ledger', function () {
    $user = User::factory()->create();

    $match = app(ExpectMatchAction::class)->handle($this->gift, $this->employer, by: $user);

    expect($match->refresh())
        ->gift_id->toBe($this->gift->id)
        ->employer_id->toBe($this->employer->id)
        ->amount_cents->toBe(10_000)
        ->currency->toBe('USD')
        ->status->toBe(MatchStatus::Expected)
        ->created_by->toBe($user->id)
        ->and(Gift::query()->count())->toBe(1);
});

it('expects what stands after a part of the gift was reversed, or the amount it is told', function () {
    app(ReverseGiftAction::class)->handle($this->gift, ReversalReason::Refund, 4_000);

    expect(app(ExpectMatchAction::class)->handle($this->gift, $this->employer)->amount_cents)->toBe(6_000);

    $other = Constituent::factory()->organization()->create();

    expect(app(ExpectMatchAction::class)->handle($this->gift, $other, 20_000)->amount_cents)->toBe(20_000);
});

it('refuses to expect a match', function (Closure $attempt, string $because) {
    expect(fn () => $attempt($this))->toThrow(InvariantViolationException::class, $because);

    expect(GiftMatch::query()->count())->toBe(0);
})->with([
    'of a draft' => [
        fn ($test) => app(ExpectMatchAction::class)->handle(recordGift($test->donor, 5_000, asDraft: true), $test->employer),
        'A match is expected for a gift that is posted, and not for a reversal.',
    ],
    'of a reversal' => [
        fn ($test) => app(ExpectMatchAction::class)->handle(app(ReverseGiftAction::class)->handle($test->gift, ReversalReason::Refund, 1_000), $test->employer),
        'A match is expected for a gift that is posted, and not for a reversal.',
    ],
    'of a gift reversed in full' => [
        function ($test) {
            app(ReverseGiftAction::class)->handle($test->gift, ReversalReason::Refund);

            return app(ExpectMatchAction::class)->handle($test->gift, $test->employer);
        },
        'This gift was reversed in full, so there is nothing for an employer to match.',
    ],
    'from a person' => [
        fn ($test) => app(ExpectMatchAction::class)->handle($test->gift, Constituent::factory()->create()),
        'A match comes from an organization.',
    ],
    'from an archived employer' => [
        fn ($test) => app(ExpectMatchAction::class)->handle($test->gift, Constituent::factory()->organization()->archived()->create(['organization_name' => 'Old Mill'])),
        'Old Mill is archived. Choose an employer that is in use.',
    ],
    'of an employer\'s own gift' => [
        fn ($test) => app(ExpectMatchAction::class)->handle(recordGift($test->employer, 5_000), $test->employer),
        'An employer matches a gift from someone else, not its own.',
    ],
    'of nothing' => [
        fn ($test) => app(ExpectMatchAction::class)->handle($test->gift, $test->employer, 0),
        'A match needs an amount above zero.',
    ],
]);

it('awaits one match from an employer for a gift at a time', function () {
    $first = app(ExpectMatchAction::class)->handle($this->gift, $this->employer);

    expect(fn () => app(ExpectMatchAction::class)->handle($this->gift, $this->employer))
        ->toThrow(InvariantViolationException::class, 'A match from Halden Tool Works is already awaited for this gift.');

    app(CloseMatchAction::class)->handle($first, 'Sent to the wrong program.');

    expect(app(ExpectMatchAction::class)->handle($this->gift, $this->employer)->status)->toBe(MatchStatus::Expected)
        ->and(GiftMatch::query()->count())->toBe(2);
});

it('marks a match submitted on the day it was sent', function () {
    $match = app(ExpectMatchAction::class)->handle($this->gift, $this->employer);

    expect(app(MarkMatchSubmittedAction::class)->handle($match, '2026-12-10')->refresh())
        ->status->toBe(MatchStatus::Submitted)
        ->submitted_on->toDateString()->toBe('2026-12-10');

    expect(fn () => app(MarkMatchSubmittedAction::class)->handle($match, '2026-12-11'))
        ->toThrow(InvariantViolationException::class, 'This match is already marked Submitted.');
});

it('refuses a day that has not come', function () {
    $match = app(ExpectMatchAction::class)->handle($this->gift, $this->employer);

    expect(fn () => app(MarkMatchSubmittedAction::class)->handle($match, '2026-12-13'))
        ->toThrow(InvariantViolationException::class, 'A match is marked submitted on the day it was sent, or after.');

    expect($match->refresh()->status)->toBe(MatchStatus::Expected);
});

it('records the employer\'s gift through the core, with a soft credit to the donor it matches', function () {
    $fund = Fund::factory()->create();
    $user = User::factory()->create();
    $match = app(ExpectMatchAction::class)->handle($this->gift, $this->employer);
    Event::fake([GiftPosted::class]);

    $match = app(RecordMatchReceivedAction::class)->handle($match, new MatchReceipt(
        amountCents: 7_500,
        receivedOn: '2026-12-11',
        paymentMethod: PaymentMethod::Check,
        fund: $fund,
        checkNumber: '20417',
        recordedBy: $user,
    ));

    expect($match->refresh())
        ->status->toBe(MatchStatus::Received)
        ->received_on->toDateString()->toBe('2026-12-11')
        ->amount_cents->toBe(10_000);

    expect($match->receivedGift)
        ->donor_id->toBe($this->employer->id)
        ->amount_cents->toBe(7_500)
        ->currency->toBe('USD')
        ->check_number->toBe('20417')
        ->memo->toBe("Employer match of gift {$this->gift->id}.")
        ->isPosted()->toBeTrue()
        ->and($match->receivedGift->gift_date->toDateString())->toBe('2026-12-11')
        ->and($match->receivedGift->designations->sole())
        ->fund_id->toBe($fund->id)
        ->amount_cents->toBe(7_500)
        ->and($match->receivedGift->softCredits->sole())
        ->constituent_id->toBe($this->donor->id)
        ->type->toBe(SoftCreditType::EmployerMatch)
        ->amount_cents->toBe(7_500);

    Event::assertDispatchedTimes(GiftPosted::class, 1);
});

it('saves neither the gift nor the match when the core refuses the gift', function () {
    $match = app(ExpectMatchAction::class)->handle($this->gift, $this->employer);

    expect(fn () => app(RecordMatchReceivedAction::class)->handle($match, new MatchReceipt(0, '2026-12-11', PaymentMethod::Check, Fund::factory()->create())))
        ->toThrow(InvariantViolationException::class);

    expect($match->refresh())
        ->status->toBe(MatchStatus::Expected)
        ->received_gift_id->toBeNull()
        ->and(Gift::query()->count())->toBe(1);
});

it('records a match once', function () {
    $receipt = new MatchReceipt(10_000, '2026-12-11', PaymentMethod::Ach, Fund::factory()->create());
    $match = app(RecordMatchReceivedAction::class)->handle(app(ExpectMatchAction::class)->handle($this->gift, $this->employer), $receipt);

    expect(fn () => app(RecordMatchReceivedAction::class)->handle($match, $receipt))
        ->toThrow(InvariantViolationException::class, 'This match is already marked Received.');

    expect(Gift::query()->count())->toBe(2);
});

it('records no gift for a match that is not coming, or whose employer is no longer on file', function () {
    $receipt = new MatchReceipt(10_000, '2026-12-11', PaymentMethod::Check, Fund::factory()->create());
    $closed = GiftMatch::factory()->notComing()->create(['gift_id' => $this->gift->id]);
    $orphan = GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'employer_id' => null]);

    expect(fn () => app(RecordMatchReceivedAction::class)->handle($closed, $receipt))
        ->toThrow(InvariantViolationException::class, 'This match is already marked Not coming.')
        ->and(fn () => app(RecordMatchReceivedAction::class)->handle($orphan, $receipt))
        ->toThrow(InvariantViolationException::class, 'The employer is no longer on file.');

    expect(Gift::query()->count())->toBe(1);
});

it('marks a match as not coming, with the reason on one line', function () {
    $match = app(ExpectMatchAction::class)->handle($this->gift, $this->employer);

    expect(app(CloseMatchAction::class)->handle($match, "  The yearly limit\n was reached. ")->refresh())
        ->status->toBe(MatchStatus::NotComing)
        ->closed_reason->toBe('The yearly limit was reached.');

    expect(fn () => app(CloseMatchAction::class)->handle($match, 'Again.'))
        ->toThrow(InvariantViolationException::class, 'This match is already marked Not coming.');
});

it('refuses a reason that is blank or too long', function (string $reason, string $because) {
    $match = app(ExpectMatchAction::class)->handle($this->gift, $this->employer);

    expect(fn () => app(CloseMatchAction::class)->handle($match, $reason))->toThrow(InvariantViolationException::class, $because);

    expect($match->refresh()->status)->toBe(MatchStatus::Expected);
})->with([
    'blank' => ["  \n ", 'Say why the match is not coming.'],
    'too long' => [str_repeat('a', 201), 'Keep the reason to 200 characters.'],
]);

it('stops awaiting a match when its gift is reversed in full, and keeps one whose gift was reversed in part', function () {
    $partly = recordGift(Constituent::factory()->create(), 8_000);
    $awaited = app(ExpectMatchAction::class)->handle($this->gift, $this->employer);
    $received = app(RecordMatchReceivedAction::class)->handle(
        app(ExpectMatchAction::class)->handle($this->gift, Constituent::factory()->organization()->create()),
        new MatchReceipt(10_000, '2026-12-11', PaymentMethod::Check, Fund::factory()->create()),
    );
    $kept = app(ExpectMatchAction::class)->handle($partly, $this->employer);

    app(ReverseGiftAction::class)->handle($this->gift, ReversalReason::Refund);
    app(ReverseGiftAction::class)->handle($partly, ReversalReason::Refund, 3_000);

    expect($awaited->refresh())
        ->status->toBe(MatchStatus::NotComing)
        ->closed_reason->toBe('The gift was reversed.')
        ->and($received->refresh()->status)->toBe(MatchStatus::Received)
        ->and($kept->refresh()->status)->toBe(MatchStatus::Expected);
});

it('totals what is awaited in each currency on its own', function () {
    GiftMatch::factory()->create(['amount_cents' => 10_000]);
    GiftMatch::factory()->submitted()->create(['amount_cents' => 2_550]);
    GiftMatch::factory()->create(['amount_cents' => 4_000, 'currency' => 'CAD']);
    GiftMatch::factory()->notComing()->create(['amount_cents' => 99_000]);

    expect(app(MatchService::class)->awaited())->toBe([
        'count' => 3,
        'totals' => ['CAD' => 4_000, 'USD' => 12_550],
    ]);
});

it('awaits nothing on a new installation', function () {
    expect(app(MatchService::class)->awaited())->toBe(['count' => 0, 'totals' => []]);
});

it('follows an employer to the record a merge kept, whether the duplicate is deleted or archived', function () {
    $kept = Constituent::factory()->organization()->create();
    $withGifts = Constituent::factory()->organization()->create();
    recordGift($withGifts, 1_000);
    $deleted = app(ExpectMatchAction::class)->handle($this->gift, $this->employer);
    $archived = app(ExpectMatchAction::class)->handle($this->gift, $withGifts);

    app(MergeConstituentsAction::class)->handle($kept, $this->employer);

    expect(Constituent::query()->find($this->employer->id))->toBeNull()
        ->and($deleted->refresh()->employer_id)->toBe($kept->id)
        ->and($archived->refresh()->employer_id)->toBe($withGifts->id);

    $elsewhere = Constituent::factory()->organization()->create();
    app(MergeConstituentsAction::class)->handle($elsewhere, $withGifts);

    expect($archived->refresh()->employer_id)->toBe($elsewhere->id);
});

it('reads a match whose employer is no longer on file as having none', function () {
    $match = GiftMatch::factory()->create(['employer_id' => 987_654]);

    expect($match->employer)->toBeNull();
});
