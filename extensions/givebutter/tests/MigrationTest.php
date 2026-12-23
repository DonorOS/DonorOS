<?php

declare(strict_types=1);

use App\Actions\Imports\Migrations\AdvanceImportMigrationAction;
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
use DonorOS\Givebutter\GivebutterSource;
use DonorOS\Givebutter\Testing\FakeGivebutter;
use DonorOS\Givebutter\Testing\GivebutterRecords;

/*
 * A migration from Givebutter, from the first request to the last note:
 * read through the source, checked and imported by DonorOS through the
 * actions the workspace calls.
 */

/**
 * Read and check every kind Givebutter holds, then import it.
 */
function migrateFromGivebutter(): ImportMigration
{
    $migration = app(StartImportMigrationAction::class)
        ->handle(GivebutterSource::KEY, ImportType::cases(), startedBy: User::factory()->create())
        ->refresh();

    expect($migration->status)->toBe(ImportMigrationStatus::Ready);

    return app(ConfirmImportMigrationAction::class)->handle($migration)->refresh();
}

/**
 * A record's ID in Givebutter, as DonorOS keeps it.
 */
function givebutterId(Constituent|Gift|Fund|Campaign $record): ?string
{
    return $record->externalReferences()->where('source', 'legacy_import:givebutter')->value('external_id');
}

beforeEach(function () {
    defaultFund('General Operating Fund');
    $this->givebutter = GivebutterRecords::install();
});

it('brings over what Givebutter holds, and says what it left out', function () {
    $migration = migrateFromGivebutter();

    expect($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and($migration->runs->map(fn (ImportRun $run): array => [$run->type->value, $run->created_count, $run->leftOut()])->all())->toEqual([
            ['funds', 2, ['funds with no ID, which no transaction can name' => 1]],
            ['campaigns', 2, []],
            ['constituents', 4, [
                'email addresses and phone numbers that are not valid' => 1,
                'addresses with no street' => 1,
                'contacts with no name' => 1,
            ]],
            // Eight gifts and a refund.
            ['gifts', 9, [
                'fees donors covered, not added to the gift\'s amount' => 1,
                'purchases made with a donation, left out of the gift' => 1,
                'transactions that are only purchases, such as tickets' => 1,
                'transactions for nothing, such as free tickets' => 1,
                'credits to a fundraiser, whom Givebutter does not name as a contact' => 1,
                'failed payments' => 1,
                'canceled payments' => 1,
                'payments not yet received' => 1,
            ]],
            ['notes', 4, [
                'mass emails, texts, and mailings' => 1,
                'soft credits, which Givebutter does not tie to a gift' => 1,
                'entries of Givebutter\'s own log, such as a gift received or a tag added' => 1,
                'notes with no text' => 1,
            ]],
        ]);
});

it('sets a gift aside with the reason when Givebutter names no donor who can be kept', function () {
    migrateFromGivebutter();

    $aside = ImportRunRow::query()->where('status', 'issue')->orderBy('id')->pluck('message', 'source_id')->all();

    expect(array_keys($aside))->toBe(['tGuest1', 'tNameless1'])
        ->and($aside['tGuest1'])->toBe('This row does not say who gave: it has no legacy ID and no email address.')
        ->and(Constituent::query()->where('last_name', 'Marlowe')->exists())->toBeFalse();
});

it('keeps a household together, with each person\'s preferences', function () {
    migrateFromGivebutter();

    $people = Constituent::query()->with(['primaryEmail', 'household'])->orderBy('id')->get()->mapWithKeys(fn (Constituent $constituent): array => [givebutterId($constituent) => $constituent]);
    [$nora, $tomas, $june, $bakery] = [$people['1501'], $people['1502'], $people['1503'], $people['1504']];

    expect($nora->household_id)->toBe($tomas->household_id)
        ->and($june->household_id)->not->toBe($nora->household_id)
        ->and($bakery->household_id)->toBeNull()
        ->and($bakery->organization_name)->toBe('Quillfeather Bakery')
        ->and($nora->primaryEmail?->email)->toBe('nora.vale@example.org')
        ->and([$nora->do_not_mail, $tomas->do_not_mail])->toBe([false, true])
        // Not subscribed to email is not a request for none.
        ->and([$nora->do_not_email, $tomas->do_not_email])->toBe([false, false]);
});

it('records each gift and refund to the cent, and nothing beyond what was given', function () {
    migrateFromGivebutter();

    $gifts = Gift::query()->with(['donor', 'designations.fund', 'designations.campaign'])->orderBy('id')->get()->map(fn (Gift $gift): array => [
        givebutterId($gift),
        givebutterId($gift->donor),
        $gift->amount_cents,
        $gift->fair_market_value_cents,
        $gift->tax_deductible_cents,
        $gift->payment_method->value,
        $gift->designations->map(fn (GiftDesignation $designation): string => "{$designation->fund->name} {$designation->amount_cents}".($designation->campaign === null ? '' : " ({$designation->campaign->name})"))->all(),
    ])->all();

    expect($gifts)->toBe([
        ['tNora1', '1501', 10_000, 0, 10_000, 'card', ['Food Pantry 10000 (Year-End 2024)']],
        ['tTomas1', '1502', 25_050, 0, 25_050, 'check', ['Building Renovation 25050']],
        ['tNora2', '1501', 7_500, 0, 7_500, 'card', ['Food Pantry 7500']],
        ['R-tNora2', '1501', -7_500, 0, -7_500, 'card', ['Food Pantry -7500']],
        ['tJune1', '1503', 15_000, 4_000, 11_000, 'card', ['Food Pantry 15000 (Harvest Gala 2025)']],
        ['tJune2', '1503', 2_500, 0, 2_500, 'card', ['General Operating Fund 2500 (Harvest Gala 2025)']],
        ['tBakery1', '1504', 125_000, 0, 125_000, 'in_kind', ['Food Pantry 125000']],
        ['tBakery2', '1504', 500_000, 0, 500_000, 'ach', ['Building Renovation 500000']],
        ['tTomas4', '1502', 4_000, 0, 4_000, 'card', ['General Operating Fund 4000 (Harvest Gala 2025)']],
    ])
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(681_550)
        ->and(Gift::query()->where('payment_method', 'in_kind')->sole()->asset_description)->toBe('Given in kind: Ten trays of bread.')
        // The API ties no soft credit to its gift, so none is recorded.
        ->and(SoftCredit::query()->count())->toBe(0);
});

it('logs each note and activity with who wrote it in Givebutter', function () {
    migrateFromGivebutter();

    expect(Interaction::query()->with('constituent')->orderBy('id')->get()->map(fn (Interaction $note): array => [givebutterId($note->constituent), $note->type->value, $note->subject])->all())->toBe([
        ['1501', 'note', 'Note on the contact in Givebutter'],
        ['1501', 'note', 'Pantry tour'],
        ['1502', 'note', 'Text message'],
        ['1504', 'call', null],
    ])
        ->and(Interaction::query()->where('body', 'like', '%newsletter%')->exists())->toBeFalse();
});

it('creates nothing when the migration is run again', function () {
    migrateFromGivebutter();
    $count = fn (): array => [Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()];
    $before = $count();

    $again = migrateFromGivebutter();

    expect($again->status)->toBe(ImportMigrationStatus::Finished)
        ->and($count())->toBe($before)
        ->and($again->runs->sum('created_count'))->toBe(0);
});

it('lets go of what it read when a transaction is deleted while it is read, and brings each over once when carried on', function () {
    config(['donoros-givebutter.page_size' => 4]);
    $this->givebutter->whileRead = function (FakeGivebutter $givebutter, string $list, int $page): void {
        if ($list === 'transactions' && $page === 2) {
            $givebutter->whileRead = null;
            $givebutter->delete('transactions', 'tNora1');
        }
    };

    $migration = app(StartImportMigrationAction::class)
        ->handle(GivebutterSource::KEY, ImportType::cases(), startedBy: User::factory()->create())
        ->refresh();
    $gifts = $migration->runs->firstOrFail(fn (ImportRun $run): bool => $run->type === ImportType::Gifts);

    expect($migration->status)->not->toBe(ImportMigrationStatus::Ready)
        ->and($gifts->hasStopped())->toBeTrue()
        ->and($gifts->rows()->count())->toBe(0);

    $migration = app(AdvanceImportMigrationAction::class)->resume($migration)->refresh();
    expect($migration->status)->toBe(ImportMigrationStatus::Ready);
    app(ConfirmImportMigrationAction::class)->handle($migration);

    // Every gift but the one that was deleted.
    expect(Gift::query()->count())->toBe(8)
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(671_550);
});
