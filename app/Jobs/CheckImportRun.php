<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Imports\CheckImportRunAction;
use App\Actions\Imports\Migrations\AdvanceImportMigrationAction;
use App\Enums\ImportRunStatus;
use App\Models\ImportRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Checks a run's rows one by one, without importing any of them, a slice
 * at a time. Each job is short, and queues the next while rows are left.
 */
final class CheckImportRun implements ShouldQueue
{
    use Queueable;

    /**
     * A check is not retried on its own. Asking for it again is safe, and
     * is a decision for a person.
     */
    public int $tries = 1;

    /**
     * Shorter than the queue's `retry_after`, so that a job still at work
     * is never handed to a second worker.
     */
    public int $timeout = 75;

    public function __construct(
        public ImportRun $run,
        public int $rows = CheckImportRunAction::SLICE_ROWS,
    ) {}

    public function handle(CheckImportRunAction $check): void
    {
        $run = $check->handle($this->run, $this->rows);

        if ($run->status === ImportRunStatus::Checking) {
            self::dispatch($run, $this->rows);
        }

        // A run of a migration that is checked hands on to the next.
        if ($run->status === ImportRunStatus::Ready) {
            app(AdvanceImportMigrationAction::class)->forRun($run);
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            report($exception);
        }

        app(CheckImportRunAction::class)->fail(
            $this->run,
            $this->run->isFromSource()
                ? 'The check stopped before it finished. Nothing was imported. Carry on to pick up where it left off.'
                : 'The check stopped before it finished. Nothing was imported. Check the file again.',
        );

        // A job that was lost after its last row may have left a migration waiting.
        app(AdvanceImportMigrationAction::class)->forRun($this->run);
    }
}
