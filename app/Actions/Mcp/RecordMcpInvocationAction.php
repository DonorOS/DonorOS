<?php

declare(strict_types=1);

namespace App\Actions\Mcp;

use App\Actions\Mcp\Data\McpInvocationData;
use App\Events\McpInvocationRecorded;
use App\Models\McpAuditLog;
use App\Services\Events\DomainEventDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records a request an AI connection made in the audit log, whatever its
 * outcome, and raises `McpInvocationRecorded` (RFC 003, section 3).
 */
final class RecordMcpInvocationAction
{
    public function __construct(
        private readonly DomainEventDispatcher $events,
    ) {}

    public function handle(McpInvocationData $data): McpAuditLog
    {
        return DB::transaction(function () use ($data): McpAuditLog {
            $entry = McpAuditLog::create([
                'user_id' => $data->user->id,
                'client_id' => $data->connection->clientId,
                'token_id' => $data->connection->tokenId,
                'connection_name' => $data->connection->name,
                'transport' => $data->connection->transport(),
                'kind' => $data->kind,
                'name' => Str::limit($data->name, 100, ''),
                'tier' => $data->tier,
                'outcome' => $data->outcome,
                'arguments' => $data->arguments,
                'message' => $data->message === null ? null : Str::limit($data->message, 250),
                'subject_type' => $data->subject?->getMorphClass(),
                'subject_id' => $data->subject?->getKey(),
                'duration_ms' => max(0, $data->durationMs),
            ]);

            $this->events->raise(McpInvocationRecorded::from($entry));

            return $entry;
        });
    }
}
