<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

/**
 * A tool as a model is told of it: its name, what it does, and the JSON
 * Schema of what it takes.
 */
final readonly class ToolSpec
{
    /**
     * @param  array<string, mixed>  $schema
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $schema,
    ) {}
}
