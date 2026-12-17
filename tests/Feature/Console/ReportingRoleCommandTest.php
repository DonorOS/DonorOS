<?php

declare(strict_types=1);

use App\Services\Reporting\ReportingRoleService;
use App\Services\Reporting\ReportingViews;
use Illuminate\Support\Facades\DB;

it('refuses a database that is not PostgreSQL before it asks for anything', function () {
    config(['database.connections.reporting_elsewhere' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $sqlite = DB::connection('reporting_elsewhere');
    $this->app->instance(ReportingRoleService::class, new ReportingRoleService($sqlite, new ReportingViews($sqlite)));

    $this->artisan('donoros:reporting-role')
        ->expectsOutputToContain('The reporting views and their role need PostgreSQL. This database is not PostgreSQL.')
        ->assertFailed();
});
