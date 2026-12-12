<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Imports\CheckImportRunAction;
use App\Models\ImportRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Checks an uploaded file row by row, without importing any of it.
 */
final class CheckImportRun implements ShouldQueue
{
    use Queueable;

    /**
     * A check is not retried on its own. Asking for it again is safe, and
     * is a decision for a person.
     */
    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(
        public ImportRun $run,
    ) {}

    public function handle(CheckImportRunAction $check): void
    {
        $check->handle($this->run);
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            report($exception);
        }

        app(CheckImportRunAction::class)->fail(
            $this->run,
            'The check stopped before it finished. Nothing was imported. Check the file again.',
        );
    }
}
