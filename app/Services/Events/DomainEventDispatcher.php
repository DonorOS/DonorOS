<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Events\DomainEvent;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells listeners what a core action did, once the action's transaction has
 * committed. A change that is rolled back raises nothing.
 *
 * A listener cannot stop or undo the work that raised an event. If one
 * throws, the exception is reported and goes no further.
 */
final class DomainEventDispatcher
{
    public function raise(DomainEvent $event): void
    {
        DB::afterCommit(static function () use ($event): void {
            try {
                event($event);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
