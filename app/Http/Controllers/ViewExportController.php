<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Filament\Pages\ViewsAndReports;
use App\Services\Export\CsvExportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a pinned view under Views & Reports as a CSV file, searched and
 * sorted as its table was when the export was asked for.
 *
 * The file is written as its rows are read, so it is never held whole in
 * memory, and a long view is a slow download and not a page that waits.
 */
final class ViewExportController extends Controller
{
    public function __invoke(Request $request, string $view, CsvExportService $csv): StreamedResponse
    {
        $page = null;

        foreach (ViewsAndReports::VIEWS as $class) {
            if ($class::getSlug() === 'reports/'.$view) {
                $page = $class;
            }
        }

        abort_if($page === null, 404);
        abort_unless($page::canAccess(), 403);

        $sort = $request->query('sort');
        $export = $page::forExport($request->string('search')->toString(), is_string($sort) ? $sort : null);

        return $csv->download(
            $export->exportFilename(),
            $export->exportHeadings(),
            $export->exportRows(),
            CsvExportService::LONG_EXPORT_SECONDS,
        );
    }
}
