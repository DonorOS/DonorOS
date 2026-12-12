<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Receipts\ProcessReceiptRunAction;
use App\Models\ReceiptRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Issues the receipts of one bulk run on the queue.
 */
final class ProcessReceiptRun implements ShouldQueue
{
    use Queueable;

    /**
     * A run is not retried on its own. Starting it again is safe, and is a
     * decision for a person.
     */
    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(
        public ReceiptRun $run,
    ) {}

    public function handle(ProcessReceiptRunAction $process): void
    {
        $process->handle($this->run);
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            report($exception);
        }

        app(ProcessReceiptRunAction::class)->fail(
            $this->run,
            'The run stopped before it finished. Receipts already issued are kept. Start a new run to issue the rest.',
        );
    }
}
