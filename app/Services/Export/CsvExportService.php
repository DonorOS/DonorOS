<?php

declare(strict_types=1);

namespace App\Services\Export;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams rows to the browser as a CSV file.
 */
final class CsvExportService
{
    /**
     * @param  list<string>  $headings
     * @param  iterable<array<array-key, scalar|null>>  $rows
     */
    public function download(string $filename, array $headings, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headings, $rows): void {
            $output = fopen('php://output', 'w');

            if ($output === false) {
                return;
            }

            // A heading can be text someone else wrote, as in the rows an
            // import hands back, so it is written as a cell is.
            fputcsv($output, array_map($this->cell(...), $headings), escape: '');

            foreach ($rows as $row) {
                fputcsv($output, array_map($this->cell(...), array_values($row)), escape: '');
            }

            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * A spreadsheet treats a cell that starts with `=`, `+`, `-`, or `@` as a
     * formula. Text that starts that way is prefixed so it stays text.
     * Numbers are left alone.
     */
    private function cell(bool|float|int|string|null $value): string
    {
        $text = match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'Yes' : 'No',
            default => (string) $value,
        };

        if ($text !== '' && ! is_numeric($text) && str_contains("=+-@\t\r", $text[0])) {
            return "'{$text}";
        }

        return $text;
    }
}
