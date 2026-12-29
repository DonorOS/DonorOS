<?php

declare(strict_types=1);

use App\Actions\Imports\Migrations\ConfirmImportMigrationAction;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Enums\HouseholdRole;
use App\Enums\ImportMigrationStatus;
use App\Enums\ImportType;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftDesignation;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\Interaction;
use App\Models\SoftCredit;
use App\Models\User;
use DonorOS\DonorPerfect\DonorPerfectSource;
use DonorOS\DonorPerfect\Testing\DonorPerfectRecords;

/*
 * A migration from DonorPerfect, from the first request to the last note:
 * read through the source, checked and imported by DonorOS through the
 * actions the workspace calls. It comes to the same over the API and from
 * exported files.
 */

/**
 * Read and check every kind DonorPerfect holds, then import it.
 */
function migrateFromDonorPerfect(): ImportMigration
{
    $migration = app(StartImportMigrationAction::class)
        ->handle(DonorPerfectSource::KEY, ImportType::cases(), startedBy: User::factory()->create())
        ->refresh();

    expect($migration->status)->toBe(ImportMigrationStatus::Ready);

    return app(ConfirmImportMigrationAction::class)->handle($migration)->refresh();
}

/**
 * A record's ID in DonorPerfect, as DonorOS keeps it.
 */
function donorPerfectId(Constituent|Gift|Fund|Campaign $record): ?string
{
    return $record->externalReferences()->where('source', 'legacy_import:donorperfect')->value('external_id');
}

beforeEach(function () {
    defaultFund('General Fund');
    $this->donorperfect = DonorPerfectRecords::install();
});

it('brings over what DonorPerfect holds, and says what it left out', function (Closure $prepare) {
    $prepare();
    $migration = migrateFromDonorPerfect();

    expect($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and($migration->runs->map(function (ImportRun $run): array {
            $leftOut = $run->leftOut();
            ksort($leftOut);

            return [$run->type->value, $run->created_count, $leftOut];
        })->all())->toBe([
            ['funds', 3, []],
            ['campaigns', 6, []],
            ['constituents', 6, ['email addresses that are not valid' => 1, 'postal addresses marked as bad' => 1]],
            // Seven rows made six gifts: the two parts of a split gift each say they made it.
            ['gifts', 7, [
                'adjustments, already in the gifts\' amounts' => 1, 'earlier amounts of adjusted gifts' => 1, 'failed payments' => 1, 'gifts of $0.00' => 1, 'pledges' => 1,
                'soft credits DonorOS has no place for' => 2,
            ]],
            ['notes', 3, ['contacts still to be done' => 1, 'contacts with no comment, such as mailings' => 1]],
        ])
        ->and(ImportRunRow::query()->where('status', 'issue')->pluck('message')->all())->toBe([])
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(272_550);
})->with([
    'over its API' => [fn () => null],
    'from its exported files' => [fn () => DonorPerfectRecords::export(DonorPerfectRecords::folder())],
]);

it('records each gift to the cent, with its funds, campaigns, and soft credits', function () {
    migrateFromDonorPerfect();

    $gifts = Gift::query()->with(['donor', 'designations.fund', 'designations.campaign.parent', 'softCredits.constituent'])->orderBy('id')->get()->map(fn (Gift $gift): array => [
        donorPerfectId($gift),
        donorPerfectId($gift->donor),
        $gift->amount_cents,
        $gift->payment_method->value,
        $gift->designations->map(fn (GiftDesignation $part): string => "{$part->fund->name} {$part->amount_cents}".($part->campaign === null ? '' : ' ('.($part->campaign->parent === null ? '' : "{$part->campaign->parent->name}, ")."{$part->campaign->name})"))->all(),
        $gift->softCredits->map(fn (SoftCredit $credit): string => donorPerfectId($credit->constituent)." {$credit->amount_cents}")->all(),
    ])->all();

    expect($gifts)->toBe([
        ['2001', '1001', 100_000, 'check', ['Food Pantry (FOOD) 100000 (Annual Fund, Spring Appeal)'], ['1004 40000']],
        ['2002', '1002', 25_000, 'check', ['Food Pantry (FOOD) 15010 (Annual Fund)', 'General Operating 9990 (Annual Fund)'], ['1003 25000']],
        ['2007', '1001', 10_000, 'card', ['General Operating 10000 (Website)'], []],
        ['2008', '1004', 5_000, 'other', ['General Operating 5000 (Annual Fund, Website (Annual Fund))'], []],
        ['2012', '1002', 125_000, 'in_kind', ['Food Pantry (FOOD) 125000'], []],
        ['2013', '1003', 7_550, 'cash', ['General Fund 7550'], []],
    ])
        ->and(Gift::query()->where('amount_cents', 7_550)->sole()->fair_market_value_cents)->toBe(2_500)
        ->and(Gift::query()->where('amount_cents', 125_000)->sole()->fair_market_value_cents)->toBe(0);
});

it('keeps a couple in one household, with the gifts on the first of them', function () {
    migrateFromDonorPerfect();

    $people = Constituent::query()->with('primaryEmail')->get()->mapWithKeys(fn (Constituent $constituent): array => [donorPerfectId($constituent) => $constituent]);

    expect($people['1001']->household_id)->toBe($people['1001-2']->household_id)
        ->and([$people['1001']->household_role, $people['1001-2']->household_role])->toBe([HouseholdRole::Primary, HouseholdRole::Spouse])
        ->and([$people['1001']->first_name, $people['1001-2']->first_name])->toBe(['Marcus', 'Elena'])
        ->and($people['1001']->gifts()->count())->toBe(2)
        ->and($people['1001-2']->gifts()->count())->toBe(0)
        ->and($people['1001-2']->primaryEmail)->toBeNull()
        ->and($people['1002']->organization_name)->toBe('Riverbend Community Foundation')
        ->and([$people['1003']->do_not_mail, $people['1003']->is_deceased, $people['1004']->do_not_mail, $people['1005']->do_not_email])->toBe([true, true, false, true]);
});

it('logs each contact and narrative with who recorded it', function () {
    migrateFromDonorPerfect();

    expect(Interaction::query()->with('constituent')->orderBy('id')->get()->map(fn (Interaction $note): array => [donorPerfectId($note->constituent), $note->type->value, $note->subject])->all())->toBe([
        ['1001', 'call', 'Phone Call'],
        ['1002', 'meeting', 'Meeting'],
        ['1001', 'note', 'Narrative from DonorPerfect'],
    ])
        ->and(Interaction::query()->where('body', 'like', 'Recorded in DonorPerfect by JLEE.%')->count())->toBe(1);
});

it('does not record a gift again when it is adjusted between two migrations', function () {
    migrateFromDonorPerfect();
    $before = [Gift::query()->count(), (int) Gift::query()->sum('amount_cents')];

    // Gift 2001 becomes $900.00, as DonorPerfect records an adjustment.
    $lines = $this->donorperfect->records('dpgift');
    $this->donorperfect->replace('dpgift', [
        [...$lines[0], 'record_type' => 'A'],
        ...array_slice($lines, 1),
        [...$lines[0], 'gift_id' => '2101', 'amount' => '900', 'alink' => '2001'],
        [...$lines[0], 'gift_id' => '2102', 'record_type' => 'H', 'amount' => '-100', 'glink' => '2001'],
    ]);
    $again = migrateFromDonorPerfect();

    expect($again->status)->toBe(ImportMigrationStatus::Finished)
        ->and($again->runs->sum('created_count'))->toBe(0)
        ->and([Gift::query()->count(), (int) Gift::query()->sum('amount_cents')])->toBe($before);
});

it('creates nothing when the migration is run again, over the API after files', function () {
    $counts = fn (): array => [Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()];

    DonorPerfectRecords::export(DonorPerfectRecords::folder());
    migrateFromDonorPerfect();
    $before = $counts();

    config(['donoros-donorperfect.export_path' => null]);
    $again = migrateFromDonorPerfect();

    expect($again->status)->toBe(ImportMigrationStatus::Finished)
        ->and($counts())->toBe($before)
        ->and($again->runs->sum('created_count'))->toBe(0)
        ->and($this->donorperfect->sent)->not->toBe([]);
});
