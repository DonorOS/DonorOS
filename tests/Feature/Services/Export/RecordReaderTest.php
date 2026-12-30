<?php

declare(strict_types=1);

use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Services\Export\RecordReader;
use Illuminate\Support\Facades\DB;

/*
 * An export reads its query once, however many rows it has: a view that
 * sums over the ledger cannot be asked again for every slice of rows.
 */

/**
 * The statements that ran the query itself, among those a callback sends.
 *
 * @return list<string>
 */
function statementsReadingConstituents(Closure $work): array
{
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        if (str_contains($query->sql, 'from "constituents"')) {
            $statements[] = $query->sql;
        }
    });

    $work();

    return $statements;
}

it('reads every record once, in the order of the query, a slice at a time', function () {
    $names = ['Abel', 'Baker', 'Cole', 'Dunn', 'Eads'];

    foreach (array_reverse($names) as $name) {
        $constituent = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => $name]);
        EmailAddress::factory()->primary()->create(['constituent_id' => $constituent->id, 'email' => strtolower($name).'@example.org']);
    }

    $read = [];
    $statements = statementsReadingConstituents(function () use (&$read): void {
        $query = Constituent::query()->with('primaryEmail')->orderBy('sort_name');

        foreach (app(RecordReader::class)->read($query, 2) as $constituent) {
            // The relation is loaded with the slice: reading it here would
            // otherwise be refused as a lazy load.
            $read[] = [$constituent->last_name, $constituent->primaryEmail?->email];
        }
    });

    expect($read)->toBe(array_map(fn (string $name): array => [$name, strtolower($name).'@example.org'], $names))
        ->and($statements)->toHaveCount(1);
});

it('reads a query that finds nothing', function () {
    expect(iterator_to_array(app(RecordReader::class)->read(Constituent::query()->orderBy('id')), false))->toBe([]);
});

it('reads a last slice that is full', function () {
    Constituent::factory()->count(4)->create();

    expect(iterator_to_array(app(RecordReader::class)->read(Constituent::query()->orderBy('id'), 2), false))->toHaveCount(4);
});

it('leaves the connection as it found it when the reading stops early', function () {
    Constituent::factory()->count(5)->create();
    $level = DB::transactionLevel();

    $reader = app(RecordReader::class)->read(Constituent::query()->orderBy('id'), 2);
    $first = $reader->current();
    unset($reader);

    expect($first)->toBeInstanceOf(Constituent::class)
        ->and(DB::transactionLevel())->toBe($level)
        ->and(Constituent::query()->count())->toBe(5)
        ->and(iterator_to_array(app(RecordReader::class)->read(Constituent::query()->orderBy('id'), 2), false))->toHaveCount(5);
});
