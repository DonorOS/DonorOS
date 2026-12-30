<?php

declare(strict_types=1);

use App\Actions\Imports\CheckImportRunAction;
use App\Actions\Imports\ClearImportRowsAction;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Actions\Imports\ProcessImportRunAction;
use App\Actions\Imports\StageImportRunAction;
use App\Actions\Imports\StartImportAction;
use App\Actions\Imports\StartSourceImportAction;
use App\Enums\DuplicatePolicy;
use App\Enums\ExtensionKind;
use App\Enums\ImportDateOrder;
use App\Enums\ImportMigrationStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\FundResource;
use App\Filament\Pages\Imports;
use App\Filament\Pages\ViewImport;
use App\Filament\Pages\ViewImportMigration;
use App\Jobs\StageImportRun;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\ExternalReference;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\Interaction;
use App\Models\User;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportRunService;
use Filament\Notifications\Notification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\KindedExtension;
use Tests\Fixtures\FakeImportSource;

/*
 * Settings → Imports: the history and the upload, and the page that takes
 * one file from its columns to its outcome.
 */

const DONORS_CSV = "First Name,Last Name,Email,Shoe Size\nAda,Lovelace,ada@example.org,7\nGrace,Hopper,grace at example,8\nAlan,Turing,alan@example.org,9\n";

/**
 * An import's page, opened by an admin.
 */
function importPage(ImportRun $run, ?User $admin = null): Testable
{
    return Livewire::actingAs($admin ?? User::factory()->create())->test(ViewImport::class, ['run' => $run->id]);
}

/**
 * The notice shown when a rule refuses a step of an import.
 */
function importRefusal(string $reason): Notification
{
    return Notification::make()->danger()->title('That could not be saved')->body($reason);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    $this->general = defaultFund('General Operating Fund');
    $this->admin = User::factory()->create(['name' => 'Ada Admin']);
    Storage::fake('local');
});

describe('the history', function () {
    it('lists every import with what became of it, newest first', function () {
        $finished = ImportRun::factory()->status(ImportRunStatus::Finished)->create([
            'original_filename' => 'donors-2024.csv', 'row_count' => 120, 'created_count' => 100, 'updated_count' => 5, 'skipped_count' => 10, 'issue_count' => 3, 'failed_count' => 2,
            'created_by' => $this->admin->id,
        ]);
        $waiting = ImportRun::factory()->gifts()->create(['original_filename' => 'gifts-2023.csv', 'row_count' => 40]);

        Livewire::actingAs($this->admin)->test(Imports::class)
            ->assertCanSeeTableRecords([$waiting, $finished], inOrder: true)
            ->assertSeeInOrder(['gifts-2023.csv', 'Historical gifts', 'Matching columns', '40'])
            ->assertSeeInOrder(['donors-2024.csv', 'Constituents and households', 'Finished', '120', '105', '10', '5', 'Ada Admin']);
    });

    it('says what to do when nothing has been imported', function () {
        Livewire::actingAs($this->admin)->test(Imports::class)
            ->assertSee('Nothing has been imported yet');
    });

    it('takes a file of funds or of campaigns as it takes one of people', function (ImportType $type, string $csv, array $mapping) {
        Livewire::actingAs($this->admin)->test(Imports::class)
            ->callAction('newImport', data: ['type' => $type->value, 'file' => UploadedFile::fake()->createWithContent('export.csv', $csv)])
            ->assertHasNoActionErrors();

        expect(ImportRun::query()->sole()->only(['type', 'status', 'mapping']))->toBe(['type' => $type, 'status' => ImportRunStatus::Mapping, 'mapping' => $mapping]);
    })->with([
        'funds' => [ImportType::Funds, "Fund Number,Fund,Restricted\n12,Building Fund,Yes\n", [0 => 'legacy_id', 1 => 'name', 2 => 'restriction']],
        'campaigns' => [ImportType::Campaigns, "Appeal ID,Appeal Name,Goal\n7,Spring Appeal,5000\n", [0 => 'legacy_id', 1 => 'name', 2 => 'goal']],
    ]);

    it('stages an uploaded file and opens it for matching', function () {
        $page = Livewire::actingAs($this->admin)->test(Imports::class)
            ->callAction('newImport', data: [
                'type' => ImportType::Constituents->value,
                'file' => UploadedFile::fake()->createWithContent('Donors 2024.csv', DONORS_CSV),
            ])
            ->assertHasNoActionErrors();

        $run = ImportRun::query()->sole();

        $page->assertRedirect(ViewImport::getUrl(['run' => $run]));

        expect($run->only(['type', 'status', 'original_filename', 'row_count', 'created_by', 'mapping']))->toBe([
            'type' => ImportType::Constituents,
            'status' => ImportRunStatus::Mapping,
            'original_filename' => 'Donors 2024.csv',
            'row_count' => 3,
            'created_by' => $this->admin->id,
            'mapping' => [0 => 'first_name', 1 => 'last_name', 2 => 'email'],
        ])
            ->and(Constituent::query()->count())->toBe(0);
    });

    it('says in plain words why a file cannot be read, and keeps the upload open', function () {
        Livewire::actingAs($this->admin)->test(Imports::class)
            ->callAction('newImport', data: [
                'type' => ImportType::Constituents->value,
                'file' => UploadedFile::fake()->createWithContent('donors.xlsx', "PK\x03\x04\x14\x00\x06\x00"),
            ])
            ->assertNotified(importRefusal('This looks like a spreadsheet workbook. Save it as CSV from your spreadsheet program, and upload that file.'))
            ->assertActionMounted('newImport')
            ->assertNoRedirect();

        expect(ImportRun::query()->count())->toBe(0);
    });

    it('asks for a file', function () {
        Livewire::actingAs($this->admin)->test(Imports::class)
            ->callAction('newImport', data: ['type' => ImportType::Gifts->value])
            ->assertHasActionErrors(['file' => 'required']);
    });
});

describe('matching columns', function () {
    it('shows each column with its suggestion and a few of its values', function () {
        $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'donors.csv', DONORS_CSV, $this->admin);

        importPage($run, $this->admin)
            ->assertOk()
            ->assertSee('donors.csv')
            ->assertSee('Match the columns')
            ->assertSchemaStateSet(['mapping' => ['c0' => 'first_name', 'c1' => 'last_name', 'c2' => 'email', 'c3' => null]])
            ->assertSeeInOrder(['First Name', 'Ada · Grace · Alan', 'Last Name', 'Lovelace · Hopper · Turing', 'Shoe Size', '7 · 8 · 9'])
            ->assertSee('Checking reads every row and saves nothing to your records.')
            ->assertDontSee('Where a row leaves a blank');
    });

    it('offers the choices a gift file leaves open', function () {
        $run = app(StartImportAction::class)->handle(ImportType::Gifts, 'gifts.csv', "Donor ID,Amount,Date\nC-1,10,25/03/2024\n", $this->admin);

        importPage($run, $this->admin)
            ->assertSee('Where a row leaves a blank')
            ->assertSchemaStateSet(['date_order' => ImportDateOrder::DayFirst, 'default_fund_id' => null, 'default_payment_method' => PaymentMethod::Other, 'mark_acknowledged' => true]);
    });

    it('asks a campaign file how it writes its dates, and a fund file nothing', function () {
        $campaigns = app(StartImportAction::class)->handle(ImportType::Campaigns, 'campaigns.csv', "Campaign ID,Name,Start Date\nA-1,Spring Appeal,25/03/2024\n", $this->admin);
        $funds = app(StartImportAction::class)->handle(ImportType::Funds, 'funds.csv', "Fund ID,Fund Name,GL Code\nF-1,Building Fund,4200\n", $this->admin);

        importPage($campaigns, $this->admin)
            ->assertSee('How the file writes dates')
            ->assertDontSee('Where a row leaves a blank')
            ->assertSchemaStateSet(['mapping' => ['c0' => 'legacy_id', 'c1' => 'name', 'c2' => 'starts_on'], 'date_order' => ImportDateOrder::DayFirst])
            ->call('check')
            ->assertHasNoFormErrors();

        importPage($funds, $this->admin)
            ->assertDontSee('How the file writes dates')
            ->assertDontSee('Where a row leaves a blank')
            ->assertSchemaStateSet(['mapping' => ['c0' => 'legacy_id', 'c1' => 'name', 'c2' => 'gl_code']]);

        expect($campaigns->refresh()->only(['status', 'new_count']))->toBe(['status' => ImportRunStatus::Ready, 'new_count' => 1])
            ->and($campaigns->dateOrder())->toBe(ImportDateOrder::DayFirst);
    });

    it('keeps the matching and checks the file', function () {
        $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'donors.csv', DONORS_CSV, $this->admin);

        importPage($run, $this->admin)
            ->fillForm(['mapping.c3' => 'legacy_id'])
            ->call('check')
            ->assertHasNoFormErrors()
            ->assertSee('Need attention')
            ->assertDontSee('Match the columns');

        expect($run->refresh()->only(['status', 'mapping', 'new_count', 'match_count', 'issue_count']))->toBe([
            'status' => ImportRunStatus::Ready,
            'mapping' => [0 => 'first_name', 1 => 'last_name', 2 => 'email', 3 => 'legacy_id'],
            'new_count' => 2,
            'match_count' => 0,
            'issue_count' => 1,
        ])
            ->and(Constituent::query()->count())->toBe(0);
    });

    it('keeps the choices made for a gift file', function () {
        $annual = Fund::factory()->create(['name' => 'Annual Fund']);
        $run = app(StartImportAction::class)->handle(ImportType::Gifts, 'gifts.csv', "Donor ID,Amount,Date\nC-1,10,3/15/2024\n", $this->admin);

        importPage($run, $this->admin)
            ->fillForm(['date_order' => 'dmy', 'default_fund_id' => $annual->id, 'default_payment_method' => 'check', 'mark_acknowledged' => false])
            ->call('check');

        // A database is free to keep the keys in an order of its own.
        expect(collect($run->refresh()->options)->sortKeys()->all())->toBe([
            'date_order' => 'dmy',
            'default_fund_id' => $annual->id,
            'default_payment_method' => PaymentMethod::Check->value,
            'mark_acknowledged' => false,
        ]);
    });

    it('says what is wrong with a matching, and keeps what was chosen', function () {
        $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'donors.csv', DONORS_CSV, $this->admin);

        importPage($run, $this->admin)
            ->fillForm(['mapping.c0' => null, 'mapping.c1' => null, 'mapping.c3' => 'legacy_id'])
            ->call('check')
            ->assertNotified(importRefusal('Match a column to a name: first name, last name, full name, or organization name.'))
            ->assertSee('Match the columns')
            ->assertSchemaStateSet(['mapping' => ['c0' => null, 'c1' => null, 'c2' => 'email', 'c3' => 'legacy_id']]);

        expect($run->refresh()->status)->toBe(ImportRunStatus::Mapping);
    });

    it('shows the check under way while the queue works on it', function () {
        Queue::fake();
        $run = app(StartImportAction::class)->handle(ImportType::Constituents, 'donors.csv', DONORS_CSV, $this->admin);

        importPage($run, $this->admin)
            ->call('check')
            ->assertSee('Checking the file')
            ->assertSee('0 of 3 rows')
            ->assertSeeHtml('wire:poll.2s')
            ->assertDontSee('Match the columns');
    });

    it('says when the check stopped, and offers it again', function () {
        $run = ImportRun::factory()->create(['failure_reason' => 'The check stopped before it finished. Nothing was imported. Check the file again.']);

        importPage($run, $this->admin)
            ->assertSee('The check stopped')
            ->assertSee('Nothing was imported. Check the file again.')
            ->assertSee('Check the file');
    });
});

describe('what the check found', function () {
    beforeEach(function () {
        $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
        EmailAddress::factory()->primary()->create(['constituent_id' => $ada->id, 'email' => 'ada@example.org']);

        $this->run = checkImport(ImportType::Constituents, DONORS_CSV, by: $this->admin);
    });

    it('says how many rows are new, already on file, and in need of a fix', function () {
        importPage($this->run, $this->admin)
            ->assertSeeInOrder(['New', '1', 'New constituents to create.', 'Already on file', '1', 'Need attention', '1'])
            ->assertSee('1 row is already on file')
            ->assertSeeInOrder(['Skip them', 'Fill in what is blank', 'Create new records'])
            ->assertSee('1 row needs attention.')
            ->assertActionVisible('import')
            ->assertActionHasLabel('import', 'Import 2 rows')
            ->assertActionVisible('downloadErrors')
            ->assertSeeHtml('data-import-status="ready"');
    });

    it('lists the rows with the ones to fix first, each with its row number and reason', function () {
        $rows = ImportRunRow::query()->where('import_run_id', $this->run->id)->orderBy('row_number')->get();

        importPage($this->run, $this->admin)
            ->assertCanSeeTableRecords([$rows[1], $rows[0], $rows[2]], inOrder: true)
            ->assertSeeInOrder(['Grace Hopper', 'Needs attention', '"grace at example" is not an email address.'])
            ->assertSeeInOrder(['Ada Lovelace', 'Already on file', 'Already on file as Ada Lovelace, with the same email and name.'])
            ->filterTable('status', 'issue')
            ->assertCanSeeTableRecords([$rows[1]])
            ->assertCanNotSeeTableRecords([$rows[0], $rows[2]]);
    });

    it('downloads the rows to fix as they were uploaded, each with its reason', function () {
        $download = importPage($this->run, $this->admin)->callAction('downloadErrors');

        $download->assertFileDownloaded('import-rows-to-fix.csv');

        expect(base64_decode((string) data_get($download->effects, 'download.content'), true))
            ->toBe("\"First Name\",\"Last Name\",Email,\"Shoe Size\",import_error\nGrace,Hopper,\"grace at example\",8,\"\"\"grace at example\"\" is not an email address.\"\n");
    });

    it('imports the rows that passed, doing with duplicates what was chosen', function (DuplicatePolicy $policy, int $created, int $updated, int $skipped, int $constituents) {
        importPage($this->run, $this->admin)
            ->fillForm(['policy' => $policy->value], 'policyForm')
            ->callAction('import')
            ->assertHasNoActionErrors()
            ->assertSee('Imported')
            ->assertSee('Back to imports')
            ->assertActionHidden('import');

        expect($this->run->refresh()->only(['status', 'duplicate_policy', 'created_count', 'updated_count', 'skipped_count', 'issue_count']))->toBe([
            'status' => ImportRunStatus::Finished,
            'duplicate_policy' => $policy,
            'created_count' => $created,
            'updated_count' => $updated,
            'skipped_count' => $skipped,
            'issue_count' => 1,
        ])
            ->and(Constituent::query()->count())->toBe($constituents);
    })->with([
        'skipping them' => [DuplicatePolicy::Skip, 1, 0, 1, 2],
        'filling in what is blank' => [DuplicatePolicy::UpdateBlanks, 1, 0, 1, 2],
        'creating new records' => [DuplicatePolicy::CreateNew, 2, 0, 0, 3],
    ]);

    it('goes back to the columns when the matching was wrong', function () {
        importPage($this->run, $this->admin)
            ->callAction('changeMatching')
            ->assertSee('Match the columns')
            ->assertSchemaStateSet(['mapping' => ['c0' => 'first_name', 'c1' => 'last_name', 'c2' => 'email', 'c3' => null]]);

        expect($this->run->refresh()->status)->toBe(ImportRunStatus::Mapping);
    });

    it('discards an import that has not started', function () {
        importPage($this->run, $this->admin)
            ->callAction('discard')
            ->assertNotified(Notification::make()->success()->title('Import discarded'))
            ->assertRedirect(Imports::getUrl());

        expect($this->run->refresh()->status)->toBe(ImportRunStatus::Canceled)
            ->and(Constituent::query()->count())->toBe(1);

        importPage($this->run, $this->admin)
            ->assertSee('This import was discarded')
            ->assertActionHidden('import')
            ->assertActionHidden('discard');
    });
});

it('says how long a finished import keeps what it read, and what stays once that is cleared', function () {
    $run = runImport(checkImport(ImportType::Constituents, DONORS_CSV, by: $this->admin));

    importPage($run, $this->admin)
        ->assertSee('DonorOS keeps what this import read until March 12, 2027.')
        ->assertSee('Imported as Alan Turing.')
        ->assertSee('"grace at example" is not an email address.')
        ->assertActionVisible('downloadErrors');

    $this->travelTo('2027-03-13 10:00:00');
    app(ClearImportRowsAction::class)->handle();

    importPage($run->refresh(), $this->admin)
        ->assertSee('What this import read was cleared on March 13, 2027: DonorOS keeps it for 90 days after an import finishes.')
        ->assertSee('Rows with a problem, which were left out.')
        ->assertDontSee('listed below with the reason')
        ->assertSee(ImportRunService::NO_LONGER_KEPT)
        ->assertSeeInOrder(['Imported', 'Needs attention'])
        ->assertDontSee('Alan Turing')
        ->assertDontSee('grace at example')
        ->assertDontSee('Nothing to note')
        ->assertDontSee('DonorOS keeps what this import read until')
        ->assertActionHidden('downloadErrors');
});

it('offers nothing to import when every row has a problem', function () {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Email\n,,nobody@example.org\n", by: $this->admin);

    importPage($run, $this->admin)
        ->assertSee('No row can be imported yet')
        ->assertActionHidden('import')
        ->assertActionVisible('downloadErrors')
        ->assertActionVisible('changeMatching');
});

it('says how many gifts come in as already acknowledged', function () {
    $donor = Constituent::factory()->create();
    ExternalReference::factory()->create(['referenceable_type' => 'constituent', 'referenceable_id' => $donor->id, 'source' => 'legacy_import', 'external_id' => 'C-1']);

    $run = checkImport(ImportType::Gifts, "Donor ID,Amount,Date,Acknowledged\nC-1,100,3/15/2024,Yes\nC-1,200,3/16/2024,Yes\nC-1,300,3/17/2024,No\n", by: $this->admin);

    $page = importPage($run, $this->admin)
        ->assertSee('Ready to import')
        ->assertSee('2 gifts come in as already acknowledged')
        ->assertSeeInOrder(['$100.00 on 3/15/2024', '$200.00 on 3/16/2024', '$300.00 on 3/17/2024'])
        ->assertDontSee('Fill in what is blank');

    $page->callAction('import')->assertSeeInOrder(['Imported', '3', 'Rows recorded as gifts and refunds.']);

    expect(Gift::query()->count())->toBe(3)
        ->and(Gift::query()->unacknowledged()->pluck('amount_cents')->all())->toBe([30000]);
});

it('says how many constituents have more email addresses or phone numbers than DonorOS keeps', function () {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Email,Email 2,Phone,Mobile\nAda,Lovelace,ada@example.org,ada@work.example,,\nGrace,Hopper,grace@example.org,,617-555-0101,617-555-0199\nAlan,Turing,alan@example.org,,,\n", by: $this->admin);

    importPage($run, $this->admin)
        ->assertSeeHtml('data-import-more-contact-details')
        ->assertSeeInOrder(['2', 'constituents have', 'more than one email address or phone number', 'one is imported and the others are left behind.']);

    importPage(checkImport(ImportType::Constituents, "First Name,Last Name,Email,Email 2\nMary,Somerville,mary@example.org,\n", by: $this->admin), $this->admin)
        ->assertDontSeeHtml('data-import-more-contact-details');
});

it('says how many rows come in beside a record they look like, because the file numbers them apart', function () {
    $run = checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name,Address,Zip\nC-1,Olga,Fairbanks,12 Fir Lane,97477\nC-2,Olga,Fairbanks,40 Oak Street,97477\nC-3,Olga,Fairbanks,7 Elm Court,97477\n", by: $this->admin);

    importPage($run, $this->admin)
        ->assertSee('Ready to import')
        ->assertSeeHtml('data-import-look-alikes')
        ->assertSeeInOrder(['2 rows look', 'like a record on file or an earlier row', 'each comes', 'in as a record of its own', 'merge the two if they are one.'])
        ->assertSee('Looks like row 2 of this file, which has another legacy ID.');

    importPage(checkImport(ImportType::Constituents, "First Name,Last Name,Address,Zip\nOlga,Fairbanks,12 Fir Lane,97477\nOlga,Fairbanks,40 Oak Street,97477\n", by: $this->admin), $this->admin)
        ->assertDontSeeHtml('data-import-look-alikes');
});

it('says how many people name an organization that cannot be found', function () {
    $run = checkImport(ImportType::Constituents, "First Name,Last Name,Organization,Employer\n,,Harbor Fund,\nAda,Vale,,Harbor Fund\nBen,Hart,,Unknown Works\n", by: $this->admin);

    importPage($run, $this->admin)
        ->assertSeeHtml('data-import-affiliations-left-out')
        ->assertSeeInOrder(['1', 'person names', 'an organization that DonorOS cannot find.', 'import the organizations first.']);

    importPage(checkImport(ImportType::Constituents, "First Name,Last Name\nCy,Lund\n", by: $this->admin), $this->admin)
        ->assertDontSeeHtml('data-import-affiliations-left-out');
});

it('says how many households have someone whose role in them is not given', function () {
    $couples = "First Name,Last Name,Household ID,Household Role\nAda,Vale,H-1,\nBen,Vale,H-1,\nCy,Hart,H-2,Primary\nDee,Hart,H-2,Spouse\n";
    $run = checkImport(ImportType::Constituents, $couples, by: $this->admin);

    importPage($run, $this->admin)
        ->assertSeeHtml('data-import-unstated-roles')
        ->assertSeeInOrder(['1', 'household has', 'someone whose role in it is not given.', 'add a column for it and upload the file again.', 'Data Health lists the people whose role is still to be set.']);

    // Once the people are in, their file is no longer the way to say it.
    importPage(runImport($run), $this->admin)
        ->assertSeeHtml('data-import-unstated-roles')
        ->assertDontSee('add a column for it');

    importPage(checkImport(ImportType::Constituents, "First Name,Last Name,Household ID,Household Role\nEve,Lund,H-3,Primary\nFin,Lund,H-3,Spouse\n", by: $this->admin), $this->admin)
        ->assertDontSeeHtml('data-import-unstated-roles');
});

it('takes a file of notes from its dates to the constituent each note is about', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    ExternalReference::factory()->create(['referenceable_type' => 'constituent', 'referenceable_id' => $ada->id, 'source' => 'legacy_import', 'external_id' => 'C-1']);
    $run = app(StartImportAction::class)->handle(ImportType::Notes, 'notes.csv', "Note ID,Donor ID,Date,Type,Subject,Note\nT-1,C-1,25/03/2024,Call,Thank-you call,Will give again in the spring.\n", $this->admin);

    importPage($run, $this->admin)
        ->assertSee('How the file writes dates')
        ->assertDontSee('Where a row leaves a blank')
        ->assertSchemaStateSet([
            'mapping' => ['c0' => 'legacy_id', 'c1' => 'constituent_legacy_id', 'c2' => 'occurred_on', 'c3' => 'type', 'c4' => 'subject', 'c5' => 'body'],
            'date_order' => ImportDateOrder::DayFirst,
        ])
        ->call('check')
        ->assertHasNoFormErrors()
        ->assertSeeInOrder(['New', '1', 'New notes to create.'])
        ->assertSee('Thank-you call')
        ->assertDontSee('Choose what happens to')
        ->callAction('import')
        ->assertHasNoActionErrors()
        ->assertSeeInOrder(['Imported', '1', 'Notes created.'])
        ->assertSeeHtml("/people/{$ada->id}")
        ->assertSee('Logged for Ada Lovelace.');

    expect(Interaction::query()->sole()->only(['constituent_id', 'subject', 'created_by']))->toBe(['constituent_id' => $ada->id, 'subject' => 'Thank-you call', 'created_by' => $this->admin->id])
        ->and(Interaction::query()->sole()->occurred_at?->toDateString())->toBe('2024-03-25');
});

it('counts a gift split across rows once, and no refund, among the gifts already acknowledged', function () {
    $donor = Constituent::factory()->create();
    ExternalReference::factory()->create(['referenceable_type' => 'constituent', 'referenceable_id' => $donor->id, 'source' => 'legacy_import', 'external_id' => 'C-1']);

    $run = checkImport(ImportType::Gifts, <<<'CSV'
        Donor ID,Gift ID,Amount,Date,Acknowledged,Refund Of
        C-1,G-1,100,3/15/2024,Yes,
        C-1,G-1,50,3/15/2024,Yes,
        C-1,G-2,25,3/16/2024,Yes,
        ,R-1,-10,3/20/2024,,G-2
        C-1,G-3,5,3/17/2024,No,
        C-1,G-4,40,3/18/2024,Yes,
        C-1,G-4,forty,3/18/2024,Yes,
        CSV, by: $this->admin);

    importPage($run, $this->admin)
        ->assertSeeInOrder(['New', '5', 'New rows, to record as gifts and refunds.'])
        ->assertSee('2 gifts come in as already acknowledged');
});

it('says which extensions will hear of each record before an import starts', function () {
    $donor = Constituent::factory()->create();
    ExternalReference::factory()->create(['referenceable_type' => 'constituent', 'referenceable_id' => $donor->id, 'source' => 'legacy_import', 'external_id' => 'C-1001']);

    // Outbound Webhooks is enabled for the suite, and listens for every event.
    $gifts = checkImport(ImportType::Gifts, "Donor ID,Amount,Date\nC-1001,25,3/1/2024\nC-1001,50,3/2/2024\nC-9999,75,3/3/2024\n", by: $this->admin);

    importPage($gifts, $this->admin)
        ->assertSeeHtml('data-import-listeners')
        ->assertSee('Outbound Webhooks acts on every gift that is recorded')
        ->assertSee('of up to 2 gifts, one at a time');

    // A fund raises no event, so there is nothing to say.
    $funds = checkImport(ImportType::Funds, "Fund Name\nBuilding Fund\n", by: $this->admin);

    importPage($funds, $this->admin)
        ->assertSee('Ready to import')
        ->assertDontSeeHtml('data-import-listeners');
});

it('shows an import under way, and lets one that stopped be continued', function () {
    Queue::fake();
    $run = checkImport(ImportType::Constituents, DONORS_CSV, by: $this->admin);
    $run->forceFill(['status' => ImportRunStatus::Checking])->save();
    app(CheckImportRunAction::class)->handle($run);

    $page = importPage($run, $this->admin)->callAction('import');

    $page->assertSee('Importing')
        ->assertSee('0 of 2 rows')
        ->assertSeeHtml('wire:poll.2s')
        ->assertActionHidden('continue');

    app(ProcessImportRunAction::class)->fail($run, 'The import stopped before it finished. The rows already imported are kept. Continue the import to bring in the rest.');

    importPage($run, $this->admin)
        ->assertSee('The import stopped')
        ->assertSee('The rows already imported are kept.')
        ->assertActionVisible('continue')
        ->callAction('continue')
        ->assertSee('Importing');

    expect($run->refresh()->status)->toBe(ImportRunStatus::Importing);
});

it('links an imported row to the record it made', function () {
    $run = runImport(checkImport(ImportType::Constituents, "First Name,Last Name\nAda,Lovelace\n", by: $this->admin));
    $ada = Constituent::query()->sole();

    importPage($run, $this->admin)
        ->assertSeeInOrder(['Imported', '1', 'Constituents created.'])
        ->assertSeeHtml("/people/{$ada->id}")
        ->assertSee('Imported as Ada Lovelace.');
});

it('uses a fund on file as it is, and links each row to its fund', function () {
    $building = Fund::factory()->create(['name' => 'Building Fund']);
    $run = checkImport(ImportType::Funds, "Fund ID,Name\nF-1,Building Fund\nF-2,Scholarships\n", by: $this->admin);

    importPage($run, $this->admin)
        ->assertSeeInOrder(['Already on file', '1', 'Rows that match a record you have, which is used as it is.'])
        ->assertSee('A fund on file is used as it is, and nothing about it is changed.')
        ->assertDontSee('Choose what happens to')
        ->callAction('import')
        ->assertHasNoActionErrors()
        ->assertSeeInOrder(['Imported', '1', 'Funds created.'])
        ->assertSeeHtml(e(FundResource::getGlobalSearchResultUrl(Fund::query()->where('name', 'Scholarships')->sole())))
        ->assertSee('Imported as Scholarships.');

    expect($run->refresh()->only(['status', 'created_count', 'skipped_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 1, 'skipped_count' => 1])
        ->and($building->externalReferences()->value('external_id'))->toBe('F-1');
});

describe('a run read from a source', function () {
    beforeEach(function () {
        $this->northwind = FakeImportSource::install([ImportType::Constituents->value => [
            ['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace'],
            ['legacy_id' => 'N-2', 'first_name' => 'Grace', 'last_name' => 'Hopper'],
            ['legacy_id' => 'N-3', 'first_name' => 'Alan', 'last_name' => 'Turing'],
        ]]);
    });

    it('shows how far the reading has got, with no file to upload and no columns to match', function () {
        Queue::fake();
        $run = app(StartSourceImportAction::class)->handle(FakeImportSource::KEY, ImportType::Constituents, $this->admin);
        app(StageImportRunAction::class)->handle($run);

        importPage($run, $this->admin)
            ->assertSee('Northwind Records: Constituents and households')
            ->assertSeeInOrder(['Read', 'Check', 'Import', 'Reading the records', '2', 'of 3', 'rows read'])
            ->assertDontSee('Match columns')
            ->assertSee('Nothing is saved to your records while they are read.')
            ->assertActionVisible('discard')
            ->assertActionHidden('carryOn');
    });

    it('says why reading stopped, and reads to the end when a person carries on', function () {
        $run = app(StartSourceImportAction::class)->record(FakeImportSource::KEY, ImportType::Constituents, $this->admin);
        $this->northwind->failNext(new ImportSourceUnavailableException('Northwind Records is not answering. Try again in a few minutes.'));
        (new StageImportRun($run))->handle(app(StageImportRunAction::class));

        importPage($run, $this->admin)
            ->assertSeeInOrder(['Reading stopped', 'Northwind Records is not answering. Try again in a few minutes.'])
            ->assertActionVisible('carryOn')
            ->callAction('carryOn')
            ->assertHasNoActionErrors()
            ->assertDontSee('Reading stopped')
            ->assertSeeInOrder(['New', '3', 'New constituents to create.']);

        expect($run->refresh()->only(['status', 'row_count', 'new_count']))->toBe(['status' => ImportRunStatus::Ready, 'row_count' => 3, 'new_count' => 3]);
    });

    it('says what the source read and left out, by how many, and keeps none of it', function () {
        $this->northwind->leftOut = [ImportType::Constituents->value => ['private notes' => 2, 'merged contacts' => 1]];
        $run = app(StartSourceImportAction::class)->handle(FakeImportSource::KEY, ImportType::Constituents, $this->admin);

        importPage($run, $this->admin)
            ->assertSeeHtml('data-import-left-out')
            ->assertSeeInOrder(['Some records were read and are not brought over:', 'merged contacts (', '2', ') and', 'private notes (', '4', ').'])
            ->assertSee('Only their number is kept.');

        FakeImportSource::install([ImportType::Constituents->value => [['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace']]]);

        importPage(app(StartSourceImportAction::class)->handle(FakeImportSource::KEY, ImportType::Constituents, $this->admin), $this->admin)
            ->assertDontSeeHtml('data-import-left-out');
    });

    it('says the records changed while they were read, and reads them again from the start', function () {
        $run = app(StartSourceImportAction::class)->record(FakeImportSource::KEY, ImportType::Constituents, $this->admin);
        $this->northwind->failNext(new ImportSourceChangedException('Northwind Records said it holds 3 people, and 2 were read.'));
        (new StageImportRun($run))->handle(app(StageImportRunAction::class));

        importPage($run, $this->admin)
            ->assertSeeInOrder(['Reading stopped', 'Northwind Records said it holds 3 people, and 2 were read. What was read has been let go. Carry on to read it again from the start.'])
            ->callAction('carryOn')
            ->assertHasNoActionErrors()
            ->assertSeeInOrder(['New', '3', 'New constituents to create.']);

        expect($run->refresh()->only(['status', 'row_count']))->toBe(['status' => ImportRunStatus::Ready, 'row_count' => 3]);
    });

    it('imports what was read, and offers no way back to columns it never had', function () {
        $run = app(StartSourceImportAction::class)->handle(FakeImportSource::KEY, ImportType::Constituents, $this->admin);

        importPage($run, $this->admin)
            ->assertActionHidden('changeMatching')
            ->callAction('import')
            ->assertHasNoActionErrors()
            ->assertSeeInOrder(['Imported', '3', 'Constituents created.']);

        expect(Constituent::query()->count())->toBe(3);
    });

    it('is discarded while it is being read', function () {
        Queue::fake();
        $run = app(StartSourceImportAction::class)->handle(FakeImportSource::KEY, ImportType::Constituents, $this->admin);
        app(StageImportRunAction::class)->handle($run);

        importPage($run, $this->admin)
            ->callAction('discard')
            ->assertNotified(Notification::make()->success()->title('Import discarded'))
            ->assertRedirect(Imports::getUrl());

        expect($run->refresh()->status)->toBe(ImportRunStatus::Canceled)
            ->and($run->rows()->count())->toBe(0);

        importPage($run, $this->admin)->assertSee('Nothing that was read was saved to your records.');
    });
});

describe('another system', function () {
    beforeEach(function () {
        $this->northwind = FakeImportSource::install([
            ImportType::Constituents->value => [['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace']],
            ImportType::Gifts->value => [['legacy_gift_id' => 'G-1', 'constituent_legacy_id' => 'N-1', 'amount' => '25.00', 'gift_date' => '2024-03-15']],
        ]);
    });

    it('offers a migration from a system that is connected, and says what it reads', function () {
        Livewire::actingAs($this->admin)->test(Imports::class)
            ->assertSee('from a spreadsheet or from another system')
            ->assertActionVisible('migrate')
            ->assertSeeInOrder(['Other systems', 'Northwind Records', 'Connected', 'DonorOS reads its constituents and gifts, and changes nothing there.'])
            ->assertDontSee('To connect,');
    });

    it('says how to connect a system that is not, and offers no migration from it', function () {
        $this->northwind->connected = false;

        Livewire::actingAs($this->admin)->test(Imports::class)
            ->assertActionHidden('migrate')
            ->assertSeeInOrder(['Northwind Records', 'Not connected', 'To connect,', 'NORTHWIND_RECORDS_URL', 'NORTHWIND_RECORDS_KEY', 'in the environment.'])
            ->callAction('testSource', arguments: ['source' => FakeImportSource::KEY])
            ->assertNotified('Not connected');
    });

    it('asks a system whether it can be read', function () {
        Livewire::actingAs($this->admin)->test(Imports::class)
            ->callAction('testSource', arguments: ['source' => FakeImportSource::KEY])
            ->assertNotified('The connection works');
    });

    it('starts a migration of the kinds chosen, and opens it', function () {
        $page = Livewire::actingAs($this->admin)->test(Imports::class)
            ->mountAction('migrate')
            ->assertActionDataSet(['source' => 'northwind', 'types' => ['constituents', 'gifts'], 'mark_acknowledged' => true])
            ->setActionData(['types' => ['constituents'], 'mark_acknowledged' => false])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $migration = ImportMigration::query()->sole();

        $page->assertRedirect(ViewImportMigration::getUrl(['migration' => $migration]));

        expect($migration->only(['source', 'status', 'options', 'created_by']))->toBe([
            'source' => 'northwind',
            'status' => ImportMigrationStatus::Ready,
            'options' => ['types' => ['constituents'], 'mark_acknowledged' => false],
            'created_by' => $this->admin->id,
        ])
            ->and(Constituent::query()->count())->toBe(0);
    });

    it('says why a migration cannot be started, and keeps the choices open', function () {
        app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, [ImportType::Constituents]);

        Livewire::actingAs($this->admin)->test(Imports::class)
            ->callAction('migrate', data: ['source' => 'northwind', 'types' => ['gifts']])
            ->assertNotified(importRefusal('A migration from this source is already under way. Finish it or discard it before starting another.'))
            ->assertActionMounted('migrate')
            ->assertNoRedirect();

        expect(ImportMigration::query()->count())->toBe(1);
    });

    it('asks for at least one kind of record', function () {
        Livewire::actingAs($this->admin)->test(Imports::class)
            ->callAction('migrate', data: ['source' => 'northwind', 'types' => []])
            ->assertHasActionErrors(['types' => 'required']);

        expect(ImportMigration::query()->count())->toBe(0);
    });

    it('lists the migrations with where each stands, and marks the imports that belong to one', function () {
        $migration = app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, [ImportType::Constituents, ImportType::Gifts], startedBy: $this->admin);

        Livewire::actingAs($this->admin)->test(Imports::class)
            ->assertSeeInOrder(['Migrations', 'Migration from Northwind Records', 'Constituents and households, Historical gifts', 'Dec 12, 2026 10:00 am · Ada Admin', 'Ready to import'])
            ->assertSeeHtml(ViewImportMigration::getUrl(['migration' => $migration]))
            ->assertSee('Historical gifts · Part of a migration');
    });

    it('takes a file whose IDs are those of a system, so that they name the records it gave them to', function () {
        Livewire::actingAs($this->admin)->test(Imports::class)
            ->mountAction('newImport')
            ->assertActionDataSet(['reference_source' => 'legacy_import'])
            ->setActionData([
                'type' => ImportType::Gifts->value,
                'file' => UploadedFile::fake()->createWithContent('gifts to fix.csv', "Gift ID,Donor ID,Amount,Date\nG-9,N-1,10.00,3/15/2024\n"),
                'reference_source' => 'legacy_import:northwind',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        expect(ImportRun::query()->sole()->only(['source', 'reference_source']))->toBe(['source' => 'csv', 'reference_source' => 'legacy_import:northwind']);
    });

    it('refuses a file whose IDs are said to come from a system DonorOS does not read', function () {
        Livewire::actingAs($this->admin)->test(Imports::class)
            ->callAction('newImport', data: [
                'type' => ImportType::Constituents->value,
                'file' => UploadedFile::fake()->createWithContent('donors.csv', DONORS_CSV),
                'reference_source' => 'legacy_import:elsewhere',
            ])
            ->assertHasActionErrors(['reference_source']);

        expect(ImportRun::query()->count())->toBe(0);
    });
});

describe('a migration source that is not running', function () {
    beforeEach(function () {
        // A registry of its own, so the page knows only what the test installs.
        $this->registry = new ExtensionRegistry(config(), app(ExtensionProblems::class));
        $this->app->instance(ExtensionRegistry::class, $this->registry);

        $this->registry->register(new KindedExtension('willow', 'Willow Records', ExtensionKind::MigrationSource, 'Brings your records over from Willow Records.'));
        $this->registry->register(new KindedExtension('harbor', 'Harbor Data', ExtensionKind::MigrationSource));
        $this->registry->register(new KindedExtension('northpay', 'North Pay', ExtensionKind::PaymentGateway));
        config(['donoros.extensions.enabled' => ['harbor']]);
    });

    it('is listed while it is turned off, with how to turn it on and a word to turn it off after', function () {
        Livewire::actingAs($this->admin)->test(Imports::class)
            ->assertSeeInOrder([
                'Other systems',
                'It changes nothing in that system, and does not keep the two in step.',
                'Willow Records',
                'Turned off',
                'Brings your records over from Willow Records.',
                'To migrate from it, add',
                'willow',
                'DONOROS_ENABLED_EXTENSIONS',
                'and restart DonorOS.',
                'Turn it off again once the migration is done.',
            ])
            ->assertSeeHtml('data-imports-source-off="willow"')
            ->assertDontSeeHtml('data-imports-source-off="harbor"')
            ->assertDontSee('North Pay')
            ->assertActionHidden('migrate');
    });

    it('says so when it cannot run here', function () {
        app(ExtensionProblems::class)->incompatible('willow', 'It was built for DonorOS 2.0.');

        Livewire::actingAs($this->admin)->test(Imports::class)
            ->assertSeeInOrder(['Willow Records', 'Not running', 'It cannot run on this installation. Settings → Extensions says why.'])
            ->assertDontSee('To migrate from it, add');
    });
});

it('asks where a file\'s IDs come from only where there is a system to choose', function () {
    // Nothing installed that reads another system.
    $this->app->instance(ExtensionRegistry::class, new ExtensionRegistry(config()));

    Livewire::actingAs($this->admin)->test(Imports::class)
        ->assertActionHidden('migrate')
        ->assertDontSee('Other systems')
        ->assertDontSee('Migrations')
        ->mountAction('newImport')
        ->assertDontSee('Where the IDs in the file come from')
        ->setActionData(['type' => ImportType::Constituents->value, 'file' => UploadedFile::fake()->createWithContent('donors.csv', DONORS_CSV)])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(ImportRun::query()->sole()->reference_source)->toBe('legacy_import');
});

it('is closed to everyone but an admin', function (UserRole $role) {
    $run = ImportRun::factory()->create();
    $user = User::factory()->role($role)->create();

    Livewire::actingAs($user)->test(Imports::class)->assertForbidden();
    Livewire::actingAs($user)->test(ViewImport::class, ['run' => $run->id])->assertForbidden();
})->with([
    'development staff' => [UserRole::Development],
    'finance' => [UserRole::Finance],
    'a viewer' => [UserRole::Viewer],
]);

it('shows the Imports tab under Settings', function () {
    $this->actingAs($this->admin)->get('/settings')->assertOk()->assertSeeInOrder(['Organization', 'Team &amp; Access', 'Imports'], false);
});
