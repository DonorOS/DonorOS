<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Mapping;

/**
 * A Virtuous campaign as a campaign. Its communications and segments are
 * not brought over: a gift is credited to the campaign its segment belongs
 * to.
 */
final class CampaignRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'description', 'starts_on', 'ends_on', 'goal', 'archived'];

    public function map(Record $campaign): Mapped
    {
        $goal = $campaign->text('givingGoal');
        $isArchived = $campaign->flag('isArchived');

        return new Mapped([[
            'legacy_id' => $campaign->id('campaignId'),
            'name' => $campaign->text('name'),
            'description' => $campaign->text('description'),
            'starts_on' => $campaign->date('startDateTimeUtc'),
            'ends_on' => $campaign->date('endDateTimeUtc'),
            // A goal of nothing is no goal.
            'goal' => preg_match('/^0*(\.0*)?$/', $goal) === 1 ? '' : $goal,
            'archived' => $isArchived === null ? '' : ($isArchived ? 'yes' : 'no'),
        ]]);
    }
}
