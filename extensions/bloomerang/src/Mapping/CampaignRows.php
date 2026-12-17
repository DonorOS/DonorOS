<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang\Mapping;

/**
 * A Bloomerang campaign as a campaign. Its appeals are not brought over.
 */
final class CampaignRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'starts_on', 'ends_on', 'goal', 'active'];

    public function map(Record $campaign): Mapped
    {
        $goal = $campaign->text('Goal');
        $isActive = $campaign->flag('IsActive');

        return new Mapped([[
            'legacy_id' => $campaign->id('Id'),
            'name' => $campaign->text('Name'),
            'starts_on' => $campaign->date('StartDate'),
            'ends_on' => $campaign->date('EndDate'),
            // A goal of nothing is no goal.
            'goal' => preg_match('/^0*(\.0*)?$/', $goal) === 1 ? '' : $goal,
            'active' => $isActive === null ? '' : ($isActive ? 'yes' : 'no'),
        ]]);
    }
}
