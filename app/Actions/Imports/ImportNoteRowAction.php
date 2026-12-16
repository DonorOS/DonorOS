<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Imports\Data\ImportRowOutcome;
use App\Actions\Interactions\Data\InteractionData;
use App\Actions\Interactions\LogInteractionAction;
use App\Enums\InteractionType;
use App\Exceptions\InvariantViolationException;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\ImportMatcher;
use Illuminate\Support\Facades\DB;

/**
 * Imports one row of a file of notes as a note, call, meeting, or email on
 * a constituent's timeline, through `LogInteractionAction`. The person who
 * started the import is its author here: who wrote it first belongs in
 * its text.
 */
final class ImportNoteRowAction
{
    public function __construct(
        private readonly ImportMatcher $matcher,
        private readonly KeepLegacyIdAction $legacyId,
        private readonly LogInteractionAction $log,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(ImportRun $run, ImportRunRow $row): ImportRowOutcome
    {
        return DB::transaction(function () use ($run, $row): ImportRowOutcome {
            $values = $row->parsed ?? [];
            $source = $run->reference_source;
            $legacyId = $values['legacy_id'] ?? null;
            $onFile = is_string($legacyId) ? $this->matcher->note($legacyId, $source) : null;

            if ($onFile !== null) {
                return ImportRowOutcome::skipped('Already on file.', $onFile->constituent, $onFile);
            }

            $about = $this->matcher->donor($values, $source, byIdAlone: $run->belongsToMigration());

            if (is_string($about)) {
                // In a migration the constituent passed the check as a row of the constituents, and that row was then refused.
                return ImportRowOutcome::failed($run->belongsToMigration() && is_string($values['constituent_legacy_id'] ?? null)
                    ? "The constituent, \"{$values['constituent_legacy_id']}\", was not imported, so this note was not either."
                    : $about);
            }

            $interaction = $this->log->handle(new InteractionData(
                type: InteractionType::from((string) $values['type']),
                constituent: $about,
                subject: $values['subject'] ?? null,
                body: $values['body'] ?? null,
                occurredAt: (string) $values['occurred_on'],
                author: $run->createdBy,
            ));

            $this->legacyId->handle($interaction, $source, $legacyId);

            return ImportRowOutcome::created("Logged for {$about->display_name}.", $about, $interaction);
        });
    }
}
