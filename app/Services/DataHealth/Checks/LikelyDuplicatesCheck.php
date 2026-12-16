<?php

declare(strict_types=1);

namespace App\Services\DataHealth\Checks;

use App\Enums\DuplicateConfidence;
use App\Models\Constituent;
use App\Services\Constituents\DuplicateConstituentService;
use App\Services\DataHealth\DataHealthCheck;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pairs of records that are likely one person or organization entered
 * twice. It counts pairs, which are reviewed two at a time.
 */
final class LikelyDuplicatesCheck implements DataHealthCheck
{
    public const string KEY = 'likely-duplicates';

    public function __construct(
        private readonly DuplicateConstituentService $duplicates,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Likely duplicates';
    }

    public function description(): string
    {
        return 'Pairs of records that share a name with an email address, a phone number, or a street address, and may be one donor entered twice.';
    }

    public function count(): int
    {
        return $this->duplicates->count(DuplicateConfidence::Likely);
    }

    public function query(): Builder
    {
        return $this->duplicates->candidates(DuplicateConfidence::Likely);
    }

    public function detailLabel(): ?string
    {
        return null;
    }

    public function detail(Constituent $constituent): ?string
    {
        return null;
    }
}
