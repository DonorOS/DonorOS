<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use App\Contracts\Imports\Data\SourcePage;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use DonorOS\NeonCrm\Mapping\CampaignRows;
use DonorOS\NeonCrm\Mapping\Record;
use RuntimeException;

/**
 * Reads the campaigns. Neon CRM gives them as one list, and the dates, the
 * goal, and the parent of each on a request of its own. A campaign comes
 * after the one it is part of, as DonorOS asks.
 */
final readonly class CampaignReader
{
    public const string GONE = 'campaigns deleted while they were read';

    public const string LOST_PARENTS = 'links to a parent campaign that Neon CRM no longer has';

    public function __construct(private NeonCrmApi $api, private CampaignRows $rows, private Pace $pace) {}

    /**
     * @param  array<mixed>|null  $cursor
     */
    public function page(?array $cursor): SourcePage
    {
        $deadline = $this->pace->deadline();
        $done = is_array($cursor['done'] ?? null) ? array_values(array_filter($cursor['done'], is_string(...))) : [];
        $listed = array_values(array_unique(array_map(
            fn (Record $campaign): string => $campaign->id('id') !== '' ? $campaign->id('id') : throw new RuntimeException('Neon CRM gave one of its campaigns without an ID.'),
            $this->api->get('/campaigns')->records(),
        )));
        $waiting = array_values(array_diff($listed, $done));
        $gathered = new Gathered;

        foreach (array_chunk($waiting, $this->pace->atOnce) as $number => $ids) {
            if ($number > 0 && Pace::isOver($deadline)) {
                return $gathered->page(['done' => $done], count($listed));
            }

            // A campaign may have come already, as the parent of one before it.
            $found = $this->find(array_values(array_diff($ids, $done)));

            foreach ($found as $id => $campaign) {
                if (in_array((string) $id, $done, true)) {
                    continue;
                }

                if ($campaign === null) {
                    $gathered->leaveOut(self::GONE);
                    $done[] = (string) $id;

                    continue;
                }

                [$family, $parent] = $this->withParents($campaign, $done);

                foreach ($family as $member) {
                    if ($parent === null) {
                        $gathered->leaveOut(self::LOST_PARENTS);
                    }

                    $gathered->add($this->rows->map($member, $parent ?? ''));
                    $done[] = $parent = $member->id('id');
                }
            }
        }

        return $gathered->page(next: null, total: count($listed));
    }

    /**
     * A campaign after each campaign above it that has not been handed
     * over, and the parent of the first: blank when it has none, and null
     * when Neon CRM no longer has it or leads back to one of them.
     *
     * @param  list<string>  $done
     * @return array{0: non-empty-list<Record>, 1: string|null}
     */
    private function withParents(Record $campaign, array $done): array
    {
        $family = [$campaign];
        $ids = [$campaign->id('id')];

        while (true) {
            $parent = $family[0]->record('parentCampaign')?->id('id') ?? '';

            if ($parent === '' || in_array($parent, $done, true)) {
                return [$family, $parent];
            }

            $found = in_array($parent, $ids, true) ? null : $this->find([$parent])[$parent];

            if ($found === null) {
                return [$family, null];
            }

            array_unshift($family, $found);
            $ids[] = $parent;
        }
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Record|null>
     */
    private function find(array $ids): array
    {
        $found = [];

        foreach ($this->api->several(array_map(fn (string $id): array => ["/campaigns/{$id}", []], $ids)) as $index => $reply) {
            $found[$ids[$index]] = $reply->isGone() ? null : $reply->record();
        }

        return $found;
    }
}
