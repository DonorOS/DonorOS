<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use App\Contracts\Imports\Data\SourcePage;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use DonorOS\NeonCrm\Mapping\NoteRows;

/**
 * Reads the activities in order of their IDs. A search finds the IDs, and
 * each activity is then read on a request of its own.
 */
final readonly class ActivityReader
{
    public const string GONE = 'activities deleted while they were read';

    public function __construct(
        private NeonCrmApi $api,
        private IdSearch $search,
        private NoteRows $rows,
        private Pace $pace,
    ) {}

    /**
     * @param  array<mixed>|null  $cursor
     */
    public function page(?array $cursor): SourcePage
    {
        $deadline = $this->pace->deadline();
        $gathered = new Gathered;
        $found = $this->search->after(
            IdSearch::ACTIVITIES,
            $cursor === null ? $this->search->begin(IdSearch::ACTIVITIES) : IdPosition::from($cursor),
            $this->pace->pageSize,
        );
        $position = $found->position;

        foreach (array_chunk($found->ids, $this->pace->atOnce) as $number => $ids) {
            if ($number > 0 && Pace::isOver($deadline)) {
                return $gathered->page($position->toCursor(), $position->total);
            }

            foreach ($this->api->several(array_map(fn (string $id): array => ["/activities/{$id}", []], $ids)) as $reply) {
                if ($reply->isGone()) {
                    $gathered->leaveOut(self::GONE);
                } else {
                    $gathered->add($this->rows->map($reply->record()));
                }
            }

            $position = $position->past($ids);
        }

        if (! $found->isLast) {
            return $gathered->page($position->toCursor(), $position->total);
        }

        $this->search->refuseGap(IdSearch::ACTIVITIES, $position);

        return $gathered->page(next: null, total: $position->total);
    }
}
