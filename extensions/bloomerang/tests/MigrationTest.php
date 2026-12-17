<?php

declare(strict_types=1);

use App\Actions\Imports\Migrations\ConfirmImportMigrationAction;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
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
use DonorOS\Bloomerang\BloomerangSource;
use DonorOS\Bloomerang\Testing\BloomerangRecords;

/*
 * A migration from Bloomerang, from the first request to the last note:
 * read through the source, checked and imported by DonorOS through the
 * actions the workspace calls.
 */

/**
 * Read and check every kind Bloomerang holds, then import it.
 */
function migrateFromBloomerang(): ImportMigration
{
    $migration = app(StartImportMigrationAction::class)
        ->handle(BloomerangSource::KEY, ImportType::cases(), startedBy: User::factory()->create())
        ->refresh();

    expect($migration->status)->toBe(ImportMigrationStatus::Ready);

    return app(ConfirmImportMigrationAction::class)->handle($migration)->refresh();
}

/**
 * A record's ID in Bloomerang, as DonorOS keeps it.
 */
function bloomerangId(Constituent|Gift|Fund|Campaign $record): ?string
{
    return $record->externalReferences()->where('source', 'legacy_import:bloomerang')->value('external_id');
}

beforeEach(function () {
    defaultFund('General Operating Fund');
    $this->bloomerang = BloomerangRecords::install();
});

it('brings over what Bloomerang holds, and says what it left out', function () {
    $migration = migrateFromBloomerang();

    expect($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and($migration->runs->map(fn (ImportRun $run): array => [$run->type->value, $run->created_count, $run->leftOut()])->all())->toBe([
            ['funds', 3, []],
            ['campaigns', 2, []],
            ['constituents', 5, []],
            // Eight rows made seven gifts: the two parts of a split gift each say they made it.
            ['gifts', 8, ['pledges and recurring gift schedules' => 2, 'soft credits beyond the first on a designation' => 1, "soft credits to the gift's own donor" => 1]],
            ['notes', 3, ['mass emails' => 1, 'notes with no text' => 1]],
        ])
        ->and(ImportRunRow::query()->where('status', 'issue')->pluck('message')->all())->toBe([]);
});

it('keeps a household together, with each person\'s preferences', function () {
    migrateFromBloomerang();

    $people = Constituent::query()->with(['primaryEmail', 'household'])->orderBy('id')->get()->mapWithKeys(fn (Constituent $constituent): array => [bloomerangId($constituent) => $constituent]);
    [$marcus, $elena, $riverbend, $june, $priya] = [$people['1001'], $people['1002'], $people['1003'], $people['1004'], $people['1005']];

    expect($marcus->household_id)->toBe($elena->household_id)
        ->and($priya->household_id)->not->toBe($marcus->household_id)
        ->and($riverbend->household_id)->toBeNull()
        ->and($riverbend->organization_name)->toBe('Riverbend Community Foundation')
        ->and($marcus->primaryEmail?->email)->toBe('mcastellano@work.example')
        ->and([$marcus->do_not_call, $elena->do_not_email, $june->do_not_mail, $june->is_deceased])->toBe([true, true, true, true])
        ->and([$marcus->do_not_email, $elena->do_not_call])->toBe([false, false]);
});

it('records each gift and refund to the cent, with its soft credits', function () {
    migrateFromBloomerang();

    $gifts = Gift::query()->with(['donor', 'designations.fund', 'designations.campaign', 'softCredits.constituent'])->orderBy('id')->get()->map(fn (Gift $gift): array => [
        bloomerangId($gift),
        bloomerangId($gift->donor),
        $gift->amount_cents,
        $gift->payment_method->value,
        $gift->designations->map(fn (GiftDesignation $designation): string => "{$designation->fund->name} {$designation->amount_cents}".($designation->campaign === null ? '' : " ({$designation->campaign->name})"))->all(),
        $gift->softCredits->map(fn (SoftCredit $credit): string => bloomerangId($credit->constituent)." {$credit->amount_cents}")->all(),
    ])->all();

    expect($gifts)->toBe([
        ['3001', '1001', 100_000, 'check', ['Building Renovation 100000 (Spring Appeal 2025)'], ['1002 100000']],
        ['3002', '1001', 25_000, 'card', ['Building Renovation 15010 (Year-End 2024)', 'Food Pantry 9990 (Year-End 2024)'], ['1005 5000']],
        ['3003', '1002', 7_550, 'cash', ['Food Pantry 7550'], []],
        ['R-8001', '1002', -7_550, 'cash', ['Food Pantry -7550'], []],
        ['3004', '1003', 500_000, 'ach', ['Food Pantry 500000'], []],
        ['3005', '1003', 125_000, 'in_kind', ['Building Renovation 125000'], []],
        ['3007', '1005', 2_500, 'other', ['Building Renovation 2500'], []],
    ])
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(752_500)
        ->and(Gift::query()->where('amount_cents', 7_550)->sole()->fair_market_value_cents)->toBe(2_500)
        ->and(Gift::query()->where('amount_cents', 125_000)->where('payment_method', 'in_kind')->sole()->asset_description)->toBe('Ten cases of canned goods');
});

it('logs each note and interaction with who wrote it in Bloomerang', function () {
    migrateFromBloomerang();

    expect(Interaction::query()->with('constituent')->orderBy('id')->get()->map(fn (Interaction $note): array => [bloomerangId($note->constituent), $note->type->value, $note->subject])->all())->toBe([
        ['1001', 'note', null],
        ['1003', 'meeting', 'Pantry tour'],
        ['1002', 'note', 'Text message'],
    ])
        ->and(Interaction::query()->where('body', 'like', '%newsletter%')->exists())->toBeFalse();
});

it('creates nothing when the migration is run again', function () {
    migrateFromBloomerang();
    $before = [Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()];

    $again = migrateFromBloomerang();

    expect($again->status)->toBe(ImportMigrationStatus::Finished)
        ->and([Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()])->toBe($before)
        ->and($again->runs->sum('created_count'))->toBe(0);
});
