<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Imports\Migrations\AdvanceImportMigrationAction;
use App\Actions\Imports\Migrations\ConfirmImportMigrationAction;
use App\Actions\Imports\Migrations\DiscardImportMigrationAction;
use App\Enums\Ability;
use App\Enums\ImportMigrationStatus;
use App\Enums\ImportType;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Models\ImportMigration;
use App\Services\Imports\Data\MigrationReport;
use App\Services\Imports\Data\MigrationRunReport;
use App\Services\Imports\ImportMigrationReportService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;

/**
 * One migration: the records of another system, read and checked a kind
 * at a time as one dry run, and imported in the same order once a person
 * has seen what they would do. Each kind's rows are on its own page.
 */
final class ViewImportMigration extends Page
{
    use HasSettingsSubNavigation;
    use ReportsInvariantViolations;
    use RequiresAbility;

    /**
     * What a kind's place in the migration is called, and the color of
     * its badge.
     *
     * @var array<string, array{string, string}>
     */
    private const array STATES = [
        'waiting' => ['Waiting its turn', 'gray'],
        'reading' => ['Reading', 'info'],
        'checking' => ['Checking', 'info'],
        'checked' => ['Checked', 'success'],
        'importing' => ['Importing', 'info'],
        'imported' => ['Imported', 'success'],
        'stopped' => ['Stopped', 'danger'],
        'discarded' => ['Discarded', 'gray'],
    ];

    protected static ?string $slug = 'settings/imports/migrations/{migration}';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.app.imports.migration';

    #[Locked]
    public int $migrationId;

    private ?ImportMigration $current = null;

    protected static function ability(): Ability
    {
        return Ability::ManageImports;
    }

    public function mount(int|string $migration): void
    {
        $this->migrationId = ImportMigration::query()->findOrFail($migration)->id;
    }

    /**
     * The migration as it stands, read once for each request and again
     * after an action changes it.
     */
    private function migration(): ImportMigration
    {
        return $this->current ??= ImportMigration::query()->with(['createdBy', 'runs'])->findOrFail($this->migrationId);
    }

    public function getTitle(): string
    {
        return 'Migration from '.app(ImportMigrationReportService::class)->sourceLabel($this->migration());
    }

    public function getSubheading(): string
    {
        $migration = $this->migration();

        return implode(' · ', array_filter([
            implode(', ', array_map(fn (ImportType $type): string => $type->getLabel(), $migration->types())),
            'Started '.$migration->created_at?->format('M j, Y g:i a'),
            $migration->createdBy?->name,
        ]));
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            Settings::getUrl() => 'Settings',
            Imports::getUrl() => 'Imports',
            '#' => $this->getTitle(),
        ];
    }

    public function importAction(): Action
    {
        return Action::make('import')
            ->label('Import these records')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->visible(fn (): bool => $this->migration()->status === ImportMigrationStatus::Ready)
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedArrowDownTray)
            ->modalHeading('Import these records?')
            ->modalDescription('Each kind is imported in the order shown, and each row is saved as it is imported. A gift is posted to the ledger: it is corrected with a reversal or an adjustment, and is never deleted.')
            ->modalSubmitActionLabel('Import')
            ->action(function (Action $action, ConfirmImportMigrationAction $confirm): void {
                $this->attempt($action, fn (): ImportMigration => $confirm->handle($this->migration()));

                $this->current = null;
            });
    }

    /**
     * Carry on a migration whose reading, check, or import stopped.
     */
    public function carryOnAction(): Action
    {
        return Action::make('carryOn')
            ->label('Carry on')
            ->icon(Heroicon::OutlinedPlay)
            ->visible(fn (): bool => $this->migration()->hasStopped())
            ->action(function (Action $action, AdvanceImportMigrationAction $advance): void {
                $this->attempt($action, fn (): ImportMigration => $advance->resume($this->migration()));

                $this->current = null;
            });
    }

    public function discardAction(): Action
    {
        return Action::make('discard')
            ->label('Discard this migration')
            ->color('gray')
            ->visible(fn (): bool => $this->migration()->canBeDiscarded())
            ->requiresConfirmation()
            ->modalHeading('Discard this migration?')
            ->modalDescription('Nothing that was read has been saved to your records. The rows are removed, and the migration stays in the history as discarded.')
            ->modalSubmitActionLabel('Discard')
            ->action(function (Action $action, DiscardImportMigrationAction $discard): void {
                $this->attempt($action, fn (): ImportMigration => $discard->handle($this->migration()));

                Notification::make()->success()->title('Migration discarded')->send();

                $this->redirect(Imports::getUrl());
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $migration = $this->migration();
        $reports = app(ImportMigrationReportService::class);
        $report = $reports->report($migration);
        $importHasBegun = $migration->started_at !== null;

        return [
            'migration' => $migration,
            'report' => $report,
            'source' => $reports->sourceLabel($migration),
            'step' => match ($migration->status) {
                ImportMigrationStatus::Checking => 1,
                ImportMigrationStatus::Ready => 2,
                default => 3,
            },
            'steps' => [1 => 'Read and check', 2 => 'Review', 3 => 'Import'],
            'stoppedReason' => $migration->stoppedReason(),
            'importHasBegun' => $importHasBegun,
            'figures' => $this->figures($migration, $report),
            'kinds' => array_map(fn (MigrationRunReport $run): array => $this->kind($run, $importHasBegun), $report->runs),
            'bringsConstituents' => in_array(ImportType::Constituents, $migration->types(), true),
            'duplicatesUrl' => Duplicates::canAccess() ? Duplicates::getUrl() : null,
        ];
    }

    /**
     * The counts the page leads with: what the check found across every
     * kind, or what the import has done.
     *
     * @return list<array{label: string, value: string, note: string}>
     */
    private function figures(ImportMigration $migration, MigrationReport $report): array
    {
        $figure = fn (string $label, int $count, string $note): array => ['label' => $label, 'value' => number_format($count), 'note' => $note];

        if ($migration->status === ImportMigrationStatus::Ready) {
            return [
                $figure('To import', $report->importable, 'Rows that passed the check, across every kind.'),
                $figure('Look like someone on file', $report->lookAlikes, 'New constituents who resemble a record you have. Each comes in as a record of its own.'),
                $figure('Need attention', $report->issues, 'Rows with a problem. They are left out, and listed with the reason under their kind.'),
            ];
        }

        if ($migration->started_at === null) {
            return [];
        }

        return [
            $figure('Imported', $report->imported, 'Records created.'),
            $figure('Skipped', $report->skipped, 'Rows that were already on file.'),
            $figure('Not imported', $report->notImported, 'Rows with a problem, listed with the reason under their kind.'),
        ];
    }

    /**
     * One kind of record as a row of the page's table.
     *
     * @return array{label: string, url: string, state: string, status: string, color: string, progress: array{done: int, total: int|null, percent: int}|null, rows: int|null, counts: list<int|null>, note: string|null}
     */
    private function kind(MigrationRunReport $report, bool $importHasBegun): array
    {
        $run = $report->run;
        [$status, $color] = self::STATES[$report->state];
        $isChecked = in_array($report->state, ['checked', 'importing', 'imported', 'stopped'], true) || ($report->state === 'waiting' && $importHasBegun);
        $hasBeenImported = $run->started_at !== null;

        $notes = [];

        if ($report->lookAlikes > 0) {
            $notes[] = number_format($report->lookAlikes).' '.($report->lookAlikes === 1 ? 'looks' : 'look').' like a record on file';
        }

        if ($report->moreContactDetails > 0) {
            $notes[] = number_format($report->moreContactDetails).' with more than one email or phone';
        }

        if ($report->unstatedHouseholdRoles > 0) {
            $notes[] = number_format($report->unstatedHouseholdRoles).' '.($report->unstatedHouseholdRoles === 1 ? 'household' : 'households').' with a role to set';
        }

        if ($report->affiliationsLeftOut > 0) {
            $notes[] = number_format($report->affiliationsLeftOut).' without the organization they name';
        }

        if ($report->amountCents !== null) {
            $amount = app(MoneyService::class)->format($report->amountCents, app(OrganizationSettingsService::class)->currency());
            $notes[] = $hasBeenImported ? "{$amount} recorded" : "{$amount} to import";
        }

        return [
            'label' => $run->type->getLabel(),
            'url' => ViewImport::getUrl(['run' => $run->id]),
            'state' => $report->state,
            'status' => $status,
            'color' => $color,
            'progress' => $report->progress,
            'rows' => $run->row_count > 0 || $isChecked ? $run->row_count : null,
            'counts' => match (true) {
                $importHasBegun => $hasBeenImported ? [$run->created_count + $run->updated_count, $run->skipped_count, $run->errorCount()] : [null, null, $run->issue_count],
                $isChecked && $run->checked_at !== null => [$run->new_count, $run->match_count, $run->issue_count],
                default => [null, null, null],
            },
            'note' => $notes === [] ? null : implode(' · ', $notes),
        ];
    }
}
