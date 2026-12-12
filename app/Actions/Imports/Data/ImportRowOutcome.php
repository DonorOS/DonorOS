<?php

declare(strict_types=1);

namespace App\Actions\Imports\Data;

use App\Enums\ImportRowStatus;
use App\Models\Constituent;
use App\Models\Gift;

/**
 * What became of one row of an import.
 */
final readonly class ImportRowOutcome
{
    private function __construct(
        public ImportRowStatus $status,
        public string $message,
        public ?int $constituentId = null,
        public ?int $giftId = null,
    ) {}

    public static function created(string $message, ?Constituent $constituent = null, ?Gift $gift = null): self
    {
        return new self(ImportRowStatus::Created, $message, $constituent?->id, $gift?->id);
    }

    public static function updated(string $message, Constituent $constituent): self
    {
        return new self(ImportRowStatus::Updated, $message, $constituent->id);
    }

    public static function skipped(string $message, ?Constituent $constituent = null, ?Gift $gift = null): self
    {
        return new self(ImportRowStatus::Skipped, $message, $constituent?->id, $gift?->id);
    }

    public static function failed(string $message): self
    {
        return new self(ImportRowStatus::Failed, $message);
    }
}
