<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\HouseholdRole;
use App\Enums\ImportRowStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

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

    /**
     * What stands for a row's summary once what its run read was cleared.
     */
    public const string NO_LONGER_KEPT = 'No longer kept';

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
     * A row of a run whose rows were cleared holds neither any longer.
     */
    public function summary(ImportRun $run, ImportRunRow $row): string
    {
        if ($run->rowsAreCleared()) {
            return self::NO_LONGER_KEPT;
        }

        $values = $row->parsed ?? [];

        if ($run->type === ImportType::Constituents) {
            $name = trim((string) ($values['organization_name'] ?? (($values['first_name'] ?? '').' '.($values['last_name'] ?? ''))));

            return $name === '' ? $this->firstCells($row) : $name;
        }

        if ($run->type === ImportType::Funds || $run->type === ImportType::Campaigns) {
            return is_string($values['name'] ?? null) ? $values['name'] : $this->firstCells($row);
        }

        if ($run->type === ImportType::Notes) {
            $words = $values['subject'] ?? $values['body'] ?? null;

            return is_string($words) ? Str::limit($words, 60) : $this->firstCells($row);
        }

        if (! is_int($values['amount_cents'] ?? null) || ! is_string($values['gift_date'] ?? null)) {
            return $this->firstCells($row);
        }

        return $this->money->format($values['amount_cents'], $this->settings->currency())
            .' on '.CarbonImmutable::parse($values['gift_date'])->format('n/j/Y');
    }

    /**
     * How many gifts that passed the check were acknowledged before they
     * were imported. A gift split across rows is one gift, and its first
     * row says whether it was acknowledged.
     */
    public function acknowledgedCount(ImportRun $run): int
    {
        if ($run->type !== ImportType::Gifts) {
            return 0;
        }

        return $run->rows()
            ->whereIn('status', ImportRowStatus::importableValues())
            ->where('parsed->acknowledged', true)
            ->where(fn (Builder $query) => $query
                ->whereNull('source_id')
                ->orWhereNotExists(fn (QueryBuilder $earlier) => $earlier
                    ->from('import_run_rows as earlier')
                    ->whereColumn('earlier.import_run_id', 'import_run_rows.import_run_id')
                    ->whereColumn('earlier.source_id', 'import_run_rows.source_id')
                    ->whereColumn('earlier.row_number', '<', 'import_run_rows.row_number')))
            ->count();
    }

    /**
     * How many constituents that passed the check have more than one
     * email address or phone number where they come from, not counting one
     * given twice. One of each is imported, and these rows say that more
     * were left behind.
     */
    public function moreContactDetailsCount(ImportRun $run): int
    {
        if ($run->type !== ImportType::Constituents) {
            return 0;
        }

        // Saved when the run's rows were cleared of what says so.
        if ($run->more_contact_details_count !== null) {
            return $run->more_contact_details_count;
        }

        return $run->rows()
            ->whereNotIn('status', [ImportRowStatus::Pending, ImportRowStatus::Issue, ImportRowStatus::Failed])
            ->where(fn (Builder $query) => $query->where('parsed->other_emails', true)->orWhere('parsed->other_phones', true))
            ->count();
    }

    /**
     * How many of the households a run brings in have someone whose row
     * does not say how they belong to it. One person may say nothing, and
     * is taken for the primary member when no one else is. Anyone further
     * comes in as another member, whom a joint statement does not name.
     *
     * Once the rows are cleared there is nothing to count, and Data Health
     * lists the people themselves.
     */
    public function unstatedHouseholdRolesCount(ImportRun $run): int
    {
        if ($run->type !== ImportType::Constituents || $run->rowsAreCleared()) {
            return 0;
        }

        $people = $run->rows()
            ->toBase()
            ->whereIn('status', [ImportRowStatus::New, ImportRowStatus::Created])
            ->whereNotNull('parsed->household_key')
            ->select(['parsed->household_key as household_key', 'parsed->household_role as household_role']);

        $households = $run->getConnection()->query()
            ->fromSub($people, 'people')
            ->select('household_key')
            ->groupBy('household_key')
            ->havingRaw('sum(case when household_role is null then 1 else 0 end) > min(case when household_role = ? then 0 else 1 end)', [HouseholdRole::Primary->value]);

        return $run->getConnection()->query()->fromSub($households, 'households')->count();
    }

    /**
     * How many people a run brings in without their role at the organization
     * their row names, because the organization is not on file and is on no
     * earlier row. Once the rows are cleared there is nothing to count.
     */
    public function affiliationsLeftOutCount(ImportRun $run): int
    {
        if ($run->type !== ImportType::Constituents || $run->rowsAreCleared()) {
            return 0;
        }

        return $run->rows()
            ->whereIn('status', [ImportRowStatus::New, ImportRowStatus::Created])
            ->where('parsed->affiliation_left_out', true)
            ->count();
    }

    /**
     * How many rows of a checked file of constituents come in as a record
     * of their own beside a record or an earlier row they look like,
     * because each has a legacy ID of its own. The check leaves a note with
     * each, and with no other new row.
     */
    public function lookAlikesCount(ImportRun $run): int
    {
        if ($run->type !== ImportType::Constituents || $run->status !== ImportRunStatus::Ready || $run->belongsToMigration()) {
            return 0;
        }

        return $run->rows()->where('status', ImportRowStatus::New)->whereNotNull('message')->count();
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
