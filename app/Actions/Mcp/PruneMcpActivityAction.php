<?php

declare(strict_types=1);

namespace App\Actions\Mcp;

use App\Models\McpAuditLog;
use Carbon\CarbonImmutable;

/**
 * Removes audit log entries older than a year (RFC 003, section 3): a
 * fiscal year and the audit after it.
 */
final class PruneMcpActivityAction
{
    /**
     * Entries are removed in slices, so no one statement holds the table long.
     */
    private const int SLICE = 5_000;

    public function handle(?CarbonImmutable $now = null): int
    {
        $before = ($now ?? CarbonImmutable::now())->subDays(McpAuditLog::RETENTION_DAYS);
        $removed = 0;

        do {
            $ids = McpAuditLog::query()->where('created_at', '<', $before)->orderBy('id')->limit(self::SLICE)->pluck('id');
            $removed += $ids->isEmpty() ? 0 : McpAuditLog::query()->whereKey($ids)->delete();
        } while ($ids->count() === self::SLICE);

        return $removed;
    }
}
