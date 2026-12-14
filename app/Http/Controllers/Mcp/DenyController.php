<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Mcp\Concerns\RedirectsWithIssuer;
use Illuminate\Http\Request;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person declines a connection on the consent screen. The client is told
 * so, and is given nothing.
 */
final class DenyController extends DenyAuthorizationController
{
    use RedirectsWithIssuer;

    public function __invoke(Request $request, ResponseInterface $psrResponse): Response
    {
        return $this->answerWithIssuer(fn (): Response => $this->deny($request, $psrResponse));
    }
}
