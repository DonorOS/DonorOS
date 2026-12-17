<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang\Mapping;

/**
 * A Bloomerang fund as a fund.
 */
final class FundRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'active'];

    public function map(Record $fund): Mapped
    {
        $isActive = $fund->flag('IsActive');

        return new Mapped([[
            'legacy_id' => $fund->id('Id'),
            'name' => $fund->text('Name'),
            'active' => $isActive === null ? '' : ($isActive ? 'yes' : 'no'),
        ]]);
    }
}
