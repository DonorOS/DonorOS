<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Demo\BootsInDemoMode;

/*
 * A demo erases and seeds its own database, so there the application's
 * login is given what the owner may do, and the command says so.
 */

uses(BootsInDemoMode::class);

it('lets the login rebuild the database on a demo, and says that it may', function () {
    $owner = (string) DB::scalar('select current_user');
    config(['donoros.database.app_login' => ['username' => 'donoros_app_on_a_demo', 'password' => 'a password for the application']]);

    $this->artisan('donoros:app-login')
        ->expectsOutputToContain('which may rebuild the database, because a demo resets itself.')
        ->doesntExpectOutputToContain('cannot change the database\'s rules')
        ->assertSuccessful();

    expect(DB::scalar('select pg_has_role(?, ?, \'member\')', ['donoros_app_on_a_demo', $owner]))->toBeTrue();
});
