<?php

declare(strict_types=1);

use App\Models\Gift;
use App\Services\Database\AppLoginService;
use Illuminate\Support\Facades\DB;

/*
 * The login the running application connects as, apart from the owner
 * that applies migrations. Creating a login is part of the transaction
 * each test runs in, so nothing here outlasts its test. These act as the
 * login with SET LOCAL ROLE, which the superuser the suite connects as may do.
 */

const APP_LOGIN = 'donoros_app_under_test';

/**
 * Set the login up as the migrate container does.
 */
function setUpAppLogin(array $config = []): void
{
    config(['donoros.database.app_login' => ['username' => APP_LOGIN, 'password' => 'a password for the application', ...$config]]);

    test()->artisan('donoros:app-login')
        ->expectsOutputToContain('The running application connects as '.APP_LOGIN)
        ->assertSuccessful();
}

function actAsAppLogin(): void
{
    DB::statement('SET LOCAL ROLE '.APP_LOGIN);
}

it('creates a login that reads and writes records as the workspace does', function () {
    setUpAppLogin();

    $attributes = DB::selectOne('select rolcanlogin, rolsuper, rolcreaterole, rolcreatedb, rolreplication, rolbypassrls from pg_roles where rolname = ?', [APP_LOGIN]);

    expect((array) $attributes)->toBe(['rolcanlogin' => true, 'rolsuper' => false, 'rolcreaterole' => false, 'rolcreatedb' => false, 'rolreplication' => false, 'rolbypassrls' => false])
        ->and((string) DB::scalar('select rolpassword from pg_authid where rolname = ?', [APP_LOGIN]))->toStartWith('SCRAM-SHA-256$4096:');

    actAsAppLogin();

    $ada = personOnFile('Ada', 'Lovelace');
    $gift = recordGift($ada, 5_000);

    expect(Gift::query()->posted()->sum('amount_cents'))->toEqual(5_000)
        ->and(DB::table('constituents')->where('id', $ada->id)->update(['first_name' => 'Augusta']))->toBe(1)
        ->and(DB::table('gifts')->where('id', $gift->id)->exists())->toBeTrue();
});

it('cannot change the rules the database keeps, which the owner can', function (string $statement, string $refusal) {
    setUpAppLogin();
    recordGift(personOnFile('Ada', 'Lovelace'), 5_000);
    actAsAppLogin();

    expectDatabaseToRefuse(fn () => DB::statement($statement), $refusal);
})->with([
    'drop a trigger of the ledger' => ['DROP TRIGGER gifts_guard ON gifts', 'must be owner of'],
    'turn the triggers of the ledger off' => ['ALTER TABLE gifts DISABLE TRIGGER ALL', 'must be owner of table gifts'],
    'add a column to a table' => ['ALTER TABLE gift_designations ADD COLUMN note text', 'must be owner of table gift_designations'],
    'empty the ledger' => ['TRUNCATE gifts CASCADE', 'permission denied for table'],
    'drop a table' => ['DROP TABLE interactions', 'must be owner of table interactions'],
    'make a table of its own' => ['CREATE TABLE notes_of_my_own (id integer)', 'permission denied for schema'],
    'make another login' => ['CREATE ROLE another_login LOGIN', 'permission denied'],
    'read a file on the server' => ["SELECT pg_read_file('/etc/passwd')", 'permission denied for function pg_read_file'],
    'run a program on the server' => ["COPY (SELECT 1) TO PROGRAM 'true'", 'permission denied'],
]);

it('says what is wrong with a name or a missing password, and never prints the password', function (array $login, string $problem) {
    config(['donoros.database.app_login' => ['username' => APP_LOGIN, 'password' => 'a password for the application', ...$login]]);

    $this->artisan('donoros:app-login')
        ->expectsOutputToContain($problem)
        ->doesntExpectOutputToContain('a password for the application')
        ->assertFailed();

    expect(DB::table('pg_roles')->where('rolname', APP_LOGIN)->exists())->toBeFalse();
})->with([
    'a name that is not one' => [['username' => 'Donor OS; DROP'], 'cannot name a login'],
    'a name PostgreSQL keeps for itself' => [['username' => 'pg_monitor'], 'cannot name a login'],
    'no password' => [['password' => ''], 'There is no password for '.APP_LOGIN.'. Set DB_APP_PASSWORD.'],
]);

it('is still refused what the ledger\'s triggers refuse', function () {
    setUpAppLogin();
    $gift = recordGift(personOnFile('Ada', 'Lovelace'), 5_000);
    actAsAppLogin();

    expectDatabaseToRefuse(fn () => DB::table('gifts')->where('id', $gift->id)->update(['amount_cents' => 1]));
    expectDatabaseToRefuse(fn () => DB::table('gifts')->where('id', $gift->id)->delete());
});

it('reads and writes a table that a later migration adds', function () {
    setUpAppLogin();
    DB::statement('CREATE TABLE ext_later_notes (id bigint generated always as identity primary key, body text)');
    actAsAppLogin();

    DB::table('ext_later_notes')->insert(['body' => 'Added after the login was made.']);

    expect(DB::table('ext_later_notes')->count())->toBe(1);
});

it('is brought back to what it may do each time, with a new password', function () {
    setUpAppLogin();
    $first = DB::scalar('select rolpassword from pg_authid where rolname = ?', [APP_LOGIN]);
    DB::statement('GRANT TRUNCATE ON gifts TO '.APP_LOGIN);

    setUpAppLogin(['password' => 'another password entirely']);

    expect(DB::scalar("select has_table_privilege(?, 'gifts', 'truncate')", [APP_LOGIN]))->toBeFalse()
        ->and(DB::scalar("select has_table_privilege(?, 'gifts', 'insert')", [APP_LOGIN]))->toBeTrue()
        ->and(DB::scalar('select rolpassword from pg_authid where rolname = ?', [APP_LOGIN]))->not->toBe($first);
});

it('may rebuild the database on a demo, and only there', function () {
    $owner = (string) DB::scalar('select current_user');
    $isMember = fn (): bool => (bool) DB::scalar('select pg_has_role(?, ?, \'member\')', [APP_LOGIN, $owner]);

    app(AppLoginService::class)->grant(APP_LOGIN, 'a password for the application', mayRebuild: true);
    expect($isMember())->toBeTrue();

    app(AppLoginService::class)->grant(APP_LOGIN, 'a password for the application');
    expect($isMember())->toBeFalse();
});

it('asks nothing of the database that only a superuser may do, for an owner that is not one', function () {
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    setUpAppLogin();
    setUpAppLogin();

    $onRoles = array_values(array_filter($statements, fn (string $sql): bool => preg_match('/^(CREATE ROLE|ALTER ROLE|GRANT "|REVOKE ")/', $sql) === 1));

    expect($onRoles)->toHaveCount(2)
        ->and($onRoles[0])->toStartWith('CREATE ROLE "'.APP_LOGIN.'" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD ')
        ->and($onRoles[1])->toStartWith('ALTER ROLE "'.APP_LOGIN.'" LOGIN PASSWORD ');
});

it('says what the database answered when it refuses, without the statement or the password\'s verifier', function () {
    DB::statement('CREATE ROLE donoros_owner_who_makes_no_roles NOLOGIN');
    DB::statement('SET LOCAL ROLE donoros_owner_who_makes_no_roles');
    config(['donoros.database.app_login' => ['username' => APP_LOGIN, 'password' => 'a password for the application']]);

    $this->artisan('donoros:app-login')
        ->expectsOutputToContain(APP_LOGIN.' could not be set up, and the database is as it was. It answered: SQLSTATE[42501]')
        ->doesntExpectOutputToContain('SCRAM-SHA-256')
        ->doesntExpectOutputToContain('CREATE ROLE')
        ->assertFailed();
});

it('says so when the login owns tables, as it does where a demo has rebuilt the database', function () {
    setUpAppLogin();
    DB::statement('CREATE TABLE made_by_a_demo_reset (id integer)');
    DB::statement('ALTER TABLE made_by_a_demo_reset OWNER TO '.APP_LOGIN);

    $this->artisan('donoros:app-login')
        ->expectsOutputToContain('which owns tables in this database and can still change them.')
        ->doesntExpectOutputToContain('cannot change the database\'s rules')
        ->assertSuccessful();
});

it('leaves the owner, and a login with privileges over the server, as they are', function () {
    $owner = (string) DB::scalar('select current_user');
    config(['donoros.database.app_login' => ['username' => $owner, 'password' => 'a password for the application']]);

    $this->artisan('donoros:app-login')->expectsOutputToContain('DonorOS connects to the database as its owner.')->assertSuccessful();

    DB::statement('CREATE ROLE '.APP_LOGIN.' CREATEROLE');
    config(['donoros.database.app_login.username' => APP_LOGIN]);

    $this->artisan('donoros:app-login')->expectsOutputToContain('privileges over the whole server')->assertFailed();

    expect(DB::scalar('select rolcreaterole from pg_roles where rolname = ?', [APP_LOGIN]))->toBeTrue();
});
