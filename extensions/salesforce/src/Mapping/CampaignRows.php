<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

/**
 * A Salesforce campaign as a campaign, within the campaign it is part of.
 */
final class CampaignRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'parent_legacy_id', 'starts_on', 'ends_on', 'active'];

    /**
     * @var list<string>
     */
    public const array COLUMNS = ['Id', 'Name', 'ParentId', 'StartDate', 'EndDate', 'IsActive'];

    public const string ENDS_TOO_SOON = 'end dates before the campaign starts';

    public function map(Record $campaign): Mapped
    {
        $isActive = $campaign->flag('IsActive');
        $startsOn = $campaign->date('StartDate');
        $endsOn = $campaign->date('EndDate');

        // An import refuses such a campaign, and every gift to it with it.
        $endsTooSoon = $startsOn !== '' && $endsOn !== '' && $endsOn < $startsOn;

        return new Mapped([[
            'legacy_id' => $campaign->id('Id'),
            'name' => $campaign->text('Name'),
            'parent_legacy_id' => $campaign->id('ParentId'),
            'starts_on' => $startsOn,
            'ends_on' => $endsTooSoon ? '' : $endsOn,
            'active' => $isActive === null ? '' : ($isActive ? 'yes' : 'no'),
        ]], $endsTooSoon ? [self::ENDS_TOO_SOON => 1] : []);
    }
}
