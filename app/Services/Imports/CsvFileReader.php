<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Exceptions\InvariantViolationException;
use App\Services\Imports\Data\CsvFile;

/**
 * Reads a CSV file as people actually save them: with or without a byte
 * order mark, in UTF-8, UTF-16, or Windows-1252, with any line endings,
 * separated by commas, semicolons, or tabs, and with stray spaces around
 * the values.
 */
final class CsvFileReader
{
    public const int MAX_BYTES = 10 * 1024 * 1024;

    public const int MAX_ROWS = 50_000;

    /**
     * More columns than any export has. Every row is kept at the width of
     * the header row, so a header of a million empty cells would be a
     * million cells for each row below it.
     */
    public const int MAX_COLUMNS = 500;

    private const array DELIMITERS = [',', ';', "\t", '|'];

    /**
     * @throws InvariantViolationException When the file cannot be read as a table with a header.
     */
    public function read(string $contents): CsvFile
    {
        if (strlen($contents) > self::MAX_BYTES) {
            throw new InvariantViolationException('This file is larger than 10 MB. Split it into smaller files and import each one.');
        }

        if (str_starts_with($contents, "PK\x03\x04") || str_starts_with($contents, "\xD0\xCF\x11\xE0")) {
            throw new InvariantViolationException('This looks like a spreadsheet workbook. Save it as CSV from your spreadsheet program, and upload that file.');
        }

        $text = $this->decode($contents);

        if (str_contains($text, "\0")) {
            throw new InvariantViolationException('This file is not a CSV file. Save your spreadsheet as CSV, and upload that file.');
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);

        if (trim($text) === '') {
            throw new InvariantViolationException('This file is empty.');
        }

        $records = $this->records($text, $this->delimiter($text));
        $headers = null;
        $rows = [];

        foreach ($records as $index => $record) {
            $cells = array_map($this->clean(...), $record);

            if (implode('', $cells) === '') {
                continue;
            }

            if ($headers === null) {
                $headers = $this->headers($cells);

                if (count($headers) > self::MAX_COLUMNS) {
                    throw new InvariantViolationException(sprintf(
                        'This file has %s columns. Import up to %s: remove the columns you do not need, and upload it again.',
                        number_format(count($headers)),
                        number_format(self::MAX_COLUMNS),
                    ));
                }

                continue;
            }

            $rows[$index + 1] = array_pad($cells, count($headers), '');
        }

        if ($headers === null || $rows === []) {
            throw new InvariantViolationException('This file has a header row and nothing below it.');
        }

        if (count($rows) > self::MAX_ROWS) {
            throw new InvariantViolationException(sprintf(
                'This file has %s rows. Import up to %s at a time: split the file, and upload each part.',
                number_format(count($rows)),
                number_format(self::MAX_ROWS),
            ));
        }

        return new CsvFile($headers, $rows);
    }

    /**
     * The file as UTF-8, whatever it was saved as.
     */
    private function decode(string $contents): string
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        if (str_starts_with($contents, "\xFF\xFE")) {
            return (string) mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16LE');
        }

        if (str_starts_with($contents, "\xFE\xFF")) {
            return (string) mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16BE');
        }

        return mb_check_encoding($contents, 'UTF-8')
            ? $contents
            : (string) mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
    }

    /**
     * The separator the header row uses most, outside quotation marks.
     */
    private function delimiter(string $text): string
    {
        $header = (string) strtok(ltrim($text, "\n"), "\n");
        $unquoted = (string) preg_replace('/"[^"]*"/', '', $header);
        $best = ',';
        $most = 0;

        foreach (self::DELIMITERS as $delimiter) {
            $count = substr_count($unquoted, $delimiter);

            if ($count > $most) {
                [$best, $most] = [$delimiter, $count];
            }
        }

        return $best;
    }

    /**
     * @return list<list<string>>
     */
    private function records(string $text, string $delimiter): array
    {
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            throw new InvariantViolationException('This file could not be read. Try uploading it again.');
        }

        fwrite($stream, $text);
        rewind($stream);

        $records = [];

        while (($record = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $records[] = array_map(fn (?string $cell): string => (string) $cell, $record);
        }

        fclose($stream);

        return $records;
    }

    /**
     * A cell without the spaces around it. Spaces of every kind count, runs
     * of them become one, and a value a spreadsheet wrapped as ="00123" to
     * keep it as text is unwrapped. So is the apostrophe an export puts
     * before text that starts like a formula, as `CsvExportService` does.
     */
    private function clean(string $cell): string
    {
        $cell = (string) preg_replace('/[\s\x{00A0}\x{2007}\x{202F}\x{200B}\x{FEFF}]+/u', ' ', $cell);
        $cell = trim($cell);

        if (preg_match('/^="(.*)"$/', $cell, $matches) === 1) {
            $cell = trim($matches[1]);
        }

        if (preg_match('/^\'[=+\-@]/', $cell) === 1) {
            $cell = substr($cell, 1);
        }

        return $cell;
    }

    /**
     * The header row, with a name for any column that has none.
     *
     * @param  list<string>  $cells
     * @return list<string>
     */
    private function headers(array $cells): array
    {
        while ($cells !== [] && end($cells) === '') {
            array_pop($cells);
        }

        return array_map(
            fn (string $header, int $index): string => $header === '' ? 'Column '.$this->letter($index) : $header,
            $cells,
            array_keys($cells),
        );
    }

    /**
     * A column's letter in a spreadsheet: A, B, and after Z, AA.
     */
    private function letter(int $index): string
    {
        $letter = '';

        for ($index++; $index > 0; $index = intdiv($index - 1, 26)) {
            $letter = chr(65 + ($index - 1) % 26).$letter;
        }

        return $letter;
    }
}
