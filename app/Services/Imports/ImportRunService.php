<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\ImportRowStatus;
use App\Enums\ImportType;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;
use Generator;

/**
 * What the import pages show about a run: a few values from each column,
 * how far the queue has got, what each row is about, and the rows to fix.
 */
final class ImportRunService
{
    /**
     * The column the reason is written under in the file of rows to fix.
     */
    public const string ERROR_COLUMN = 'import_error';

    private const int ROWS_SAMPLED = 200;

    public function __construct(
        private readonly MoneyService $money,
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * A few different values from each column, by the column's position,
     * for someone to recognize the column by.
     *
     * @return array<int, list<string>>
     */
    public function samples(ImportRun $run, int $limit = 5): array
    {
        $samples = array_fill(0, count($run->headers), []);

        foreach ($run->rows()->orderBy('row_number')->limit(self::ROWS_SAMPLED)->pluck('cells') as $cells) {
            foreach ($samples as $column => $values) {
                $value = is_array($cells) ? (string) ($cells[$column] ?? '') : '';

                if ($value !== '' && count($values) < $limit && ! in_array($value, $values, true)) {
                    $samples[$column][] = mb_strimwidth($value, 0, 40, '…');
                }
            }
        }

        return $samples;
    }

    /**
     * How far the queue has got with the run's check or its import.
     *
     * @return array{done: int, total: int, percent: int}
     */
    public function progress(ImportRun $run): array
    {
        $total = $run->started_at === null ? $run->row_count : $run->importableCount();
        $done = min($run->processed_count, $total);

        return ['done' => $done, 'total' => $total, 'percent' => $total === 0 ? 0 : intdiv($done * 100, $total)];
    }

    /**
     * How far the reading of a source has got: the rows staged so far, out
     * of how many the source said it holds, when it has said.
     *
     * @return array{done: int, total: int|null, percent: int}
     */
    public function reading(ImportRun $run): array
    {
        $total = $run->sourceTotal();
        $done = $total === null ? $run->row_count : min($run->row_count, $total);

        return ['done' => $done, 'total' => $total, 'percent' => $total === null || $total === 0 ? 0 : intdiv($done * 100, $total)];
    }

    /**
     * What a row is about: the name it gives, or a gift's amount and date.
     */
    public function summary(ImportRun $run, ImportRunRow $row): string
    {
        $values = $row->parsed ?? [];

        if ($run->type === ImportType::Constituents) {
            $name = trim((string) ($values['organization_name'] ?? (($values['first_name'] ?? '').' '.($values['last_name'] ?? ''))));

            return $name === '' ? $this->firstCells($row) : $name;
        }

        if ($run->type === ImportType::Funds || $run->type === ImportType::Campaigns) {
            return is_string($values['name'] ?? null) ? $values['name'] : $this->firstCells($row);
        }

        if (! is_int($values['amount_cents'] ?? null) || ! is_string($values['gift_date'] ?? null)) {
            return $this->firstCells($row);
        }

        return $this->money->format($values['amount_cents'], $this->settings->currency())
            .' on '.CarbonImmutable::parse($values['gift_date'])->format('n/j/Y');
    }

    /**
     * How many rows that passed the check are gifts acknowledged before
     * they were imported.
     */
    public function acknowledgedCount(ImportRun $run): int
    {
        return $run->type === ImportType::Gifts
            ? $run->rows()->whereIn('status', ImportRowStatus::importableValues())->where('parsed->acknowledged', true)->count()
            : 0;
    }

    /**
     * @return list<string>
     */
    public function errorHeadings(ImportRun $run): array
    {
        return $this->errorColumn($run) === null ? [...$run->headers, self::ERROR_COLUMN] : $run->headers;
    }

    /**
     * The rows that were not imported, as they were uploaded, each with the
     * reason in its last column. A file that already has that column, from
     * an earlier import, has it written over.
     *
     * @return Generator<int, list<string>>
     */
    public function errorRows(ImportRun $run): Generator
    {
        $width = count($run->headers);
        $errorColumn = $this->errorColumn($run) ?? $width;

        foreach ($run->rows()->whereIn('status', ImportRowStatus::errorValues())->orderBy('row_number')->lazy() as $row) {
            $cells = array_pad(array_slice($row->cells, 0, $width), $width, '');
            $cells[$errorColumn] = (string) $row->message;

            yield array_values($cells);
        }
    }

    public function errorFilename(ImportRun $run): string
    {
        $name = $run->isFromSource() ? "{$run->source}-{$run->type->value}" : pathinfo($run->original_filename, PATHINFO_FILENAME);

        return "{$name}-rows-to-fix.csv";
    }

    private function errorColumn(ImportRun $run): ?int
    {
        foreach ($run->headers as $column => $header) {
            if (mb_strtolower($header) === self::ERROR_COLUMN) {
                return $column;
            }
        }

        return null;
    }

    private function firstCells(ImportRunRow $row): string
    {
        return mb_strimwidth(implode(', ', array_slice(array_filter($row->cells, fn (string $cell): bool => $cell !== ''), 0, 3)), 0, 60, '…');
    }
}
