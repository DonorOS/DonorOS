<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Imports\CheckImportRunAction;
use App\Actions\Imports\ConfirmImportAction;
use App\Actions\Imports\Data\ImportOptionsData;
use App\Actions\Imports\DiscardImportAction;
use App\Actions\Imports\SaveImportMappingAction;
use App\Actions\Imports\StageImportRunAction;
use App\Enums\Ability;
use App\Enums\DuplicatePolicy;
use App\Enums\ImportDateOrder;
use App\Enums\ImportRowStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Enums\PaymentMethod;
use App\Exceptions\InvariantViolationException;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\CampaignResource;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\FundResource;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\Fund;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Export\CsvExportService;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportNoticeService;
use App\Services\Imports\ImportRunService;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One import, from matching its columns to its outcome. The page shows the
 * step the import has reached: the columns to match, the check under way,
 * what the check found, the import under way, or what was imported.
 */
final class ViewImport extends Page implements HasTable
{
    use HasSettingsSubNavigation;
    use InteractsWithTable;
    use ReportsInvariantViolations;
    use RequiresAbility;

    protected static ?string $slug = 'settings/imports/{run}';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.app.imports.show';

    #[Locked]
    public int $runId;

    /**
     * The field chosen for each column, and what to do where the file
     * leaves a choice open.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * What to do with rows that are already on file.
     *
     * @var array<string, mixed>|null
     */
    public ?array $choice = [];

    private ?ImportRun $current = null;

    protected static function ability(): Ability
    {
        return Ability::ManageImports;
    }

    public function mount(int|string $run): void
    {
        $this->runId = ImportRun::query()->findOrFail($run)->id;

        $this->fillForms();
    }

    /**
     * The run as it stands, read once for each request and again after an
     * action changes it.
     */
    private function run(): ImportRun
    {
        return $this->current ??= ImportRun::query()->with('createdBy')->findOrFail($this->runId);
    }

    public function getTitle(): string
    {
        return $this->run()->original_filename;
    }

    public function getSubheading(): string
    {
        $run = $this->run();

        return implode(' · ', array_filter([
            $run->type->getLabel(),
            number_format($run->row_count).' '.($run->row_count === 1 ? 'row' : 'rows'),
            ($run->isFromSource() ? 'Started ' : 'Uploaded ').$run->created_at?->format('M j, Y g:i a'),
            $run->createdBy?->name,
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
            '#' => $this->run()->original_filename,
        ];
    }

    public function form(Schema $schema): Schema
    {
        $run = $this->run();
        $fields = app(ImportFieldCatalog::class)->options($run->type);
        $samples = $run->status === ImportRunStatus::Mapping ? app(ImportRunService::class)->samples($run) : [];
        $isGifts = $run->type === ImportType::Gifts;
        $hasDates = in_array($run->type, [ImportType::Gifts, ImportType::Campaigns, ImportType::Notes], true);

        return $schema
            ->statePath('data')
            ->components([
                Section::make('Match the columns')
                    ->description('Each column of your file, with the field it will be read as. Change a suggestion that is wrong, and leave a column on Ignore to leave it out.')
                    ->schema(collect($run->headers)
                        ->map(fn (string $header, int $column): Select => Select::make("mapping.c{$column}")
                            ->label($header)
                            ->inlineLabel()
                            ->options($fields)
                            ->placeholder('Ignore this column')
                            ->helperText(($samples[$column] ?? []) === [] ? 'Every row leaves this column blank.' : implode(' · ', $samples[$column])))
                        ->all()),
                Section::make($isGifts ? 'Where a row leaves a blank' : 'How the file writes dates')
                    ->description($isGifts ? 'What a gift takes when its row does not say.' : null)
                    ->visible($hasDates)
                    ->schema([
                        Select::make('date_order')
                            ->label('Dates are written')
                            ->helperText('Read from the dates in the file. A date that does not fit is set aside, never guessed.')
                            ->options(ImportDateOrder::class)
                            ->selectablePlaceholder(false)
                            ->required(),
                        Select::make('default_fund_id')
                            ->label('Fund')
                            ->visible($isGifts)
                            ->options(fn (): array => Fund::query()->active()->orderBy('name')->pluck('name', 'id')->all())
                            ->placeholder('The organization\'s default fund'),
                        Select::make('default_payment_method')
                            ->label('Payment method')
                            ->visible($isGifts)
                            ->options(PaymentMethod::class)
                            ->selectablePlaceholder(false)
                            ->required(),
                        Toggle::make('mark_acknowledged')
                            ->label('These gifts were acknowledged before they were imported')
                            ->visible($isGifts)
                            ->helperText('They ask for no receipt and stay out of the unacknowledged list. A column matched to Already acknowledged decides for the rows it fills in.'),
                    ]),
            ]);
    }

    public function policyForm(Schema $schema): Schema
    {
        $policies = DuplicatePolicy::for($this->run()->type);

        return $schema
            ->statePath('choice')
            ->components([
                Radio::make('policy')
                    ->hiddenLabel()
                    ->options(array_column(array_map(fn (DuplicatePolicy $policy): array => [$policy->value, $policy->getLabel()], $policies), 1, 0))
                    ->descriptions(array_column(array_map(fn (DuplicatePolicy $policy): array => [$policy->value, $policy->getDescription()], $policies), 1, 0))
                    ->required(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => ImportRunRow::query()->where('import_run_id', $this->runId)->with(['fund', 'campaign']))
            ->columns([
                TextColumn::make('row_number')
                    ->label('Row')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('summary')
                    ->label(fn (): string => match ($this->run()->type) {
                        ImportType::Gifts => 'Gift',
                        ImportType::Funds => 'Fund',
                        ImportType::Campaigns => 'Campaign',
                        ImportType::Constituents => 'Name',
                        ImportType::Notes => 'Note',
                    })
                    ->state(fn (ImportRunRow $record, ImportRunService $imports): string => $imports->summary($this->run(), $record))
                    ->url(fn (ImportRunRow $record): ?string => match (true) {
                        ! $record->status->isImported() => null,
                        $record->gift_id !== null => GiftResource::getUrl('view', ['record' => $record->gift_id]),
                        $record->fund !== null => FundResource::getGlobalSearchResultUrl($record->fund),
                        $record->campaign !== null => CampaignResource::getGlobalSearchResultUrl($record->campaign),
                        $record->constituent_id !== null => ConstituentResource::getUrl('view', ['record' => $record->constituent_id]),
                        default => null,
                    }),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('message')
                    ->label('What happened')
                    ->wrap()
                    ->placeholder(fn (): string => $this->run()->rowsAreCleared() ? ImportRunService::NO_LONGER_KEPT : 'Nothing to note'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(ImportRowStatus::class),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw("case when status in ('issue', 'failed') then 0 when status in ('match', 'skipped') then 1 else 2 end")
                ->orderBy('row_number'))
            ->paginated([25, 50, 100]);
    }

    /**
     * Keep the matching and send the file to be checked.
     */
    public function check(SaveImportMappingAction $save): void
    {
        $state = $this->getSchema('form')?->getState() ?? [];
        $mapping = [];

        foreach ((array) ($state['mapping'] ?? []) as $key => $field) {
            $mapping[(int) substr((string) $key, 1)] = $field;
        }

        $fund = filled($state['default_fund_id'] ?? null) ? Fund::query()->whereKey($state['default_fund_id'])->first() : null;

        try {
            $save->handle($this->run(), $mapping, new ImportOptionsData(
                dateOrder: $this->enum(ImportDateOrder::class, $state['date_order'] ?? null) ?? ImportDateOrder::MonthFirst,
                defaultFund: $fund,
                defaultPaymentMethod: $this->enum(PaymentMethod::class, $state['default_payment_method'] ?? null) ?? PaymentMethod::Other,
                markAcknowledged: (bool) ($state['mark_acknowledged'] ?? true),
            ));
        } catch (InvariantViolationException $exception) {
            $this->refuse($exception);
        }

        $this->current = null;
    }

    public function importAction(): Action
    {
        return Action::make('import')
            ->label(fn (): string => 'Import '.$this->rows($this->run()->importableCount()))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->visible(fn (): bool => $this->run()->status === ImportRunStatus::Ready && $this->run()->importableCount() > 0 && ! $this->run()->belongsToMigration())
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedArrowDownTray)
            ->modalHeading('Import this file?')
            ->modalDescription(fn (): string => $this->run()->type === ImportType::Gifts
                ? 'Each gift is posted to the ledger. A posted gift is corrected with a reversal or an adjustment, and is never deleted.'
                : 'Each row is saved as it is imported. A record that should not have come in can be archived or merged afterwards.')
            ->modalSubmitActionLabel('Import')
            ->action(function (Action $action, ConfirmImportAction $confirm): void {
                $this->attempt($action, fn (): ImportRun => $confirm->handle($this->run(), $this->policy()));

                $this->current = null;
            });
    }

    public function downloadErrorsAction(): Action
    {
        return Action::make('downloadErrors')
            ->label('Download rows to fix')
            ->icon(Heroicon::OutlinedDocumentArrowDown)
            ->color('gray')
            ->visible(fn (): bool => $this->run()->errorCount() > 0 && ! $this->run()->rowsAreCleared() && ! in_array($this->run()->status, [ImportRunStatus::Mapping, ImportRunStatus::Checking, ImportRunStatus::Canceled], true))
            ->action(fn (CsvExportService $csv, ImportRunService $imports): StreamedResponse => $csv->download(
                $imports->errorFilename($this->run()),
                $imports->errorHeadings($this->run()),
                $imports->errorRows($this->run()),
            ));
    }

    public function changeMatchingAction(): Action
    {
        return Action::make('changeMatching')
            ->label('Change the matching')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(fn (): bool => $this->run()->status === ImportRunStatus::Ready && ! $this->run()->isFromSource())
            ->action(function (Action $action, SaveImportMappingAction $save): void {
                $this->attempt($action, fn (): ImportRun => $save->reopen($this->run()));

                $this->current = null;
                $this->fillForms();
            });
    }

    public function continueAction(): Action
    {
        return Action::make('continue')
            ->label('Continue the import')
            ->icon(Heroicon::OutlinedPlay)
            ->visible(fn (): bool => $this->run()->status === ImportRunStatus::Failed && ! $this->run()->belongsToMigration())
            ->action(function (Action $action, ConfirmImportAction $confirm): void {
                $this->attempt($action, fn (): ImportRun => $confirm->resume($this->run()));

                $this->current = null;
            });
    }

    /**
     * Carry on a run from a source whose reading, or whose check, stopped.
     */
    public function carryOnAction(): Action
    {
        return Action::make('carryOn')
            ->label('Carry on')
            ->icon(Heroicon::OutlinedPlay)
            ->visible(fn (): bool => $this->run()->hasStopped() && ! $this->run()->belongsToMigration())
            ->action(function (Action $action, StageImportRunAction $stage, CheckImportRunAction $check): void {
                $this->attempt($action, fn (): ImportRun => $this->run()->status === ImportRunStatus::Staging
                    ? $stage->resume($this->run())
                    : $check->resume($this->run()));

                $this->current = null;
            });
    }

    public function discardAction(): Action
    {
        return Action::make('discard')
            ->label('Discard this import')
            ->color('gray')
            ->visible(fn (): bool => $this->run()->canBeDiscarded())
            ->requiresConfirmation()
            ->modalHeading('Discard this import?')
            ->modalDescription(fn (): string => $this->run()->isFromSource()
                ? 'Nothing that was read has been saved to your records. The rows are removed, and the import stays in the history as discarded.'
                : 'Nothing from this file has been saved to your records. The upload is removed, and the import stays in the history as discarded.')
            ->modalSubmitActionLabel('Discard')
            ->action(function (Action $action, DiscardImportAction $discard): void {
                $this->attempt($action, fn (): ImportRun => $discard->handle($this->run()));

                Notification::make()->success()->title('Import discarded')->send();

                $this->redirect(Imports::getUrl());
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $run = $this->run();
        $imports = app(ImportRunService::class);

        return [
            'run' => $run,
            // A run from a source has no file to upload and no columns to match.
            'step' => match ($run->status) {
                ImportRunStatus::Staging => 1,
                ImportRunStatus::Mapping => 2,
                ImportRunStatus::Checking, ImportRunStatus::Ready => $run->isFromSource() ? 2 : 3,
                default => $run->isFromSource() ? 3 : 4,
            },
            'steps' => $run->isFromSource() ? [1 => 'Read', 2 => 'Check', 3 => 'Import'] : [1 => 'Upload', 2 => 'Match columns', 3 => 'Check', 4 => 'Import'],
            'progress' => $imports->progress($run),
            'reading' => $imports->reading($run),
            'noun' => $run->type->noun(2),
            'figures' => $this->figures($run),
            'acknowledgedCount' => $run->status === ImportRunStatus::Ready ? $imports->acknowledgedCount($run) : 0,
            'lookAlikes' => $imports->lookAlikesCount($run),
            // Counted from the rows once the queue has done with them, and not while it is at work.
            'moreContactDetails' => $run->status->isWorking() ? 0 : $imports->moreContactDetailsCount($run),
            'unstatedHouseholdRoles' => $run->status->isWorking() ? 0 : $imports->unstatedHouseholdRolesCount($run),
            'affiliationsLeftOut' => $run->status->isWorking() ? 0 : $imports->affiliationsLeftOutCount($run),
            'leftOut' => $run->leftOut(),
            'rowsKeptUntil' => $run->rowsKeptUntil(),
            'rowsClearedAt' => $run->rows_cleared_at,
            'rowsKeptDays' => ImportRun::ROWS_KEPT_DAYS,
            'listeners' => $run->status === ImportRunStatus::Ready ? app(ImportNoticeService::class)->forRun($run) : null,
            'hasChoice' => count(DuplicatePolicy::for($run->type)) > 1,
            // A run of a migration is started, carried on, and discarded from the migration's page.
            'migrationUrl' => $run->belongsToMigration() ? ViewImportMigration::getUrl(['migration' => $run->import_migration_id]) : null,
            'hasRows' => in_array($run->status, [ImportRunStatus::Ready, ImportRunStatus::Importing, ImportRunStatus::Finished, ImportRunStatus::Failed], true),
        ];
    }

    /**
     * The counts the page leads with: what the check found, or what the
     * import did.
     *
     * @return list<array{label: string, value: string, note: string}>
     */
    private function figures(ImportRun $run): array
    {
        $figure = fn (string $label, int $count, string $note): array => ['label' => $label, 'value' => number_format($count), 'note' => $note];
        $noun = $run->type->noun(2);
        // A gift may be several rows of its file, and a refund is a row of its own.
        $isGifts = $run->type === ImportType::Gifts;

        if ($run->status === ImportRunStatus::Ready) {
            return [
                $figure('New', $run->new_count, $isGifts ? 'New rows, to record as gifts and refunds.' : "New {$noun} to create."),
                $figure('Already on file', $run->match_count, match (true) {
                    $run->belongsToMigration() => 'Rows that are on file under the same legacy ID, which are passed over.',
                    count(DuplicatePolicy::for($run->type)) > 1 => 'Rows that match a record you have. You choose what happens to them.',
                    default => 'Rows that match a record you have, which is used as it is.',
                }),
                $figure('Need attention', $run->issue_count, 'Rows with a problem. They are left out, and listed below with the reason.'),
            ];
        }

        return [
            $figure('Imported', $run->created_count, $isGifts ? 'Rows recorded as gifts and refunds.' : ucfirst($noun).' created.'),
            ...($run->type === ImportType::Constituents ? [$figure('Updated', $run->updated_count, 'Records on file that had a blank filled in.')] : []),
            $figure('Skipped', $run->skipped_count, 'Rows that were already on file.'),
            $figure('Not imported', $run->errorCount(), $run->rowsAreCleared() ? 'Rows with a problem, which were left out.' : 'Rows with a problem, listed below with the reason.'),
        ];
    }

    /**
     * Show the run's matching and choices in the forms.
     */
    private function fillForms(): void
    {
        $run = $this->run();
        $mapping = [];

        foreach (array_keys($run->headers) as $column) {
            $mapping["c{$column}"] = $run->mapping[$column] ?? null;
        }

        $this->getSchema('form')?->fill([
            'mapping' => $mapping,
            'date_order' => $run->dateOrder()->value,
            'default_fund_id' => $run->options['default_fund_id'] ?? null,
            'default_payment_method' => $run->options['default_payment_method'] ?? PaymentMethod::Other->value,
            'mark_acknowledged' => (bool) ($run->options['mark_acknowledged'] ?? true),
        ]);

        $this->getSchema('policyForm')?->fill(['policy' => DuplicatePolicy::Skip->value]);
    }

    private function policy(): DuplicatePolicy
    {
        return $this->enum(DuplicatePolicy::class, $this->choice['policy'] ?? null) ?? DuplicatePolicy::Skip;
    }

    /**
     * @template TEnum of \BackedEnum
     *
     * @param  class-string<TEnum>  $enum
     * @return TEnum|null
     */
    private function enum(string $enum, mixed $value): mixed
    {
        return match (true) {
            $value instanceof $enum => $value,
            is_string($value) => $enum::tryFrom($value),
            default => null,
        };
    }

    private function rows(int $count): string
    {
        return number_format($count).' '.($count === 1 ? 'row' : 'rows');
    }
}
