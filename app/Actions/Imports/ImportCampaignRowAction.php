<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Archiving\ArchiveRecordAction;
use App\Actions\Campaigns\Data\CampaignData;
use App\Actions\Campaigns\ManageCampaignsAction;
use App\Actions\Imports\Data\ImportRowOutcome;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\Data\CampaignMatch;
use App\Services\Imports\FundAndCampaignMatcher;
use Illuminate\Support\Facades\DB;

/**
 * Imports one row of a campaign file through `ManageCampaignsAction`, as
 * the campaigns page saves one. A campaign that is on file is used as it
 * is, and keeps the row's legacy ID. The campaign a row is part of is found
 * among the campaigns on file, which by then hold the rows before it.
 */
final class ImportCampaignRowAction
{
    public function __construct(
        private readonly FundAndCampaignMatcher $matcher,
        private readonly ManageCampaignsAction $campaigns,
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
            $match = $this->matcher->campaign($values, $source);

            if (is_string($match)) {
                return ImportRowOutcome::failed($match);
            }

            if ($match instanceof CampaignMatch) {
                $this->legacyId->handle($match->campaign, $source, $values['legacy_id'] ?? null);

                return ImportRowOutcome::skipped("Already on file as {$match->campaign->name}.", $match->campaign);
            }

            $parent = $this->parent($values, $source);

            if (is_string($parent)) {
                return ImportRowOutcome::failed($parent);
            }

            $campaign = $this->campaigns->create(new CampaignData(
                name: (string) ($values['name'] ?? ''),
                code: $values['code'] ?? null,
                parent: $parent,
                startsOn: $values['starts_on'] ?? null,
                endsOn: $values['ends_on'] ?? null,
                goalCents: $values['goal_cents'] ?? null,
                description: $values['description'] ?? null,
            ));

            if ((bool) ($values['archived'] ?? false)) {
                $this->archive->archive($campaign);
            }

            $this->legacyId->handle($campaign, $source, $values['legacy_id'] ?? null);

            return ImportRowOutcome::created("Imported as {$campaign->name}.", $campaign);
        });
    }

    /**
     * The campaign the row says it is part of, none when it says nothing,
     * or the reason it cannot be found.
     *
     * @param  array<string, mixed>  $values
     */
    private function parent(array $values, string $source): Campaign|string|null
    {
        $legacyId = $values['parent_legacy_id'] ?? null;
        $name = $values['parent'] ?? null;

        if (is_string($legacyId)) {
            return $this->matcher->campaignByLegacyId($legacyId, $source)
                ?? "The campaign this one is part of, with the legacy ID \"{$legacyId}\", was not imported.";
        }

        if (! is_string($name)) {
            return null;
        }

        return $this->matcher->campaignCalled($name) ?? "The campaign this one is part of, \"{$name}\", was not imported.";
    }
}
