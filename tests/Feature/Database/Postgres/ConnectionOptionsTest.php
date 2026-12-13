<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * A connection to the test database, as config/database.php builds it for
 * an installation with DB_DISABLE_PREPARES set to the given value.
 */
function connectWithPreparesDisabled(string $setting): string
{
    $before = $_SERVER['DB_DISABLE_PREPARES'] ?? null;
    $_SERVER['DB_DISABLE_PREPARES'] = $setting;

    try {
        $connection = (require config_path('database.php'))['connections']['pgsql'];
    } finally {
        if ($before === null) {
            unset($_SERVER['DB_DISABLE_PREPARES']);
        } else {
            $_SERVER['DB_DISABLE_PREPARES'] = $before;
        }
    }

    config(["database.connections.prepares_{$setting}" => $connection]);

    return "prepares_{$setting}";
}

afterEach(function () {
    DB::purge('prepares_true');
    DB::purge('prepares_false');
});

// A prepared query is held by the database until it is released, so the
// query that counts them finds itself there.
it('prepares each query while the setting is off', function () {
    $connection = DB::connection(connectWithPreparesDisabled('false'));

    expect($connection->scalar('select count(*) from pg_prepared_statements'))->toBeGreaterThan(0);
});

it('sends a query in one trip, with its values bound as before, while the setting is on', function () {
    $connection = DB::connection(connectWithPreparesDisabled('true'));

    $row = $connection->selectOne(
        'select ? = true as flag, ?::text as words, ? + 1 as number, ?::date is null as missing',
        [true, "it's", 41, null],
    );

    expect($row)
        ->flag->toBeTrue()
        ->words->toBe("it's")
        ->number->toBe(42)
        ->missing->toBeTrue()
        ->and($connection->scalar('select count(*) from pg_prepared_statements'))->toBe(0);
});
