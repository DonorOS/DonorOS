<?php

declare(strict_types=1);

use App\Exceptions\ExtensionFailedException;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustHosts;
use App\Services\Demo\DemoMode;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustHosts as FrameworkTrustHosts;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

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

        // Only the host in APP_URL, and any in TRUSTED_HOSTS, is answered.
        $middleware->trustHosts();
        $middleware->replace(FrameworkTrustHosts::class, TrustHosts::class);

        // A proxy is believed about the visitor's address and scheme, and the
        // host and port they asked for. It is not believed about a path prefix.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);

        $middleware->append(SecurityHeaders::class);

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

        // A request under a host name the installation does not answer to
        // (see App\Http\Middleware\TrustHosts). The answer is plain text,
        // because a page would write its links with the name that was sent.
        $exceptions->render(fn (BadRequestHttpException $exception): ?Response => $exception->getPrevious() instanceof SuspiciousOperationException
            ? response(
                "DonorOS does not answer under this address.\n\nIf you run this server: set APP_URL to the address your team uses, or add this host name to TRUSTED_HOSTS, then start DonorOS again.\n",
                Response::HTTP_BAD_REQUEST,
                ['Content-Type' => 'text/plain; charset=UTF-8'],
            )
            : null);

        // While a public demo's data is reset its tables are gone for a
        // moment. A visitor who arrives then is told so, not shown an error.
        $exceptions->render(fn (QueryException $exception): ?Response => app(DemoMode::class)->isResetting($exception)
            ? response()->view('public.demo.resetting', status: 503, headers: ['Retry-After' => '60'])
            : null);
    })->create();
