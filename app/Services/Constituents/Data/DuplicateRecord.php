<?php

declare(strict_types=1);

namespace App\Services\Constituents\Data;

use App\Models\Constituent;
use Carbon\CarbonImmutable;

/**
 * One of two records being compared, with what a person needs to tell
 * them apart and to choose which to keep.
 */
final readonly class DuplicateRecord
{
    /**
     * @param  list<string>  $emails  The primary address first.
     * @param  list<string>  $phones  The primary number first.
     * @param  list<string>  $addressLines  Where mail goes: the record's own address, or the household's.
     * @param  int  $lifetimeCents  Hard credit in the organization's currency.
     */
    public function __construct(
        public Constituent $constituent,
        public array $emails,
        public array $phones,
        public array $addressLines,
        public int $lifetimeCents,
        public ?CarbonImmutable $lastGiftOn,
    ) {}
}
