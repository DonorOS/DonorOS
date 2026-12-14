<?php

declare(strict_types=1);

namespace App\Actions\Interactions\Data;

use App\Enums\InteractionType;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use App\Models\User;
use DateTimeInterface;

/**
 * A call, email, meeting, note, or task to record. It is about exactly one
 * of a constituent, a household, or a gift.
 */
final readonly class InteractionData
{
    /**
     * @param  DateTimeInterface|string|null  $occurredAt  When it happened. Null means now. A task has no such time.
     * @param  DateTimeInterface|string|null  $dueOn  When a task is due.
     * @param  string|null  $createdVia  The AI connection that logged it, if one did.
     */
    public function __construct(
        public InteractionType $type,
        public ?Constituent $constituent = null,
        public ?Household $household = null,
        public ?Gift $gift = null,
        public ?string $subject = null,
        public ?string $body = null,
        public DateTimeInterface|string|null $occurredAt = null,
        public DateTimeInterface|string|null $dueOn = null,
        public ?User $assignee = null,
        public ?User $author = null,
        public ?string $createdVia = null,
    ) {}
}
