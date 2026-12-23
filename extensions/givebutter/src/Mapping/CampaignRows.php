<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Mapping;

/**
 * A Givebutter campaign as a campaign. Givebutter does not say when one
 * began, and the text and settings of its page are not brought over.
 */
final class CampaignRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'code', 'ends_on', 'goal', 'active'];

    public function map(Record $campaign): Mapped
    {
        $goal = $campaign->text('goal');

        return new Mapped([[
            'legacy_id' => $campaign->id('id'),
            'name' => $campaign->text('title'),
            'code' => FundRows::code($campaign),
            'ends_on' => $campaign->day('end_at', $campaign->text('timezone')),
            // A goal of nothing is no goal.
            'goal' => preg_match('/^0*(\.0*)?$/', $goal) === 1 ? '' : $goal,
            // Any other status says nothing DonorOS can be sure of, and the campaign stays in use.
            'active' => match (mb_strtolower($campaign->text('status'))) {
                'active' => 'yes',
                'inactive' => 'no',
                default => '',
            },
        ]]);
    }
}
