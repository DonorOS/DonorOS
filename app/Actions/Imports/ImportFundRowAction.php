<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Archiving\ArchiveRecordAction;
use App\Actions\Funds\Data\FundData;
use App\Actions\Funds\ManageFundsAction;
use App\Actions\Imports\Data\ImportRowOutcome;
use App\Enums\FundRestriction;
use App\Exceptions\InvariantViolationException;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\FundAndCampaignMatcher;
use Illuminate\Support\Facades\DB;

/**
 * Imports one row of a fund file through `ManageFundsAction`, as the funds
 * page saves one. A fund that is on file is used as it is: nothing about it
 * is changed, and it keeps the row's legacy ID, so that the gifts that name
 * the ID find it.
 */
final class ImportFundRowAction
{
    public function __construct(
        private readonly FundAndCampaignMatcher $matcher,
        private readonly ManageFundsAction $funds,
        private readonly ArchiveRecordAction $archive,
        private readonly KeepLegacyIdAction $legacyId,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(ImportRun $run, ImportRunRow $row): ImportRowOutcome
    {
        return DB::transaction(function () use ($run, $row): ImportRowOutcome {
            $values = $row->parsed ?? [];
            $source = $run->reference_source;
            $match = $this->matcher->fund($values, $source);

            if ($match !== null) {
                $this->legacyId->handle($match->fund, $source, $values['legacy_id'] ?? null);

                return ImportRowOutcome::skipped("Already on file as {$match->fund->name}.", $match->fund);
            }

            $fund = $this->funds->create(new FundData(
                name: (string) ($values['name'] ?? ''),
                code: $values['code'] ?? null,
                glCode: $values['gl_code'] ?? null,
                restriction: FundRestriction::tryFrom((string) ($values['restriction'] ?? '')) ?? FundRestriction::Unrestricted,
                description: $values['description'] ?? null,
            ));

            if ((bool) ($values['archived'] ?? false)) {
                $this->archive->archive($fund);
            }

            $this->legacyId->handle($fund, $source, $values['legacy_id'] ?? null);

            return ImportRowOutcome::created("Imported as {$fund->name}.", $fund);
        });
    }
}
