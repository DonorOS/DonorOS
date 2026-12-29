<?php

declare(strict_types=1);

use App\Actions\Imports\Migrations\ConfirmImportMigrationAction;
use App\Actions\Imports\Migrations\DiscardImportMigrationAction;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Enums\ImportMigrationStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Enums\UserRole;
use App\Exceptions\ImportSourceUnavailableException;
use App\Filament\Pages\Duplicates;
use App\Filament\Pages\Imports;
use App\Filament\Pages\ViewImport;
use App\Filament\Pages\ViewImportMigration;
use App\Jobs\ProcessImportRun;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\FakeImportSource;

/*
 * Settings → Imports → a migration: what the dry run found across every
 * kind of record, the one button that imports them in order, and what
 * became of each kind.
 */

/**
 * A fund, three people, one of whom is on file already under another
 * record, and three gifts, one from a person the source has no record of.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function recordsOnThePage(): array
{
    return [
        'funds' => [
            ['legacy_id' => 'F-1', 'name' => 'Building Fund'],
        ],
        'constituents' => [
            ['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org'],
            ['legacy_id' => 'N-2', 'first_name' => 'Grace', 'last_name' => 'Hopper'],
            ['legacy_id' => 'N-3', 'first_name' => 'Mary', 'last_name' => 'Somerville'],
        ],
        'gifts' => [
            ['legacy_gift_id' => 'G-1', 'constituent_legacy_id' => 'N-1', 'amount' => '1250.00', 'gift_date' => '2024-03-15', 'fund_legacy_id' => 'F-1'],
            ['legacy_gift_id' => 'G-2', 'constituent_legacy_id' => 'N-2', 'amount' => '0.07', 'gift_date' => '2024-04-01'],
            ['legacy_gift_id' => 'G-3', 'constituent_legacy_id' => 'N-404', 'amount' => '999.99', 'gift_date' => '2024-04-02'],
        ],
    ];
}

function migrationOnThePage(?User $by = null): ImportMigration
{
    return app(StartImportMigrationAction::class)
        ->handle(FakeImportSource::KEY, [ImportType::Funds, ImportType::Constituents, ImportType::Gifts], startedBy: $by)
        ->refresh();
}

function migrationPage(ImportMigration $migration, ?User $admin = null): Testable
{
    return Livewire::actingAs($admin ?? User::factory()->create())->test(ViewImportMigration::class, ['migration' => $migration->id]);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    defaultFund('General Operating Fund');
    $this->admin = User::factory()->create(['name' => 'Ada Admin']);
    $this->source = FakeImportSource::install(recordsOnThePage());
});

it('shows what a checked migration would do before anything is imported', function () {
    personOnFile('Ada', 'Lovelace', email: 'ada@example.org');
    buildMatchKeys();

    migrationPage(migrationOnThePage($this->admin), $this->admin)
        ->assertSee('Migration from Northwind Records')
        ->assertSee('Funds, Constituents and households, Historical gifts · Started Dec 12, 2026 10:00 am · Ada Admin')
        ->assertSeeInOrder(['To import', '6', 'Look like someone on file', '1', 'Need attention', '1'])
        ->assertSee('Ready to import')
        ->assertSee('1 constituent looks like someone on file.')
        ->assertSee('1 row needs attention and will be left out.')
        // Each kind in order, with what the check found: new, already on file, and with a problem.
        ->assertSeeInOrder(['Funds', 'Checked', '1', '1', '0', '0'])
        ->assertSeeInOrder(['Constituents and households', '1 looks like a record on file', 'Checked', '3', '3', '0', '0'])
        ->assertSeeInOrder(['Historical gifts', '$1,250.07 to import', 'Checked', '3', '2', '0', '1'])
        ->assertActionVisible('import')
        ->assertActionVisible('discard')
        ->assertActionHidden('carryOn')
        ->assertDontSeeHtml('wire:poll');

    expect(Constituent::query()->count())->toBe(1)
        ->and(Gift::query()->count())->toBe(0);
});

it('says how many constituents have more email addresses or phone numbers than are brought over', function () {
    $records = recordsOnThePage();
    $records['constituents'][0]['other_emails'] = 'ada@work.example';
    $records['constituents'][1]['phone'] = '617-555-0101';
    $records['constituents'][1]['other_phones'] = '617-555-0199';
    // Mary's only email address is brought over, so nothing of hers is left behind.
    $records['constituents'][2]['other_emails'] = 'mary@example.org';
    FakeImportSource::install($records);

    migrationPage(migrationOnThePage($this->admin), $this->admin)
        ->assertSeeInOrder(['Constituents and households', '2 with more than one email or phone'])
        ->assertSeeHtml('data-migration-more-contact-details')
        ->assertSee('2 constituents have')
        ->assertSee('more than one email address or phone number in Northwind Records.')
        ->assertSee('one is brought over and the others are left behind.');
});

it('says how many people name an organization that is not among the records', function () {
    $records = recordsOnThePage();
    $records['constituents'][0]['affiliation_legacy_id'] = 'C-404';
    FakeImportSource::install($records);

    migrationPage(migrationOnThePage($this->admin), $this->admin)
        ->assertSeeInOrder(['Constituents and households', '1 without the organization they name'])
        ->assertSeeHtml('data-migration-affiliations-left-out')
        ->assertSee('an organization that is not among these records.');
});

it('says how many households have someone whose role the source does not give', function () {
    $records = recordsOnThePage();
    $records['constituents'][0]['household_key'] = 'H-1';
    $records['constituents'][1]['household_key'] = 'H-1';
    FakeImportSource::install($records);

    migrationPage(migrationOnThePage($this->admin), $this->admin)
        ->assertSeeInOrder(['Constituents and households', '1 household with a role to set'])
        ->assertSeeHtml('data-migration-unstated-roles')
        ->assertSee('someone whose role in it Northwind Records does not give.');
});

it('leaves that out when every constituent has one of each', function () {
    migrationPage(migrationOnThePage($this->admin), $this->admin)
        ->assertDontSeeHtml('data-migration-unstated-roles')
        ->assertDontSeeHtml('data-migration-affiliations-left-out')
        ->assertDontSeeHtml('data-migration-more-contact-details')
        ->assertDontSeeHtml('data-migration-left-out')
        ->assertDontSee('with more than one email or phone');
});

it('says what the source read and left out, by how many', function () {
    $this->source->leftOut = [ImportType::Constituents->value => ['merged contacts' => 1], ImportType::Gifts->value => ['pledge schedules' => 2, 'merged contacts' => 1]];

    migrationPage(migrationOnThePage($this->admin), $this->admin)
        ->assertSeeHtml('data-migration-left-out')
        // Each kind of record is read in two pages, and each page counted what it left out.
        ->assertSeeInOrder(['Some records in Northwind Records were read and are not brought over:', 'merged contacts (', '4', ') and', 'pledge schedules (', '4', ').'])
        ->assertSee('Only their number is kept.');
});

it('says which extensions will hear of the records before the import starts', function () {
    // Outbound Webhooks is enabled for the suite, and listens for every event.
    migrationPage(migrationOnThePage())
        ->assertSee('Outbound Webhooks acts on every record of these kinds')
        ->assertSee('of up to 5 records, one at a time.');
});

it('imports every kind in order when a person confirms', function () {
    $migration = migrationOnThePage();

    migrationPage($migration, $this->admin)
        ->callAction('import')
        ->assertHasNoActionErrors()
        ->assertSee('The migration has finished')
        ->assertSeeInOrder(['Imported', '6', 'Skipped', '0', 'Not imported', '1'])
        ->assertSee('1 row was not imported.')
        ->assertSeeInOrder(['Historical gifts', '$1,250.07 recorded', 'Imported', '3', '2', '0', '1'])
        ->assertSee('Review likely duplicates')
        ->assertSeeHtml(Duplicates::getUrl())
        ->assertActionHidden('import')
        ->assertActionHidden('discard');

    expect($migration->refresh()->status)->toBe(ImportMigrationStatus::Finished)
        ->and((int) Gift::query()->sum('amount_cents'))->toBe(125_007);
});

it('offers nothing to import when no row passed the check', function () {
    FakeImportSource::install(['constituents' => [['first_name' => 'Grace', 'last_name' => 'Hopper']]]);
    $migration = app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, [ImportType::Constituents]);

    migrationPage($migration)
        ->assertSee('No row can be imported yet')
        ->assertDontSee('Import these records')
        ->assertActionVisible('discard');
});

it('imports nothing for a migration that was discarded while its page was open', function () {
    $migration = migrationOnThePage();
    $page = migrationPage($migration, $this->admin);

    app(DiscardImportMigrationAction::class)->handle($migration);

    // The next request finds the migration as it now stands, and the button gone.
    $page->callAction('import')->assertActionHidden('import');

    expect($migration->refresh()->status)->toBe(ImportMigrationStatus::Canceled)
        ->and(Gift::query()->count())->toBe(0);
});

it('shows the kind being read, and those waiting their turn, while the migration is checked', function () {
    Queue::fake();

    migrationPage(migrationOnThePage())
        ->assertSee('Reading and checking the records of Northwind Records')
        ->assertSeeHtml('wire:poll.2s')
        ->assertSeeInOrder(['Funds', 'Reading', 'Constituents and households', 'Waiting its turn', 'Historical gifts', 'Waiting its turn'])
        ->assertDontSee('To import')
        ->assertActionHidden('import')
        ->assertActionVisible('discard');
});

it('says why a migration stopped, and carries it on', function () {
    $this->source->failNext(new ImportSourceUnavailableException('Northwind Records is not answering.'));

    $migration = migrationOnThePage();

    migrationPage($migration, $this->admin)
        ->assertSee('The migration stopped')
        ->assertSee('Northwind Records is not answering.')
        ->assertSeeInOrder(['Funds', 'Stopped'])
        ->assertDontSeeHtml('wire:poll')
        ->callAction('carryOn')
        ->assertHasNoActionErrors()
        ->assertSee('Ready to import')
        ->assertDontSee('The migration stopped');

    expect($migration->refresh()->status)->toBe(ImportMigrationStatus::Ready);
});

it('shows an import that stopped part of the way, and continues it', function () {
    $migration = migrationOnThePage();
    Queue::fake([ProcessImportRun::class]);
    app(ConfirmImportMigrationAction::class)->handle($migration);
    $funds = $migration->runs()->where('type', ImportType::Funds)->sole();

    (new ProcessImportRun($funds))->failed(null);

    migrationPage($migration, $this->admin)
        ->assertSee('The import stopped')
        ->assertSee('The rows already imported are kept.')
        ->assertSeeInOrder(['Funds', 'Stopped', 'Constituents and households', 'Waiting its turn'])
        ->assertActionHidden('discard')
        ->callAction('carryOn')
        ->assertHasNoActionErrors()
        ->assertSee('Importing')
        ->assertSeeHtml('wire:poll.2s');

    expect($migration->refresh()->status)->toBe(ImportMigrationStatus::Importing);
    Queue::assertPushed(ProcessImportRun::class, 2);
});

it('discards a migration and goes back to the imports', function () {
    $migration = migrationOnThePage();

    migrationPage($migration, $this->admin)
        ->callAction('discard')
        ->assertNotified(Notification::make()->success()->title('Migration discarded'))
        ->assertRedirect(Imports::getUrl());

    expect($migration->refresh()->status)->toBe(ImportMigrationStatus::Canceled)
        ->and(ImportRunRow::query()->count())->toBe(0);

    migrationPage($migration, $this->admin)
        ->assertSee('This migration was discarded')
        ->assertSeeInOrder(['Funds', 'Discarded'])
        ->assertActionHidden('import')
        ->assertActionHidden('discard');
});

it('links each kind to its rows, where the import is left to the migration', function () {
    personOnFile('Ada', 'Lovelace', email: 'ada@example.org');
    buildMatchKeys();
    $migration = migrationOnThePage();
    $constituents = $migration->runs()->where('type', ImportType::Constituents)->sole();

    migrationPage($migration, $this->admin)->assertSeeHtml(ViewImport::getUrl(['run' => $constituents->id]));

    Livewire::actingAs($this->admin)->test(ViewImport::class, ['run' => $constituents->id])
        ->assertSee('Part of a migration.')
        ->assertSeeHtml(ViewImportMigration::getUrl(['migration' => $migration->id]))
        ->assertSee('Checked, and waiting for the migration')
        ->assertSee('Looks like Ada Lovelace, who is on file with the same email and name.')
        ->assertActionHidden('import')
        ->assertActionHidden('discard')
        ->assertActionHidden('changeMatching')
        ->assertDontSee('Choose what happens to');

    expect($constituents->refresh()->status)->toBe(ImportRunStatus::Ready);
});

it('refuses a run of a migration that is started from its own page', function () {
    $migration = migrationOnThePage();
    $funds = $migration->runs()->where('type', ImportType::Funds)->sole();

    Livewire::actingAs($this->admin)->test(ViewImport::class, ['run' => $funds->id])
        ->assertActionHidden('import')
        ->assertActionHidden('continue')
        ->assertActionHidden('carryOn');

    expect($funds->refresh()->status)->toBe(ImportRunStatus::Ready)
        ->and(ImportRun::query()->where('status', ImportRunStatus::Importing)->count())->toBe(0);
});

it('answers 404 for a migration that does not exist', function () {
    $this->actingAs($this->admin)->get('/settings/imports/migrations/999')->assertNotFound();
    $this->actingAs($this->admin)->get('/settings/imports/migrations/abc')->assertNotFound();
});

it('is closed to everyone but an admin', function (UserRole $role) {
    $migration = ImportMigration::factory()->create();

    Livewire::actingAs(User::factory()->role($role)->create())
        ->test(ViewImportMigration::class, ['migration' => $migration->id])
        ->assertForbidden();
})->with([
    'development staff' => [UserRole::Development],
    'finance' => [UserRole::Finance],
    'a viewer' => [UserRole::Viewer],
]);
