<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

/**
 * What a migration would do, or has done, across its runs.
 */
final readonly class MigrationReport
{
    /**
     * @param  list<MigrationRunReport>  $runs  In the order they are read and imported.
     * @param  int  $importable  The rows that passed the check.
     * @param  int  $issues  The rows with a problem, which are left out.
     * @param  int  $lookAlikes  The new constituents that look like one on file.
     * @param  int  $imported  The records the import created, so far.
     * @param  int  $skipped  The rows it passed over as already on file, so far.
     * @param  int  $notImported  The rows left out: those with a problem at the check, and those a rule refused at the import.
     * @param  ImportNotice|null  $listeners  The extensions that will hear of each record, if any will.
     * @param  int  $moreContactDetails  The constituents with more than one email address or phone number where they come from.
     * @param  array<string, int>  $leftOut  How many records the source read and did not hand over, by what they are.
     * @param  int  $unstatedHouseholdRoles  The households with someone whose row does not say how they belong to it.
     * @param  int  $affiliationsLeftOut  The people whose row names an organization that is not found.
     */
    public function __construct(
        public array $runs,
        public int $importable,
        public int $issues,
        public int $lookAlikes,
        public int $imported,
        public int $skipped,
        public int $notImported,
        public ?ImportNotice $listeners,
        public int $moreContactDetails = 0,
        public array $leftOut = [],
        public int $unstatedHouseholdRoles = 0,
        public int $affiliationsLeftOut = 0,
    ) {}
}
