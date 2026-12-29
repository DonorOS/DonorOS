<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\ImportMigrationStatus;
use App\Enums\ImportRowStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Models\Gift;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\Data\MigrationReport;
use App\Services\Imports\Data\MigrationRunReport;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a migration would do, and what it did: its runs in order, with what
 * the check found for each and what the import made of them.
 */
final class ImportMigrationReportService
{
    public function __construct(
        private readonly ImportRunService $runs,
        private readonly ImportSourceManager $sources,
        private readonly ImportNoticeService $notices,
    ) {}

    /**
     * The latest migrations, newest first.
     *
     * @return Collection<int, ImportMigration>
     */
    public function recent(int $limit = 5): Collection
    {
        return ImportMigration::query()->with(['createdBy', 'runs'])->latest('id')->limit($limit)->get();
    }

    /**
     * The name a person knows the migration's source by. A source whose
     * extension has since been removed keeps the name it was registered
     * under.
     */
    public function sourceLabel(ImportMigration $migration): string
    {
        return $this->sources->find($migration->source)?->label() ?? Str::headline($migration->source);
    }

    public function report(ImportMigration $migration): MigrationReport
    {
        $isChecked = $migration->status === ImportMigrationStatus::Ready;
        $runs = [];

        foreach ($migration->runs as $run) {
            $runs[] = new MigrationRunReport(
                run: $run,
                state: $this->state($migration, $run),
                progress: $this->progress($run),
                lookAlikes: $isChecked ? $this->lookAlikes($run) : 0,
                amountCents: $this->amountCents($migration, $run),
                // Counted from the rows once the queue has done with the migration, and not while it is at work.
                moreContactDetails: $migration->status->isWorking() ? 0 : $this->runs->moreContactDetailsCount($run),
                unstatedHouseholdRoles: $migration->status->isWorking() ? 0 : $this->runs->unstatedHouseholdRolesCount($run),
                affiliationsLeftOut: $migration->status->isWorking() ? 0 : $this->runs->affiliationsLeftOutCount($run),
            );
        }

        $constituents = array_values(array_filter($runs, fn (MigrationRunReport $report): bool => $report->run->type === ImportType::Constituents));

        return new MigrationReport(
            runs: $runs,
            importable: (int) $migration->runs->sum(fn (ImportRun $run): int => $run->importableCount()),
            issues: (int) $migration->runs->sum('issue_count'),
            lookAlikes: array_sum(array_map(fn (MigrationRunReport $report): int => $report->lookAlikes, $constituents)),
            imported: (int) $migration->runs->sum(fn (ImportRun $run): int => $run->created_count + $run->updated_count),
            skipped: (int) $migration->runs->sum('skipped_count'),
            notImported: (int) $migration->runs->sum(fn (ImportRun $run): int => $run->errorCount()),
            listeners: $isChecked ? $this->notices->forRuns($migration->runs) : null,
            moreContactDetails: array_sum(array_map(fn (MigrationRunReport $report): int => $report->moreContactDetails, $runs)),
            leftOut: $this->leftOut($migration),
            unstatedHouseholdRoles: array_sum(array_map(fn (MigrationRunReport $report): int => $report->unstatedHouseholdRoles, $runs)),
            affiliationsLeftOut: array_sum(array_map(fn (MigrationRunReport $report): int => $report->affiliationsLeftOut, $runs)),
        );
    }

    /**
     * What the source read and left out, across the migration's runs.
     *
     * @return array<string, int>
     */
    private function leftOut(ImportMigration $migration): array
    {
        $counts = [];

        foreach ($migration->runs as $run) {
            foreach ($run->leftOut() as $what => $count) {
                $counts[$what] = ($counts[$what] ?? 0) + $count;
            }
        }

        return $counts;
    }

    /**
     * Where a run stands within its migration, in a word the page turns
     * into a label: a run whose turn has not come is waiting, whatever
     * its own status says.
     */
    private function state(ImportMigration $migration, ImportRun $run): string
    {
        $isCurrent = $migration->currentRun()?->is($run) === true;
        $importHasBegun = in_array($migration->status, [ImportMigrationStatus::Importing, ImportMigrationStatus::Failed], true);

        return match (true) {
            $run->status === ImportRunStatus::Canceled => 'discarded',
            $run->status === ImportRunStatus::Finished => 'imported',
            $run->status === ImportRunStatus::Failed, $isCurrent && $run->hasStopped() => 'stopped',
            $run->status === ImportRunStatus::Importing => 'importing',
            $run->status === ImportRunStatus::Ready => $importHasBegun ? 'waiting' : 'checked',
            $run->status === ImportRunStatus::Checking => 'checking',
            $isCurrent => 'reading',
            default => 'waiting',
        };
    }

    /**
     * How far the queue has got with a run it is working on.
     *
     * @return array{done: int, total: int|null, percent: int}|null
     */
    private function progress(ImportRun $run): ?array
    {
        return match ($run->status) {
            ImportRunStatus::Staging => $this->runs->reading($run),
            ImportRunStatus::Checking, ImportRunStatus::Importing => $this->runs->progress($run),
            default => null,
        };
    }

    /**
     * The new rows of a checked run that look like a record on file. The
     * check leaves a note with each, and with no other new row.
     */
    private function lookAlikes(ImportRun $run): int
    {
        if (! in_array($run->type, [ImportType::Constituents, ImportType::Gifts], true)) {
            return 0;
        }

        return $run->rows()->where('status', ImportRowStatus::New)->whereNotNull('message')->count();
    }

    /**
     * The total of a run of gifts: of its new rows, while they wait to be
     * imported, and of the gifts it recorded, once it has ended. A row
     * that is already on file adds nothing to either. It is not worked
     * out while the queue is at work on the run.
     */
    private function amountCents(ImportMigration $migration, ImportRun $run): ?int
    {
        if ($run->type !== ImportType::Gifts) {
            return null;
        }

        if ($migration->status === ImportMigrationStatus::Ready) {
            // Each engine reads a value out of the row's JSON in its own words.
            return (int) $run->rows()->toBase()
                ->where('status', ImportRowStatus::New)
                ->selectRaw(DB::connection()->getDriverName() === 'pgsql'
                    ? "coalesce(sum(cast(parsed->>'amount_cents' as bigint)), 0) as total"
                    : "coalesce(sum(cast(json_extract(parsed, '$.amount_cents') as integer)), 0) as total")
                ->value('total');
        }

        if (! in_array($run->status, [ImportRunStatus::Finished, ImportRunStatus::Failed], true)) {
            return null;
        }

        return (int) Gift::query()
            ->whereIn('id', ImportRunRow::query()->select('gift_id')->where('import_run_id', $run->id)->where('status', ImportRowStatus::Created))
            ->sum('amount_cents');
    }
}
