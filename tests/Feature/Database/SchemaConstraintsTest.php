<?php

declare(strict_types=1);

use App\Enums\GiftEntryType;
use App\Enums\HouseholdRole;
use App\Enums\ImportMigrationStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\CustomFieldDefinition;
use App\Models\EmailAddress;
use App\Models\ExternalReference;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftDesignation;
use App\Models\GiftTribute;
use App\Models\Household;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\Interaction;
use App\Models\PhoneNumber;
use App\Models\Receipt;
use App\Models\RecurringPlan;
use App\Models\SoftCredit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('allows only one of something that must be unique', function (Closure $first) {
    $second = $first();

    expectDatabaseToRefuse($second, exception: UniqueConstraintViolationException::class);
})->with([
    'a primary member in a household' => [function () {
        $household = Constituent::factory()->create()->household;

        return fn () => Constituent::factory()->inHousehold($household, HouseholdRole::Primary)->create();
    }],
    'a primary email address for a constituent' => [function () {
        $email = EmailAddress::factory()->primary()->create();

        return fn () => EmailAddress::factory()->primary()->create(['constituent_id' => $email->constituent_id]);
    }],
    'an email address listed twice for a constituent' => [function () {
        $email = EmailAddress::factory()->create(['email' => 'elena@example.org']);

        return fn () => EmailAddress::factory()->create(['constituent_id' => $email->constituent_id, 'email' => 'elena@example.org']);
    }],
    'a match key listed twice for a constituent' => [function () {
        $key = ['constituent_id' => Constituent::factory()->create()->id, 'kind' => 'email', 'key' => 'elena@example.org'];
        DB::table('constituent_match_keys')->insert($key);

        return fn () => DB::table('constituent_match_keys')->insert($key);
    }],
    'a pair of constituents set aside twice' => [function () {
        $pair = ['constituent_id' => Constituent::factory()->create()->id, 'other_constituent_id' => Constituent::factory()->create()->id];
        DB::table('duplicate_dismissals')->insert($pair);

        return fn () => DB::table('duplicate_dismissals')->insert($pair);
    }],
    'a primary phone number for a constituent' => [function () {
        $phone = PhoneNumber::factory()->primary()->create();

        return fn () => PhoneNumber::factory()->primary()->create(['constituent_id' => $phone->constituent_id]);
    }],
    'a primary address for a household' => [function () {
        $address = Address::factory()->primary()->create();

        return fn () => Address::factory()->primary()->create(['household_id' => $address->household_id]);
    }],
    'a primary address of a constituent\'s own' => [function () {
        $constituent = Constituent::factory()->create();
        Address::factory()->primary()->ownedBy($constituent)->create();

        return fn () => Address::factory()->primary()->ownedBy($constituent)->create();
    }],
    'a current affiliation in one role with one organization' => [function () {
        $affiliation = Affiliation::factory()->create();

        return fn () => Affiliation::factory()->create([
            'constituent_id' => $affiliation->constituent_id,
            'organization_id' => $affiliation->organization_id,
        ]);
    }],
    'an organization\'s primary contact' => [function () {
        $affiliation = Affiliation::factory()->create(['is_primary_contact' => true]);

        return fn () => Affiliation::factory()->create(['organization_id' => $affiliation->organization_id, 'is_primary_contact' => true]);
    }],
    'a connection of one type between two people, whichever comes first' => [function () {
        $connection = ConstituentConnection::factory()->create();

        return fn () => ConstituentConnection::factory()->create([
            'from_constituent_id' => $connection->to_constituent_id,
            'to_constituent_id' => $connection->from_constituent_id,
        ]);
    }],
    'a soft credit for a constituent on a gift' => [function () {
        $softCredit = SoftCredit::factory()->create();

        return fn () => SoftCredit::factory()->type(SoftCreditType::Solicitor)->create([
            'gift_id' => $softCredit->gift_id,
            'constituent_id' => $softCredit->constituent_id,
        ]);
    }],
    'a tribute on a gift' => [function () {
        $tribute = GiftTribute::factory()->create();

        return fn () => GiftTribute::factory()->create(['gift_id' => $tribute->gift_id]);
    }],
    'a replacement for a gift' => [function () {
        $original = Gift::factory()->create();
        Gift::factory()->create(['replaces_gift_id' => $original->id]);

        return fn () => Gift::factory()->create(['replaces_gift_id' => $original->id]);
    }],
    'a gift for a processor payment' => [function () {
        Gift::factory()->create(['processor' => 'stripe', 'processor_payment_id' => 'pi_example_1']);

        return fn () => Gift::factory()->create(['processor' => 'stripe', 'processor_payment_id' => 'pi_example_1']);
    }],
    'a recurring plan for a processor subscription' => [function () {
        RecurringPlan::factory()->create(['processor_subscription_id' => 'sub_example_1']);

        return fn () => RecurringPlan::factory()->create(['processor_subscription_id' => 'sub_example_1']);
    }],
    'a receipt with a given number' => [function () {
        Receipt::factory()->create(['receipt_number' => 1001]);

        return fn () => Receipt::factory()->create(['receipt_number' => 1001]);
    }],
    'a fund with a given name' => [function () {
        Fund::factory()->create(['name' => 'General Fund']);

        return fn () => Fund::factory()->create(['name' => 'General Fund']);
    }],
    'a custom field with a given key on one kind of record' => [function () {
        CustomFieldDefinition::factory()->create(['key' => 'shirt_size']);

        return fn () => CustomFieldDefinition::factory()->create(['key' => 'shirt_size']);
    }],
    'a record for an identifier from one source' => [function () {
        ExternalReference::factory()->create(['external_id' => 'A-1042']);

        return fn () => ExternalReference::factory()->create(['external_id' => 'A-1042']);
    }],
]);

it('refuses an import of a kind, at a stage, or with a choice that is not one', function (string $table, string $column, string $value) {
    $run = ImportRun::factory()->create();
    ImportRunRow::factory()->create(['import_run_id' => $run->id]);
    ImportMigration::factory()->create();

    expectDatabaseToRefuse(fn () => DB::table($table)->update([$column => $value]));
})->with([
    'a kind of import' => ['import_runs', 'type', 'pledges'],
    'a stage of an import' => ['import_runs', 'status', 'paused'],
    'a stage of a migration' => ['import_migrations', 'status', 'paused'],
    'a choice about records on file' => ['import_runs', 'duplicate_policy', 'overwrite'],
    'what became of a row' => ['import_run_rows', 'status', 'merged'],
]);

it('accepts every kind and stage an import can have', function () {
    $run = ImportRun::factory()->create();

    foreach (ImportType::cases() as $type) {
        DB::table('import_runs')->where('id', $run->id)->update(['type' => $type->value]);
    }

    foreach (ImportRunStatus::cases() as $status) {
        DB::table('import_runs')->where('id', $run->id)->update(['status' => $status->value]);
    }

    // The words RFC 001 gives the two that this release brought into use.
    DB::table('import_runs')->where('id', $run->id)->update(['type' => 'notes', 'status' => 'staging']);

    expect(DB::table('import_runs')->where('id', $run->id)->value('status'))->toBe('staging');
});

it('accepts every stage a migration can have', function () {
    $migration = ImportMigration::factory()->create();

    foreach (ImportMigrationStatus::cases() as $status) {
        DB::table('import_migrations')->where('id', $migration->id)->update(['status' => $status->value]);
    }

    expect(DB::table('import_migrations')->where('id', $migration->id)->value('status'))->toBe('canceled');
});

it('keeps to one migration from a source that has not finished or been discarded', function () {
    $first = ImportMigration::factory()->create(['source' => 'northwind']);

    expectDatabaseToRefuse(fn () => ImportMigration::factory()->create(['source' => 'northwind']));

    DB::table('import_migrations')->where('id', $first->id)->update(['status' => 'failed']);
    expectDatabaseToRefuse(fn () => ImportMigration::factory()->create(['source' => 'northwind']));

    DB::table('import_migrations')->where('id', $first->id)->update(['status' => 'finished']);
    $second = ImportMigration::factory()->create(['source' => 'northwind']);

    DB::table('import_migrations')->where('id', $second->id)->update(['status' => 'canceled']);
    ImportMigration::factory()->create(['source' => 'northwind']);

    expect(DB::table('import_migrations')->where('source', 'northwind')->count())->toBe(3);
});

it('keeps a migration for as long as it has a run', function () {
    $migration = ImportMigration::factory()->create();
    $run = ImportRun::factory()->create();
    DB::table('import_runs')->where('id', $run->id)->update(['import_migration_id' => $migration->id, 'position' => 1]);

    expectDatabaseToRefuse(fn () => DB::table('import_migrations')->where('id', $migration->id)->delete());

    expect(DB::table('import_migrations')->count())->toBe(1);
});

it('keeps an import row when the fund or campaign it names is deleted', function () {
    $row = ImportRunRow::factory()->create(['fund_id' => Fund::factory(), 'campaign_id' => Campaign::factory()]);

    DB::table('funds')->delete();
    DB::table('campaigns')->delete();

    expect($row->refresh()->only(['fund_id', 'campaign_id']))->toBe(['fund_id' => null, 'campaign_id' => null]);
});

it('keeps an import row when the note it logged is deleted', function () {
    $row = ImportRunRow::factory()->create(['interaction_id' => Interaction::factory()]);

    DB::table('interactions')->delete();

    expect($row->refresh()->interaction_id)->toBeNull();
});

it('lets a corrected gift carry the processor payment of the gift it replaces', function () {
    $original = Gift::factory()->create(['processor' => 'stripe', 'processor_payment_id' => 'pi_example_1']);

    $replacement = Gift::factory()->create([
        'processor' => 'stripe',
        'processor_payment_id' => 'pi_example_1',
        'replaces_gift_id' => $original->id,
    ]);

    $this->assertModelExists($replacement);
});

it('refuses to delete a record that financial history refers to', function (Closure $record) {
    $record = $record();

    expectDatabaseToRefuse(fn () => $record->delete());

    $this->assertModelExists($record);
})->with([
    'a donor with a gift' => [fn () => Gift::factory()->create()->donor],
    'a constituent with a soft credit' => [fn () => SoftCredit::factory()->create()->constituent],
    'a fund with a designation' => [fn () => GiftDesignation::factory()->create()->fund],
    'a campaign with a designation' => [function () {
        $campaign = Campaign::factory()->create();
        GiftDesignation::factory()->create(['campaign_id' => $campaign->id]);

        return $campaign;
    }],
    'a campaign with an appeal beneath it' => [function () {
        $campaign = Campaign::factory()->create();
        Campaign::factory()->childOf($campaign)->create();

        return $campaign;
    }],
    'a household with a member' => [fn () => Constituent::factory()->create()->household],
    'a household a receipt was issued to' => [function () {
        $household = Household::factory()->create();
        Receipt::factory()->forHousehold($household)->create();

        return $household;
    }],
    'a gift with a receipt' => [function () {
        $gift = Gift::factory()->create();
        Receipt::factory()->create()->gifts()->attach($gift);

        return $gift;
    }],
    'a gift that another entry reverses' => [function () {
        $gift = Gift::factory()->create();
        Gift::factory()->create([
            'entry_type' => GiftEntryType::Reversal,
            'reverses_gift_id' => $gift->id,
            'reversal_reason' => ReversalReason::EntryError,
            'amount_cents' => -5_000,
        ]);

        return $gift;
    }],
    'a gift that another entry replaces' => [function () {
        $gift = Gift::factory()->create();
        Gift::factory()->create(['replaces_gift_id' => $gift->id]);

        return $gift;
    }],
]);

it('removes a constituent\'s contact points with the constituent', function () {
    $constituent = Constituent::factory()->create();
    EmailAddress::factory()->create(['constituent_id' => $constituent->id]);
    PhoneNumber::factory()->create(['constituent_id' => $constituent->id]);
    Address::factory()->ownedBy($constituent)->create();
    Affiliation::factory()->create(['constituent_id' => $constituent->id]);
    buildMatchKeys();

    expect($constituent->matchKeys()->count())->toBeGreaterThan(0);

    $constituent->delete();

    $this->assertDatabaseCount('constituent_match_keys', 0);
    $this->assertDatabaseCount('email_addresses', 0);
    $this->assertDatabaseCount('phone_numbers', 0);
    $this->assertDatabaseCount('addresses', 0);
    $this->assertDatabaseCount('affiliations', 0);
});

it('removes a draft gift\'s designations, soft credits, and tribute with the draft', function () {
    $draft = Gift::factory()->create();
    GiftDesignation::factory()->create(['gift_id' => $draft->id]);
    SoftCredit::factory()->create(['gift_id' => $draft->id]);
    GiftTribute::factory()->create(['gift_id' => $draft->id]);

    $draft->delete();

    $this->assertDatabaseCount('gift_designations', 0);
    $this->assertDatabaseCount('soft_credits', 0);
    $this->assertDatabaseCount('gift_tributes', 0);
});

it('keeps a tribute when its honoree\'s record is deleted', function () {
    $honoree = Constituent::factory()->create();
    $tribute = GiftTribute::factory()->create(['honoree_name' => 'Rosa Morales', 'honoree_constituent_id' => $honoree->id]);

    $honoree->delete();

    $this->assertDatabaseHas('gift_tributes', ['id' => $tribute->id, 'honoree_name' => 'Rosa Morales', 'honoree_constituent_id' => null]);
});
