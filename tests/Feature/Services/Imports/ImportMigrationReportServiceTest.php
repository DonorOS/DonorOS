<?php

declare(strict_types=1);

use App\Actions\Imports\Migrations\ConfirmImportMigrationAction;
use App\Actions\Imports\Migrations\DiscardImportMigrationAction;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Actions\Imports\StageImportRunAction;
use App\Enums\ImportType;
use App\Events\ConstituentCreated;
use App\Exceptions\ImportSourceUnavailableException;
use App\Models\ImportMigration;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\Data\MigrationRunReport;
use App\Services\Imports\ImportMigrationReportService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Extensions\SampleExtension;
use Tests\Fixtures\Extensions\SampleListener;
use Tests\Fixtures\FakeImportSource;

/*
 * What a migration's page shows: its runs in order, what the check found
 * for each, and what the import made of them.
 */

/**
 * Two funds, three people, one of whom looks like someone on file, and
 * three gifts, one of them from a person the source has no record of.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function recordsToReportOn(): array
{
    return [
        'funds' => [
            ['legacy_id' => 'F-1', 'name' => 'Building Fund'],
            ['legacy_id' => 'F-2', 'name' => 'Scholarships'],
        ],
        'constituents' => [
            ['legacy_id' => 'N-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org'],
            ['legacy_id' => 'N-2', 'first_name' => 'Grace', 'last_name' => 'Hopper'],
            ['legacy_id' => 'N-3', 'first_name' => 'Mary', 'last_name' => 'Somerville'],
        ],
        'gifts' => [
            ['legacy_gift_id' => 'G-1', 'constituent_legacy_id' => 'N-1', 'amount' => '1250.00', 'gift_date' => '2024-03-15', 'fund_legacy_id' => 'F-1'],
            ['legacy_gift_id' => 'G-2', 'constituent_legacy_id' => 'N-2', 'amount' => '0.07', 'gift_date' => '2024-04-01', 'fund_legacy_id' => 'F-2'],
            ['legacy_gift_id' => 'G-3', 'constituent_legacy_id' => 'N-404', 'amount' => '999.99', 'gift_date' => '2024-04-02', 'fund_legacy_id' => 'F-1'],
        ],
    ];
}

function migrationToReportOn(): ImportMigration
{
    return app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, [ImportType::Funds, ImportType::Constituents, ImportType::Gifts])->refresh();
}

/**
 * What the report says of each run, in order.
 *
 * @return list<array{string, string, int, int|null}>
 */
function reportedRuns(ImportMigration $migration): array
{
    return array_map(
        fn (MigrationRunReport $run): array => [$run->run->type->value, $run->state, $run->lookAlikes, $run->amountCents],
        app(ImportMigrationReportService::class)->report($migration->refresh())->runs,
    );
}

beforeEach(function () {
    defaultFund();
    personOnFile('Ada', 'Lovelace', email: 'ada@example.org');
    buildMatchKeys();
    $this->source = FakeImportSource::install(recordsToReportOn());
});

it('says what a checked migration would do, kind by kind', function () {
    $migration = migrationToReportOn();
    $report = app(ImportMigrationReportService::class)->report($migration);

    // The gifts that can come over total 1,250.00 and 0.07. The one from no one on record is left out of the sum.
    expect(reportedRuns($migration))->toBe([
        ['funds', 'checked', 0, null],
        ['constituents', 'checked', 1, null],
        ['gifts', 'checked', 0, 125_007],
    ])
        ->and([$report->importable, $report->issues, $report->lookAlikes])->toBe([7, 1, 1])
        ->and(array_map(fn (MigrationRunReport $run): ?array => $run->progress, $report->runs))->toBe([null, null, null]);
});

it('says which extensions will hear of the records, once each and by name', function () {
    config(['donoros.extensions.enabled' => ['sample', 'webhooks']]);
    app(ExtensionRegistry::class)->register(new SampleExtension);
    Event::listen(ConstituentCreated::class, SampleListener::class);

    $notice = app(ImportMigrationReportService::class)->report(migrationToReportOn())->listeners;

    // Three constituents and two gifts raise an event. A fund raises none.
    expect($notice?->records)->toBe(5)
        ->and($notice?->extensions)->toBe(['Outbound Webhooks', 'Sample Extension']);
});

it('says what a migration brought over once it has been imported', function () {
    $migration = app(ConfirmImportMigrationAction::class)->handle(migrationToReportOn());
    $report = app(ImportMigrationReportService::class)->report($migration->refresh());

    expect(reportedRuns($migration))->toBe([
        ['funds', 'imported', 0, null],
        ['constituents', 'imported', 0, null],
        ['gifts', 'imported', 0, 125_007],
    ])
        // The notice is for a person about to start an import, and this one is done.
        ->and($report->listeners)->toBeNull();
});

it('shows a kind whose turn has not come as waiting, and how far the reading has got', function () {
    Queue::fake();

    $migration = migrationToReportOn();

    expect(reportedRuns($migration))->toBe([
        ['funds', 'reading', 0, null],
        ['constituents', 'waiting', 0, null],
        ['gifts', 'waiting', 0, null],
    ]);

    $this->source->failNext(new ImportSourceUnavailableException('Northwind Records is not answering.'));
    rescue(fn () => app(StageImportRunAction::class)->handle($migration->runs[0]), report: false);

    expect(reportedRuns($migration)[0])->toBe(['funds', 'stopped', 0, null]);

    app(StageImportRunAction::class)->handle($migration->runs[0]);
    $report = app(ImportMigrationReportService::class)->report($migration->refresh());

    expect($report->runs[0]->state)->toBe('checking')
        ->and($report->runs[0]->progress)->toBe(['done' => 0, 'total' => 2, 'percent' => 0])
        ->and($report->runs[1]->progress)->toBe(['done' => 0, 'total' => null, 'percent' => 0]);
});

it('shows the kinds of a discarded migration as discarded', function () {
    $migration = app(DiscardImportMigrationAction::class)->handle(migrationToReportOn());

    expect(array_column(reportedRuns($migration), 1))->toBe(['discarded', 'discarded', 'discarded']);
});

it('names the source of a migration, and still names it once its extension is gone', function () {
    $reports = app(ImportMigrationReportService::class);

    expect($reports->sourceLabel(migrationToReportOn()))->toBe('Northwind Records')
        ->and($reports->sourceLabel(ImportMigration::factory()->create(['source' => 'old_ledger'])))->toBe('Old Ledger');
});

it('lists the latest migrations, newest first', function () {
    $older = ImportMigration::factory()->create();
    $newer = ImportMigration::factory()->create();

    expect(app(ImportMigrationReportService::class)->recent()->modelKeys())->toBe([$newer->id, $older->id])
        ->and(app(ImportMigrationReportService::class)->recent(limit: 1)->modelKeys())->toBe([$newer->id]);
});
