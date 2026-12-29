<?php

declare(strict_types=1);

use App\Services\Database\AppLoginService;
use App\Services\Reporting\ReportingRoleService;
use Illuminate\Support\Facades\DB;

/*
 * What the command does with a login is tested against PostgreSQL in
 * tests/Feature/Database/Postgres/AppLoginTest.php.
 */

it('changes nothing while no login is named', function (?string $username) {
    config(['donoros.database.app_login' => ['username' => $username, 'password' => 'a password for the application']]);

    $this->artisan('donoros:app-login')
        ->expectsOutputToContain('DonorOS connects to the database as its owner.')
        ->assertSuccessful();
})->with([null, '', '  ']);

it('refuses a database that is not PostgreSQL', function () {
    config(['database.connections.app_login_elsewhere' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $this->app->instance(AppLoginService::class, new AppLoginService(DB::connection('app_login_elsewhere'), app(ReportingRoleService::class)));
    config(['donoros.database.app_login' => ['username' => 'donoros_app', 'password' => 'a password for the application']]);

    $this->artisan('donoros:app-login')
        ->expectsOutputToContain('A separate login for the application needs PostgreSQL.')
        ->assertFailed();
});
