<?php

declare(strict_types=1);

namespace App\Services\Receipts\Data;

/**
 * The next recipients a bulk run would list, and how far through its
 * donors or gifts the page reads. A run lists a page at a time, and the
 * check before a run adds every page up.
 */
final readonly class ReceiptPreflightPage
{
    /**
     * @param  list<ReceiptRecipient>  $recipients
     * @param  int  $alreadyIssued  Statements left out because one is already in force.
     * @param  array{0: string, 1: int}  $through  The last record the page read: what it is ordered by, and its id.
     */
    public function __construct(
        public array $recipients,
        public int $alreadyIssued,
        public array $through,
    ) {}
}
