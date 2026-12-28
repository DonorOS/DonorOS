<?php

declare(strict_types=1);

use App\Models\User;

/*
 * DonorOS answers under the name in APP_URL and no other, so that a link it
 * writes can never carry a name a visitor sent.
 */

beforeEach(function () {
    config(['app.url' => 'https://donors.example.org']);
});

beforeEach(function () {
    User::factory()->create();
});

it('answers under the name in APP_URL', function () {
    $this->get('https://donors.example.org/login')->assertOk();
});

it('answers under the server\'s own name, for a tunnel to it', function (string $address) {
    $this->get($address)->assertOk();
})->with([
    'http://localhost:8080/login',
    'http://127.0.0.1:8000/login',
    'http://[::1]:8000/login',
]);

it('answers under a name that TRUSTED_HOSTS adds', function () {
    config(['trustedhosts.hosts' => ['giving.example.org']]);

    $this->get('https://giving.example.org/login')->assertOk();
});

it('answers the health check under any name, as a platform that asks by address needs', function (string $address) {
    $this->get($address)->assertOk();
})->with([
    'http://10.8.0.12:8080/up',
    'http://donoros-app-7c9d:8080/up',
]);

it('holds the next request to its names after a health check', function () {
    $this->get('http://10.8.0.12:8080/up')->assertOk();

    $this->get('http://10.8.0.12:8080/login')->assertBadRequest();
});

it('refuses a request under any other name', function (string $address) {
    $this->get($address)->assertBadRequest();
})->with([
    'another site' => ['https://evil.example/password-reset/request'],
    'a subdomain of its own name' => ['https://www.donors.example.org/login'],
    'a name that only begins with its own' => ['https://donors.example.org.evil.example/login'],
    'a name that only ends with its own' => ['https://evildonors.example.org/login'],
]);

it('refuses a name that a trusted proxy forwards', function () {
    config(['trustedproxy.proxies' => '*']);

    $this->get('https://donors.example.org/password-reset/request', ['X-Forwarded-Host' => 'evil.example'])
        ->assertBadRequest();
});

it('tells whoever runs the server what to set, and names no host', function () {
    $this->get('https://evil.example/login')
        ->assertBadRequest()
        ->assertSee('APP_URL')
        ->assertSee('TRUSTED_HOSTS')
        ->assertDontSee('donors.example.org');
});
