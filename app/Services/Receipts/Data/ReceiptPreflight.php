<?php

declare(strict_types=1);

namespace App\Services\Receipts\Data;

use App\Enums\ReceiptChannel;

/**
 * What a bulk run would do, before it does anything: who would be emailed,
 * who needs a printed copy, and who cannot be sent a receipt yet.
 */
final readonly class ReceiptPreflight
{
    /**
     * @param  list<ReceiptRecipient>  $recipients
     * @param  int  $alreadyIssued  Statements left out because one is already in force.
     * @param  bool  $isBrokenDown  False for a run too large to break down before it starts, which lists no recipient.
     */
    public function __construct(
        public array $recipients,
        public int $alreadyIssued = 0,
        public bool $isBrokenDown = true,
    ) {}

    /**
     * A run too large to break down before it starts. The run counts how
     * each receipt went out as it works.
     */
    public static function notBrokenDown(): self
    {
        return new self([], isBrokenDown: false);
    }

    public function count(ReceiptChannel $channel): int
    {
        return count($this->in($channel));
    }

    /**
     * How many receipts can be issued and sent.
     */
    public function sendable(): int
    {
        return $this->count(ReceiptChannel::Email) + $this->count(ReceiptChannel::Print);
    }

    /**
     * @return list<ReceiptRecipient>
     */
    public function in(ReceiptChannel $channel): array
    {
        return array_values(array_filter(
            $this->recipients,
            fn (ReceiptRecipient $recipient): bool => $recipient->plan->channel === $channel,
        ));
    }
}
