<?php

declare(strict_types=1);

namespace App\Actions\Assistant;

use App\Models\AssistantConversation;
use App\Models\AssistantUsage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Removes conversations nobody has returned to for a day, and what the
 * assistant used longer ago than is kept (RFC 004, sections 5 and 6).
 */
final class PruneAssistantAction
{
    /**
     * Rows are removed in slices, so no one statement holds a table long.
     */
    private const int SLICE = 1_000;

    /**
     * @return array{conversations: int, usage: int}
     */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return [
            'conversations' => $this->remove(AssistantConversation::query()
                ->where('last_used_at', '<', $now->subHours(AssistantConversation::KEPT_HOURS))),
            'usage' => $this->remove(AssistantUsage::query()
                ->where('created_at', '<', $now->subDays(AssistantUsage::RETENTION_DAYS))),
        ];
    }

    /**
     * @param  Builder<AssistantConversation>|Builder<AssistantUsage>  $old
     */
    private function remove(Builder $old): int
    {
        $removed = 0;

        do {
            $ids = (clone $old)->orderBy('id')->limit(self::SLICE)->pluck('id');
            $removed += $ids->isEmpty() ? 0 : (int) $old->getModel()->newQuery()->whereKey($ids)->delete();
        } while ($ids->count() === self::SLICE);

        return $removed;
    }
}
