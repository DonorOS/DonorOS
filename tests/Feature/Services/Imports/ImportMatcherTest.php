<?php

declare(strict_types=1);

use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ConstituentType;
use App\Enums\ImportRowStatus;
use App\Enums\ReversalReason;
use App\Models\Constituent;
use App\Models\Household;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\Interaction;
use App\Services\Imports\ImportMatcher;
use Illuminate\Support\Facades\Event;

/*
 * A legacy ID belongs to the system it came from. The matcher looks for it
 * under the name its run keeps identifiers under, and nowhere else.
 */

const NORTHWIND = 'legacy_import:northwind';

/**
 * A constituent known by a legacy ID under a source's name.
 */
function knownAs(string $source, string $legacyId, mixed ...$attributes): Constituent
{
    $constituent = Constituent::factory()->create($attributes);
    $constituent->externalReferences()->create(['source' => $source, 'external_id' => $legacyId]);

    return $constituent;
}

it('names a system\'s identifiers after the source that reads it', function () {
    expect(ImportMatcher::sourceFor('northwind'))->toBe('legacy_import:northwind');
});

it('knows a name legacy IDs can be kept under', function (string $source, bool $isOne) {
    expect(ImportMatcher::isSource($source))->toBe($isOne);
})->with([
    'an uploaded file\'s' => ['legacy_import', true],
    'a system\'s' => ['legacy_import:northwind', true],
    'a system\'s, with digits and underscores' => ['legacy_import:crm_2', true],
    'a gateway\'s' => ['stripe', false],
    'a key that starts with a digit' => ['legacy_import:2crm', false],
    'a key in capitals' => ['legacy_import:Northwind', false],
    'a key that is too long' => ['legacy_import:'.str_repeat('a', 33), false],
    'no key after the colon' => ['legacy_import:', false],
    'nothing' => ['', false],
]);

it('finds a constituent by the ID its own source gave it, and not by another source\'s', function () {
    $fromFile = knownAs(ImportMatcher::SOURCE, '42', first_name: 'Ada', last_name: 'Lovelace');
    $fromNorthwind = knownAs(NORTHWIND, '42', first_name: 'Grace', last_name: 'Hopper');
    $row = ['type' => ConstituentType::Individual->value, 'legacy_id' => '42', 'first_name' => 'Alan', 'last_name' => 'Turing', 'address' => null];
    $matcher = app(ImportMatcher::class);

    expect($matcher->constituent($row, ImportMatcher::SOURCE)?->constituent->id)->toBe($fromFile->id)
        ->and($matcher->constituent($row, ImportMatcher::SOURCE)?->isCertain)->toBeTrue()
        ->and($matcher->constituent($row, NORTHWIND)?->constituent->id)->toBe($fromNorthwind->id)
        ->and($matcher->constituent($row, 'legacy_import:elsewhere'))->toBeNull();
});

it('finds a gift\'s donor by the ID its own source gave them', function () {
    $fromFile = knownAs(ImportMatcher::SOURCE, '42');
    $fromNorthwind = knownAs(NORTHWIND, '42');
    $matcher = app(ImportMatcher::class);

    expect($matcher->donor(['constituent_legacy_id' => '42'], ImportMatcher::SOURCE))->id->toBe($fromFile->id)
        ->and($matcher->donor(['constituent_legacy_id' => '42'], NORTHWIND))->id->toBe($fromNorthwind->id)
        ->and($matcher->donor(['constituent_legacy_id' => '42'], 'legacy_import:elsewhere'))
        ->toBe('No constituent has the legacy ID "42". Import constituents first, or correct the ID.');
});

it('finds a household by the ID its own source gave it', function () {
    $household = Household::factory()->create();
    $household->externalReferences()->create(['source' => NORTHWIND, 'external_id' => 'H-7']);
    $matcher = app(ImportMatcher::class);

    expect($matcher->household('H-7', NORTHWIND)?->id)->toBe($household->id)
        ->and($matcher->household('H-7', ImportMatcher::SOURCE))->toBeNull();
});

it('finds a gift by the ID its own source gave it', function () {
    $donor = Constituent::factory()->create();
    $fromFile = recordGift($donor, 10_000, giftDate: '2024-03-15');
    $fromFile->externalReferences()->create(['source' => ImportMatcher::SOURCE, 'external_id' => 'G-1']);
    $fromNorthwind = recordGift($donor, 25_000, giftDate: '2024-04-01');
    $fromNorthwind->externalReferences()->create(['source' => NORTHWIND, 'external_id' => 'G-1']);
    $row = ['legacy_gift_id' => 'G-1', 'gift_date' => '2020-01-01', 'amount_cents' => 1];
    $matcher = app(ImportMatcher::class);

    expect($matcher->gift($donor, $row, ImportMatcher::SOURCE)?->gift->id)->toBe($fromFile->id)
        ->and($matcher->gift($donor, $row, NORTHWIND)?->gift->id)->toBe($fromNorthwind->id)
        ->and($matcher->gift($donor, $row, NORTHWIND)?->isCertain)->toBeTrue()
        ->and($matcher->gift($donor, $row, 'legacy_import:elsewhere'))->toBeNull();
});

it('does not take a gift for one its source numbers apart', function (array $row, string $source, bool $matches) {
    $donor = Constituent::factory()->create();
    $gift = recordGift($donor, 10_000, giftDate: '2024-03-15');
    $gift->externalReferences()->create(['source' => NORTHWIND, 'external_id' => 'G-1']);

    $match = app(ImportMatcher::class)->gift($donor, ['gift_date' => '2024-03-15', 'amount_cents' => 10_000, ...$row], $source);

    expect($match?->gift->id)->toBe($matches ? $gift->id : null)
        ->and($match?->isCertain ?? false)->toBeFalse();
})->with([
    'another ID from the same source: a second gift' => [['legacy_gift_id' => 'G-2'], NORTHWIND, false],
    'an ID from another source: the same gift, as far as anyone can tell' => [['legacy_gift_id' => 'G-2'], ImportMatcher::SOURCE, true],
    'no ID at all' => [[], NORTHWIND, true],
]);

it('leaves out, while a run is checked, a gift that an earlier row with another ID is taken for', function () {
    $donor = Constituent::factory()->create();
    $first = recordGift($donor, 10_000, giftDate: '2024-03-15');
    $second = recordGift($donor, 10_000, giftDate: '2024-03-15');
    $run = ImportRun::factory()->create();
    ImportRunRow::factory()->for($run, 'run')->create(['row_number' => 3, 'status' => ImportRowStatus::Match, 'source_id' => 'G-1', 'gift_id' => $first->id]);
    $before = ImportRunRow::factory()->for($run, 'run')->create(['row_number' => 2]);
    $after = ImportRunRow::factory()->for($run, 'run')->create(['row_number' => 4]);
    $ofAnotherRun = ImportRunRow::factory()->create(['row_number' => 4]);

    $matcher = app(ImportMatcher::class);
    $gift = fn (?string $legacyId, ?ImportRunRow $checking): ?int => $matcher
        ->gift($donor, ['gift_date' => '2024-03-15', 'amount_cents' => 10_000, 'legacy_gift_id' => $legacyId], ImportMatcher::SOURCE, $checking)?->gift->id;

    expect($gift('G-2', $after))->toBe($second->id)
        // Another part of the gift the row was taken for, a row without an ID, and a row before it all find the first.
        ->and($gift('G-1', $after))->toBe($first->id)
        ->and($gift(null, $after))->toBe($first->id)
        ->and($gift('G-2', $before))->toBe($first->id)
        // So does a row of another run, and the import, which asks about no row.
        ->and($gift('G-2', $ofAnotherRun))->toBe($first->id)
        ->and($gift('G-2', null))->toBe($first->id);
});

it('finds the gift a refund names by the ID its own source gave it, and never takes a refund for one', function () {
    $donor = Constituent::factory()->create();
    $gift = recordGift($donor, 10_000, giftDate: '2024-03-15');
    $gift->externalReferences()->create(['source' => NORTHWIND, 'external_id' => 'G-1']);
    $refund = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000, '2024-04-01');
    $refund->externalReferences()->create(['source' => NORTHWIND, 'external_id' => 'R-1']);
    $matcher = app(ImportMatcher::class);

    expect($matcher->refunded('G-1', NORTHWIND)?->id)->toBe($gift->id)
        ->and($matcher->refunded('G-1', ImportMatcher::SOURCE))->toBeNull()
        ->and($matcher->refunded('R-1', NORTHWIND))->toBeNull();
});

it('finds a refund on file by its own ID, or by its gift, date, and amount when its source has not numbered it', function (array $row, string $source, bool $matches, bool $isCertain) {
    $gift = recordGift(Constituent::factory()->create(), 10_000, giftDate: '2024-03-15');
    $refund = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000, '2024-04-01');
    $refund->externalReferences()->create(['source' => NORTHWIND, 'external_id' => 'R-1']);

    $match = app(ImportMatcher::class)->refund($gift, ['gift_date' => '2024-04-01', 'amount_cents' => -4_000, ...$row], $source);

    expect($match?->gift->id)->toBe($matches ? $refund->id : null)
        ->and($match?->isCertain ?? false)->toBe($isCertain);
})->with([
    'its own ID, whatever else the row says' => [['legacy_gift_id' => 'R-1', 'gift_date' => '2020-01-01', 'amount_cents' => -1], NORTHWIND, true, true],
    'another ID from the same source: a second refund' => [['legacy_gift_id' => 'R-2'], NORTHWIND, false, false],
    'an ID from another source: the same refund, as far as anyone can tell' => [['legacy_gift_id' => 'R-2'], ImportMatcher::SOURCE, true, false],
    'another amount' => [['legacy_gift_id' => 'R-2', 'amount_cents' => -4_001], ImportMatcher::SOURCE, false, false],
    'another date' => [['legacy_gift_id' => 'R-2', 'gift_date' => '2024-04-02'], ImportMatcher::SOURCE, false, false],
]);

it('finds a note by the ID its own source gave it', function () {
    $note = Interaction::factory()->create();
    $note->externalReferences()->create(['source' => NORTHWIND, 'external_id' => 'T-1']);
    $matcher = app(ImportMatcher::class);

    expect($matcher->note('T-1', NORTHWIND)?->id)->toBe($note->id)
        ->and($matcher->note('T-1', ImportMatcher::SOURCE))->toBeNull();
});

it('finds a person by name and postal code without reading the others of the surname', function (int $relatives) {
    organizationReadyForReceipts();
    $ada = personOnFile('Ada', 'Lovelace', postalCode: '97477-1234');

    foreach (range(1, $relatives) as $number) {
        personOnFile("Relative{$number}", 'Lovelace', postalCode: '97477');
    }

    buildMatchKeys();

    $read = 0;
    Event::listen('eloquent.retrieved: '.Constituent::class, function () use (&$read): void {
        $read++;
    });

    $match = app(ImportMatcher::class)->constituent(
        ['type' => ConstituentType::Individual->value, 'legacy_id' => null, 'first_name' => 'ADA', 'last_name' => 'lovelace', 'email' => null, 'address' => ['postal_code' => '97477']],
        ImportMatcher::SOURCE,
    );

    expect($match?->constituent->id)->toBe($ada->id)
        ->and($match?->by)->toBe('name and postal code')
        ->and($read)->toBe(1);
})->with([3, 30]);

it('takes the earliest of two people with one name in one postal code', function () {
    organizationReadyForReceipts();
    $first = personOnFile('Ada', 'Lovelace', postalCode: '97477');
    personOnFile('Ada', 'Lovelace', postalCode: '97477');
    buildMatchKeys();

    $match = app(ImportMatcher::class)->constituent(
        ['type' => ConstituentType::Individual->value, 'legacy_id' => null, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => null, 'address' => ['postal_code' => '97477']],
        ImportMatcher::SOURCE,
    );

    expect($match?->constituent->id)->toBe($first->id);
});

it('does not take a constituent for one their source numbers apart', function (array $row, string $source, bool $isSame) {
    organizationReadyForReceipts();
    $ada = personOnFile('Ada', 'Lovelace', email: 'ada@example.org', postalCode: '97477');
    $ada->externalReferences()->create(['source' => NORTHWIND, 'external_id' => 'C-1']);
    buildMatchKeys();

    $match = app(ImportMatcher::class)->constituent(
        ['type' => ConstituentType::Individual->value, 'legacy_id' => null, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => null, 'address' => ['postal_code' => '97477'], ...$row],
        $source,
    );

    expect($match?->constituent->id)->toBe($ada->id)
        ->and($match?->hasAnotherId)->toBe(! $isSame)
        ->and($match?->isCertain)->toBeFalse();
})->with([
    'another ID from the same source: someone else of that name' => [['legacy_id' => 'C-2'], NORTHWIND, false],
    'another ID from the same source, and the same email address' => [['legacy_id' => 'C-2', 'email' => 'ada@example.org'], NORTHWIND, false],
    'an ID from another source: the same person, as far as anyone can tell' => [['legacy_id' => 'C-2'], ImportMatcher::SOURCE, true],
    'no ID at all' => [[], NORTHWIND, true],
]);

it('takes a row with an ID for the record its source has not numbered, before one it has', function () {
    organizationReadyForReceipts();
    $numbered = personOnFile('Ada', 'Lovelace', email: 'ada@example.org', postalCode: '97477');
    $numbered->externalReferences()->create(['source' => NORTHWIND, 'external_id' => 'C-1']);
    $byHand = personOnFile('Ada', 'Lovelace', postalCode: '97477');
    buildMatchKeys();

    $row = ['type' => ConstituentType::Individual->value, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org', 'address' => ['postal_code' => '97477']];
    $matcher = app(ImportMatcher::class);

    $match = $matcher->constituent([...$row, 'legacy_id' => 'C-2'], NORTHWIND);

    expect($match?->constituent->id)->toBe($byHand->id)
        ->and($match?->by)->toBe('name and postal code')
        ->and($match?->hasAnotherId)->toBeFalse()
        // A row without an ID takes the earliest that resembles it, as it always has.
        ->and($matcher->constituent([...$row, 'legacy_id' => null], NORTHWIND)?->constituent->id)->toBe($numbered->id);
});
