<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Data;

/**
 * A subscription as Authorize.net reports it. Its amount is the text
 * Authorize.net sent, and becomes cents elsewhere.
 */
final readonly class Subscription
{
    /**
     * The statuses of a subscription that will not charge again.
     */
    private const array ENDED = ['canceled', 'terminated', 'expired'];

    public function __construct(
        public string $id,
        public ?string $status,
        public ?string $amount,
        public ?string $intervalLength,
        public ?string $intervalUnit,
    ) {}

    /**
     * Read the subscription in the answer to `ARBGetSubscriptionRequest`.
     * Null when the answer holds none.
     */
    public static function fromReply(Reply $reply, string $id): ?self
    {
        if (! $reply->has('subscription')) {
            return null;
        }

        return new self(
            id: $id,
            status: $reply->text('subscription.status'),
            amount: $reply->text('subscription.amount'),
            intervalLength: $reply->text('subscription.paymentSchedule.interval.length'),
            intervalUnit: $reply->text('subscription.paymentSchedule.interval.unit'),
        );
    }

    public function hasEnded(): bool
    {
        return in_array($this->status, self::ENDED, true);
    }
}
