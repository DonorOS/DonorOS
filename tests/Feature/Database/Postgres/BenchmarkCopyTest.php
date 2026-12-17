<?php

declare(strict_types=1);

use App\Models\Constituent;
use App\Models\Fund;
use App\Models\User;
use App\Services\Benchmark\LedgerLoader;
use App\Services\Benchmark\SyntheticNonprofit;
use App\Services\Benchmark\Writers\PostgresCopyWriter;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/*
 * On PostgreSQL the benchmark seeder writes with COPY, past the actions.
 * What it writes must arrive exactly as it was given, and the ledger's
 * triggers must still judge every gift it posts.
 */

/**
 * The connection the tests run on, as the seeder is given it.
 */
function copyConnection(): Connection
{
    $connection = DB::connection();

    return $connection instanceof Connection ? $connection : throw new LogicException('Expected a database connection.');
}

/**
 * A gift row as `SyntheticNonprofit` lists its columns, with what a test changes.
 *
 * @param  array<string, int|string|bool|null>  $values
 * @return list<int|string|bool|null>
 */
function copyGiftRow(array $values): array
{
    $row = array_fill_keys(SyntheticNonprofit::COLUMNS['gifts'], null);

    return array_values(array_replace($row, [
        'entry_type' => 'gift',
        'status' => 'draft',
        'gift_date' => '2026-03-02',
        'amount_cents' => 5_000,
        'currency' => 'USD',
        'fair_market_value_cents' => 0,
        'tax_deductible_cents' => 5_000,
        'payment_method' => 'check',
        'is_anonymous' => false,
        'created_at' => '2026-03-02 12:00:00',
        'updated_at' => '2026-03-02 12:00:00',
    ], $values));
}

it('writes text as it was given: tabs, line breaks, backslashes, and the marker for nothing', function () {
    $name = "Tab\there, a line\nbreak, a return\r, a \\ and \\N spelled out";

    (new PostgresCopyWriter(copyConnection()))->write('households', SyntheticNonprofit::COLUMNS['households'], [
        [90_001, $name, '', 'Friends', '2026-01-01 00:00:00', null],
    ]);

    $household = DB::table('households')->where('id', 90_001)->sole();

    expect($household->name)->toBe($name)
        ->and($household->formal_salutation)->toBe('')
        ->and($household->informal_salutation)->toBe('Friends')
        ->and($household->updated_at)->toBeNull();
});

it('writes true and false as PostgreSQL reads them', function () {
    $donor = Constituent::factory()->create();

    (new PostgresCopyWriter(copyConnection()))->write('email_addresses', SyntheticNonprofit::COLUMNS['email_addresses'], [
        [90_001, $donor->id, 'first@example.org', 'personal', true, '2026-01-01 00:00:00', '2026-01-01 00:00:00'],
        [90_002, $donor->id, 'second@example.org', 'work', false, '2026-01-01 00:00:00', '2026-01-01 00:00:00'],
    ]);

    expect(DB::table('email_addresses')->orderBy('id')->pluck('is_primary', 'email')->all())
        ->toBe(['first@example.org' => true, 'second@example.org' => false]);
});

it('cannot write a gift that is already posted', function () {
    $donor = Constituent::factory()->create();

    expectDatabaseToRefuse(fn () => (new PostgresCopyWriter(copyConnection()))->write('gifts', SyntheticNonprofit::COLUMNS['gifts'], [
        copyGiftRow(['id' => 90_001, 'donor_id' => $donor->id, 'status' => 'posted']),
    ]), 'gifts are inserted as drafts', PDOException::class);
});

it('posts a gift only when its designations total its amount, and writes nothing of a chunk that fails', function () {
    $donor = Constituent::factory()->create();
    $fund = Fund::factory()->create();
    $loader = new LedgerLoader(copyConnection(), new PostgresCopyWriter(copyConnection()), User::factory()->create()->id);
    $chunk = fn (int $designated): array => [
        'gifts' => [copyGiftRow(['id' => 90_001, 'donor_id' => $donor->id])],
        'gift_designations' => [[90_001, 90_001, $fund->id, null, $designated, '2026-03-02 12:00:00', '2026-03-02 12:00:00']],
    ];

    expectDatabaseToRefuse(fn () => $loader->load($chunk(4_000)), 'designations total 4000 but the gift amount is 5000');

    expect(DB::table('gifts')->where('id', 90_001)->exists())->toBeFalse();

    $loader->load($chunk(5_000));

    expect(DB::table('gifts')->where('id', 90_001)->value('status'))->toBe('posted');
});
