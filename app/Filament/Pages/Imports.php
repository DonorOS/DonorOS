<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Actions\Imports\StartImportAction;
use App\Contracts\Imports\ImportSource;
use App\Enums\Ability;
use App\Enums\ExtensionKind;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\User;
use App\Services\Demo\DemoMode;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\CsvFileReader;
use App\Services\Imports\ImportMatcher;
use App\Services\Imports\ImportMigrationReportService;
use App\Services\Imports\ImportSourceManager;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Every import, newest first, and the ways to start one. A file is uploaded
 * here and then matched, checked, and imported on its own page. Where an
 * extension reads from another system, a migration from it starts here too.
 */
final class Imports extends Page implements HasTable
{
    use HasSettingsSubNavigation;
    use InteractsWithTable;
    use ReportsInvariantViolations;
    use RequiresAbility;

    protected static ?string $title = 'Imports';

    protected static ?string $slug = 'settings/imports';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.app.imports';

    protected static function ability(): Ability
    {
        return Ability::ManageImports;
    }

    public function getSubheading(): string
    {
        return $this->sources() === []
            ? 'Bring in funds, campaigns, constituents, past gifts, and notes from a spreadsheet. You see what a file would do before anything is saved.'
            : 'Bring in funds, campaigns, constituents, past gifts, and notes from a spreadsheet or from another system. You see what an import would do before anything is saved.';
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            Settings::getUrl() => 'Settings',
            '#' => 'Imports',
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => ImportRun::query()->with('createdBy'))
            ->columns([
                TextColumn::make('original_filename')
                    ->label('File')
                    ->weight('medium')
                    ->description(fn (ImportRun $record): string => $record->type->getLabel().($record->belongsToMigration() ? ' · Part of a migration' : ''))
                    ->searchable(),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('row_count')
                    ->label('Rows')
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('imported')
                    ->state(fn (ImportRun $record): int => $record->created_count + $record->updated_count)
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('skipped_count')
                    ->label('Skipped')
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('not_imported')
                    ->label('Not imported')
                    ->state(fn (ImportRun $record): int => $record->errorCount())
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('created_at')
                    ->label('Uploaded')
                    ->dateTime('M j, Y g:i a')
                    ->description(fn (ImportRun $record): ?string => $record->createdBy?->name)
                    ->sortable(),
            ])
            ->recordUrl(fn (ImportRun $record): string => ViewImport::getUrl(['run' => $record]))
            ->defaultSort('id', 'desc')
            ->emptyStateIcon(Heroicon::OutlinedArrowUpTray)
            ->emptyStateHeading('Nothing has been imported yet')
            ->emptyStateDescription('Upload a CSV file of funds, campaigns, or constituents, or of past gifts and notes once the constituents they name are on file.')
            ->paginated([25, 50]);
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('newImport')
                ->label('New import')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->modalWidth(Width::Large)
                ->modalHeading('Import a CSV file')
                ->modalDescription('Uploading saves nothing to your records. Next you match the columns and see what the file would do.')
                ->modalSubmitActionLabel('Upload and continue')
                ->schema([
                    Radio::make('type')
                        ->label('What is in the file?')
                        ->options(ImportType::class)
                        ->default(ImportType::Constituents)
                        ->required(),
                    FileUpload::make('file')
                        ->label('CSV file')
                        ->helperText('Save a spreadsheet as CSV first. Up to 10 MB and 50,000 rows, with the column names in the first row.')
                        ->storeFiles(false)
                        ->maxSize(intdiv(CsvFileReader::MAX_BYTES, 1024))
                        ->required(),
                    Select::make('reference_source')
                        ->label('Where the IDs in the file come from')
                        ->helperText('Choose a system when the file holds its records, such as rows a migration left for you to correct. An ID in the file then names the record that system gave it to.')
                        ->options(fn (): array => [
                            ImportMatcher::SOURCE => 'This file alone',
                            ...collect($this->sources())->mapWithKeys(fn (ImportSource $source): array => [ImportMatcher::sourceFor($source->key()) => $source->label()])->all(),
                        ])
                        ->default(ImportMatcher::SOURCE)
                        ->selectablePlaceholder(false)
                        ->visible(fn (): bool => $this->sources() !== [])
                        ->required(),
                ])
                ->action(function (array $data, Action $action, StartImportAction $start): void {
                    $run = $this->attempt($action, fn (): ImportRun => $this->stage($data, $start));

                    $this->redirect(ViewImport::getUrl(['run' => $run]));
                }),
            Action::make('migrate')
                ->label('Migrate from another system')
                ->icon(Heroicon::OutlinedArrowsRightLeft)
                ->color('gray')
                ->visible(fn (): bool => $this->connectedSources() !== [])
                ->modalWidth(Width::Large)
                ->modalHeading('Migrate from another system')
                ->modalDescription('Starting saves nothing to your records. DonorOS reads the records and checks them, and you see what the migration would do before you import.')
                ->modalSubmitActionLabel('Read and check')
                ->schema([
                    Select::make('source')
                        ->label('System')
                        ->options(fn (): array => collect($this->connectedSources())->mapWithKeys(fn (ImportSource $source): array => [$source->key() => $source->label()])->all())
                        ->default(fn (): ?string => ($this->connectedSources()[0] ?? null)?->key())
                        ->selectablePlaceholder(false)
                        ->live()
                        ->afterStateUpdated(fn (Set $set, ?string $state) => $set('types', $this->typesOf($state)))
                        ->required(),
                    CheckboxList::make('types')
                        ->label('What to bring over')
                        ->helperText('They are read and imported in this order. A gift needs its donor, its fund, and its campaign: leave a kind out only when its records are on file already.')
                        ->options(fn (Get $get): array => collect($this->typesOf($get('source')))->mapWithKeys(fn (string $type): array => [$type => ImportType::from($type)->getLabel()])->all())
                        ->default(fn (): array => $this->typesOf(($this->connectedSources()[0] ?? null)?->key()))
                        ->required(),
                    Toggle::make('mark_acknowledged')
                        ->label('These gifts were acknowledged before they were imported')
                        ->helperText('They ask for no receipt and stay out of the unacknowledged list. A gift that says for itself decides for itself.')
                        ->default(true),
                ])
                ->action(function (array $data, Action $action, StartImportMigrationAction $start): void {
                    $user = Filament::auth()->user();

                    $migration = $this->attempt($action, fn (): ImportMigration => $start->handle(
                        (string) ($data['source'] ?? ''),
                        array_values(array_filter(array_map(fn (mixed $type): ?ImportType => ImportType::tryFrom((string) $type), (array) ($data['types'] ?? [])))),
                        (bool) ($data['mark_acknowledged'] ?? true),
                        $user instanceof User ? $user : null,
                    ));

                    $this->redirect(ViewImportMigration::getUrl(['migration' => $migration]));
                }),
        ];
    }

    /**
     * Ask a source whether it can be read, and say what it answers.
     */
    public function testSourceAction(): Action
    {
        return Action::make('testSource')
            ->label('Test connection')
            ->color('gray')
            ->action(function (array $arguments): void {
                $source = collect($this->sources())->first(fn (ImportSource $source): bool => $source->key() === ($arguments['source'] ?? null));

                abort_if($source === null, 404);

                $check = $source->testConnection();

                Notification::make()
                    ->title(e($check->ok ? 'The connection works' : 'Not connected'))
                    ->body(e($check->message))
                    ->color($check->ok ? 'success' : 'warning')
                    ->icon($check->ok ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedExclamationTriangle)
                    ->send();
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $reports = app(ImportMigrationReportService::class);

        return [
            'sources' => array_map(fn (ImportSource $source): array => [
                'key' => $source->key(),
                'label' => $source->label(),
                'isConnected' => $source->isConnected(),
                'variables' => $source->connectionSettings()->variables,
                'kinds' => array_map(fn (ImportType $type): string => $type->noun(2), $source->recordTypes()),
            ], $this->sources()),
            'notRunning' => $this->sourcesNotRunning(),
            'migrations' => $reports->recent()->map(fn (ImportMigration $migration): array => [
                'url' => ViewImportMigration::getUrl(['migration' => $migration]),
                'source' => $reports->sourceLabel($migration),
                'status' => $migration->hasStopped() ? 'Stopped' : $migration->status->getLabel(),
                'color' => $migration->hasStopped() ? 'danger' : $migration->status->getColor(),
                'kinds' => implode(', ', array_map(fn (ImportType $type): string => $type->getLabel(), $migration->types())),
                'started' => implode(' · ', array_filter([$migration->created_at?->format('M j, Y g:i a'), $migration->createdBy?->name])),
            ])->all(),
        ];
    }

    /**
     * The systems an import can be read from, as the extensions that are
     * enabled register them. A demo offers none.
     *
     * @return list<ImportSource>
     */
    private function sources(): array
    {
        return app(ImportSourceManager::class)->available();
    }

    /**
     * The migration sources that are installed and not running, by name: an
     * extension's source is registered only while the extension is enabled,
     * so these are known by the kind the extension declares. A demo lists
     * none, as it offers none.
     *
     * @return list<array{slug: string, name: string, description: string, setAside: bool}>
     */
    private function sourcesNotRunning(): array
    {
        if (app(DemoMode::class)->isEnabled()) {
            return [];
        }

        $registry = app(ExtensionRegistry::class);
        $problems = app(ExtensionProblems::class);
        $notRunning = [];

        foreach ($registry->ofKind(ExtensionKind::MigrationSource) as $extension) {
            if (! $registry->isEnabled($extension->slug())) {
                $notRunning[] = [
                    'slug' => $extension->slug(),
                    'name' => $extension->name(),
                    'description' => $extension->description(),
                    'setAside' => $problems->hasSetAside($extension->slug()),
                ];
            }
        }

        return $notRunning;
    }

    /**
     * @return list<ImportSource>
     */
    private function connectedSources(): array
    {
        return array_values(array_filter($this->sources(), fn (ImportSource $source): bool => $source->isConnected()));
    }

    /**
     * The kinds of record a source holds, in the order they are imported.
     *
     * @return list<string>
     */
    private function typesOf(?string $key): array
    {
        $source = collect($this->connectedSources())->first(fn (ImportSource $source): bool => $source->key() === $key);

        return $source === null ? [] : array_map(fn (ImportType $type): string => $type->value, $source->recordTypes());
    }

    /**
     * Read the uploaded file and stage its rows. Only a file that was just
     * uploaded is read: a path sent in its place is refused.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvariantViolationException
     */
    private function stage(array $data, StartImportAction $start): ImportRun
    {
        $file = $data['file'] ?? null;

        if (! $file instanceof TemporaryUploadedFile) {
            throw new InvariantViolationException('The file did not upload. Choose it again.');
        }

        $user = Filament::auth()->user();
        $type = $data['type'] instanceof ImportType ? $data['type'] : ImportType::from((string) $data['type']);

        try {
            return $start->handle(
                $type,
                $file->getClientOriginalName(),
                (string) $file->get(),
                $user instanceof User ? $user : null,
                (string) ($data['reference_source'] ?? ImportMatcher::SOURCE),
            );
        } finally {
            $file->delete();
        }
    }
}
