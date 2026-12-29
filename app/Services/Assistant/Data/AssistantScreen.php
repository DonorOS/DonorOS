<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

use App\Enums\AssistantArea;

/**
 * The screen a person is on when they ask: its area, what it is called,
 * and the record it shows, by id alone. Nothing about the record itself is
 * sent to an AI provider until a question calls for it.
 */
final readonly class AssistantScreen
{
    /**
     * The records a screen can show, and what each is called in words.
     */
    public const array RECORDS = [
        'constituent' => 'constituent (donor)',
        'gift' => 'gift',
        'gift_batch' => 'gift batch',
    ];

    public function __construct(
        public AssistantArea $area,
        public string $title,
        public ?string $recordType = null,
        public ?int $recordId = null,
        public ?string $extension = null,
    ) {}

    /**
     * What the assistant is told of the screen, with the question.
     */
    public function describe(): string
    {
        $record = $this->recordType === null || $this->recordId === null
            ? ''
            : ', showing the '.self::RECORDS[$this->recordType]." with id {$this->recordId}";

        return "The person is on the screen \"{$this->title}\"{$record}.";
    }

    /**
     * @return array{area: string, title: string, record_type: string|null, record_id: int|null, extension: string|null}
     */
    public function toArray(): array
    {
        return [
            'area' => $this->area->value,
            'title' => $this->title,
            'record_type' => $this->recordType,
            'record_id' => $this->recordId,
            'extension' => $this->extension,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $screen
     */
    public static function fromArray(array $screen): self
    {
        $type = $screen['record_type'] ?? null;
        $id = $screen['record_id'] ?? null;
        $hasRecord = is_string($type) && isset(self::RECORDS[$type]) && is_int($id);

        return new self(
            AssistantArea::tryFrom((string) ($screen['area'] ?? '')) ?? AssistantArea::Overview,
            (string) ($screen['title'] ?? AssistantArea::Overview->getLabel()),
            $hasRecord ? $type : null,
            $hasRecord ? $id : null,
            is_string($screen['extension'] ?? null) ? $screen['extension'] : null,
        );
    }
}
