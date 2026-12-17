<?php

declare(strict_types=1);

namespace App\Services\Benchmark;

use App\Models\User;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Opens a page of the workspace inside this process, through the whole
 * HTTP stack, as a person who is signed in: middleware, authorization,
 * Filament, Livewire, and the Blade views. Nothing goes over the network.
 */
final readonly class PageVisitor
{
    public function __construct(
        private Kernel $kernel,
        private AuthFactory $auth,
    ) {}

    /**
     * @throws RuntimeException When the page does not open.
     */
    public function open(string $url, User $as): void
    {
        $request = Request::create($url);
        $this->auth->guard('web')->setUser($as);

        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException("[{$url}] answered {$response->getStatusCode()}.");
        }
    }
}
