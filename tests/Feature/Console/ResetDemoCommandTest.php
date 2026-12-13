<?php

declare(strict_types=1);

use App\Enums\DemoAccount;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\GivingPage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * `donoros:demo-reset` erases the database and seeds the demo nonprofit
 * again. It runs only on a public demo.
 */

/**
 * Turn demo mode on, as DONOROS_DEMO_MODE does.
 */
function demoModeOn(): void
{
    config(['donoros.demo.enabled' => true]);
}

/**
 * The four demo accounts.
 */
function demoAccounts(): void
{
    foreach (DemoAccount::cases() as $account) {
        User::factory()->role($account->role())->create(['email' => $account->email()]);
    }
}

it('refuses to run while demo mode is off, and changes nothing', function (array $options) {
    demoAccounts();
    $donor = Constituent::factory()->create();

    $this->artisan('donoros:demo-reset', $options)
        ->expectsOutputToContain('Demo mode is off, so nothing was changed.')
        ->assertFailed();

    expect(User::query()->count())->toBe(4)
        ->and($donor->fresh())->not->toBeNull();
})->with([
    'asked plainly' => [[]],
    'forced' => [['--force' => true]],
]);

it('refuses a database whose accounts are not the demo\'s, even in demo mode', function (Closure $accounts) {
    demoModeOn();
    $accounts();
    $donor = Constituent::factory()->create();
    $users = User::query()->count();

    $this->artisan('donoros:demo-reset', ['--force' => true])
        ->expectsOutputToContain('This database holds accounts that are not the demo\'s, so nothing was changed.')
        ->assertFailed();

    expect(User::query()->count())->toBe($users)
        ->and($donor->fresh())->not->toBeNull();
})->with([
    'an installation\'s own admin' => [fn () => User::factory()->create(['email' => 'ada@riverbend.example'])],
    'three of the four demo accounts' => [function () {
        demoAccounts();
        User::query()->where('email', DemoAccount::Viewer->email())->delete();
    }],
]);

it('asks before it erases anything, and stops when the answer is no', function () {
    demoModeOn();
    demoAccounts();
    $donor = Constituent::factory()->create();

    $this->artisan('donoros:demo-reset')
        ->expectsConfirmation('This erases every record in the database and seeds the demo again. Continue?', 'no')
        ->expectsOutputToContain('Nothing was changed.')
        ->assertFailed();

    expect($donor->fresh())->not->toBeNull();
});

it('erases what visitors left, seeds the demo again, and leaves nothing in the cache or on the queue', function () {
    // The reset replaces the schema, which cannot happen inside the
    // transaction a test runs in. The next test migrates afresh.
    DB::rollBack();
    demoModeOn();
    demoAccounts();
    $stranger = User::factory()->create(['email' => 'visitor@example.net']);
    $left = Constituent::factory()->create(['first_name' => 'Left', 'last_name' => 'Behind']);
    Cache::put('left-by-a-visitor', true);
    config(['queue.default' => 'database']);
    $this->travelTo('2026-12-12 10:00:00');

    $this->artisan('donoros:demo-reset', ['--force' => true])
        ->expectsOutputToContain('The demo was reset.')
        ->assertSuccessful();

    expect(User::query()->orderBy('id')->pluck('email')->all())
        ->toBe(['admin@example.org', 'development@example.org', 'finance@example.org', 'viewer@example.org'])
        ->and(User::query()->whereKey($stranger->id)->where('email', $stranger->email)->exists())->toBeFalse()
        ->and(Constituent::query()->where('last_name', $left->last_name)->where('first_name', 'Left')->exists())->toBeFalse()
        ->and(Gift::query()->count())->toBeGreaterThan(100)
        ->and(GiftBatch::query()->count())->toBeGreaterThan(0)
        ->and(GivingPage::query()->where('slug', 'give')->where('is_published', true)->exists())->toBeTrue()
        ->and(Cache::has('left-by-a-visitor'))->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('seeds a database that holds no accounts, as on the demo\'s first run', function (Closure $arrange) {
    DB::rollBack();
    $arrange();
    demoModeOn();
    $this->travelTo('2026-12-12 10:00:00');

    $this->artisan('donoros:demo-reset', ['--force' => true])->assertSuccessful();

    expect(User::query()->count())->toBe(4);
})->with([
    'no tables yet' => [fn () => Schema::dropAllTables()],
    'migrated and empty' => [fn () => null],
]);
