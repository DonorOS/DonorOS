<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Mcp\AuthorizeController;
use App\Http\Responses\McpConsentResponse;
use App\Mcp\McpRegistrar;
use App\Services\Demo\DemoMode;
use App\Services\Mcp\McpAccess;
use App\Services\Mcp\OAuthKeyStore;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Passport;
use Laravel\Passport\PersonalAccessTokenFactory;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;

/**
 * AI connections over the Model Context Protocol (RFC 003): the OAuth server
 * that approves them, and the limits on what reaches it.
 *
 * The routes are in routes/ai.php. Passport's own are not drawn: DonorOS
 * draws the ones it uses, with its own consent screen, and leaves out the
 * device and password grants.
 */
class McpServiceProvider extends ServiceProvider
{
    /**
     * The scopes a person chooses between on the consent screen.
     */
    public const array SCOPES = [
        'mcp:read' => 'Read the records you can see',
        'mcp:write' => 'Draft records for you to review',
    ];

    /**
     * Scopes a client may ask for, which the person's choice replaces:
     * the one laravel/mcp names, and the one that asks for a refresh token.
     */
    public const array ACCEPTED_SCOPES = [
        'mcp:use' => 'Use the MCP server',
        'offline_access' => 'Stay connected',
    ];

    public function register(): void
    {
        Passport::ignoreRoutes();
        Passport::$deviceCodeGrantEnabled = false;

        $this->app->singleton(Registrar::class, McpRegistrar::class);

        // Kept for the length of a request, or of the stdio server.
        $this->app->scoped(McpAccess::class);

        $this->app->bind(AuthorizationViewResponse::class, McpConsentResponse::class);

        // The consent screen signs a person in to the workspace, as
        // Passport's own does.
        $this->app->when(AuthorizeController::class)
            ->needs(StatefulGuard::class)
            ->give(fn (): StatefulGuard => Auth::guard('web'));

        // Passport reads its key pair when it builds a server. The pair is
        // put into its configuration just before, so a request that never
        // reaches OAuth never reads it.
        foreach ([AuthorizationServer::class, ResourceServer::class, PersonalAccessTokenFactory::class] as $abstract) {
            $this->app->beforeResolving($abstract, function (): void {
                $this->app->make(OAuthKeyStore::class)->load();
            });
        }
    }

    public function boot(): void
    {
        Passport::tokensCan([...self::SCOPES, ...self::ACCEPTED_SCOPES]);

        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));
        Passport::personalAccessTokensExpireIn(CarbonInterval::days(90));

        // A client that registers itself is written to the database only
        // when a person approves it. One nobody approves expires in a day.
        Passport::statelessClientsExpireIn(CarbonInterval::day());

        $this->configureRateLimiting();
    }

    /**
     * Each person may make 120 requests a minute to /mcp. A public demo
     * allows each visitor 20, and everyone together 300, so that nobody
     * can run up its cost.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('mcp', function (Request $request): Limit|array {
            if ($this->app->make(DemoMode::class)->isEnabled()) {
                return [
                    Limit::perMinute(20)->by('ip:'.$request->ip()),
                    Limit::perMinute(300)->by('demo'),
                ];
            }

            return Limit::perMinute(120)->by('user:'.($request->user('api')?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('mcp-oauth', fn (Request $request): Limit => Limit::perMinute(30)->by((string) $request->ip()));
        RateLimiter::for('mcp-registration', fn (Request $request): Limit => Limit::perHour(10)->by((string) $request->ip()));
    }
}
