<?php

declare(strict_types=1);

namespace App\Actions\Interactions;

use App\Actions\Interactions\Data\InteractionData;
use App\Enums\InteractionType;
use App\Exceptions\InvariantViolationException;
use App\Models\Interaction;
use App\Services\Mcp\Data\McpConnection;

/**
 * Records a call, email, meeting, or note on the timeline, or opens a task.
 */
final class LogInteractionAction
{
    /**
     * @throws InvariantViolationException
     */
    public function handle(InteractionData $data): Interaction
    {
        $subjects = count(array_filter([$data->constituent, $data->household, $data->gift]));

        if ($subjects !== 1) {
            throw new InvariantViolationException('An interaction is about one constituent, one household, or one gift.');
        }

        if (blank($data->subject) && blank($data->body)) {
            throw new InvariantViolationException('Write a subject or a note.');
        }

        $isTask = $data->type === InteractionType::Task;

        if (! $isTask && $data->dueOn !== null) {
            throw new InvariantViolationException('Only a task has a due date.');
        }

        return Interaction::create([
            'type' => $data->type,
            'constituent_id' => $data->constituent?->id,
            'household_id' => $data->household?->id,
            'gift_id' => $data->gift?->id,
            'subject' => filled($data->subject) ? trim((string) $data->subject) : null,
            'body' => filled($data->body) ? trim((string) $data->body) : null,
            'occurred_at' => $isTask ? null : ($data->occurredAt ?? now()),
            'due_on' => $data->dueOn,
            'assigned_to' => $isTask ? ($data->assignee ?? $data->author)?->id : null,
            'created_by' => $data->author?->id,
            'created_via' => $data->createdVia === null ? null : McpConnection::clean($data->createdVia),
        ]);
    }
}
