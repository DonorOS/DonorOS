<?php

declare(strict_types=1);

namespace App\Actions\Interactions;

use App\Enums\InteractionType;
use App\Exceptions\InvariantViolationException;
use App\Models\Interaction;
use Illuminate\Support\Facades\DB;

/**
 * Marks a task as done.
 */
final class CompleteTaskAction
{
    /**
     * @throws InvariantViolationException
     */
    public function handle(Interaction $task): Interaction
    {
        return DB::transaction(function () use ($task): Interaction {
            $task = Interaction::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();

            if ($task->type !== InteractionType::Task) {
                throw new InvariantViolationException('Only a task can be completed.');
            }

            if ($task->completed_at !== null) {
                throw new InvariantViolationException('This task is already complete.');
            }

            $task->update(['completed_at' => now()]);

            return $task;
        });
    }
}
