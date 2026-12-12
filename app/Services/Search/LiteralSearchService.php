<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Searches for text exactly as it was typed.
 *
 * In a LIKE pattern, `%` and `_` are wildcards. Typed into a search box they
 * are ordinary characters: "100%" means the text "100%", and an underscore in
 * an email address is an underscore. Every search the application writes
 * goes through here, so what a person types is never read as a pattern.
 */
final class LiteralSearchService
{
    /**
     * Marks a character in a pattern as literal. The queries name it in an
     * ESCAPE clause, because SQLite has no escape character of its own.
     */
    private const string ESCAPE = '!';

    /**
     * The text with its wildcards and the escape character made literal.
     */
    public function escape(string $text): string
    {
        return str_replace(
            [self::ESCAPE, '%', '_'],
            [self::ESCAPE.self::ESCAPE, self::ESCAPE.'%', self::ESCAPE.'_'],
            $text,
        );
    }

    /**
     * A pattern that matches a value containing the text.
     */
    public function containing(string $text): string
    {
        return '%'.$this->escape(trim($text)).'%';
    }

    /**
     * Keep the rows whose column contains the text, whatever its case.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  'and'|'or'  $boolean
     * @return Builder<TModel>
     */
    public function whereContains(Builder $query, string $column, string $text, string $boolean = 'and'): Builder
    {
        return $query->whereRaw(
            new LiteralMatchExpression($column, self::ESCAPE),
            [$this->containing($text)],
            $boolean,
        );
    }
}
