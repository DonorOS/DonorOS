<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Api;

use DonorOS\Givebutter\Mapping\Record;

/**
 * One page of a list, as Givebutter gave it.
 */
final readonly class Page
{
    /**
     * @param  list<Record>  $records
     * @param  int|null  $total  How many records the whole list holds, when Givebutter says.
     * @param  bool|null  $isLast  Whether any page follows. Null when Givebutter does not say.
     */
    public function __construct(
        public array $records,
        public ?int $total = null,
        public ?bool $isLast = null,
    ) {}
}
