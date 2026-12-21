<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\DemoAccount;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * What visitors do on a public demo, written one JSON line at a time to
 * the `demo_activity` log channel, for the demo's operator to count.
 *
 * It records sign-ins, page views, the sign-in page seen by a visitor who
 * has not signed in, and the components and methods a signed-in visitor's
 * actions call. A visitor is named by a key drawn from their session,
 * which groups their lines and cannot be turned back into the session.
 * Nothing is kept of an address, a browser, a request's body, a typed
 * value, or a record.
 *
 * `DemoModeServiceProvider` listens with it only while demo mode is on. A
 * line that cannot be written is let go: the visitor's request never fails
 * for it.
 */
final class DemoActivityLog
{
    public const string CHANNEL = 'demo_activity';

    /**
     * The request attribute that marks a request in which someone signed in.
     */
    private const string SIGNED_IN = 'donoros.demo_activity.signed_in';

    /**
     * The most components, and the most calls of each, one action line lists.
     */
    private const int MOST_LISTED = 20;

    public function __construct(
        private readonly LogManager $logs,
        private readonly Session $session,
        private readonly Repository $config,
    ) {}

    /**
     * Marks the request in which someone signed in. The line is written once
     * the request is handled, under the session the visitor goes on with.
     */
    public function signedIn(Login $event): void
    {
        $this->quietly(fn () => request()->attributes->set(self::SIGNED_IN, true));
    }

    public function requestHandled(RequestHandled $event): void
    {
        $this->quietly(fn () => $this->record($event->request, $event->response));
    }

    private function record(Request $request, Response $response): void
    {
        if ($request->attributes->get(self::SIGNED_IN) === true) {
            $this->writeSignIn($request);
        }

        $route = $request->route();
        $name = $route?->getName();

        if ($route === null || $name === null) {
            return;
        }

        if ($route->named('*livewire.update')) {
            $user = $request->user();

            if ($user instanceof User && $request->isMethod('POST')) {
                $this->write('demo.action', [
                    ...$this->who($user),
                    'components' => $this->calls($request),
                    'status' => $response->getStatusCode(),
                ]);
            }

            return;
        }

        if (! str_starts_with($name, 'filament.') || ! $request->isMethod('GET') || ! $response->isSuccessful()) {
            return;
        }

        $user = $request->user();

        if ($user instanceof User) {
            $this->write('demo.page_view', [...$this->who($user), 'route' => $name]);
        } elseif ($name === 'filament.app.auth.login') {
            $this->write('demo.sign_in_page', ['visitor' => $this->visitor(), 'route' => $name]);
        }
    }

    private function writeSignIn(Request $request): void
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return;
        }

        // Signing in starts a new session. The key of the one the visitor
        // arrived with ties this line to their visit to the sign-in page.
        $arrivedWith = $request->cookies->get($this->session->getName());

        $this->write('demo.sign_in', [
            ...$this->who($user),
            'visitor_before_sign_in' => is_string($arrivedWith) && $arrivedWith !== '' ? $this->keyFor($arrivedWith) : null,
        ]);
    }

    /**
     * @return array{visitor: string, account: ?string, role: string}
     */
    private function who(User $user): array
    {
        return [
            'visitor' => $this->visitor(),
            'account' => DemoAccount::tryFrom(mb_strtolower($user->email))?->name,
            'role' => $user->role->value,
        ];
    }

    /**
     * The components an action reached and the methods it called on each,
     * by name only: never their arguments, their properties, or what was
     * typed into them.
     *
     * @return list<array{component: string, methods: list<string>}>
     */
    private function calls(Request $request): array
    {
        $components = $request->input('components');

        if (! is_array($components)) {
            return [];
        }

        $listed = [];

        foreach (array_slice($components, 0, self::MOST_LISTED) as $component) {
            if (! is_array($component)) {
                continue;
            }

            $snapshot = is_string($component['snapshot'] ?? null) ? json_decode($component['snapshot'], true) : null;
            $name = is_array($snapshot) ? ($snapshot['memo']['name'] ?? null) : null;
            $calls = is_array($component['calls'] ?? null) ? array_slice($component['calls'], 0, self::MOST_LISTED) : [];

            $methods = [];

            foreach ($calls as $call) {
                $methods[] = $this->identifier(is_array($call) ? ($call['method'] ?? null) : null);
            }

            $listed[] = ['component' => $this->identifier($name), 'methods' => $methods];
        }

        return $listed;
    }

    /**
     * A component's or a method's name as Livewire spells one, or a stand-in
     * for anything else, so that a line holds no text a visitor chose.
     */
    private function identifier(mixed $name): string
    {
        return is_string($name) && preg_match('/\A[A-Za-z0-9_.$:\\\\-]{1,120}\z/', $name) === 1 ? $name : 'unrecognized';
    }

    /**
     * The key that groups one visitor's lines: their session's id, signed
     * with the application's key and shortened, so that it names no one and
     * cannot be used as the session.
     */
    private function visitor(): string
    {
        return $this->keyFor($this->session->getId());
    }

    private function keyFor(string $sessionId): string
    {
        $key = (string) $this->config->get('app.key');

        return substr(hash_hmac('sha256', "demo-visitor:{$sessionId}", $key), 0, 16);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function write(string $event, array $context): void
    {
        $this->logs->channel(self::CHANNEL)->info($event, $context);
    }

    /**
     * Runs work that must never fail a visitor's request.
     *
     * @param  callable(): mixed  $work
     */
    private function quietly(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $exception) {
            try {
                report($exception);
            } catch (Throwable) {
                // The log that would report it is the one that failed.
            }
        }
    }
}
