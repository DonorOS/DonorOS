<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Filament\Pages\DataHealth;
use App\Services\Export\CsvExportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the list behind one Data Health check as a CSV file, searched and
 * sorted as its table was when the export was asked for. The file is
 * written as its rows are read.
 */
final class DataHealthExportController extends Controller
{
    public function __invoke(Request $request, string $check, CsvExportService $csv): StreamedResponse
    {
        abort_unless(DataHealth::canAccess(), 403);

        $sort = $request->query('sort');
        $export = DataHealth::forExport($check, $request->string('search')->toString(), is_string($sort) ? $sort : null);

        abort_if($export === null, 404);

        return $csv->download(
            $export->exportFilename(),
            $export->exportHeadings(),
            $export->exportRows(),
            CsvExportService::LONG_EXPORT_SECONDS,
        );
    }
}
