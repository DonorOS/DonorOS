<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

use App\Models\ImportRun;

/**
 * One run of a migration, as its page shows it.
 */
final readonly class MigrationRunReport
{
    /**
     * @param  array{done: int, total: int|null, percent: int}|null  $progress  How far the queue has got with the run, while it is working on it.
     * @param  int  $lookAlikes  The new rows that look like a record on file, and come in beside it.
     * @param  int|null  $amountCents  For gifts, the total of the rows to import, and once it has ended, of the gifts it recorded. Refunds are taken off.
     * @param  int  $moreContactDetails  The constituents with more than one email address or phone number where they come from. One of each is imported.
     * @param  int  $unstatedHouseholdRoles  The households with someone whose row does not say how they belong to it.
     * @param  int  $affiliationsLeftOut  The people whose row names an organization that is not found.
     */
    public function __construct(
        public ImportRun $run,
        public string $state,
        public ?array $progress,
        public int $lookAlikes,
        public ?int $amountCents,
        public int $moreContactDetails = 0,
        public int $unstatedHouseholdRoles = 0,
        public int $affiliationsLeftOut = 0,
    ) {}
}
