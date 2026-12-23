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
use DonorOS\NeonCrm\NeonCrmSource;
use DonorOS\NeonCrm\Testing\NeonCrmRecords;

/*
 * A migration from Neon CRM, from the first request to the last note: read
 * through the source, checked and imported by DonorOS through the actions
 * the workspace calls.
 */

/**
 * Read and check every kind Neon CRM holds, then import it.
 */
function migrateFromNeonCrm(bool $markAcknowledged = true): ImportMigration
{
    $migration = app(StartImportMigrationAction::class)
        ->handle(NeonCrmSource::KEY, ImportType::cases(), $markAcknowledged, User::factory()->create())
        ->refresh();

    expect($migration->status)->toBe(ImportMigrationStatus::Ready);

    return app(ConfirmImportMigrationAction::class)->handle($migration)->refresh();
}

/**
 * A record's ID in Neon CRM, as DonorOS keeps it.
 */
function neonCrmId(Constituent|Gift|Fund|Campaign $record): ?string
{
    return $record->externalReferences()->where('source', 'legacy_import:neon_crm')->value('external_id');
}

beforeEach(function () {
    defaultFund('General Operating Fund');
    $this->neon = NeonCrmRecords::install();
});

it('brings over what Neon CRM holds, and says what it left out and set aside', function () {
    $migration = migrateFromNeonCrm();

    expect($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and($migration->runs->map(fn (ImportRun $run): array => [$run->type->value, $run->created_count, array_sum($run->leftOut())])->all())->toBe([
            ['funds', 3, 0],
            ['campaigns', 3, 0],
            ['constituents', 5, 3],
            ['gifts', 7, 9],
            ['notes', 3, 2],
        ])
        // Neon CRM does not say how much of a payment was refunded, so a person records what was kept.
        ->and(ImportRunRow::query()->where('status', 'issue')->pluck('message')->all())->toBe(['"80.0, partly refunded" is not an amount.']);
});

it('keeps a household together, a person linked to a company a person, and each one\'s preferences', function () {
    migrateFromNeonCrm();

    $people = Constituent::query()->with(['primaryEmail', 'household'])->orderBy('id')->get()->mapWithKeys(fn (Constituent $constituent): array => [neonCrmId($constituent) => $constituent]);
    [$june, $marcus, $elena, $larkspur, $priya] = [$people['998'], $people['1001'], $people['1002'], $people['1003'], $people['1005']];

    expect($people)->toHaveCount(5)
        ->and($marcus->household_id)->not->toBeNull()->toBe($elena->household_id)
        ->and($priya->household_id)->not->toBe($marcus->household_id)
        ->and($marcus->organization_name)->toBeNull()
        ->and($larkspur->household_id)->toBeNull()
        ->and($larkspur->organization_name)->toBe('Larkspur Community Foundation')
        ->and($marcus->primaryEmail?->email)->toBe('marcus.vale@example.org')
        ->and([$june->is_deceased, $june->do_not_mail, $marcus->do_not_call, $priya->do_not_email])->toBe([true, true, true, true])
        ->and([$june->do_not_email, $marcus->do_not_mail, $elena->do_not_email])->toBe([false, false, false]);
});

it('records each payment received to the cent, with its soft credit', function () {
    migrateFromNeonCrm();

    $gifts = Gift::query()->with(['donor', 'designations.fund', 'designations.campaign', 'softCredits.constituent'])->orderBy('id')->get()->map(fn (Gift $gift): array => [
        neonCrmId($gift),
        neonCrmId($gift->donor),
        $gift->amount_cents,
        $gift->payment_method->value,
        $gift->gift_date->toDateString(),
        $gift->designations->map(fn (GiftDesignation $designation): string => "{$designation->fund->name} {$designation->amount_cents}".($designation->campaign === null ? '' : " ({$designation->campaign->name})"))->all(),
        $gift->softCredits->map(fn (SoftCredit $credit): string => neonCrmId($credit->constituent)." {$credit->amount_cents}")->all(),
    ])->all();

    expect($gifts)->toBe([
        ['3006', '998', 500_000, 'ach', '2023-09-30', ['Food Pantry 500000'], []],
        ['3002', '1001', 25_010, 'card', '2024-12-20', ['Food Pantry 25010 (Year-End 2024)'], []],
        ['3001', '1001', 100_000, 'check', '2025-05-02', ['Building Renovation 100000 (Spring Appeal 2025)'], ['1002 100000']],
        ['3004', '1002', 6_000, 'cash', '2025-06-10', ['Food Pantry 6000'], []],
        ['3004-9005', '1002', 4_000, 'cash', '2025-07-10', ['Food Pantry 4000'], []],
        ['3011', '1003', 100_000, 'ach', '2025-03-01', ['Building Renovation 100000 (Spring Appeal 2025)'], ['1001 100000']],
        ['3005', '1003', 125_000, 'in_kind', '2025-04-18', ['Food Pantry 125000'], []],
    ])
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(860_010)
        ->and(Gift::query()->where('amount_cents', 25_010)->sole())
        ->fair_market_value_cents->toBe(4_000)
        ->is_anonymous->toBeTrue()
        ->and(Gift::query()->where('payment_method', 'in_kind')->sole()->asset_description)->toBe('Ten cases of canned goods');
});

it('leaves whether gifts were acknowledged to the person who starts the migration, as Neon CRM does not say', function (bool $answer, int $waiting) {
    migrateFromNeonCrm(markAcknowledged: $answer);

    expect(Gift::query()->unacknowledged()->count())->toBe($waiting);
})->with([[true, 0], [false, 7]]);

it('keeps a campaign part of the one it is part of', function () {
    migrateFromNeonCrm();

    expect(Campaign::query()->where('name', 'Spring Appeal 2025')->sole()->parent?->name)->toBe('Annual Giving');
});

it('logs each completed activity with who entered it in Neon CRM', function () {
    migrateFromNeonCrm();

    expect(Interaction::query()->with('constituent')->orderBy('id')->get()->map(fn (Interaction $note): array => [neonCrmId($note->constituent), $note->type->value, $note->subject])->all())->toBe([
        ['1001', 'call', 'Thanked for the renovation gift'],
        ['1002', 'meeting', 'Kitchen tour'],
        ['1003', 'meeting', 'Kitchen tour'],
    ])
        ->and(Interaction::query()->orderBy('id')->first()?->body)->toStartWith('Written in Neon CRM by Dana Whitfield.')
        ->and(Interaction::query()->where('subject', 'like', '%tour dates%')->exists())->toBeFalse();
});

it('creates nothing when the migration is run again', function () {
    migrateFromNeonCrm();
    $counts = fn (): array => [Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()];
    $before = $counts();

    $again = migrateFromNeonCrm();

    expect($again->status)->toBe(ImportMigrationStatus::Finished)
        ->and($counts())->toBe($before)
        ->and($again->runs->sum('created_count'))->toBe(0);
});

it('adds only the payment that came since when the migration is run again', function () {
    migrateFromNeonCrm();

    // The pledge's second payment has come.
    $this->neon->replace('pledgePayments', array_map(function (array $payment): array {
        $payment['date'] = '2025-03-01T00:00:00Z';
        $payment['payment']['paymentStatus'] = 'Succeeded';

        return $payment;
    }, NeonCrmRecords::pledgePayments()));

    migrateFromNeonCrm();

    expect(Gift::query()->count())->toBe(8)
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(960_010);
});
