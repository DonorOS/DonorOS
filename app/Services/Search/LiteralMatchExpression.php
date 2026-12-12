<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;

/**
 * A condition that compares a column with one bound pattern, ignoring case
 * and naming the character that makes a wildcard literal.
 *
 * SQLite has no escape character unless one is named, and PostgreSQL needs
 * `ilike` to ignore case, so the condition is written for the database it
 * runs on.
 */
final readonly class LiteralMatchExpression implements Expression
{
    public function __construct(
        private string $column,
        private string $escape,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        return sprintf(
            "%s %s ? escape '%s'",
            $grammar->wrap($this->column),
            $grammar instanceof PostgresGrammar ? 'ilike' : 'like',
            $this->escape,
        );
    }
}
