<?php

declare(strict_types=1);

use App\Services\Reporting\ReportingRoleService;
use App\Services\Reporting\ReportingViews;
use Illuminate\Support\Facades\DB;

/*
 * The reporting role is what a reporting tool signs in to PostgreSQL as.
 * A role belongs to the server, but creating one is part of the transaction
 * each test runs in, so nothing here outlasts its test. These act as the
 * role with SET LOCAL ROLE, which the superuser the suite connects as may do.
 */

const REPORTING_PASSWORD = 'quarterly-board-report-2026';

/**
 * Act as the role for what follows in the test.
 */
function actAsReportingRole(string $role = 'donoros_reporting'): void
{
    DB::statement("SET LOCAL ROLE {$role}");
}

/**
 * What the role is: its connection limit, its settings, and the views it
 * may read, in order.
 *
 * @return array{limit: int, settings: list<string>, reads: list<string>}
 */
function reportingRole(string $role = 'donoros_reporting'): array
{
    $settings = DB::scalar('select array_to_json(rolconfig)::text from pg_roles where rolname = ?', [$role]);

    return [
        'limit' => (int) DB::scalar('select rolconnlimit from pg_roles where rolname = ?', [$role]),
        'settings' => json_decode((string) $settings, true) ?? [],
        'reads' => array_values(array_filter(
            ReportingViews::VIEWS,
            fn (string $view): bool => (bool) DB::scalar("select has_table_privilege(?, ?, 'select')", [$role, $view]),
        )),
    ];
}

function reportingPasswordVerifier(string $role = 'donoros_reporting'): ?string
{
    $verifier = DB::scalar('select rolpassword from pg_authid where rolname = ?', [$role]);

    return $verifier === null ? null : (string) $verifier;
}

it('creates a role that reads the views without contact details, and nothing else', function () {
    $this->artisan('donoros:reporting-role')
        ->expectsQuestion('Password for donoros_reporting', REPORTING_PASSWORD)
        ->expectsOutputToContain('donoros_reporting can now read the reporting views, without names or contact details.')
        ->assertSuccessful();

    expect(reportingRole())->toBe([
        'limit' => ReportingRoleService::CONNECTION_LIMIT,
        'settings' => ['default_transaction_read_only=on', 'statement_timeout=2min', 'idle_in_transaction_session_timeout=5min'],
        'reads' => array_values(array_diff(ReportingViews::VIEWS, ReportingViews::CONTACT_VIEWS)),
    ])->and(reportingPasswordVerifier())->toStartWith('SCRAM-SHA-256$4096:');

    recordGift(personOnFile('Ada', 'Lovelace'), 5_000);
    actAsReportingRole();

    expect(DB::table('reporting_gifts')->sum('amount_cents'))->toEqual(5_000);

    expectDatabaseToRefuse(fn () => DB::table('gifts')->count(), 'permission denied for table gifts');
    expectDatabaseToRefuse(fn () => DB::table('constituents')->count(), 'permission denied for table constituents');
    expectDatabaseToRefuse(fn () => DB::table('reporting_donor_contacts')->count(), 'permission denied for view reporting_donor_contacts');
    expectDatabaseToRefuse(fn () => DB::table('funds')->update(['name' => 'Renamed by a report']), 'permission denied for table funds');
    expectDatabaseToRefuse(fn () => DB::statement('CREATE TABLE notes_of_my_own (id integer)'), 'permission denied for schema');
});

it('lets the role read names and contact details only when asked to, and takes them back', function () {
    $this->artisan('donoros:reporting-role', ['--with-contacts' => true])
        ->expectsQuestion('Password for donoros_reporting', REPORTING_PASSWORD)
        ->expectsOutputToContain('with names and contact details')
        ->assertSuccessful();

    expect(reportingRole()['reads'])->toBe(ReportingViews::VIEWS);

    $verifier = reportingPasswordVerifier();

    $this->artisan('donoros:reporting-role')
        ->expectsQuestion('New password for donoros_reporting', '')
        ->assertSuccessful();

    expect(reportingRole()['reads'])->not->toContain('reporting_donor_contacts')
        ->and(reportingPasswordVerifier())->toBe($verifier);
});

it('gives an existing role a new password only when one is typed', function () {
    app(ReportingRoleService::class)->grant('donoros_reporting', false, REPORTING_PASSWORD);
    $verifier = reportingPasswordVerifier();

    $this->artisan('donoros:reporting-role')
        ->expectsQuestion('New password for donoros_reporting', 'a different password for 2027')
        ->assertSuccessful();

    expect(reportingPasswordVerifier())->not->toBe($verifier)->toStartWith('SCRAM-SHA-256$4096:');
});

it('keeps the password from the server, sending only the verifier PostgreSQL itself would keep', function () {
    DB::statement("SET LOCAL password_encryption = 'scram-sha-256'");
    DB::statement("CREATE ROLE reporting_verifier_check LOGIN PASSWORD 'quarterly-board-report-2026'");

    $kept = (string) reportingPasswordVerifier('reporting_verifier_check');
    $salt = base64_decode(explode(':', explode('$', $kept)[1])[1], true);

    expect(app(ReportingRoleService::class)->verifier(REPORTING_PASSWORD, (string) $salt))->toBe($kept);
});

it('refuses a password that is short, or not plain ASCII, and changes nothing', function (string $password, string $problem) {
    $this->artisan('donoros:reporting-role')
        ->expectsQuestion('Password for donoros_reporting', $password)
        ->expectsOutputToContain($problem)
        ->assertFailed();

    expect(app(ReportingRoleService::class)->exists('donoros_reporting'))->toBeFalse();
})->with([
    'too short' => ['board-report', 'Use at least 16 characters.'],
    'not ASCII' => ['rapport-trimestriel-été', 'Use letters, digits, spaces, and the punctuation on a US keyboard.'],
]);

it('removes the role, and says so when there is none', function () {
    app(ReportingRoleService::class)->grant('donoros_reporting', true, REPORTING_PASSWORD);

    $this->artisan('donoros:reporting-role', ['--revoke' => true])
        ->expectsOutputToContain('donoros_reporting was removed.')
        ->assertSuccessful();

    expect(app(ReportingRoleService::class)->exists('donoros_reporting'))->toBeFalse();

    $this->artisan('donoros:reporting-role', ['--revoke' => true])
        ->expectsOutputToContain('There is no role named donoros_reporting. Nothing was changed.')
        ->assertSuccessful();
});

it('prints the statements for the owner of the database to run, and changes nothing', function () {
    $this->artisan('donoros:reporting-role', ['role' => 'board_reports', '--sql' => true])
        ->expectsOutputToContain('CREATE ROLE "board_reports" LOGIN CONNECTION LIMIT 5;')
        ->expectsOutputToContain('ALTER ROLE "board_reports" SET default_transaction_read_only = on;')
        ->expectsOutputToContain('GRANT SELECT ON reporting_gifts, reporting_gift_designations, reporting_soft_credits, reporting_donors, reporting_funds, reporting_campaigns, reporting_retention TO "board_reports";')
        ->expectsOutputToContain('\\password board_reports')
        ->doesntExpectOutputToContain('PASSWORD')
        ->assertSuccessful();

    expect(app(ReportingRoleService::class)->exists('board_reports'))->toBeFalse();
});

it('refuses a role that is more than a reporting role, and leaves it as it is', function (string $name, string $refusal) {
    $this->artisan('donoros:reporting-role', ['role' => $name, '--revoke' => true])
        ->expectsOutputToContain($refusal)
        ->assertFailed();

    expect(app(ReportingRoleService::class)->exists($name))->toBeTrue();
})->with([
    'the role DonorOS connects as' => [fn (): string => (string) DB::scalar('select current_user'), 'is the role DonorOS itself connects as'],
    'a role that may create databases' => [function (): string {
        DB::statement('CREATE ROLE reporting_with_createdb LOGIN CREATEDB');

        return 'reporting_with_createdb';
    }, 'more than a reporting role may have'],
    'a role that belongs to another' => [function (): string {
        DB::statement('CREATE ROLE reporting_member LOGIN IN ROLE pg_read_all_data');

        return 'reporting_member';
    }, 'more than a reporting role may have'],
]);

it('refuses a name that is not a plain lower-case identifier', function (string $name) {
    $this->artisan('donoros:reporting-role', ['role' => $name, '--sql' => true])
        ->expectsOutputToContain('cannot name a reporting role')
        ->assertFailed();
})->with(['Reporting', 'reporting"; drop table gifts; --', 'pg_reporting', '1reporting']);
