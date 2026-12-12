<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Enums\Ability;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Pages\ViewsAndReports;
use App\Services\Export\CsvExportService;
use Closure;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A pinned operational view: one query from `OperationalViewService`, shown
 * as a table and exported as CSV in the order and search the table shows.
 * A view adds no rules of its own.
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
                ->action(fn (CsvExportService $csv): StreamedResponse => $csv->download(
                    $this->exportFilename(),
                    array_keys($this->exportColumns()),
                    $this->exportRows(),
                )),
        ];
    }

    public function exportFilename(): string
    {
        return Str::slug((string) static::$title).'-'.today()->toDateString().'.csv';
    }

    /**
     * @return iterable<list<bool|float|int|string|null>>
     */
    private function exportRows(): iterable
    {
        $columns = array_values($this->exportColumns());

        // The rows as the table shows them: searched and sorted. A last sort
        // by key makes the order total, so reading in chunks never repeats
        // or skips a row.
        $records = $this->getTableQueryForExport();
        $records->orderBy($records->getModel()->getQualifiedKeyName());

        foreach ($records->lazy(200) as $record) {
            yield array_map(fn (Closure $read): bool|float|int|string|null => $read($record), $columns);
        }
    }
}
