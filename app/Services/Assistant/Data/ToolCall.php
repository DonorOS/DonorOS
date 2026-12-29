<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

/**
 * One use of a tool a model asked for, under the id the provider gave it.
 */
final readonly class ToolCall
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $arguments,
    ) {}

    /**
     * @return array{id: string, name: string, arguments: array<string, mixed>}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'arguments' => $this->arguments];
    }

    /**
     * @param  array<array-key, mixed>  $call
     */
    public static function fromArray(array $call): self
    {
        /** @var array<string, mixed> $arguments */
        $arguments = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];

        return new self((string) ($call['id'] ?? ''), (string) ($call['name'] ?? ''), $arguments);
    }
}
