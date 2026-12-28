<?php

declare(strict_types=1);

use App\Http\Middleware\LimitRequestsByAddress;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/*
 * What every answer tells the browser about how far to trust the page, and
 * the limit on an address that is counted before a token is read.
 */

it('sends the headers on a page anyone can open and on a page of the workspace', function (Closure $get) {
    $get()
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Content-Security-Policy', "base-uri 'self'; frame-ancestors 'self'; object-src 'none'")
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), geolocation=(), microphone=()');
})->with([
    'the sign-in page' => [function () {
        User::factory()->create();

        return test()->get('/login');
    }],
    'Home' => [fn () => test()->actingAs(User::factory()->create())->get('/')],
    'the health check' => [fn () => test()->get('/up')],
]);

it('sends them on an answer that is an error', function () {
    $this->get('/no-such-page')->assertNotFound()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
});

it('keeps a browser to HTTPS only when it arrived over HTTPS', function () {
    User::factory()->create();

    $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
});

it('keeps the stricter header a page sets for itself', function () {
    Route::get('/_test/framed', fn () => response('ok', headers: ['X-Frame-Options' => 'DENY']));

    $this->get('/_test/framed')->assertHeader('X-Frame-Options', 'DENY');
});

it('limits an address before its token is read', function () {
    Route::get('/_test/limited', fn () => 'ok')->middleware([LimitRequestsByAddress::class.':test,3', 'auth:api']);

    foreach (range(1, 3) as $request) {
        $this->getJson('/_test/limited')->assertUnauthorized();
    }

    $this->getJson('/_test/limited')->assertTooManyRequests()->assertHeader('Retry-After');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->getJson('/_test/limited')->assertUnauthorized();
});

it('counts a request to the AI server by its address before it asks for a token', function () {
    $middleware = Route::getRoutes()->getByName('mcp')->gatherMiddleware();

    expect(array_search(LimitRequestsByAddress::class.':mcp,600', $middleware, true))
        ->toBeLessThan(array_search('auth:api', $middleware, true));
});
