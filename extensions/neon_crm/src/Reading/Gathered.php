<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use App\Contracts\Imports\Data\SourcePage;
use DonorOS\NeonCrm\Mapping\Mapped;

/**
 * What a page has come to so far: its rows, and how many records were read
 * and left out, by what they are.
 */
final class Gathered
{
    /**
     * @var list<array<string, string>>
     */
    private array $rows = [];

    /**
     * @var array<string, int>
     */
    private array $leftOut = [];

    public function add(Mapped $mapped): void
    {
        array_push($this->rows, ...$mapped->rows);

        foreach ($mapped->leftOut as $what => $count) {
            $this->leaveOut($what, $count);
        }
    }

    public function leaveOut(string $what, int $count = 1): void
    {
        if ($count > 0) {
            $this->leftOut[$what] = ($this->leftOut[$what] ?? 0) + $count;
        }
    }

    /**
     * @param  array<string, mixed>|null  $next
     */
    public function page(?array $next, ?int $total = null): SourcePage
    {
        return new SourcePage(rows: $this->rows, next: $next, total: $total, leftOut: $this->leftOut);
    }
}
