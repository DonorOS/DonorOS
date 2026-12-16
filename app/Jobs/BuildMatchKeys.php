<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Constituents\BuildMatchKeysAction;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Builds match keys for the constituents on file, a slice at a time. Each
 * job is short, and queues the next while constituents are left.
 *
 * Only one waits in the queue, however often the work is asked for. A job
 * that fails leaves the work where it stands, and the next request for it
 * carries on from there.
 */
final class BuildMatchKeys implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Shorter than the queue's `retry_after`, so that a job still at work
     * is never handed to a second worker.
     */
    public int $timeout = 75;

    /**
     * How long a job that never ran keeps another from being queued.
     */
    public int $uniqueFor = 900;

    public function __construct(
        public int $constituents = BuildMatchKeysAction::SLICE,
    ) {}

    public function handle(BuildMatchKeysAction $build): void
    {
        if (! $build->handle($this->constituents)) {
            self::dispatch($this->constituents);
        }
    }
}
