<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

use App\Enums\ImportRowStatus;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\Interaction;

/**
 * What the check found for one row: whether it is new, already on file, or
 * has a problem, the reason in plain words, the row's values as they were
 * read, and the records on file it names.
 */
final readonly class RowFinding
{
    /**
     * @param  array<string, mixed>|null  $values
     */
    private function __construct(
        public ImportRowStatus $status,
        public ?string $message,
        public ?array $values,
        public ?int $constituentId = null,
        public ?int $giftId = null,
        public ?int $fundId = null,
        public ?int $campaignId = null,
        public ?int $interactionId = null,
        public ?string $legacyId = null,
    ) {}

    /**
     * A row that could not be read, so that it has no values. The legacy
     * ID is kept when the row still gave one, for the rows that belong
     * with it.
     */
    public static function unread(string $message, ?string $legacyId = null): self
    {
        return new self(ImportRowStatus::Issue, $message, null, legacyId: $legacyId);
    }

    /**
     * A row that will create a record.
     *
     * @param  array<string, mixed>  $values
     */
    public static function fresh(array $values, Campaign|Constituent|Fund|Gift|Interaction|null ...$records): self
    {
        return self::about(ImportRowStatus::New, null, $values, $records);
    }

    /**
     * A row of a migration that will create a record beside one on file
     * that it looks like. The note says which, for a person to compare the
     * two afterwards.
     *
     * @param  array<string, mixed>  $values
     */
    public static function lookAlike(string $note, array $values, Campaign|Constituent|Fund|Gift|Interaction|null ...$records): self
    {
        return self::about(ImportRowStatus::New, $note, $values, $records);
    }

    /**
     * A row that describes a record on file, or an earlier row of its run.
     *
     * @param  array<string, mixed>  $values
     */
    public static function onFile(string $message, array $values, Campaign|Constituent|Fund|Gift|Interaction|null ...$records): self
    {
        return self::about(ImportRowStatus::Match, $message, $values, $records);
    }

    /**
     * A row with a problem, which is left out of the import.
     *
     * @param  array<string, mixed>|null  $values
     */
    public static function issue(string $message, ?array $values = null, Campaign|Constituent|Fund|Gift|Interaction|null ...$records): self
    {
        return self::about(ImportRowStatus::Issue, $message, $values, $records);
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @param  array<array-key, Campaign|Constituent|Fund|Gift|Interaction|null>  $records
     */
    private static function about(ImportRowStatus $status, ?string $message, ?array $values, array $records): self
    {
        $ids = [];

        foreach ($records as $record) {
            if ($record !== null) {
                $ids[$record::class] = $record->id;
            }
        }

        return new self(
            $status,
            $message,
            $values,
            constituentId: $ids[Constituent::class] ?? null,
            giftId: $ids[Gift::class] ?? null,
            fundId: $ids[Fund::class] ?? null,
            campaignId: $ids[Campaign::class] ?? null,
            interactionId: $ids[Interaction::class] ?? null,
        );
    }
}
