<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

/**
 * A General Accounting Unit as a fund.
 */
final class FundRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'description', 'active'];

    /**
     * @var list<string>
     */
    public const array COLUMNS = ['Id', 'Name', 'npsp__Active__c', 'npsp__Description__c'];

    public function map(Record $unit): Mapped
    {
        $isActive = $unit->flag('npsp__Active__c');

        return new Mapped([[
            'legacy_id' => $unit->id('Id'),
            'name' => $unit->text('Name'),
            'description' => $unit->text('npsp__Description__c'),
            'active' => $isActive === null ? '' : ($isActive ? 'yes' : 'no'),
        ]]);
    }
}
