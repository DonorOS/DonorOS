<?php

declare(strict_types=1);

use App\Http\Controllers\Mcp\ApproveController;
use App\Http\Controllers\Mcp\AuthorizationServerMetadataController;
use App\Http\Controllers\Mcp\AuthorizeController;
use App\Http\Controllers\Mcp\DenyController;
use App\Http\Controllers\Mcp\ProtectedResourceMetadataController;
use App\Http\Controllers\Mcp\RegisterClientController;
use App\Http\Middleware\LimitRequestsByAddress;
use App\Http\Middleware\RequireTwoStepSignIn;
use App\Mcp\McpRegistrar;
use App\Mcp\Servers\DonorOsServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Controllers\AccessTokenController;

/*
 * AI connections over the Model Context Protocol (RFC 003). laravel/mcp
 * loads this file. The workspace's own routes are in web.php.
 */

// The server, for AI clients on the internet: Claude, ChatGPT, Grok Build,
// and any other MCP client. Each request carries a token, and acts as the
// person who approved it. An address is limited before its token is read,
// since the limit for each person counts only requests that carry a good one.
Mcp::web('/'.McpRegistrar::PATH, DonorOsServer::class)
    ->middleware([LimitRequestsByAddress::class.':mcp,'.McpRegistrar::MOST_REQUESTS_A_MINUTE_FROM_ONE_ADDRESS, 'auth:api', 'throttle:mcp'])
    ->name('mcp');

// The same server over stdio, for a client on the server itself:
// `php artisan mcp:start donoros`, with a token in DONOROS_MCP_TOKEN.
Mcp::local('donoros', DonorOsServer::class);

// The metadata a client reads to find how to sign in: which server issues
// tokens, and where to register, ask, and exchange. Drawn here, under the
// names laravel/mcp gives them, because its own routes lose DonorOS's
// metadata once routes are cached (see ProtectedResourceMetadataController).
Route::get('/.well-known/oauth-protected-resource', ProtectedResourceMetadataController::class)
    ->name('mcp.oauth.protected-resource');
Route::get('/.well-known/oauth-protected-resource/{path}', ProtectedResourceMetadataController::class)
    ->where('path', '.*')
    ->name('mcp.oauth.protected-resource.nested');
Route::get('/.well-known/oauth-authorization-server', AuthorizationServerMetadataController::class)
    ->name('mcp.oauth.authorization-server');
Route::get('/.well-known/oauth-authorization-server/{path}', AuthorizationServerMetadataController::class)
    ->where('path', '.*')
    ->name('mcp.oauth.authorization-server.nested');

Route::post('/oauth/register', RegisterClientController::class)
    ->middleware('throttle:mcp-registration')
    ->name('mcp.oauth.register');

// The OAuth server. Passport's own routes are not drawn: these are the ones
// DonorOS uses, under the names Passport gives them.
Route::prefix('oauth')->name('passport.')->group(function (): void {
    Route::post('/token', [AccessTokenController::class, 'issueToken'])
        ->middleware('throttle:mcp-oauth')
        ->name('token');

    // The consent screen, for a person signed in to the workspace. One who
    // owes the organization a second step sets it up before approving anything.
    Route::middleware(['web', 'throttle:public-pages', RequireTwoStepSignIn::class])->group(function (): void {
        Route::get('/authorize', AuthorizeController::class)->name('authorizations.authorize');

        Route::middleware(['auth', 'throttle:public-forms'])->group(function (): void {
            Route::post('/authorize', ApproveController::class)->name('authorizations.approve');
            Route::delete('/authorize', DenyController::class)->name('authorizations.deny');
        });
    });
});
