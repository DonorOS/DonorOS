<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Api;

use DonorOS\NeonCrm\Mapping\Record;

/**
 * A page of one of Neon CRM's lists, with how many records and pages the
 * list has in all.
 */
final readonly class Listing
{
    /**
     * @param  list<Record>  $records
     */
    public function __construct(
        public array $records,
        public int $total,
        public int $pages,
    ) {}
}
