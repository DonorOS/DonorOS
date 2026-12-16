<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Data;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * A transaction as Authorize.net reports it when asked. A notification
 * names a transaction and little else, so this is where a payment's
 * amount, status, and invoice number come from.
 *
 * Amounts are the text Authorize.net sent, and become cents elsewhere.
 */
final readonly class Transaction
{
    public const string PAYMENT = 'authCaptureTransaction';

    public const string REFUND = 'refundTransaction';

    /**
     * The statuses of a payment that has been taken.
     */
    private const array TAKEN = ['capturedPendingSettlement', 'pendingFinalSettlement', 'settledSuccessfully', 'approvedReview'];

    /**
     * The statuses of a payment that waits for a person at Authorize.net.
     */
    private const array HELD = ['FDSPendingReview', 'FDSAuthorizedPendingReview', 'underReview'];

    /**
     * The statuses of a charge that Authorize.net tried and did not take.
     */
    private const array FAILED = ['declined', 'generalError', 'communicationError', 'failedReview', 'settlementError'];

    /**
     * The statuses of a refund that has been made.
     */
    private const array RETURNED = ['refundPendingSettlement', 'refundSettledSuccessfully'];

    public function __construct(
        public string $id,
        public string $type,
        public string $status,
        public ?string $responseCode,
        public ?string $reasonCode,
        public ?string $invoiceNumber,
        public ?string $refersTo,
        public ?string $subscriptionId,
        public ?int $paymentNumber,
        public ?string $authAmount,
        public ?string $settleAmount,
        public ?CarbonImmutable $submittedAt,
        public bool $wasPaidByCard,
        public ?string $email,
        public ?string $payerName,
    ) {}

    /**
     * Read the transaction in the answer to `getTransactionDetailsRequest`.
     * Null when the answer holds none that can be used.
     *
     * @param  string  $timezone  The time zone times are kept in.
     */
    public static function fromReply(Reply $reply, string $timezone): ?self
    {
        $id = $reply->text('transaction.transId');
        $type = $reply->text('transaction.transactionType');
        $status = $reply->text('transaction.transactionStatus');

        if ($id === null || $type === null || $status === null || preg_match('/^[0-9]{1,20}$/', $id) !== 1) {
            return null;
        }

        $paymentNumber = $reply->text('transaction.subscription.payNum');
        $payerName = trim($reply->text('transaction.billTo.firstName').' '.$reply->text('transaction.billTo.lastName'));

        return new self(
            id: $id,
            type: $type,
            status: $status,
            responseCode: $reply->text('transaction.responseCode'),
            reasonCode: $reply->text('transaction.responseReasonCode'),
            invoiceNumber: $reply->text('transaction.order.invoiceNumber'),
            refersTo: self::identifier($reply->text('transaction.refTransId')),
            subscriptionId: self::identifier($reply->text('transaction.subscription.id')),
            paymentNumber: $paymentNumber !== null && ctype_digit($paymentNumber) ? (int) $paymentNumber : null,
            authAmount: $reply->text('transaction.authAmount'),
            settleAmount: $reply->text('transaction.settleAmount'),
            submittedAt: self::time($reply->text('transaction.submitTimeUTC'), $timezone),
            wasPaidByCard: $reply->has('transaction.payment.creditCard') || $reply->has('transaction.payment.tokenInformation'),
            email: $reply->text('transaction.customer.email'),
            payerName: $payerName === '' ? null : $payerName,
        );
    }

    public function isPayment(): bool
    {
        return $this->type === self::PAYMENT;
    }

    public function isRefund(): bool
    {
        return $this->type === self::REFUND;
    }

    /**
     * Whether the payment was approved and taken.
     */
    public function wasTaken(): bool
    {
        return $this->responseCode === '1' && in_array($this->status, self::TAKEN, true);
    }

    /**
     * Whether Authorize.net is holding the payment for review.
     */
    public function isHeld(): bool
    {
        return $this->responseCode === '4' || in_array($this->status, self::HELD, true);
    }

    /**
     * Whether Authorize.net tried the charge and did not take it: the card
     * was declined, or the charge ended in an error.
     */
    public function hasFailed(): bool
    {
        return ! $this->wasTaken()
            && ! $this->isHeld()
            && ! $this->isVoided()
            && (in_array($this->responseCode, ['2', '3'], true) || in_array($this->status, self::FAILED, true));
    }

    /**
     * Whether the refund was approved and made.
     */
    public function wasReturned(): bool
    {
        return $this->responseCode === '1' && in_array($this->status, self::RETURNED, true);
    }

    public function isVoided(): bool
    {
        return $this->status === 'voided';
    }

    /**
     * Authorize.net's name for the status, when it is safe to repeat.
     */
    public function statusName(): string
    {
        return preg_match('/^[A-Za-z]{1,40}$/', $this->status) === 1 ? $this->status : 'unknown';
    }

    private static function identifier(?string $value): ?string
    {
        return $value !== null && preg_match('/^[0-9]{1,20}$/', $value) === 1 && $value !== '0' ? $value : null;
    }

    private static function time(?string $utc, string $timezone): ?CarbonImmutable
    {
        if ($utc === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($utc, 'UTC')->setTimezone($timezone);
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
