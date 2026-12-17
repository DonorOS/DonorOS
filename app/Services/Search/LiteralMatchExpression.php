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
 * SQLite has no escape character unless one is named, and its `like`
 * already ignores case. PostgreSQL's does not, so there both sides are
 * lowercased: that is how Filament's own search compares too, so one
 * trigram index on `lower(column)` serves both.
 */
final readonly class LiteralMatchExpression implements Expression
{
    public function __construct(
        private string $column,
        private string $escape,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        $column = $grammar->wrap($this->column);

        return $grammar instanceof PostgresGrammar
            ? sprintf("lower(%s) like lower(?) escape '%s'", $column, $this->escape)
            : sprintf("%s like ? escape '%s'", $column, $this->escape);
    }
}
