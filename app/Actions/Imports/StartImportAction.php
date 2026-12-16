<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Imports\Data\ImportOptionsData;
use App\Contracts\Imports\ProvidesHeaderPresets;
use App\Enums\ImportDateOrder;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\User;
use App\Services\Imports\CsvFileReader;
use App\Services\Imports\Data\CsvFile;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportMatcher;
use App\Services\Imports\ImportSourceManager;
use App\Services\Imports\ImportValueParser;
use Illuminate\Support\Facades\DB;

/**
 * Takes an uploaded CSV file and stages it: the run, the field each column
 * most likely holds, and every row as it was uploaded. No constituent or
 * gift is touched.
 */
final class StartImportAction
{
    private const int ROWS_PER_INSERT = 500;

    public function __construct(
        private readonly CsvFileReader $reader,
        private readonly ImportFieldCatalog $catalog,
        private readonly ImportValueParser $parser,
        private readonly ImportSourceManager $sources,
    ) {}

    /**
     * @param  string  $referenceSource  The name the file's legacy IDs are kept under: the one uploaded files share, or another system's, for a file that comes from it.
     *
     * @throws InvariantViolationException When the file cannot be read as a table with a header.
     */
    public function handle(
        ImportType $type,
        string $filename,
        string $contents,
        ?User $startedBy = null,
        string $referenceSource = ImportMatcher::SOURCE,
    ): ImportRun {
        if (! ImportMatcher::isSource($referenceSource)) {
            throw new InvariantViolationException('Choose where the IDs in this file come from.');
        }

        $file = $this->reader->read($contents);

        return DB::transaction(function () use ($type, $filename, $file, $startedBy, $referenceSource): ImportRun {
            $earlier = $this->earlierRun($type, $file->headers);
            $mapping = $earlier === null
                ? $this->catalog->suggest($type, $file->headers, $this->presets($type, $referenceSource))
                : $earlier->mapping;

            $run = ImportRun::create([
                'type' => $type,
                'reference_source' => $referenceSource,
                'original_filename' => mb_substr(basename($filename), 0, 255),
                'headers' => $file->headers,
                'mapping' => $mapping,
                'options' => $earlier === null ? $this->options($file, $mapping) : $earlier->options,
                'created_by' => $startedBy?->id,
            ]);

            $run->forceFill(['row_count' => count($file->rows)])->save();

            foreach (array_chunk($file->rows, self::ROWS_PER_INSERT, preserve_keys: true) as $rows) {
                ImportRunRow::query()->insert(array_map(fn (array $cells, int $number): array => [
                    'import_run_id' => $run->id,
                    'row_number' => $number,
                    'cells' => json_encode($cells, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'status' => 'pending',
                ], $rows, array_keys($rows)));
            }

            return $run;
        });
    }

    /**
     * The headers the files of a system use, when the file's IDs are kept
     * under that system's name and its source knows them.
     *
     * @return array<string, list<string>>
     */
    private function presets(ImportType $type, string $referenceSource): array
    {
        $source = $this->sources->forReferenceSource($referenceSource);

        return $source instanceof ProvidesHeaderPresets ? $source->headerPresets($type) : [];
    }

    /**
     * The last import of a file with these same columns that was checked.
     * A file that is uploaded again, corrected, keeps the choices made for
     * it the first time.
     *
     * @param  list<string>  $headers
     */
    private function earlierRun(ImportType $type, array $headers): ?ImportRun
    {
        return ImportRun::query()
            ->where('type', $type)
            ->where('source', ImportRun::CSV)
            ->whereNotNull('checked_at')
            ->latest('id')
            ->limit(20)
            ->get()
            ->first(fn (ImportRun $run): bool => $run->headers === $headers);
    }

    /**
     * The choices a new import starts with. The order of day and month is
     * read from the dates in the file where they say.
     *
     * @param  array<int, string>  $mapping
     * @return array<string, mixed>
     */
    private function options(CsvFile $file, array $mapping): array
    {
        $dateColumns = array_keys(array_intersect($mapping, ['gift_date', 'starts_on', 'ends_on', 'occurred_on']));
        $dates = [];

        foreach ($file->rows as $cells) {
            foreach ($dateColumns as $column) {
                $dates[] = $cells[$column] ?? '';
            }
        }

        $dateOrder = $this->parser->dateOrder($dates);

        return (new ImportOptionsData(dateOrder: $dateOrder ?? ImportDateOrder::MonthFirst))->toArray();
    }
}
