<?php

declare(strict_types=1);

use App\Actions\Imports\Migrations\ConfirmImportMigrationAction;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Enums\AffiliationRole;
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
use DonorOS\Salesforce\SalesforceSource;
use DonorOS\Salesforce\Testing\FakeSalesforce;
use DonorOS\Salesforce\Testing\SalesforceRecords;

/*
 * A migration from Salesforce, from the first request to the last note:
 * read through the source, checked and imported by DonorOS through the
 * actions the workspace calls.
 */

/**
 * Read and check every kind Salesforce holds, then import it.
 */
function migrateFromSalesforce(): ImportMigration
{
    $migration = app(StartImportMigrationAction::class)
        ->handle(SalesforceSource::KEY, ImportType::cases(), startedBy: User::factory()->create())
        ->refresh();

    expect($migration->status)->toBe(ImportMigrationStatus::Ready);

    return app(ConfirmImportMigrationAction::class)->handle($migration)->refresh();
}

/**
 * A record's ID in Salesforce as DonorOS keeps it, as its object's three
 * characters and its place among the sample records.
 */
function salesforceId(Constituent|Gift|Fund|Campaign $record): string
{
    return SalesforceRecords::short((string) $record->externalReferences()->where('source', 'legacy_import:salesforce')->value('external_id'));
}

beforeEach(function () {
    defaultFund('General Operating Fund');
    $this->salesforce = SalesforceRecords::install();
});

it('brings over what Salesforce holds, and says what it left out', function () {
    $migration = migrateFromSalesforce();

    expect(ImportRunRow::query()->where('status', 'issue')->pluck('message')->all())->toBe([])
        ->and($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and($migration->runs->map(fn (ImportRun $run): array => [$run->type->value, $run->created_count, $run->leftOut()])->all())->toBe([
            ['funds', 3, []],
            ['campaigns', 4, []],
            ['constituents', 7, ['addresses marked as undeliverable' => 1, 'email addresses that bounced' => 1]],
            // Fourteen rows made nine gifts: each part of a split gift says it made it.
            ['gifts', 14, [
                'contact roles that give no soft credit' => 1,
                'donations and payments with no amount' => 1,
                'payments not paid, or written off' => 1,
                'pledges, prospects, and lost donations with nothing paid' => 2,
                'soft credits beyond the first on a donation' => 1,
                'won donations with no payment marked as paid' => 1,
            ]],
            ['notes', 3, ['events not yet past' => 1, 'mass emails' => 1, 'private events' => 1, 'tasks and events about no contact' => 1, 'tasks and events with no text' => 1, 'tasks not completed' => 1]],
        ]);
});

it('keeps each person apart, in the household they share', function () {
    migrateFromSalesforce();

    $all = Constituent::query()->with(['primaryEmail', 'household'])->orderBy('id')->get()->mapWithKeys(fn (Constituent $constituent): array => [salesforceId($constituent) => $constituent]);
    [$marian, $theo, $june, $dana, $priya, $larkfield] = [$all['003-1'], $all['003-2'], $all['003-3'], $all['003-4'], $all['003-5'], $all['001-3']];

    expect($all->keys()->all())->toBe(['001-3', '001-5', '003-1', '003-2', '003-3', '003-4', '003-5'])
        ->and($marian->household_id)->toBe($theo->household_id)
        ->and(collect([$marian, $june, $dana, $priya])->pluck('household_id')->filter()->unique())->toHaveCount(4)
        ->and($larkfield->household_id)->toBeNull()
        ->and($larkfield->affiliates()->sole()->only(['constituent_id', 'role']))->toBe(['constituent_id' => $dana->id, 'role' => AffiliationRole::Contact])
        ->and($theo->affiliations()->sole()->organization_id)->toBe($all['001-5']->id)
        ->and($marian->affiliations()->count() + $priya->affiliations()->count())->toBe(0)
        ->and($larkfield->organization_name)->toBe('Larkfield Community Foundation')
        ->and([$marian->primaryEmail?->email, $theo->primaryEmail?->email])->toBe(['marian.vale@example.org', 'theo.vale@example.org'])
        ->and([$marian->do_not_call, $theo->do_not_email, $june->is_deceased, $priya->do_not_email, $priya->do_not_call])->toBe([true, true, true, true, true])
        ->and([$marian->do_not_email, $theo->do_not_call, $june->do_not_email])->toBe([false, false, false]);
});

it('keeps a campaign within the campaign it is part of, though it was made first', function () {
    migrateFromSalesforce();

    expect(Campaign::query()->with('parent')->orderBy('name')->get()->mapWithKeys(fn (Campaign $campaign): array => [$campaign->name => $campaign->parent?->name])->all())->toBe([
        'Annual Fund 2025' => null,
        'Lapsed Donors' => 'Spring Mailing',
        'Spring Mailing' => 'Annual Fund 2025',
        'Year-End 2024' => null,
    ]);
});

it('records the money received and refunded to the cent, with its funds and soft credits', function () {
    migrateFromSalesforce();

    $gifts = Gift::query()->with(['donor', 'designations.fund', 'designations.campaign', 'softCredits.constituent'])->orderBy('id')->get()->map(fn (Gift $gift): array => [
        salesforceId($gift),
        salesforceId($gift->donor),
        $gift->amount_cents,
        $gift->payment_method->value,
        $gift->designations->map(fn (GiftDesignation $designation): string => "{$designation->fund->name} {$designation->amount_cents}".($designation->campaign === null ? '' : " ({$designation->campaign->name})"))->all(),
        $gift->softCredits->map(fn (SoftCredit $credit): string => salesforceId($credit->constituent)." {$credit->amount_cents}")->all(),
    ])->all();

    expect($gifts)->toBe([
        ['a01-1', '003-1', 10_001, 'check', ['Building Renovation 5001 (Spring Mailing)', 'Food Pantry 2500 (Spring Mailing)', 'General Operating Fund 2500 (Spring Mailing)'], ['003-2 10001']],
        ['a01-2', '003-2', 33_333, 'ach', ['Food Pantry 13333', 'Building Renovation 20000'], ['003-5 3333']],
        ['a01-3', '003-2', 33_333, 'ach', ['Food Pantry 13333', 'Building Renovation 20000'], ['003-5 3333']],
        ['a01-4', '003-2', 33_334, 'ach', ['Food Pantry 13334', 'Building Renovation 20000'], ['003-5 3334']],
        ['a01-7', '001-3', 500_000, 'ach', ['Food Pantry 500000 (Annual Fund 2025)'], ['003-4 500000']],
        ['a01-8', '003-3', 7_550, 'cash', ['General Operating Fund 7550 (Year-End 2024)'], []],
        ['a01-9', '003-3', -2_550, 'cash', ['General Operating Fund -2550 (Year-End 2024)'], []],
        ['006-7', '001-5', 125_000, 'in_kind', ['General Operating Fund 125000'], []],
        ['a01-10', '003-5', 2_500, 'card', ['General Operating Fund 2500'], []],
    ])
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(742_501)
        ->and(Gift::query()->where('payment_method', 'in_kind')->sole()->asset_description)->toBe('Ten sets of steel shelves & bolts')
        // What an in-kind gift was worth is not what its donor received.
        ->and(Gift::query()->where('payment_method', 'in_kind')->sole()->fair_market_value_cents)->toBe(0);
});

it('logs each completed task and past event with who wrote it in Salesforce', function () {
    migrateFromSalesforce();

    expect(Interaction::query()->with('constituent')->orderBy('id')->get()->map(fn (Interaction $note): array => [salesforceId($note->constituent), $note->type->value, $note->subject, $note->body])->all())->toBe([
        ['003-1', 'call', 'Thank-you call', "Written in Salesforce by Avery Lindqvist.\n\nMarian asked about the spring renovation."],
        ['003-2', 'email', 'Email: Pledge', "Written in Salesforce by Avery Lindqvist.\n\nTheo will give monthly."],
        ['003-4', 'meeting', 'Pantry tour', "Written in Salesforce by Avery Lindqvist.\n\nWalked Dana through the new cold store."],
    ]);
});

it('sets aside, with the reason, a gift or refund it cannot be certain of, and brings over the rest', function () {
    $household = ['AccountId' => SalesforceRecords::id('001', 1), 'npsp__Primary_Contact__c' => SalesforceRecords::id('003', 1), 'CloseDate' => '2025-09-01', 'IsWon' => true, 'CurrencyIsoCode' => 'USD'];
    $this->salesforce->withFields('Opportunity', 'CurrencyIsoCode')
        ->change('Account', SalesforceRecords::id('001', 1), ['npe01__One2OneContact__c' => null])
        ->with('Opportunity', [
            // No one is named as its donor.
            ['Id' => SalesforceRecords::id('006', 20), ...$household, 'npsp__Primary_Contact__c' => null, 'Amount' => FakeSalesforce::number('10.0')],
            // Another currency.
            ['Id' => SalesforceRecords::id('006', 21), ...$household, 'Amount' => FakeSalesforce::number('11.0'), 'CurrencyIsoCode' => 'CAD'],
            // Less than a cent.
            ['Id' => SalesforceRecords::id('006', 22), ...$household, 'Amount' => FakeSalesforce::number('12.005')],
            // A refund that names no payment.
            ['Id' => SalesforceRecords::id('006', 23), ...$household, 'Amount' => FakeSalesforce::number('13.0')],
        ])
        ->with('npe01__OppPayment__c', [SalesforceRecords::payment(20, 23, '13.0', '2025-09-01'), SalesforceRecords::payment(21, 23, '-13.0', '2025-09-02')]);

    $migration = migrateFromSalesforce();
    $issues = ImportRunRow::query()->where('status', 'issue')->orderBy('id')->get();

    expect($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and($issues->map(fn (ImportRunRow $row): string => SalesforceRecords::short((string) $row->message))->all())->toBe([
            'The donor, "001-1", is not among the constituents of this migration, and is not on file.',
            'This gift is in CAD, and DonorOS records your gifts in USD. An import converts no amount, so the row is left out.',
            '"12.005" is not an amount.',
            'A negative amount is a refund, and this row does not say which gift it refunds. Give that gift\'s legacy ID in a column matched to "Refund of: the gift\'s legacy ID".',
        ])
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(742_501 + 1_300);
});

it('creates nothing when the migration is run again', function () {
    migrateFromSalesforce();
    $before = [Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()];

    $again = migrateFromSalesforce();

    expect($again->status)->toBe(ImportMigrationStatus::Finished)
        ->and([Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()])->toBe($before)
        ->and($again->runs->sum('created_count'))->toBe(0);
});

it('records only the new money when a donation is paid further between two migrations', function () {
    migrateFromSalesforce();
    $before = [Gift::query()->count(), (int) Gift::query()->sum('amount_cents')];

    // A donation that was one payment of the whole becomes a larger one, paid in two.
    $this->salesforce->with('npe01__OppPayment__c', [SalesforceRecords::payment(90, 1, '20.0', '2025-08-01')]);
    migrateFromSalesforce();

    expect([Gift::query()->count(), (int) Gift::query()->sum('amount_cents')])->toBe([$before[0] + 1, $before[1] + 2_000]);
});
