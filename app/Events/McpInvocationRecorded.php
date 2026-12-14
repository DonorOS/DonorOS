<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Models\McpAuditLog;

/**
 * An AI connection called a tool, opened a prompt, or read a resource, and
 * the audit log recorded it (RFC 003, section 3). It carries what was done
 * and how it ended, never the arguments or the connection's name.
 */
final readonly class McpInvocationRecorded implements DomainEvent
{
    public function __construct(
        public int $invocationId,
        public int $userId,
        public string $kind,
        public string $name,
        public string $tier,
        public string $outcome,
        public ?string $subjectType,
        public ?int $subjectId,
    ) {}

    public static function from(McpAuditLog $entry): self
    {
        return new self(
            invocationId: $entry->id,
            userId: $entry->user_id,
            kind: $entry->kind->value,
            name: $entry->name,
            tier: $entry->tier->value,
            outcome: $entry->outcome->value,
            subjectType: $entry->subject_type,
            subjectId: $entry->subject_id,
        );
    }

    public function type(): DomainEventType
    {
        return DomainEventType::McpInvocationRecorded;
    }

    public function payload(): array
    {
        return [
            'invocation_id' => $this->invocationId,
            'user_id' => $this->userId,
            'kind' => $this->kind,
            'name' => $this->name,
            'tier' => $this->tier,
            'outcome' => $this->outcome,
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
        ];
    }
}
