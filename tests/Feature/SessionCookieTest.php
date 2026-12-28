<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Tests\Fixtures\Environment;

/*
 * The sign-in cookie. Behind a TLS proxy that is not yet trusted, a request
 * looks like plain HTTP, and a cookie that followed the request would be
 * issued without the Secure flag. So the flag follows APP_URL instead.
 */

/**
 * The session configuration as it loads with the environment given.
 *
 * @param  array<string, string>  $environment
 * @return array<string, mixed>
 */
function sessionConfig(array $environment): array
{
    return Environment::during(
        ['APP_URL' => '', 'SESSION_SECURE_COOKIE' => '', 'SESSION_LIFETIME' => '', ...$environment],
        fn (): array => require config_path('session.php'),
    );
}

it('sends the cookie over HTTPS only once APP_URL is an https address', function (array $environment, ?bool $secure) {
    expect(sessionConfig($environment)['secure'])->toBe($secure);
})->with([
    'an https address' => [['APP_URL' => 'https://donors.example.org'], true],
    'a plain address, where the cookie follows the request' => [['APP_URL' => 'http://localhost:8000'], null],
    'an https address, with the setting saying otherwise' => [['APP_URL' => 'https://donors.example.org', 'SESSION_SECURE_COOKIE' => 'false'], false],
    'a plain address, with the setting saying otherwise' => [['APP_URL' => 'http://localhost:8000', 'SESSION_SECURE_COOKIE' => 'true'], true],
]);

it('keeps a person signed in for two hours unless the setting says otherwise', function (array $environment, int $minutes) {
    expect(sessionConfig($environment)['lifetime'])->toBe($minutes);
})->with([
    'left out of .env, as Compose passes it' => [[], 120],
    'set' => [['SESSION_LIFETIME' => '30'], 30],
]);

it('keeps the cookie from scripts and from requests other sites make', function () {
    expect(config('session.http_only'))->toBeTrue()
        ->and(config('session.same_site'))->toBe('lax');
});

it('remembers a device for thirty days', function () {
    $this->freezeTime();
    $guard = Auth::guard('web');

    $guard->login(User::factory()->create(), remember: true);

    expect(Cookie::queued($guard->getRecallerName())->getExpiresTime())->toBe(now()->addDays(30)->getTimestamp());
});
