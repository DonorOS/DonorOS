<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Imports\Data\ImportOptionsData;
use App\Contracts\Imports\ImportSource;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Jobs\StageImportRun;
use App\Models\ImportRun;
use App\Models\User;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportSourceManager;
use Illuminate\Support\Facades\DB;

/**
 * Begins an import of one kind of record from a source. The run is
 * recorded with the fields the source's rows carry, and its rows are then
 * read on the queue, a page at a time. Nothing is asked of the source here,
 * and no record is touched.
 */
final class StartSourceImportAction
{
    public function __construct(
        private readonly ImportSourceManager $sources,
        private readonly ImportFieldCatalog $catalog,
    ) {}

    /**
     * Record the run and queue the reading of its first page.
     *
     * @throws InvariantViolationException
     */
    public function handle(string $source, ImportType $type, ?User $startedBy = null): ImportRun
    {
        $run = DB::transaction(fn (): ImportRun => $this->record($source, $type, $startedBy));

        StageImportRun::dispatch($run)->afterCommit();

        return $run;
    }

    /**
     * Record the run and leave it to be read when its turn comes.
     *
     * @param  array<string, mixed>  $options  Choices the run starts with, in place of the usual ones.
     *
     * @throws InvariantViolationException
     */
    public function record(string $source, ImportType $type, ?User $startedBy = null, array $options = []): ImportRun
    {
        $source = $this->source($source);

        if (! in_array($type, $source->recordTypes(), true)) {
            throw new InvariantViolationException("{$source->label()} has no {$type->noun(2)} to import.");
        }

        if (! $source->isConnected()) {
            $variables = implode(', ', $source->connectionSettings()->variables);

            throw new InvariantViolationException(
                "{$source->label()} is not connected.".($variables === '' ? '' : " Set {$variables} in the environment, and try again."),
            );
        }

        $headers = $this->headers($source, $type);

        // Each column holds the field it is named for, so there is nothing for a person to match.
        $this->catalog->validate($type, $headers, count($headers));

        return DB::transaction(function () use ($source, $type, $startedBy, $headers, $options): ImportRun {
            $run = ImportRun::create([
                'type' => $type,
                'source' => $source->key(),
                'reference_source' => $this->sources->referenceSource($source),
                'original_filename' => mb_substr("{$source->label()}: {$type->getLabel()}", 0, 255),
                'headers' => $headers,
                'mapping' => $headers,
                'options' => [...(new ImportOptionsData)->toArray(), ...$options],
                'created_by' => $startedBy?->id,
            ]);

            $run->forceFill(['status' => ImportRunStatus::Staging])->save();

            return $run;
        });
    }

    /**
     * @throws InvariantViolationException
     */
    private function source(string $key): ImportSource
    {
        foreach ($this->sources->available() as $source) {
            if ($source->key() === $key) {
                return $source;
            }
        }

        throw new InvariantViolationException('DonorOS cannot read from that source here. Check that its extension is installed and enabled.');
    }

    /**
     * The fields the source's rows carry, in the order an import lists
     * them. A field an import does not read is refused: its values would
     * be dropped without a word.
     *
     * @return list<string>
     *
     * @throws InvariantViolationException
     */
    private function headers(ImportSource $source, ImportType $type): array
    {
        $fields = $source->fields($type);
        $known = $this->catalog->keys($type);
        $unknown = array_values(array_diff($fields, $known));

        if ($unknown !== []) {
            throw new InvariantViolationException(
                "{$source->label()} gives a field that an import of {$type->noun(2)} does not read: ".implode(', ', $unknown).'. Its extension may be built for another version of DonorOS.',
            );
        }

        return array_values(array_intersect($known, $fields));
    }
}
