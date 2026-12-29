<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

/**
 * One request to a model, in no provider's own terms.
 */
final readonly class ModelRequest
{
    /**
     * The most a model may write in one answer, its reasoning included.
     */
    public const int MAX_TOKENS = 8_000;

    /**
     * @param  list<ToolSpec>  $tools
     * @param  list<PersonSaid|AssistantSaid|ToolAnswered>  $transcript  From a person's question, the oldest first.
     * @param  bool  $mayUseTools  False on the last step a question is given, so that the model answers with what it has.
     */
    public function __construct(
        public string $instructions,
        public array $tools,
        public array $transcript,
        public AssistantScreen $screen,
        public bool $mayUseTools = true,
        public int $maxTokens = self::MAX_TOKENS,
    ) {}
}
