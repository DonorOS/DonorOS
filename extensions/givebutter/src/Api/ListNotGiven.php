<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Api;

use RuntimeException;

/**
 * Givebutter did not give the list that belongs to one record: the record
 * is gone, or was archived, or the key may not read its list.
 */
final class ListNotGiven extends RuntimeException
{
    public function __construct(string $path, public readonly int $status)
    {
        parent::__construct("Givebutter did not give [GET {$path}] for one record. It answered with status {$status}.");
    }
}
