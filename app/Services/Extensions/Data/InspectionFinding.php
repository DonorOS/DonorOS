<?php

declare(strict_types=1);

namespace App\Services\Extensions\Data;

use App\Enums\ExtensionRule;

/**
 * One rule an extension's files break, and where.
 */
final readonly class InspectionFinding
{
    /**
     * @param  string  $file  The file, from the extension's own directory.
     */
    public function __construct(
        public ExtensionRule $rule,
        public string $file,
        public ?int $line,
        public string $message,
    ) {}

    /**
     * Where the finding is, as an editor reads it.
     */
    public function location(): string
    {
        return $this->line === null ? $this->file : "{$this->file}:{$this->line}";
    }

    /**
     * @return array{rule: string, file: string, line: int|null, message: string}
     */
    public function toArray(): array
    {
        return [
            'rule' => $this->rule->value,
            'file' => $this->file,
            'line' => $this->line,
            'message' => $this->message,
        ];
    }
}
