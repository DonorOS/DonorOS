<?php

declare(strict_types=1);

use App\Exceptions\ExtensionFailedException;
use App\Services\Demo\DemoMode;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The framework's TrustProxies middleware is in the global stack. It
        // takes its proxies from TRUSTED_PROXIES through config/trustedproxy.php,
        // not from here, because this runs before the environment file is read.

        // A person who must sign in first, such as one an AI client sent to
        // approve a connection, signs in to the workspace and is brought back.
        $middleware->redirectGuestsTo(fn (): string => route('filament.app.auth.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // An extension that cannot start fails again on every request. It
        // is reported once a minute, not once a request.
        $exceptions->throttle(
            fn (ExtensionFailedException $exception): Limit => Limit::perMinute(1)->by("extension-failed:{$exception->slug}"),
        );

        // While a public demo's data is reset its tables are gone for a
        // moment. A visitor who arrives then is told so, not shown an error.
        $exceptions->render(fn (QueryException $exception): ?Response => app(DemoMode::class)->isResetting($exception)
            ? response()->view('public.demo.resetting', status: 503, headers: ['Retry-After' => '60'])
            : null);
    })->create();
