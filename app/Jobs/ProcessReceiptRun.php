<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Receipts\ProcessReceiptRunAction;
use App\Enums\ReceiptRunStatus;
use App\Models\ReceiptRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Issues the receipts of one bulk run on the queue, a slice at a time. Each
 * job is short, and queues the next while recipients are left.
 */
final class ProcessReceiptRun implements ShouldQueue
{
    use Queueable;

    /**
     * A run is not retried on its own. Starting it again is safe, and is a
     * decision for a person.
     */
    public int $tries = 1;

    /**
     * Shorter than the queue's `retry_after`, so that a job still at work
     * is never handed to a second worker.
     */
    public int $timeout = 75;

    public function __construct(
        public ReceiptRun $run,
        public int $recipients = ProcessReceiptRunAction::SLICE_RECIPIENTS,
    ) {}

    public function handle(ProcessReceiptRunAction $process): void
    {
        $run = $process->handle($this->run, $this->recipients);

        if ($run->status === ReceiptRunStatus::Running) {
            self::dispatch($run, $this->recipients);
        }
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
