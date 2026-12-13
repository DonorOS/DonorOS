<?php

declare(strict_types=1);

namespace App\Contracts\Events;

use App\Enums\DomainEventType;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Something a core action has done, told to whoever is listening once the
 * change is committed.
 *
 * An event is immutable. It names the records involved by id and carries a
 * few stable values, never a model, a contact detail, or a secret, so it can
 * be queued, stored, and sent as it is.
 */
interface DomainEvent extends ShouldDispatchAfterCommit
{
    public function type(): DomainEventType;

    /**
     * The event's values under snake_case keys.
     *
     * @return array<string, int|string|bool|list<int>|null>
     */
    public function payload(): array;
}
