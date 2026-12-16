<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Imports\Migrations\AdvanceImportMigrationAction;
use App\Actions\Imports\ProcessImportRunAction;
use App\Enums\ImportRunStatus;
use App\Models\ImportRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Imports the rows of a checked file, a slice at a time. Each job is
 * short, and queues the next while rows are left.
 */
final class ProcessImportRun implements ShouldQueue
{
    use Queueable;

    /**
     * An import is not retried on its own. Continuing it is safe, and is a
     * decision for a person.
     */
    public int $tries = 1;

    /**
     * Shorter than the queue's `retry_after`, so that a job still at work
     * is never handed to a second worker.
     */
    public int $timeout = 75;

    public function __construct(
        public ImportRun $run,
        public int $rows = ProcessImportRunAction::SLICE_ROWS,
    ) {}

    public function handle(ProcessImportRunAction $process): void
    {
        $run = $process->handle($this->run, $this->rows);

        if ($run->status === ImportRunStatus::Importing) {
            self::dispatch($run, $this->rows);
        }

        // A run of a migration that has finished hands on to the next.
        if ($run->status === ImportRunStatus::Finished) {
            app(AdvanceImportMigrationAction::class)->forRun($run);
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            report($exception);
        }

        app(ProcessImportRunAction::class)->fail(
            $this->run,
            'The import stopped before it finished. The rows already imported are kept. Continue the import to bring in the rest.',
        );

        // A migration stops with the run it had reached, or moves on if the job was lost after its last row.
        app(AdvanceImportMigrationAction::class)->forRun($this->run);
    }
}
