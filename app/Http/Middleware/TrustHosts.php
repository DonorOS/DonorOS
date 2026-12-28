<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\TrustHosts as FrameworkTrustHosts;
use Illuminate\Http\Request;

/**
 * The host names this installation answers to: the one in APP_URL, any
 * named in TRUSTED_HOSTS, and the server's own loopback names, which a
 * tunnel to the server uses.
 *
 * A request under any other name is refused before it reaches a page, so
 * a link DonorOS writes, such as the one in a password reset email, can
 * only ever carry a name the operator chose. Without this, a visitor who
 * sends a Host header of their own would have that name written into the
 * link.
 */
final class TrustHosts extends FrameworkTrustHosts
{
    /**
     * Names that reach only the machine a request is made from. A link
     * that carries one leads a reader to their own computer.
     */
    private const array LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * The path of the health route in `bootstrap/app.php`.
     */
    private const string HEALTH_CHECK = 'up';

    /**
     * The health check is answered under any name. A container platform
     * asks it by the container's address, which no setting could name in
     * advance, and its answer holds no link and nothing of a record.
     *
     * @param  Closure  $next
     */
    public function handle(Request $request, $next): mixed
    {
        if ($request->is(self::HEALTH_CHECK)) {
            Request::setTrustedHosts([]);

            return $next($request);
        }

        return parent::handle($request, $next);
    }

    /**
     * @return list<string>
     */
    public function hosts(): array
    {
        /** @var list<string> $named */
        $named = (array) config('trustedhosts.hosts', []);
        $own = parse_url((string) config('app.url'), PHP_URL_HOST);

        $hosts = array_filter([is_string($own) ? $own : null, ...$named, ...self::LOOPBACK]);

        return array_values(array_unique(array_map(
            fn (string $host): string => '^'.preg_quote(strtolower($host), '{').'$',
            $hosts,
        )));
    }

    /**
     * A developer's machine is reached under whatever name suits them.
     * Everywhere else, tests included, the names are held to.
     */
    protected function shouldSpecifyTrustedHosts(): bool
    {
        return ! $this->app->environment('local');
    }
}
