<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

/**
 * What a model answered earlier: its words, and the tools it asked for.
 *
 * `payload` is the answer as the provider sent it, in JSON. It is given
 * back only to the provider and model that wrote it, during the question it
 * was written for, and while the instructions and tools are the ones it was
 * written under. Some models refuse their own reasoning in any other case.
 */
final readonly class AssistantSaid
{
    /**
     * @param  list<ToolCall>  $calls
     */
    public function __construct(
        public string $text,
        public array $calls = [],
        public ?string $payload = null,
    ) {}
}
