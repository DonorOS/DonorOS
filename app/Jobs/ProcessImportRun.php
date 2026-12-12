<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Imports\ProcessImportRunAction;
use App\Models\ImportRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Imports the rows of a checked file.
 */
final class ProcessImportRun implements ShouldQueue
{
    use Queueable;

    /**
     * An import is not retried on its own. Continuing it is safe, and is a
     * decision for a person.
     */
    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(
        public ImportRun $run,
    ) {}

    public function handle(ProcessImportRunAction $process): void
    {
        $process->handle($this->run);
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
    }
}
