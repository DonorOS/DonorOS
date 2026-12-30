<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Artisan;

/*
 * `donoros:benchmark-run` measures what the workspace does with the data
 * on file. Each scenario runs once here, on a small seeded nonprofit, so
 * that none stops working unseen.
 */

beforeEach(function () {
    $this->artisan('donoros:benchmark-seed', ['--constituents' => 150, '--gifts' => 900, '--years' => 3, '--seed' => 11])->assertSuccessful();
});

it('runs every scenario and reports its times and queries', function () {
    $path = tempnam(sys_get_temp_dir(), 'benchmark');

    $code = Artisan::call('donoros:benchmark-run', ['--runs' => 1, '--json' => $path]);
    $results = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    unlink($path);

    expect($code)->toBe(0)
        ->and(array_column($results, 'name'))->toContain('home', 'home.figures', 'people.by-giving', 'gifts.unacknowledged', 'views', 'count.lybunt', 'view.lybunt', 'view.expiring-cards', 'profile', 'duplicates', 'search.global', 'search.name', 'search.short', 'campaigns', 'campaigns.raised', 'funds', 'funds.raised', 'export.active-donors', 'mcp.lapsed', 'receipts', 'receipts.waiting', 'receipts.preview', 'receipts.preview-gifts', 'receipts.listing', 'search.two-letters', 'picker.two-letters', 'picker.name', 'data-health')
        ->and(collect($results)->every(fn (array $result): bool => $result['failure'] === null && $result['runs'] === 1 && $result['medianMs'] >= 0))->toBeTrue()
        ->and(collect($results)->firstWhere('name', 'home')['queries'])->toBeGreaterThan(0);
});

it('measures only the scenarios named, by name or by prefix', function () {
    $path = tempnam(sys_get_temp_dir(), 'benchmark');

    $this->artisan('donoros:benchmark-run', ['scenarios' => ['home', 'view.*'], '--runs' => 1, '--json' => $path])->assertSuccessful();
    $names = array_column(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR), 'name');
    unlink($path);

    expect($names[0])->toBe('home')
        ->and(array_slice($names, 1))->toHaveCount(8)
        ->each->toStartWith('view.');
});

it('lists the scenarios without measuring them', function () {
    $this->artisan('donoros:benchmark-run', ['--list' => true])
        ->expectsOutputToContain('receipts.preview')
        ->doesntExpectOutputToContain('median')
        ->assertSuccessful();
});

it('says when a scenario named is not one', function () {
    $this->artisan('donoros:benchmark-run', ['scenarios' => ['homepage']])
        ->expectsOutputToContain('There is no scenario [homepage].')
        ->assertFailed();
});

it('refuses to run in production and on a demo', function (Closure $setting, string $message) {
    $setting();

    $this->artisan('donoros:benchmark-run', ['--runs' => 1])
        ->expectsOutputToContain($message)
        ->doesntExpectOutputToContain('median')
        ->assertFailed();
})->with([
    'in production' => [fn () => app()->instance('env', 'production'), 'does not run in production'],
    'on a demo' => [fn () => config(['donoros.demo.enabled' => true]), 'does not run on a public demo'],
]);

it('needs an admin who can sign in', function () {
    User::query()->update(['deactivated_at' => now()]);

    $this->artisan('donoros:benchmark-run', ['--runs' => 1])
        ->expectsOutputToContain('No admin can sign in.')
        ->assertFailed();
});
