<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp\Concerns;

use App\Mcp\McpRegistrar;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the authorization server's identifier to the redirect that answers
 * an authorization request, approved or denied (RFC 9207). A client that
 * talks to more than one server can then tell which one answered.
 */
trait RedirectsWithIssuer
{
    /**
     * Answer the request, approved or denied. A denial reaches the client
     * as a redirect that Passport throws, which carries the identifier too.
     *
     * @param  Closure(): Response  $answer
     */
    protected function answerWithIssuer(Closure $answer): Response
    {
        try {
            return $this->withIssuer($answer());
        } catch (HttpResponseException $exception) {
            return $this->withIssuer($exception->getResponse());
        }
    }

    protected function withIssuer(Response $response): Response
    {
        $location = $response->headers->get('Location');

        if (! is_string($location) || $location === '' || str_contains($location, '#')) {
            return $response;
        }

        $separator = str_contains($location, '?') ? '&' : '?';

        $response->headers->set('Location', $location.$separator.http_build_query(['iss' => McpRegistrar::issuer()]));

        return $response;
    }
}
