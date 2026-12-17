<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Mapping;

/**
 * A Virtuous project as a fund. A project within another comes in as a fund
 * of its own: DonorOS's funds stand side by side.
 */
final class FundRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['legacy_id', 'name', 'code', 'gl_code', 'description', 'active'];

    public function map(Record $project): Mapped
    {
        $isActive = $project->flag('isActive');

        return new Mapped([[
            'legacy_id' => $project->id('id'),
            'name' => $project->text('name'),
            'code' => $project->text('projectCode'),
            'gl_code' => $project->text('externalAccountingCode'),
            'description' => $project->text('description'),
            'active' => $isActive === null ? '' : ($isActive ? 'yes' : 'no'),
        ]]);
    }
}
