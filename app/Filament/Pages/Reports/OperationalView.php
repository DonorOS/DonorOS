<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Enums\Ability;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Pages\ViewsAndReports;
use App\Services\Export\RecordReader;
use Closure;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A pinned operational view: one query from `OperationalViewService`, shown
 * as a table and exported as CSV in the order and search the table shows.
 * A view adds no rules of its own.
 *
 * The table reads a page of rows and does not count the view: a count over
 * the ledger would hold the rows back. `ViewCount` counts it above the
 * table once the page has been drawn, as it does on the view's card.
 *
 * The export is a download of its own, served by `ViewExportController`
 * and written as its rows are read, so a view of any length can be
 * exported. The button carries the table's search and order to it.
 */
abstract class OperationalView extends Page implements HasTable
{
    use InteractsWithTable;
    use RequiresAbility;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.app.reports.view';

    protected static function ability(): Ability
    {
        return Ability::ViewReports;
    }

    /**
     * One sentence saying who or what the view lists.
     */
    abstract public static function description(): string;

    /**
     * The records in the view.
     *
     * @return Builder<covariant Model>
     */
    abstract public static function records(): Builder;

    /**
     * @return list<Column>
     */
    abstract protected function columns(): array;

    /**
     * The CSV columns: each heading with how to read its value from a record.
     *
     * @return array<string, Closure(Model): (bool|float|int|string|null)>
     */
    abstract protected function exportColumns(): array;

    public static function count(): int
    {
        return static::records()->count();
    }

    public function getSubheading(): string
    {
        return static::description();
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            ViewsAndReports::getUrl() => 'Views & Reports',
            '#' => (string) static::$title,
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => static::records())
            ->columns($this->columns())
            ->paginated([25, 50, 100])
            ->paginationMode(PaginationMode::Simple)
            ->emptyStateHeading('No one is in this view right now');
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
                ->url(fn (): string => $this->exportUrl()),
        ];
    }

    /**
     * Where the view downloads from, as the table is searched and sorted now.
     */
    public function exportUrl(): string
    {
        return route('filament.app.reports.export', array_filter([
            'view' => Str::after(static::getSlug(), 'reports/'),
            'search' => is_string($this->tableSearch) ? $this->tableSearch : null,
            'sort' => $this->tableSort,
        ], filled(...)));
    }

    /**
     * The view outside its page, searched and sorted as a download asks.
     * A column that cannot be sorted by is passed over, as the table does.
     */
    public static function forExport(string $search = '', ?string $sort = null): static
    {
        $view = app(static::class);
        $view->tableSearch = $search;
        $view->tableSort = $sort;
        $view->bootedInteractsWithTable();

        return $view;
    }

    public function exportFilename(): string
    {
        return Str::slug((string) static::$title).'-'.today()->toDateString().'.csv';
    }

    /**
     * @return list<string>
     */
    public function exportHeadings(): array
    {
        return array_keys($this->exportColumns());
    }

    /**
     * The rows as the table shows them: searched and sorted, with a last
     * sort by key so that rows that tie keep one order. The view's query
     * runs once, however many rows it has.
     *
     * @return iterable<list<bool|float|int|string|null>>
     */
    public function exportRows(): iterable
    {
        $columns = array_values($this->exportColumns());

        $records = $this->getTableQueryForExport();
        $records->orderBy($records->getModel()->getQualifiedKeyName());

        foreach (app(RecordReader::class)->read($records) as $record) {
            yield array_map(fn (Closure $read): bool|float|int|string|null => $read($record), $columns);
        }
    }
}
