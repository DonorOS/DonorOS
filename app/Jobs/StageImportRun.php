<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Imports\StageImportRunAction;
use App\Enums\ImportRunStatus;
use App\Exceptions\ImportSourceUnavailableException;
use App\Models\ImportRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads a run's rows from its source, page after page, for a short while.
 * Each job queues the next while pages are left.
 */
final class StageImportRun implements ShouldQueue
{
    use Queueable;

    /**
     * The longest a source may ask DonorOS to wait before the job tries
     * again on its own, in seconds. Past that, a person carries on.
     */
    public const int LONGEST_WAIT = 900;

    /**
     * How many times in a row the job waits and tries again on its own.
     */
    public const int WAITS = 5;

    private const int SLICE_SECONDS = 30;

    /**
     * Reading is not retried by the queue. Carrying on is safe, and is
     * decided here or by a person.
     */
    public int $tries = 1;

    /**
     * Shorter than the queue's `retry_after`, so that a job still at work
     * is never handed to a second worker.
     */
    public int $timeout = 75;

    /**
     * @param  int  $waits  How many times in a row the source has said to wait.
     */
    public function __construct(
        public ImportRun $run,
        public int $waits = 0,
    ) {}

    public function handle(StageImportRunAction $stage): void
    {
        $deadline = hrtime(true) + self::SLICE_SECONDS * 1_000_000_000;

        try {
            do {
                $run = $stage->handle($this->run);
            } while ($run->status === ImportRunStatus::Staging && ! $run->hasStopped() && hrtime(true) < $deadline);
        } catch (ImportSourceUnavailableException $exception) {
            $wait = $exception->retryAfterSeconds;

            // The reason is with the run. A source that says how long to wait is asked again then.
            if ($wait !== null && $wait <= self::LONGEST_WAIT && $this->waits < self::WAITS) {
                self::dispatch($this->run, $this->waits + 1)->delay(max(1, $wait));
            }

            return;
        }

        if ($run->status === ImportRunStatus::Staging && ! $run->hasStopped()) {
            self::dispatch($run);
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            report($exception);
        }

        app(StageImportRunAction::class)->stop(
            $this->run,
            'Reading stopped before it finished. Nothing was imported. Carry on to pick up where it left off.',
        );
    }
}
