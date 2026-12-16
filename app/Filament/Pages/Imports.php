<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Imports\StartImportAction;
use App\Enums\Ability;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Models\ImportRun;
use App\Models\User;
use App\Services\Imports\CsvFileReader;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Every import, newest first, and the way to start one. A file is uploaded
 * here and then matched, checked, and imported on its own page.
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
        return 'Bring in funds, campaigns, constituents, and past gifts from a spreadsheet. You see what a file would do before anything is saved.';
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
                    ->description(fn (ImportRun $record): string => $record->type->getLabel())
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
            ->emptyStateDescription('Upload a CSV file of funds, campaigns, or constituents, or of past gifts once their donors are on file.')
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
                ])
                ->action(function (array $data, Action $action, StartImportAction $start): void {
                    $run = $this->attempt($action, fn (): ImportRun => $this->stage($data, $start));

                    $this->redirect(ViewImport::getUrl(['run' => $run]));
                }),
        ];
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
            return $start->handle($type, $file->getClientOriginalName(), (string) $file->get(), $user instanceof User ? $user : null);
        } finally {
            $file->delete();
        }
    }
}
