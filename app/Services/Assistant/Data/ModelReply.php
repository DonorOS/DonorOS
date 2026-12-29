<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

/**
 * What a model answered: words, tools it would use, or both.
 */
final readonly class ModelReply
{
    /**
     * @param  list<ToolCall>  $calls
     * @param  string|null  $payload  The answer as the provider sent it, in JSON, when it is to be given back that way.
     * @param  bool  $cutShort  Whether it ran out of room before it was done.
     * @param  bool  $declined  Whether the provider would not answer.
     */
    public function __construct(
        public string $text,
        public array $calls,
        public TokenUsage $usage,
        public ?string $payload = null,
        public bool $cutShort = false,
        public bool $declined = false,
    ) {}
}
