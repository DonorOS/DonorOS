<?php

declare(strict_types=1);

namespace App\Actions\Imports\Data;

use App\Enums\ImportRowStatus;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\Interaction;

/**
 * What became of one row of an import, and the records it names: the one it
 * created, filled in, or was taken for, and for a gift its donor.
 */
final readonly class ImportRowOutcome
{
    private function __construct(
        public ImportRowStatus $status,
        public string $message,
        public ?int $constituentId = null,
        public ?int $giftId = null,
        public ?int $fundId = null,
        public ?int $campaignId = null,
        public ?int $interactionId = null,
    ) {}

    public static function created(string $message, Campaign|Constituent|Fund|Gift|Interaction|null ...$records): self
    {
        return self::about(ImportRowStatus::Created, $message, $records);
    }

    public static function updated(string $message, Constituent $constituent): self
    {
        return new self(ImportRowStatus::Updated, $message, $constituent->id);
    }

    public static function skipped(string $message, Campaign|Constituent|Fund|Gift|Interaction|null ...$records): self
    {
        return self::about(ImportRowStatus::Skipped, $message, $records);
    }

    public static function failed(string $message): self
    {
        return new self(ImportRowStatus::Failed, $message);
    }

    /**
     * @param  array<array-key, Campaign|Constituent|Fund|Gift|Interaction|null>  $records
     */
    private static function about(ImportRowStatus $status, string $message, array $records): self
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
            constituentId: $ids[Constituent::class] ?? null,
            giftId: $ids[Gift::class] ?? null,
            fundId: $ids[Fund::class] ?? null,
            campaignId: $ids[Campaign::class] ?? null,
            interactionId: $ids[Interaction::class] ?? null,
        );
    }
}
