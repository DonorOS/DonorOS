<?php

declare(strict_types=1);

use App\Enums\ImportDateOrder;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\ExternalReference;
use App\Models\Fund;
use App\Models\Gift;
use Tests\Fixtures\Extensions\RecordsWrites;

/*
 * A file of campaigns and appeals. Each row becomes a campaign through
 * `ManageCampaignsAction`, or is taken for the campaign on file it
 * describes. Campaigns may share a name, so a name alone never chooses
 * between two of them.
 */

/**
 * A campaign an earlier import brought in under a legacy ID.
 *
 * @param  array<string, mixed>  $attributes
 */
function importedCampaign(string $legacyId, array $attributes = [], string $source = 'legacy_import'): Campaign
{
    $campaign = Campaign::factory()->create($attributes);
    ExternalReference::factory()->create(['referenceable_type' => 'campaign', 'referenceable_id' => $campaign->id, 'source' => $source, 'external_id' => $legacyId]);

    return $campaign;
}

/**
 * The legacy IDs a campaign goes by under a source.
 *
 * @return list<string>
 */
function campaignIds(Campaign $campaign, string $source = 'legacy_import'): array
{
    return $campaign->externalReferences()->where('source', $source)->orderBy('id')->pluck('external_id')->all();
}

beforeEach(function () {
    $this->general = defaultFund('General Operating Fund');
});

it('checks a file and writes to nothing but the import', function () {
    $written = RecordsWrites::during(fn () => $this->run = checkImport(ImportType::Campaigns, "Campaign ID,Campaign Name\nA-1,Annual Fund\nA-2,Spring Appeal\n"));

    expect($this->run->status)->toBe(ImportRunStatus::Ready)
        ->and($this->run->only(['row_count', 'new_count', 'match_count', 'issue_count']))
        ->toBe(['row_count' => 2, 'new_count' => 2, 'match_count' => 0, 'issue_count' => 0])
        ->and(array_values(array_unique(array_diff($written, ['users']))))->toEqualCanonicalizing(['import_runs', 'import_run_rows', 'import_run_row_keys'])
        ->and(Campaign::query()->count())->toBe(0);
});

it('imports each row as a campaign, under the campaign it is part of', function () {
    $capital = Campaign::factory()->create(['name' => 'Capital Campaign', 'code' => 'CAP']);

    $run = runImport(checkImport(ImportType::Campaigns, <<<'CSV'
        Campaign ID,Campaign Name,Campaign Code,Parent ID,Parent Campaign,Start Date,End Date,Goal,Description,Archived
        A-1,Annual   Fund 2024,AF24,,,1/1/2024,12/31/2024,"$250,000.00",The year's appeal,
        A-2,Spring Appeal,SPR24,A-1,,3/1/2024,4/30/2024,40000,,No
        A-3,Gala 2019,,,,,,0,,Yes
        A-4,Naming Gifts,,,cap,,,,,
        CSV));

    $campaigns = Campaign::query()->with('parent')->whereKeyNot($capital->id)->orderBy('id')->get();
    [$annual, $spring, $gala, $naming] = $campaigns->all();

    expect($run->status)->toBe(ImportRunStatus::Finished)
        ->and($run->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 4, 'skipped_count' => 0, 'failed_count' => 0])
        ->and($campaigns->map->only(['name', 'code', 'parent_id', 'goal_cents', 'currency', 'description'])->all())->toBe([
            ['name' => 'Annual Fund 2024', 'code' => 'AF24', 'parent_id' => null, 'goal_cents' => 25_000_000, 'currency' => 'USD', 'description' => 'The year\'s appeal'],
            ['name' => 'Spring Appeal', 'code' => 'SPR24', 'parent_id' => $annual->id, 'goal_cents' => 4_000_000, 'currency' => 'USD', 'description' => null],
            // A goal of nothing is no goal.
            ['name' => 'Gala 2019', 'code' => null, 'parent_id' => null, 'goal_cents' => null, 'currency' => 'USD', 'description' => null],
            ['name' => 'Naming Gifts', 'code' => null, 'parent_id' => $capital->id, 'goal_cents' => null, 'currency' => 'USD', 'description' => null],
        ])
        ->and([$annual->starts_on?->toDateString(), $annual->ends_on?->toDateString(), $gala->starts_on, $gala->ends_on])->toBe(['2024-01-01', '2024-12-31', null, null])
        ->and($campaigns->map(fn (Campaign $campaign): bool => $campaign->isArchived())->all())->toBe([false, false, true, false])
        ->and($campaigns->map(fn (Campaign $campaign): array => campaignIds($campaign))->all())->toBe([['A-1'], ['A-2'], ['A-3'], ['A-4']])
        ->and($run->rows()->orderBy('row_number')->pluck('campaign_id')->all())->toBe($campaigns->modelKeys())
        ->and(importRows($run)[3])->toBe(['created', 'Imported as Spring Appeal.'])
        ->and($spring->parent?->is($annual))->toBeTrue()
        ->and($naming->parent?->is($capital))->toBeTrue();
});

it('finds the campaign a row is part of by the name of an earlier row', function () {
    runImport(checkImport(ImportType::Campaigns, "Campaign ID,Name,Parent\nA-1,Annual Fund,\nA-2,Spring Appeal,annual fund\n,Phonathon,Spring Appeal\n"));

    expect(Campaign::query()->with('parent')->orderBy('id')->get()->map(fn (Campaign $campaign): ?string => $campaign->parent?->name)->all())
        ->toBe([null, 'Annual Fund', 'Spring Appeal']);
});

it('reads the day first when the file writes its dates that way', function () {
    $run = checkImport(ImportType::Campaigns, "Name,Start Date,End Date\nSpring Appeal,1/3/2024,30/4/2024\n");

    expect($run->dateOrder())->toBe(ImportDateOrder::DayFirst);

    runImport($run);

    $spring = Campaign::query()->sole();

    expect([$spring->starts_on?->toDateString(), $spring->ends_on?->toDateString()])->toBe(['2024-03-01', '2024-04-30']);
});

it('takes a row for the campaign on file it describes, and changes nothing about that campaign', function (string $row, string $by) {
    $spring = importedCampaign('A-2', ['name' => 'Spring Appeal', 'code' => 'SPR24', 'goal_cents' => 100_00, 'description' => 'As it was']);

    $run = checkImport(ImportType::Campaigns, "Campaign ID,Name,Code,Goal,Description\n{$row}\n");

    expect(importRows($run))->toBe([2 => ['match', "Already on file as Spring Appeal, with the same {$by}."]])
        ->and($run->rows()->sole()->campaign_id)->toBe($spring->id);

    $run = runImport($run);

    expect(importRows($run))->toBe([2 => ['skipped', 'Already on file as Spring Appeal.']])
        ->and(Campaign::query()->count())->toBe(1)
        ->and($spring->refresh()->only(['name', 'code', 'goal_cents', 'description']))
        ->toBe(['name' => 'Spring Appeal', 'code' => 'SPR24', 'goal_cents' => 100_00, 'description' => 'As it was']);
})->with([
    'the same legacy ID, under another name' => ['A-2,Spring Mailing,SM,500,New words', 'legacy ID'],
    'the same code, whatever its case' => ['A-9,Spring Mailing,spr24,500,New words', 'code'],
    'the same name, with no ID of its own' => [',spring  appeal,,500,New words', 'name'],
]);

it('leaves the legacy ID of a matched row with the campaign', function () {
    $spring = Campaign::factory()->create(['name' => 'Spring Appeal']);

    runImport(checkImport(ImportType::Campaigns, "Campaign ID,Name\nA-77,Spring Appeal\n"));

    expect(campaignIds($spring))->toBe(['A-77']);
});

describe('campaigns that share a name', function () {
    it('never guesses which of two a row without an ID means', function () {
        Campaign::factory()->count(2)->create(['name' => 'Gala']);

        $run = checkImport(ImportType::Campaigns, "Name\nGala\nGolf Outing\n");

        expect(importRows($run))->toBe([
            2 => ['issue', 'More than one campaign is named "Gala". Use the campaign\'s code or its legacy ID to say which.'],
            3 => ['new', null],
        ]);
    });

    it('takes the one in use over an archived one of the same name', function () {
        Campaign::factory()->archived()->create(['name' => 'Gala']);
        $current = Campaign::factory()->create(['name' => 'Gala']);

        $run = checkImport(ImportType::Campaigns, "Name\nGala\n");

        expect($run->rows()->sole()->campaign_id)->toBe($current->id);
    });

    it('imports two that their source numbers apart as two campaigns', function () {
        $earlier = importedCampaign('A-1', ['name' => 'Gala']);

        $run = runImport(checkImport(ImportType::Campaigns, "Campaign ID,Name\nA-5,Gala\nA-6,Gala\nA-6,Gala\n"));

        expect(importRows($run))->toBe([
            2 => ['created', 'Imported as Gala.'],
            3 => ['created', 'Imported as Gala.'],
            4 => ['skipped', 'Already on file as Gala.'],
        ])
            ->and(Campaign::query()->where('name', 'Gala')->count())->toBe(3)
            ->and(campaignIds($earlier))->toBe(['A-1']);
    });
});

it('creates nothing when the same file is imported again', function () {
    $csv = "Campaign ID,Name,Parent ID\nA-1,Annual Fund,\nA-2,Spring Appeal,A-1\nA-3,Spring Appeal,A-1\n";

    runImport(checkImport(ImportType::Campaigns, $csv));
    $again = runImport(checkImport(ImportType::Campaigns, $csv));

    expect($again->only(['match_count', 'created_count', 'skipped_count']))->toBe(['match_count' => 3, 'created_count' => 0, 'skipped_count' => 3])
        ->and(Campaign::query()->count())->toBe(3)
        ->and(ExternalReference::query()->where('referenceable_type', 'campaign')->count())->toBe(3);
});

it('sets aside a campaign whose goal is in another currency, and converts nothing', function (string $goal, ?string $reason) {
    $run = checkImport(ImportType::Campaigns, "Campaign ID,Name,Goal\nA-1,Spring Appeal,{$goal}\n");

    expect(importRows($run))->toBe([2 => $reason === null ? ['new', null] : ['issue', $reason]]);
})->with([
    'another currency\'s sign' => ['£5000', '"£5000" is in GBP, and DonorOS records your campaigns in USD. An import converts no amount.'],
    'another currency\'s code' => ['GBP 5000', '"GBP 5000" is in GBP, and DonorOS records your campaigns in USD. An import converts no amount.'],
    'a sign two other currencies write' => ['¥5000', '"¥5000" is in JPY or CNY, and DonorOS records your campaigns in USD. An import converts no amount.'],
    'our own sign' => ['$5000', null],
    'our own code' => ['5000 USD', null],
]);

it('sets aside a row it cannot read, in plain words, and imports the rest', function () {
    Campaign::factory()->count(2)->create(['name' => 'Gala']);

    $run = checkImport(ImportType::Campaigns, <<<'CSV'
        Campaign ID,Name,Parent ID,Parent,Start Date,End Date,Goal,Active
        A-1,,,,,,,
        A-2,Spring Appeal,,,soon,,,
        A-3,Fall Appeal,,,10/1/2024,9/1/2024,,
        A-4,Phonathon,,,,,lots,
        A-5,Year End,,,,,-500,
        A-6,Giving Day,A-99,,,,,
        A-7,Auction,,Winter Ball,,,,
        A-8,Raffle,,Gala,,,,
        A-9,Itself,A-9,,,,,
        A-10,Mailing,A-11,,,,,
        A-11,Direct Mail,,,,,,Maybe
        A-12,Major Gifts,,,,,,
        A-13,Reunion,A-9,,,,,
        CSV);

    expect(importRows($run))->toBe([
        2 => ['issue', 'This row has no name.'],
        3 => ['issue', '"soon" is not a start date DonorOS can read. Write it as 3/15/2024 or 2024-03-15.'],
        4 => ['issue', 'The campaign ends before it starts.'],
        5 => ['issue', '"lots" is not a goal. Write an amount, or leave it blank.'],
        6 => ['issue', '"-500" is not a goal. Write an amount, or leave it blank.'],
        7 => ['issue', 'No campaign has the legacy ID "A-99". Put the campaign this one is part of on an earlier row, or correct the ID.'],
        8 => ['issue', 'No campaign is named "Winter Ball". Put the campaign this one is part of on an earlier row, or correct the name.'],
        9 => ['issue', 'More than one campaign is named "Gala". Use the campaign\'s code or its legacy ID to say which.'],
        10 => ['issue', 'No campaign has the legacy ID "A-9". Put the campaign this one is part of on an earlier row, or correct the ID.'],
        // The campaign it is part of is on a later row, and that row cannot be read.
        11 => ['issue', 'No campaign has the legacy ID "A-11". Put the campaign this one is part of on an earlier row, or correct the ID.'],
        12 => ['issue', '"Maybe" under In use is not yes or no.'],
        13 => ['new', null],
        // A row that was set aside is no campaign for a later row to be part of.
        14 => ['issue', 'No campaign has the legacy ID "A-9". Put the campaign this one is part of on an earlier row, or correct the ID.'],
    ]);

    $run = runImport($run);

    expect($run->only(['created_count', 'issue_count']))->toBe(['created_count' => 1, 'issue_count' => 12])
        ->and(Campaign::query()->where('name', '!=', 'Gala')->pluck('name')->all())->toBe(['Major Gifts']);
});

it('marks a row with the rule that refused it, and imports the rows after it', function () {
    Campaign::factory()->create(['name' => 'Annual Fund']);

    $run = checkImport(ImportType::Campaigns, "Campaign ID,Name,Parent\nA-2,Spring Appeal,Annual Fund\nA-3,Golf Outing,\n");

    // Since the check, a second campaign has taken the name the row gives for the one it is part of.
    Campaign::factory()->create(['name' => 'Annual Fund']);

    $run = runImport($run);

    expect(importRows($run))->toBe([
        2 => ['failed', 'More than one campaign is named "Annual Fund". Use the campaign\'s code or its legacy ID to say which.'],
        3 => ['created', 'Imported as Golf Outing.'],
    ])
        ->and($run->only(['created_count', 'failed_count']))->toBe(['created_count' => 1, 'failed_count' => 1])
        ->and(Campaign::query()->where('name', 'Spring Appeal')->exists())->toBeFalse();
});

it('needs a column for the campaign\'s name', function () {
    expect(fn () => checkImport(ImportType::Campaigns, "Campaign ID,Code\nA-1,AF24\n"))
        ->toThrow(InvariantViolationException::class, 'Match a column to the campaign\'s name.');
});

describe('a gift that names its campaign by legacy ID', function () {
    beforeEach(function () {
        $this->ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
        ExternalReference::factory()->create(['referenceable_type' => 'constituent', 'referenceable_id' => $this->ada->id, 'source' => 'legacy_import', 'external_id' => 'C-1001']);
    });

    it('is raised through the campaign that was imported under that ID, whatever others share its name', function () {
        runImport(checkImport(ImportType::Campaigns, "Campaign ID,Name\n5,Gala\n6,Gala\n"));
        [$first, $second] = Campaign::query()->orderBy('id')->get()->all();

        $run = runImport(checkImport(ImportType::Gifts, "Donor ID,Amount,Date,Campaign ID\nC-1001,100,3/15/2024,6\nC-1001,50,3/16/2024,5\nC-1001,25,3/17/2024,\n"));

        expect($run->only(['created_count', 'issue_count', 'failed_count']))->toBe(['created_count' => 3, 'issue_count' => 0, 'failed_count' => 0])
            ->and(Gift::query()->orderBy('id')->get()->map(fn (Gift $gift): ?int => $gift->designations()->sole()->campaign_id)->all())
            ->toBe([$second->id, $first->id, null]);
    });

    it('is set aside when no campaign has that ID, or when a name it gives is shared', function () {
        Campaign::factory()->count(2)->create(['name' => 'Gala']);
        Fund::factory()->create(['name' => 'Building Fund']);

        $run = checkImport(ImportType::Gifts, "Donor ID,Amount,Date,Campaign ID,Campaign\nC-1001,100,3/15/2024,6,\nC-1001,50,3/16/2024,,Gala\n");

        expect(importRows($run))->toBe([
            2 => ['issue', 'No campaign has the legacy ID "6". Import campaigns first, or correct the ID.'],
            3 => ['issue', 'More than one campaign is named "Gala". Use the campaign\'s code or its legacy ID to say which.'],
        ]);
    });
});
