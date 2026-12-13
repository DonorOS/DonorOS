<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('removes the entries of the database cache that have expired, and keeps the rest', function () {
    config(['cache.default' => 'database']);
    $this->travelTo('2026-12-12 10:00:00');
    Cache::put('rate-limit', 3, now()->addMinute());
    Cache::put('goal', 250_000, now()->addDay());
    Cache::forever('installed', true);

    $this->travel(5)->minutes();

    $this->artisan('donoros:prune-cache')
        ->expectsOutputToContain('1 expired entry was removed.')
        ->assertSuccessful();

    expect(DB::table('cache')->count())->toBe(2)
        ->and(Cache::get('goal'))->toBe(250_000)
        ->and(Cache::get('installed'))->toBeTrue();
});

it('removes nothing when the cache is kept somewhere else', function () {
    DB::table('cache')->insert(['key' => 'left-by-another-store', 'value' => 'i:1;', 'expiration' => now()->subDay()->getTimestamp()]);

    $this->artisan('donoros:prune-cache')
        ->expectsOutputToContain('The cache is not kept in the database, so nothing was removed.')
        ->assertSuccessful();

    expect(DB::table('cache')->count())->toBe(1);
});
