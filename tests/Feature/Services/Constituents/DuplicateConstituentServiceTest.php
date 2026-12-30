<?php

declare(strict_types=1);

use App\Actions\Constituents\DismissDuplicateAction;
use App\Enums\DuplicateConfidence;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Services\Constituents\DuplicateConstituentService;
use Illuminate\Support\Facades\DB;

/*
 * Which two constituents are a pair to review, how sure the pair is, and
 * what a person is told the two share.
 */

/**
 * The pairs of a confidence, each as its two ids.
 *
 * @return list<array{int, int}>
 */
function pairsFound(DuplicateConfidence $confidence): array
{
    return app(DuplicateConstituentService::class)->pairs($confidence)
        ->orderBy('a.constituent_id')
        ->orderBy('b.constituent_id')
        ->get()
        ->map(fn (object $row): array => [(int) $row->constituent_id, (int) $row->other_constituent_id])
        ->all();
}

it('pairs two records as likely duplicates', function (Closure $records, array $reasons) {
    [$first, $second] = $records();
    buildMatchKeys();
    $duplicates = app(DuplicateConstituentService::class);

    expect(pairsFound(DuplicateConfidence::Likely))->toBe([[$first->id, $second->id]])
        ->and(pairsFound(DuplicateConfidence::Possible))->toBe([])
        ->and($duplicates->count(DuplicateConfidence::Likely))->toBe(1)
        ->and($duplicates->count(DuplicateConfidence::Possible))->toBe(0)
        ->and($duplicates->reasons($first, $second))->toBe($reasons);
})->with([
    'the same name and email address' => [
        fn () => [personOnFile('Elena', 'Morales', email: 'elena@example.org'), personOnFile('elena', 'MORALES', email: 'elena@example.org')],
        ['Same name and email address'],
    ],
    'the same name and phone number, written differently' => [
        fn () => [personOnFile('Elena', 'Morales', phone: '(541) 555-0101'), personOnFile('Elena', 'Morales', phone: '+1 541.555.0101')],
        ['Same name and phone number'],
    ],
    'the same name and street address, written differently' => [
        fn () => [personOnFile('Elena', 'Morales', street: '12 North Mill Street, Apt 2', postalCode: '97477'), personOnFile('Elena', 'Morales', street: '12 N. Mill St', postalCode: '97477-1234')],
        ['Same name and street address'],
    ],
    'the same name and street address where one has no postal code' => [
        fn () => [personOnFile('Elena', 'Morales', street: '12 Mill Street'), personOnFile('Elena', 'Morales', street: '12 Mill St', postalCode: '97477')],
        ['Same name and street address'],
    ],
    'two organizations with the same name and email address' => [
        fn () => [
            tap(Constituent::factory()->organization()->create(['organization_name' => 'Riverbend Hardware']), fn (Constituent $one) => EmailAddress::factory()->create(['constituent_id' => $one->id, 'email' => 'office@riverbend.example'])),
            tap(Constituent::factory()->organization()->create(['organization_name' => 'Riverbend Hardware.']), fn (Constituent $one) => EmailAddress::factory()->create(['constituent_id' => $one->id, 'email' => 'office@riverbend.example'])),
        ],
        ['Same name and email address'],
    ],
    'everything the same, told once each' => [
        fn () => [
            personOnFile('Elena', 'Morales', email: 'elena@example.org', phone: '541-555-0101', street: '12 Mill St', postalCode: '97477'),
            personOnFile('Elena', 'Morales', email: 'elena@example.org', phone: '541-555-0101', street: '12 Mill St', postalCode: '97477'),
        ],
        ['Same name and email address', 'Same name and phone number', 'Same name and street address'],
    ],
]);

it('pairs two records as possible duplicates', function (Closure $records, array $reasons) {
    [$first, $second] = $records();
    buildMatchKeys();
    $duplicates = app(DuplicateConstituentService::class);

    expect(pairsFound(DuplicateConfidence::Possible))->toBe([[$first->id, $second->id]])
        ->and(pairsFound(DuplicateConfidence::Likely))->toBe([])
        ->and($duplicates->count(DuplicateConfidence::Possible))->toBe(1)
        ->and($duplicates->reasons($first, $second))->toBe($reasons);
})->with([
    'the same name in one postal code, at different streets' => [
        fn () => [personOnFile('Elena', 'Morales', street: '12 Mill St', postalCode: '97477'), personOnFile('Elena', 'Morales', street: '40 Oak Ave', postalCode: '97477')],
        ['Same name and postal code'],
    ],
    'a similar name in one postal code' => [
        fn () => [personOnFile('Katherine', 'Smyth', street: '12 Mill St', postalCode: '97477'), personOnFile('Kathy', 'Smith', street: '40 Oak Ave', postalCode: '97477')],
        ['Similar name and the same postal code'],
    ],
    'an email address shared between households' => [
        fn () => [personOnFile('Elena', 'Morales', email: 'family@example.org'), personOnFile('Marco', 'Diaz', email: 'family@example.org')],
        ['Same email address'],
    ],
    'a phone number shared between households' => [
        fn () => [personOnFile('Elena', 'Morales', phone: '541-555-0101'), personOnFile('Marco', 'Diaz', phone: '541-555-0101')],
        ['Same phone number'],
    ],
]);

it('does not pair two records', function (Closure $records) {
    $records();
    buildMatchKeys();

    expect(pairsFound(DuplicateConfidence::Likely))->toBe([])
        ->and(pairsFound(DuplicateConfidence::Possible))->toBe([]);
})->with([
    'with the same name and nothing else in common' => [fn () => [personOnFile('Elena', 'Morales', email: 'one@example.org'), personOnFile('Elena', 'Morales', email: 'two@example.org')]],
    'who share an email address and a phone number within one household' => [function () {
        $elena = personOnFile('Elena', 'Morales', email: 'family@example.org', phone: '541-555-0101');
        $marco = personOnFile('Marco', 'Morales', email: 'family@example.org', phone: '541-555-0101', attributes: ['household_id' => $elena->household_id, 'household_role' => 'spouse']);

        return [$elena, $marco];
    }],
    'who share a surname and a first initial within one household' => [function () {
        $miriam = personOnFile('Miriam', 'Calloway', postalCode: '97477');
        $mei = personOnFile('Mei', 'Calloway', attributes: ['household_id' => $miriam->household_id, 'household_role' => 'child']);

        return [$miriam, $mei];
    }],
    'when one is a person and the other an organization' => [function () {
        $person = personOnFile('Riverbend', 'Hardware', email: 'office@riverbend.example');
        $organization = Constituent::factory()->organization()->create(['organization_name' => 'Riverbend Hardware']);
        EmailAddress::factory()->create(['constituent_id' => $organization->id, 'email' => 'office@riverbend.example']);

        return [$person, $organization];
    }],
    'when one is archived' => [fn () => [personOnFile('Elena', 'Morales', email: 'elena@example.org'), personOnFile('Elena', 'Morales', email: 'elena@example.org', attributes: ['archived_at' => now()])]],
    'in different postal codes with similar names' => [fn () => [personOnFile('Katherine', 'Smyth', postalCode: '97477'), personOnFile('Kathy', 'Smith', postalCode: '97401')]],
    'in one postal code, whose last names only end alike' => [fn () => [personOnFile('Miriam', 'Farouk', postalCode: '97477'), personOnFile('Mateo', 'Varga', postalCode: '97477')]],
]);

it('pairs two people in one household who have the same name and email address', function () {
    $elena = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $again = personOnFile('Elena', 'Morales', email: 'elena@example.org', attributes: ['household_id' => $elena->household_id, 'household_role' => 'other']);
    buildMatchKeys();

    expect(pairsFound(DuplicateConfidence::Likely))->toBe([[$elena->id, $again->id]]);
});

it('counts a pair once, as likely, when it shares more than one thing', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org', street: '12 Mill St', postalCode: '97477');
    $second = personOnFile('Elena', 'Morales', email: 'elena@example.org', street: '40 Oak Ave', postalCode: '97477');
    buildMatchKeys();
    $duplicates = app(DuplicateConstituentService::class);

    expect($duplicates->count(DuplicateConfidence::Likely))->toBe(1)
        ->and($duplicates->count(DuplicateConfidence::Possible))->toBe(0)
        ->and($duplicates->reasons($first, $second))->toBe(['Same name and email address', 'Same name and postal code'])
        ->and($duplicates->pairs()->get())->toHaveCount(1);
});

it('leaves out a key that more than twenty constituents share', function () {
    $sharing = fn (int $count, string $email) => Constituent::factory()->count($count)->create()
        ->each(fn (Constituent $constituent) => EmailAddress::factory()->create(['constituent_id' => $constituent->id, 'email' => $email]));

    $sharing(DuplicateConstituentService::CROWD + 1, 'frontdesk@bigemployer.example');
    $sharing(3, 'family@example.org');
    buildMatchKeys();

    // Three people sharing an address are three pairs. Twenty-one are none.
    expect(app(DuplicateConstituentService::class)->count(DuplicateConfidence::Possible))->toBe(3);
});

it('leaves out a pair that was set aside, until it is offered again', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $second = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $third = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    buildMatchKeys();
    $duplicates = app(DuplicateConstituentService::class);

    $dismissal = app(DismissDuplicateAction::class)->handle($second, $first);

    expect(pairsFound(DuplicateConfidence::Likely))->toBe([[$first->id, $third->id], [$second->id, $third->id]])
        ->and($duplicates->dismissedCount())->toBe(1)
        ->and($duplicates->dismissed()->items()[0]->is($dismissal))->toBeTrue();

    app(DismissDuplicateAction::class)->undo($dismissal);

    expect($duplicates->count(DuplicateConfidence::Likely))->toBe(3)
        ->and($duplicates->dismissedCount())->toBe(0);
});

it('lists the constituents who are in a pair', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $second = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $shared = personOnFile('Marco', 'Diaz', email: 'family@example.org');
    $sharing = personOnFile('Rosa', 'Diaz', email: 'family@example.org');
    personOnFile('Nobody', 'Else', email: 'alone@example.org');
    buildMatchKeys();
    $duplicates = app(DuplicateConstituentService::class);

    expect($duplicates->candidates(DuplicateConfidence::Likely)->orderBy('id')->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and($duplicates->candidates(DuplicateConfidence::Possible)->orderBy('id')->pluck('id')->all())->toBe([$shared->id, $sharing->id]);
});

it('gives a page of pairs with what a person needs to compare them', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org', phone: '541-555-0101', street: '12 Mill St', postalCode: '97477');
    $second = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    EmailAddress::factory()->create(['constituent_id' => $first->id, 'email' => 'aaa-second@example.org']);
    recordGift($first, 12_500, giftDate: '2026-03-01');
    recordGift($first, 2_500, giftDate: '2026-06-01');
    buildMatchKeys();

    $page = app(DuplicateConstituentService::class)->page(DuplicateConfidence::Likely);
    $pair = $page->items()[0];

    expect($page->total())->toBe(1)
        ->and($pair->confidence)->toBe(DuplicateConfidence::Likely)
        ->and($pair->reasons)->toBe(['Same name and email address'])
        ->and($pair->first->constituent->is($first))->toBeTrue()
        ->and($pair->first->emails)->toBe(['elena@example.org', 'aaa-second@example.org'])
        ->and($pair->first->phones)->toBe(['541-555-0101'])
        ->and($pair->first->addressLines[0])->toBe('12 Mill St')
        ->and($pair->first->lifetimeCents)->toBe(15_000)
        ->and($pair->first->lastGiftOn?->toDateString())->toBe('2026-06-01')
        ->and($pair->second->constituent->is($second))->toBeTrue()
        ->and($pair->second->phones)->toBe([])
        ->and($pair->second->addressLines)->toBe([])
        ->and($pair->second->lifetimeCents)->toBe(0)
        ->and($pair->second->lastGiftOn)->toBeNull();
});

it('pages through the pairs in a steady order', function () {
    foreach (range(1, 3) as $family) {
        personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org");
        personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org");
    }

    buildMatchKeys();
    $duplicates = app(DuplicateConstituentService::class);

    $first = $duplicates->page(DuplicateConfidence::Likely, 1, 2);
    $second = $duplicates->page(DuplicateConfidence::Likely, 2, 2);

    expect($first->total())->toBe(3)
        ->and($first->items())->toHaveCount(2)
        ->and($first->hasMorePages())->toBeTrue()
        ->and($second->items())->toHaveCount(1)
        ->and($second->hasMorePages())->toBeFalse()
        ->and($first->items()[0]->first->constituent->id)->toBeLessThan($second->items()[0]->first->constituent->id);
});

it('finds the pairs once for a page and for the counts of both confidences', function () {
    foreach (range(1, 3) as $family) {
        personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org");
        personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org");
    }
    personOnFile('Marcus', 'Bell', street: '12 Mill St', postalCode: '97477');
    personOnFile('Marcus', 'Bell', street: '40 Oak Ave', postalCode: '97477');
    buildMatchKeys();
    $duplicates = app(DuplicateConstituentService::class);

    DB::enableQueryLog();
    $review = $duplicates->review(DuplicateConfidence::Likely, 2, 2);
    $comparisons = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'count(*) between 2 and'));
    DB::disableQueryLog();
    DB::flushQueryLog();

    expect($comparisons)->toHaveCount(1)
        ->and($review->counts)->toBe(['likely' => 3, 'possible' => 1])
        ->and($review->pairs->total())->toBe(3)
        ->and($review->pairs->currentPage())->toBe(2)
        ->and($review->pairs->items())->toHaveCount(1)
        ->and($duplicates->counts())->toBe(['likely' => 3, 'possible' => 1])
        ->and($duplicates->review(DuplicateConfidence::Possible)->counts)->toBe(['likely' => 3, 'possible' => 1])
        ->and($duplicates->review(DuplicateConfidence::Possible)->pairs->items())->toHaveCount(1);
});

it('gives the last page when asked for one past it, and the counts when there are no pairs', function () {
    $duplicates = app(DuplicateConstituentService::class);

    expect($duplicates->counts())->toBe(['likely' => 0, 'possible' => 0])
        ->and($duplicates->review(DuplicateConfidence::Likely, 4)->pairs->currentPage())->toBe(1);

    foreach (range(1, 3) as $family) {
        personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org");
        personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org");
    }
    buildMatchKeys();

    $review = $duplicates->review(DuplicateConfidence::Likely, 9, 2);

    expect($review->pairs->currentPage())->toBe(2)
        ->and($review->pairs->items())->toHaveCount(1)
        ->and($review->counts)->toBe(['likely' => 3, 'possible' => 0])
        ->and($duplicates->review(DuplicateConfidence::Possible, 9, 2)->pairs->currentPage())->toBe(1);
});

it('finds the pairs with statements that are no larger for more of them', function () {
    $enter = fn (int $from, int $to) => collect(range($from, $to))->each(function (int $family): void {
        personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org");
        personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org");
    });

    $bound = function (): int {
        DB::enableQueryLog();
        app(DuplicateConstituentService::class)->count(DuplicateConfidence::Likely);
        $statements = DB::getQueryLog();
        DB::disableQueryLog();
        DB::flushQueryLog();

        return count($statements) * 1000 + count($statements[0]['bindings']);
    };

    $enter(1, 2);
    buildMatchKeys();
    $forTwo = $bound();

    $enter(3, 12);
    buildMatchKeys();

    expect(app(DuplicateConstituentService::class)->count(DuplicateConfidence::Likely))->toBe(12)
        ->and($bound())->toBe($forTwo);
});
