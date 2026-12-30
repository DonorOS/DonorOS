<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Constituents\BuildMatchKeysAction;
use App\Enums\Ability;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Tables\MoneyColumn;
use App\Models\Constituent;
use App\Services\DataHealth\Checks\LikelyDuplicatesCheck;
use App\Services\DataHealth\Data\DataHealthFinding;
use App\Services\DataHealth\DataHealthCheck;
use App\Services\DataHealth\DataHealthService;
use App\Services\Export\RecordReader;
use App\Services\Money\MoneyService;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;

/**
 * The checks of the records on file: how many each finds, and the list
 * behind one of them, which exports as CSV. The checks and their figures
 * come from `DataHealthService`. Nothing here changes a record.
 */
final class DataHealth extends Page implements HasTable
{
    use InteractsWithTable;
    use RequiresAbility;

    protected static ?string $title = 'Data Health';

    protected static ?string $slug = 'data-health';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.app.data-health.index';

    /**
     * The key of the check whose list is shown, or nothing for them all.
     */
    #[Url]
    public string $check = '';

    protected static function ability(): Ability
    {
        return Ability::ViewConstituents;
    }

    public function mount(BuildMatchKeysAction $build): void
    {
        // Duplicates are reviewed two at a time, on a page of their own.
        if ($this->check === LikelyDuplicatesCheck::KEY) {
            $this->redirect(Duplicates::getUrl());

            return;
        }

        if ($this->selected() === null) {
            $this->check = '';
        }

        // An installation that had constituents before keys were kept compares them once, on the queue.
        $build->start();
    }

    public function getTitle(): string
    {
        return $this->selected()?->label() ?? 'Data Health';
    }

    public function getSubheading(): string
    {
        return $this->selected()?->description()
            ?? 'Records worth a second look before the next mailing, receipt run, or report.';
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        $selected = $this->selected();

        return [
            ConstituentResource::getUrl() => 'People & Households',
            ...($selected === null
                ? ['#' => 'Data Health']
                : [self::getUrl() => 'Data Health', '#' => $selected->label()]),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->records())
            ->columns([
                TextColumn::make('display_name')
                    ->label('Name')
                    ->weight('medium')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn('constituents.id', Constituent::query()->search($search)->select('constituents.id')))
                    ->sortable(['sort_name']),
                TextColumn::make('detail')
                    ->label(fn (): string => (string) $this->selected()?->detailLabel())
                    ->state(fn (Constituent $record): ?string => $this->selected()?->detail($record))
                    ->visible(fn (): bool => $this->selected()?->detailLabel() !== null)
                    ->placeholder('—'),
                TextColumn::make('primaryEmail.email')
                    ->label('Email')
                    ->placeholder('—'),
                TextColumn::make('primaryPhone.number')
                    ->label('Phone')
                    ->placeholder('—')
                    ->toggleable(),
                MoneyColumn::make('lifetime_cents')
                    ->label('Lifetime')
                    ->sortable(),
                TextColumn::make('last_gift_on')
                    ->label('Last gift')
                    ->date('M j, Y')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->defaultSort('sort_name')
            ->recordUrl(fn (Constituent $record): ?string => ConstituentResource::profileUrl($record))
            ->paginated([25, 50, 100])
            ->emptyStateHeading('Nothing to fix here')
            ->emptyStateDescription('No record on file is in this check right now.');
    }

    public function exportFilename(): string
    {
        return Str::slug('data-health-'.$this->check).'-'.today()->toDateString().'.csv';
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('Export CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => $this->selected() !== null)
                ->url(fn (): string => $this->exportUrl()),
        ];
    }

    /**
     * Where the check's list downloads from, as the table is searched and
     * sorted now. `DataHealthExportController` serves it, and writes the
     * rows as they are read.
     */
    public function exportUrl(): string
    {
        return route('filament.app.data-health.export', array_filter([
            'check' => $this->check,
            'search' => is_string($this->tableSearch) ? $this->tableSearch : null,
            'sort' => $this->tableSort,
        ], filled(...)));
    }

    /**
     * A check's list outside its page, searched and sorted as a download
     * asks, or nothing when no check has that key.
     */
    public static function forExport(string $check, string $search = '', ?string $sort = null): ?self
    {
        $page = app(self::class);
        $page->check = $check;

        if ($page->selected() === null) {
            return null;
        }

        $page->tableSearch = $search;
        $page->tableSort = $sort;
        $page->bootedInteractsWithTable();

        return $page;
    }

    /**
     * The checks are named at once, and each is counted apart by
     * `DataHealthCount`, so that the page waits for none of them and a
     * quick check is not held up by a slow one.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $health = app(DataHealthService::class);
        $selected = $this->selected();

        return [
            'selected' => $selected,
            'isChecking' => $health->isChecking(),
            'checks' => $selected !== null ? [] : array_map(fn (DataHealthCheck $check): array => [
                'key' => $check->key(),
                'label' => $check->label(),
                'description' => $check->description(),
                'url' => self::urlFor($check->key()),
            ], $health->checks()),
        ];
    }

    /**
     * Where a check's list is. Duplicates are reviewed on a page of their own.
     */
    public static function urlFor(string $check): string
    {
        return $check === LikelyDuplicatesCheck::KEY ? Duplicates::getUrl() : self::getUrl(['check' => $check]);
    }

    /**
     * What a check counts. Duplicates are counted in pairs.
     */
    public static function unit(string $check, int $count): string
    {
        return Str::plural($check === LikelyDuplicatesCheck::KEY ? 'pair' : 'record', $count);
    }

    /**
     * A finding with what it counts and where its list is. Duplicates are
     * counted in pairs, and reviewed on a page of their own.
     *
     * @return array{finding: DataHealthFinding, unit: string, url: string}
     */
    public static function present(DataHealthFinding $finding): array
    {
        return [
            'finding' => $finding,
            'unit' => self::unit($finding->key, $finding->count),
            'url' => self::urlFor($finding->key),
        ];
    }

    private function selected(): ?DataHealthCheck
    {
        return $this->check === '' || $this->check === LikelyDuplicatesCheck::KEY
            ? null
            : app(DataHealthService::class)->find($this->check);
    }

    /**
     * @return Builder<Constituent>
     */
    private function records(): Builder
    {
        $selected = $this->selected();

        return $selected === null
            ? Constituent::query()->whereKey([])
            : app(DataHealthService::class)->records($selected);
    }

    /**
     * @return list<string>
     */
    public function exportHeadings(): array
    {
        $detail = $this->selected()?->detailLabel();

        return ['Record', 'Name', 'Type', ...($detail === null ? [] : [$detail]), 'Email', 'Phone', 'Lifetime', 'Last gift'];
    }

    /**
     * The rows as the table shows them: searched and sorted, with a last
     * sort by key so that rows that tie keep one order. The check's query
     * runs once, however many rows it has.
     *
     * @return iterable<list<int|string|null>>
     */
    public function exportRows(): iterable
    {
        $selected = $this->selected();
        $money = app(MoneyService::class);

        $records = $this->getTableQueryForExport();
        $records->orderBy($records->getModel()->getQualifiedKeyName());

        foreach (app(RecordReader::class)->read($records) as $record) {
            if (! $record instanceof Constituent) {
                continue;
            }

            yield [
                $record->id,
                $record->display_name,
                $record->type->getLabel(),
                ...($selected?->detailLabel() === null ? [] : [$selected->detail($record)]),
                $record->primaryEmail?->email,
                $record->primaryPhone?->number,
                $money->toDecimal((int) $record->getAttribute('lifetime_cents')),
                filled($record->getAttribute('last_gift_on')) ? substr((string) $record->getAttribute('last_gift_on'), 0, 10) : null,
            ];
        }
    }
}
