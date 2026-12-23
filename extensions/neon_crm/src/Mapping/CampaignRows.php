<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Mapping;

/**
 * A Neon CRM campaign as a campaign, part of the one it is part of there.
 */
final class CampaignRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'code', 'parent_legacy_id', 'starts_on', 'ends_on', 'goal', 'active'];

    public const string REVERSED_DATES = 'campaign end dates that fall before the campaign starts';

    /**
     * @param  string  $parentId  The ID of the campaign it is part of. Blank for none.
     */
    public function map(Record $campaign, string $parentId): Mapped
    {
        [$code, $leftOut] = FundRows::code($campaign);
        $goal = $campaign->text('goal');
        $startsOn = $campaign->date('startDate');
        $endsOn = $campaign->date('endDate');

        if ($startsOn !== '' && $endsOn !== '' && $endsOn < $startsOn) {
            $leftOut[self::REVERSED_DATES] = 1;
            $endsOn = '';
        }

        return new Mapped([[
            'legacy_id' => $campaign->id('id'),
            'name' => $campaign->text('name'),
            'code' => $code,
            'parent_legacy_id' => $parentId,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            // A goal of nothing is no goal.
            'goal' => preg_match('/^0*(\.0*)?$/', $goal) === 1 ? '' : $goal,
            'active' => FundRows::active($campaign),
        ]], $leftOut);
    }
}
