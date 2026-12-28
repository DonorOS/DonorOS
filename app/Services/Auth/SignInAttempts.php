<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Str;

/**
 * Counts the attempts to sign in as one email address, wherever they come
 * from. The sign-in page already limits each visitor's address, which does
 * nothing about guesses spread over many. This limits what can be tried
 * against one account.
 *
 * An address is counted whether or not it has an account, so the answer
 * tells a visitor nothing about who does. Someone kept out by another
 * person's guesses gets back in by resetting their password, which clears
 * the count.
 */
final class SignInAttempts
{
    /**
     * Attempts allowed for one email address in each window.
     */
    public const int MOST = 10;

    public const int WINDOW_MINUTES = 15;

    public function __construct(
        private readonly RateLimiter $limiter,
    ) {}

    public function tooMany(string $email): bool
    {
        return $this->limiter->tooManyAttempts($this->key($email), self::MOST);
    }

    public function secondsUntilAllowed(string $email): int
    {
        return $this->limiter->availableIn($this->key($email));
    }

    public function record(string $email): void
    {
        $this->limiter->hit($this->key($email), self::WINDOW_MINUTES * 60);
    }

    public function clear(string $email): void
    {
        $this->limiter->clear($this->key($email));
    }

    private function key(string $email): string
    {
        return 'sign-in:'.hash('sha256', Str::lower(trim($email)));
    }
}
