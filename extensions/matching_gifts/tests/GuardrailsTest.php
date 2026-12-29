<?php

declare(strict_types=1);

use App\Actions\Constituents\MergeConstituentsAction;
use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\User;
use DonorOS\MatchingGifts\Actions\CloseMatchAction;
use DonorOS\MatchingGifts\Actions\Data\MatchReceipt;
use DonorOS\MatchingGifts\Actions\ExpectMatchAction;
use DonorOS\MatchingGifts\Actions\FollowMergedEmployerAction;
use DonorOS\MatchingGifts\Actions\MarkMatchSubmittedAction;
use DonorOS\MatchingGifts\Actions\RecordMatchReceivedAction;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Mcp\ListMatchingGiftsTool;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Laravel\Mcp\Request;
use Tests\Fixtures\Extensions\RecordsWrites;

/*
 * The rules of RFC 002 the extension is held to: it writes to no table but
 * its own, and what it adds to the ledger is added by the core's action.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('writes to no table but its own', function () {
    // What the core does first is the core's own work.
    $user = User::factory()->create();
    $employer = Constituent::factory()->organization()->create();
    $other = Constituent::factory()->organization()->create();
    $gift = recordGift(Constituent::factory()->create(), 10_000);
    $second = recordGift(Constituent::factory()->create(), 2_500);
    $this->actingAs($user);

    $written = expectWritesOnlyTo('ext_matching_gifts_', function () use ($gift, $second, $employer, $other, $user): void {
        // Everything the extension does that is its own: a match is expected, sent, and found not to be coming.
        $match = app(ExpectMatchAction::class)->handle($gift, $employer, by: $user);
        app(MarkMatchSubmittedAction::class)->handle($match, '2026-12-10');
        app(CloseMatchAction::class)->handle($match, 'The yearly limit was reached.');

        // Another follows its employer to the record a merge kept, and is closed with its gift.
        app(ExpectMatchAction::class)->handle($second, $employer, 2_000);
        app(FollowMergedEmployerAction::class)->handle($other->id, $employer->id);
        app(CloseMatchAction::class)->forReversedGift($second->id);
    });

    expect(array_values(array_unique($written)))->toBe(['ext_matching_gifts_matches'])
        ->and(count($written))->toBe(6)
        ->and(GiftMatch::query()->where('status', MatchStatus::NotComing)->count())->toBe(2);
});

it('writes nothing when an AI app reads the matches, beyond the core\'s own record of the request', function () {
    GiftMatch::factory()->count(2)->create();
    $this->actingAs(User::factory()->create());

    $written = RecordsWrites::during(fn () => app(ListMatchingGiftsTool::class)->handle(new Request([])));

    // Another extension may listen for the request. This one writes nothing, and the core writes its log.
    expect($written)->not->toContain('ext_matching_gifts_matches')
        ->and(array_values(array_filter($written, fn (string $table): bool => ! str_starts_with($table, 'ext_'))))->toBe(['mcp_audit_logs']);
});

it('adds an employer\'s gift to the ledger exactly as the core\'s own action writes one', function () {
    $fund = Fund::factory()->create();
    $employer = Constituent::factory()->organization()->create();
    $donor = Constituent::factory()->create();
    $match = app(ExpectMatchAction::class)->handle(recordGift($donor, 10_000), $employer);

    // The same gift, recorded by the workspace.
    $byTheCore = RecordsWrites::during(fn () => recordGift(
        $employer,
        10_000,
        giftDate: '2026-12-11',
        designations: [new DesignationData($fund)],
        softCredits: [new SoftCreditData($donor, SoftCreditType::EmployerMatch)],
    ));

    $byTheExtension = RecordsWrites::during(fn () => app(RecordMatchReceivedAction::class)->handle(
        $match,
        new MatchReceipt(10_000, '2026-12-11', PaymentMethod::Check, $fund),
    ));

    expect($byTheCore)->not->toBeEmpty()
        ->and($byTheExtension)->toBe([...$byTheCore, 'ext_matching_gifts_matches']);
});

it('follows a reversal and a merge through the core\'s events, and writes only its own table for each', function () {
    $employer = Constituent::factory()->organization()->create();
    $kept = Constituent::factory()->organization()->create();
    $gift = recordGift(Constituent::factory()->create(), 10_000);
    $other = recordGift(Constituent::factory()->create(), 4_000);
    app(ExpectMatchAction::class)->handle($gift, $employer);
    $follows = app(ExpectMatchAction::class)->handle($other, $employer);

    $reversal = RecordsWrites::during(fn () => app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund));
    $merge = RecordsWrites::during(fn () => app(MergeConstituentsAction::class)->handle($kept, $employer));

    expect(array_values(array_filter($reversal, fn (string $table): bool => str_starts_with($table, 'ext_'))))->toBe(['ext_matching_gifts_matches'])
        ->and(array_values(array_filter($merge, fn (string $table): bool => str_starts_with($table, 'ext_'))))->toBe(['ext_matching_gifts_matches'])
        ->and($follows->refresh()->employer_id)->toBe($kept->id);
});

it('names every table in its migrations with its own prefix, and never stops the core from removing a row', function () {
    $migrations = glob(__DIR__.'/../database/migrations/*.php') ?: [];
    $source = implode("\n", array_map(fn (string $file): string => (string) file_get_contents($file), $migrations));

    preg_match_all('/Schema::\w+\(\s*[\'"]([^\'"]+)[\'"]/', $source, $tables);
    preg_match_all('/->constrained\(\s*[\'"]([^\'"]+)[\'"]\)->(\w+)\(/', $source, $keys, PREG_SET_ORDER);

    expect($migrations)->toHaveCount(1)
        ->and(array_values(array_unique($tables[1])))->toBe(['ext_matching_gifts_matches'])
        ->and(array_map(fn (array $key): array => [$key[1], $key[2]], $keys))->toBe([
            ['gifts', 'cascadeOnDelete'],
            ['gifts', 'nullOnDelete'],
            ['users', 'nullOnDelete'],
        ]);
});

it('passes the check DonorOS runs on every extension', function () {
    $this->artisan('donoros:extension:check matching_gifts')->assertSuccessful();
});
