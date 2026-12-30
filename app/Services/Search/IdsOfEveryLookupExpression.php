<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder;

/**
 * A condition that keeps the rows whose id every one of several lookups
 * finds, with the ids handed to PostgreSQL as a list.
 *
 * Written as `id in (lookup)`, PostgreSQL plans the lookup and the table
 * together from its guess of how many ids there will be. For a short word
 * that guess is a large part of the ledger, and it reads the ledger to find
 * a few thousand gifts. An array is worked out first and each id in it is
 * looked up, however many were guessed.
 */
final readonly class IdsOfEveryLookupExpression implements Expression
{
    /**
     * @param  non-empty-list<Builder>  $lookups  Each selects one column of ids.
     */
    public function __construct(
        private string $column,
        private array $lookups,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        $found = [];

        foreach ($this->lookups as $index => $lookup) {
            $found[] = "select * from ({$lookup->toSql()}) as lookup_{$index}";
        }

        return sprintf('%s = any(array(%s))', $grammar->wrap($this->column), implode(' intersect ', $found));
    }

    /**
     * The values the lookups bind, in the order their SQL is written.
     *
     * @return list<mixed>
     */
    public function bindings(): array
    {
        $bindings = [];

        foreach ($this->lookups as $lookup) {
            array_push($bindings, ...$lookup->getBindings());
        }

        return $bindings;
    }
}
