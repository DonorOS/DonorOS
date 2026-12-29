<?php

declare(strict_types=1);

use App\Actions\Imports\Migrations\ConfirmImportMigrationAction;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Enums\AffiliationRole;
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
use App\Models\User;
use DonorOS\Virtuous\Testing\VirtuousRecords;
use DonorOS\Virtuous\VirtuousSource;

/*
 * A migration from Virtuous, from the first request to the last gift: read
 * through the source, checked and imported by DonorOS through the actions
 * the workspace calls.
 */

/**
 * Read and check every kind Virtuous holds, then import it.
 */
function migrateFromVirtuous(): ImportMigration
{
    $migration = app(StartImportMigrationAction::class)
        ->handle(VirtuousSource::KEY, ImportType::cases(), startedBy: User::factory()->create())
        ->refresh();

    expect($migration->status)->toBe(ImportMigrationStatus::Ready);

    return app(ConfirmImportMigrationAction::class)->handle($migration)->refresh();
}

/**
 * A record's ID in Virtuous, as DonorOS keeps it.
 */
function virtuousId(Constituent|Gift|Fund|Campaign $record): ?string
{
    return $record->externalReferences()->where('source', 'legacy_import:virtuous')->value('external_id');
}

beforeEach(function () {
    defaultFund('General Operating Fund');
    $this->virtuous = VirtuousRecords::install();
});

it('brings over what Virtuous holds, and says what it left out', function () {
    $migration = migrateFromVirtuous();

    expect($migration->status)->toBe(ImportMigrationStatus::Finished)
        ->and($migration->runs->map(fn (ImportRun $run): array => [$run->type->value, $run->created_count, $run->leftOut()])->all())->toBe([
            ['funds', 3, []],
            ['campaigns', 2, []],
            ['constituents', 5, ['household contacts with no individual' => 1, 'merged contacts' => 1]],
            // Seven rows made six gifts: the two parts of a split gift each say they made it.
            ['gifts', 7, []],
            ['notes', 2, ['private notes' => 1]],
        ])
        ->and(ImportRunRow::query()->where('status', 'issue')->pluck('message')->all())->toBe([
            "A negative amount is a refund, and this row does not say which gift it refunds. Give that gift's legacy ID in a column matched to \"Refund of: the gift's legacy ID\".",
            'This gift is in EUR, and DonorOS records your gifts in USD. An import converts no amount, so the row is left out.',
        ]);
});

it('keeps a household together, and an organization\'s people apart from it', function () {
    migrateFromVirtuous();

    $people = Constituent::query()->with(['primaryEmail', 'household'])->orderBy('id')->get()->mapWithKeys(fn (Constituent $constituent): array => [virtuousId($constituent) => $constituent]);
    [$marcus, $elena, $priya, $june, $riverbend] = [$people['I-200234'], $people['I-200235'], $people['I-200300'], $people['I-200500'], $people['C-100300']];

    expect($marcus->household_id)->toBe($elena->household_id)
        ->and([$marcus->household_role, $elena->household_role])->toBe([HouseholdRole::Primary, HouseholdRole::Spouse])
        ->and($marcus->household?->formal_salutation)->toBe('Mr. Marcus Castellano and Mrs. Elena Castellano')
        ->and($priya->household_id)->not->toBe($marcus->household_id)
        ->and($riverbend->household_id)->toBeNull()
        ->and($riverbend->affiliates()->sole()->only(['constituent_id', 'role', 'is_primary_contact']))->toBe(['constituent_id' => $priya->id, 'role' => AffiliationRole::Contact, 'is_primary_contact' => false])
        ->and($riverbend->organization_name)->toBe('Riverbend Community Foundation')
        ->and($marcus->primaryEmail?->email)->toBe('mcastellano@work.example')
        ->and([$elena->do_not_email, $marcus->do_not_email])->toBe([true, false])
        ->and($june->is_deceased)->toBeTrue()
        ->and($marcus->household?->addresses()->sole()->line1)->toBe('219 Oak Hill Drive')
        ->and($priya->addresses()->count() + ($priya->household?->addresses()->count() ?? 0))->toBe(0);
});

it('records each gift to the one who gave it, to the cent', function () {
    migrateFromVirtuous();

    $gifts = Gift::query()->with(['donor', 'designations.fund', 'designations.campaign'])->orderBy('id')->get()->map(fn (Gift $gift): array => [
        virtuousId($gift),
        virtuousId($gift->donor),
        $gift->amount_cents,
        $gift->payment_method->value,
        $gift->designations->map(fn (GiftDesignation $designation): string => "{$designation->fund->name} {$designation->amount_cents}".($designation->campaign === null ? '' : " ({$designation->campaign->name})"))->all(),
    ])->all();

    expect($gifts)->toBe([
        ['500142', 'I-200234', 100_000, 'check', ['Building Renovation 100000 (Spring Appeal 2025)']],
        ['500143', 'I-200234', 25_000, 'card', ['Building Renovation 15010 (Year-End 2024)', 'Food Pantry 9990 (Year-End 2024)']],
        ['500144', 'I-200235', 7_550, 'cash', ['Food Pantry 7550']],
        // The foundation's gift is the foundation's, though it names its program officer.
        ['500150', 'C-100300', 500_000, 'ach', ['Food Pantry 500000']],
        ['500151', 'C-100300', 125_000, 'stock', ['Building Renovation 125000']],
        ['500160', 'I-200235', -7_550, 'cash', ['Food Pantry -7550']],
    ])
        // What Virtuous holds nets to what DonorOS records, but for the two rows set aside.
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(750_000)
        ->and(Gift::query()->where('amount_cents', 7_550)->sole()->tax_deductible_cents)->toBe(0)
        ->and(Gift::query()->where('amount_cents', 125_000)->sole()->asset_description)->toBe('10 shares of an index fund');
});

it('logs each note with who wrote it in Virtuous, and no private one', function () {
    migrateFromVirtuous();

    expect(Interaction::query()->with('constituent')->orderBy('id')->get()->map(fn (Interaction $note): array => [virtuousId($note->constituent), $note->type->value, $note->subject, $note->body])->all())->toBe([
        ['I-200234', 'call', null, "Written in Virtuous by Development Team.\n\nThanked Marcus for the renovation gift."],
        ['C-100300', 'meeting', 'Site Visit', "Written in Virtuous by Ana Ruiz.\n\nToured the pantry with Priya."],
    ])
        ->and(Interaction::query()->where('body', 'like', '%private matter%')->exists())->toBeFalse();
});

it('creates nothing when the migration is run again', function () {
    migrateFromVirtuous();
    $before = [Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()];

    $again = migrateFromVirtuous();

    expect($again->status)->toBe(ImportMigrationStatus::Finished)
        ->and([Fund::query()->count(), Campaign::query()->count(), Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()])->toBe($before)
        ->and($again->runs->sum('created_count'))->toBe(0);
});
