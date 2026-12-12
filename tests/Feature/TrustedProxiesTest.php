<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/**
 * A request from 10.0.0.5 that claims, in forwarded headers, to be an HTTPS
 * request from 203.0.113.9.
 */
function forwardedRequest(): TestResponse
{
    Route::get('/_test/request', fn (Request $request): array => [
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
    ]);

    return test()
        ->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->get('/_test/request', [
            'X-Forwarded-For' => '203.0.113.9',
            'X-Forwarded-Proto' => 'https',
        ]);
}

/**
 * The trusted proxy configuration as it loads with TRUSTED_PROXIES set to the value.
 *
 * @return array{proxies: string|null}
 */
function trustedProxyConfig(?string $value): array
{
    $original = $_ENV['TRUSTED_PROXIES'] ?? null;

    if ($value === null) {
        unset($_ENV['TRUSTED_PROXIES']);
    } else {
        $_ENV['TRUSTED_PROXIES'] = $value;
    }

    try {
        return require config_path('trustedproxy.php');
    } finally {
        if ($original === null) {
            unset($_ENV['TRUSTED_PROXIES']);
        } else {
            $_ENV['TRUSTED_PROXIES'] = $original;
        }
    }
}

it('ignores forwarded headers until a proxy is trusted', function () {
    expect(config('trustedproxy.proxies'))->toBeNull();

    forwardedRequest()->assertExactJson(['ip' => '10.0.0.5', 'secure' => false]);
});

it('honors forwarded headers from a trusted proxy', function (string $proxies) {
    config(['trustedproxy.proxies' => $proxies]);

    forwardedRequest()->assertExactJson(['ip' => '203.0.113.9', 'secure' => true]);
})->with([
    'whichever host connects' => ['*'],
    'a listed address' => ['10.0.0.5'],
    'a listed range among several' => ['192.168.0.0/16, 10.0.0.0/8'],
]);

it('ignores forwarded headers from a host that is not trusted', function () {
    config(['trustedproxy.proxies' => '192.168.0.0/16']);

    forwardedRequest()->assertExactJson(['ip' => '10.0.0.5', 'secure' => false]);
});

it('takes the trusted proxies from TRUSTED_PROXIES', function (?string $value, ?string $proxies) {
    expect(trustedProxyConfig($value))->toBe(['proxies' => $proxies]);
})->with([
    'unset' => [null, null],
    'empty' => ['', null],
    'every proxy' => ['*', '*'],
    'addresses and ranges' => ['10.0.0.5,172.16.0.0/12', '10.0.0.5,172.16.0.0/12'],
]);
