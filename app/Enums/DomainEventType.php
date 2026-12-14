<?php

declare(strict_types=1);

namespace App\Enums;

use App\Contracts\Events\DomainEvent;
use App\Events\BatchClosed;
use App\Events\BatchPosted;
use App\Events\ConstituentCreated;
use App\Events\ConstituentMerged;
use App\Events\ConstituentUpdated;
use App\Events\GiftAdjusted;
use App\Events\GiftPosted;
use App\Events\GiftReversed;
use App\Events\McpInvocationRecorded;
use App\Events\ReceiptIssued;
use App\Events\ReceiptVoided;
use App\Events\RecurringPlanCanceled;
use App\Events\RecurringPlanCreated;
use App\Events\RecurringPlanPaymentFailed;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * The events the core raises, by the name each is known by outside the
 * application. A name never changes once it is released.
 */
enum DomainEventType: string implements HasDescription, HasLabel
{
    case GiftPosted = 'gift.posted';
    case GiftReversed = 'gift.reversed';
    case GiftAdjusted = 'gift.adjusted';
    case BatchClosed = 'batch.closed';
    case BatchPosted = 'batch.posted';
    case ReceiptIssued = 'receipt.issued';
    case ReceiptVoided = 'receipt.voided';
    case ConstituentCreated = 'constituent.created';
    case ConstituentUpdated = 'constituent.updated';
    case ConstituentMerged = 'constituent.merged';
    case RecurringPlanCreated = 'recurring_plan.created';
    case RecurringPlanPaymentFailed = 'recurring_plan.payment_failed';
    case RecurringPlanCanceled = 'recurring_plan.canceled';
    case McpInvocationRecorded = 'mcp.invocation_recorded';

    public function getLabel(): string
    {
        return match ($this) {
            self::GiftPosted => 'Gift posted',
            self::GiftReversed => 'Gift reversed',
            self::GiftAdjusted => 'Gift adjusted',
            self::BatchClosed => 'Batch closed',
            self::BatchPosted => 'Batch posted',
            self::ReceiptIssued => 'Receipt issued',
            self::ReceiptVoided => 'Receipt voided',
            self::ConstituentCreated => 'Constituent added',
            self::ConstituentUpdated => 'Constituent updated',
            self::ConstituentMerged => 'Constituents merged',
            self::RecurringPlanCreated => 'Recurring plan started',
            self::RecurringPlanPaymentFailed => 'Recurring payment failed',
            self::RecurringPlanCanceled => 'Recurring plan canceled',
            self::McpInvocationRecorded => 'AI connection used',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::GiftPosted => 'A gift enters the ledger, alone or with its batch.',
            self::GiftReversed => 'A refund, a returned payment, or a correction is recorded.',
            self::GiftAdjusted => 'A posted gift is corrected by a reversal and a replacement.',
            self::BatchClosed => 'A batch is closed for posting.',
            self::BatchPosted => 'A batch and its gifts are posted.',
            self::ReceiptIssued => 'A receipt or statement is issued.',
            self::ReceiptVoided => 'A receipt is voided.',
            self::ConstituentCreated => 'A person or organization is added.',
            self::ConstituentUpdated => 'A constituent\'s own details are saved.',
            self::ConstituentMerged => 'A duplicate is merged into the record that is kept.',
            self::RecurringPlanCreated => 'A recurring plan begins with its first payment.',
            self::RecurringPlanPaymentFailed => 'A payment on a recurring plan fails.',
            self::RecurringPlanCanceled => 'A recurring plan is canceled.',
            self::McpInvocationRecorded => 'An AI connection reads or drafts something, and the audit log records it.',
        };
    }

    /**
     * @return class-string<DomainEvent>
     */
    public function eventClass(): string
    {
        return match ($this) {
            self::GiftPosted => GiftPosted::class,
            self::GiftReversed => GiftReversed::class,
            self::GiftAdjusted => GiftAdjusted::class,
            self::BatchClosed => BatchClosed::class,
            self::BatchPosted => BatchPosted::class,
            self::ReceiptIssued => ReceiptIssued::class,
            self::ReceiptVoided => ReceiptVoided::class,
            self::ConstituentCreated => ConstituentCreated::class,
            self::ConstituentUpdated => ConstituentUpdated::class,
            self::ConstituentMerged => ConstituentMerged::class,
            self::RecurringPlanCreated => RecurringPlanCreated::class,
            self::RecurringPlanPaymentFailed => RecurringPlanPaymentFailed::class,
            self::RecurringPlanCanceled => RecurringPlanCanceled::class,
            self::McpInvocationRecorded => McpInvocationRecorded::class,
        };
    }
}
