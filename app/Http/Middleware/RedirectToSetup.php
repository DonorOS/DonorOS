<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Setup\SetupService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a visitor to first-run setup while the installation has no
 * accounts, so a new installation opens on setup and not on a sign-in page
 * nobody can use.
 */
final class RedirectToSetup
{
    public function __construct(
        private readonly SetupService $setup,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null && $request->isMethod('GET') && $this->setup->isNeeded()) {
            return redirect()->route('setup');
        }

        return $next($request);
    }
}
