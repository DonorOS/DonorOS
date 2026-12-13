<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Contracts\Extensions\PublicDemo;
use App\Enums\DemoAccount;
use App\Exceptions\InvariantViolationException;
use App\Models\User;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\QueryException;

/**
 * Whether this installation is a public demo, and what that changes.
 *
 * A demo runs on sample data that anyone may sign in to, so it sends
 * nothing out: no email, no webhook request, and no payment. Its demo
 * accounts cannot be changed, so that one visitor cannot lock out the
 * next, and its database is erased and seeded again on a schedule.
 *
 * `DONOROS_DEMO_MODE` turns it on. Off, which is the default, nothing
 * here changes anything.
 */
final class DemoMode implements PublicDemo
{
    /**
     * How often the demo's data is reset, in hours. The scheduler runs
     * `donoros:demo-reset` this often, at the top of the hour in UTC.
     */
    public const int RESET_EVERY_HOURS = 6;

    public function __construct(
        private readonly Repository $config,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) $this->config->get('donoros.demo.enabled', false);
    }

    /**
     * Whether a user is one of the demo accounts, which stay as they were
     * seeded for as long as demo mode is on.
     */
    public function protects(User $user): bool
    {
        return $this->isEnabled() && DemoAccount::tryFrom(mb_strtolower($user->email)) !== null;
    }

    /**
     * @throws InvariantViolationException When the user is a demo account.
     */
    public function assertMayChange(User $user): void
    {
        if ($this->protects($user)) {
            throw new InvariantViolationException(
                "{$user->name} is a demo account. Demo accounts stay as they are, so that the next visitor can use them.",
            );
        }
    }

    /**
     * Whether a query failed because the demo's tables are not there,
     * as they are not for a moment while its data is reset.
     */
    public function isResetting(QueryException $exception): bool
    {
        return $this->isEnabled() && (
            $exception->getCode() === '42P01'
            || str_contains($exception->getMessage(), 'no such table')
        );
    }
}
