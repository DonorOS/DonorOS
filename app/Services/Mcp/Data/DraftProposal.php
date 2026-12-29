<?php

declare(strict_types=1);

namespace App\Services\Mcp\Data;

/**
 * What a tool that drafts would save, in the words of the workspace, for a
 * person to read before they agree to it (RFC 004, section 3).
 */
final readonly class DraftProposal
{
    /**
     * @param  string  $title  What would be saved, naming whom it is about.
     * @param  string  $confirm  What the button that saves it says.
     * @param  array<string, string>  $details  Each value that would be saved, by what it is.
     */
    private function __construct(
        public string $title,
        public string $confirm,
        public array $details,
    ) {}

    /**
     * A value that is not given is left out.
     *
     * @param  array<string, string|null>  $details
     */
    public static function to(string $title, string $confirm, array $details): self
    {
        return new self($title, $confirm, array_filter($details, fn (?string $value): bool => $value !== null && trim($value) !== ''));
    }

    /**
     * @return array{title: string, confirm: string, details: array<string, string>}
     */
    public function toArray(): array
    {
        return ['title' => $this->title, 'confirm' => $this->confirm, 'details' => $this->details];
    }
}
