<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;

/*
 * An address names a record by its id. PostgreSQL refuses to compare an id
 * with anything but a whole number in range, so an address that holds
 * something else is answered as a missing page before it reaches the
 * database.
 */

it('answers not found for an address whose record key cannot be an id', function (string $address, string $key) {
    $this->actingAs(User::factory()->create())
        ->get(str_replace('{key}', $key, $address))
        ->assertNotFound();
})->with([
    'a constituent' => '/people/{key}',
    'a gift' => '/gifts/{key}',
    'a batch' => '/gift-batches/{key}',
    'a deposit summary' => '/gift-batches/{key}/deposit-summary',
    'a receipt' => '/receipts/{key}/pdf',
    'a run\'s packet' => '/receipt-runs/{key}/packet',
    'an import' => '/settings/imports/{key}',
    'an invitation' => '/invitation/{key}',
])->with([
    'a word' => 'batches',
    'a number too large to be an id' => '99999999999999999999',
]);

it('leaves no key in an address unchecked', function () {
    // The parameters that are text by design: a giving page's slug, a
    // gateway's name, and the files the framework serves.
    $text = ['slug', 'provider', 'component', 'filename', 'path'];

    $unchecked = collect(Route::getRoutes()->getRoutes())
        ->flatMap(fn (RegisteredRoute $route) => collect($route->parameterNames())
            ->diff($text)
            ->reject(fn (string $name) => isset($route->wheres[$name]))
            ->map(fn (string $name) => $route->uri().' {'.$name.'}'))
        ->values()
        ->all();

    expect($unchecked)->toBe([]);
});
