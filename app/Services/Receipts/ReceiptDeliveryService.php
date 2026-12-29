<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\Enums\HouseholdRole;
use App\Enums\ReceiptChannel;
use App\Models\Constituent;
use App\Models\Household;
use App\Models\Receipt;
use App\Services\Demo\DemoMode;
use App\Services\Mail\OutgoingMail;
use App\Services\Receipts\Data\DeliveryPlan;

/**
 * Decides how a receipt may reach its recipient, and honors what they have
 * asked for.
 *
 * A receipt is emailed only to a primary email address of someone who is not
 * marked Do Not Email. Otherwise it is printed for the mail, unless they are
 * marked Do Not Mail or have no mailing address. When neither is possible
 * the receipt is held, and the reason is given.
 *
 * Until the installation sends email, no receipt is emailed: each is
 * printed or held by the same rules.
 *
 * A household is reached through its primary member, at the household's
 * address.
 */
final class ReceiptDeliveryService
{
    public function __construct(
        private readonly OutgoingMail $mail,
        private readonly DemoMode $demo,
    ) {}

    /**
     * Whether receipts are emailed at all. Without a mail provider one
     * would be recorded as emailed and reach nobody. A public demo offers
     * it, holds each message back, and says so.
     */
    public function offersEmail(): bool
    {
        return $this->mail->isSetUp() || $this->demo->isEnabled();
    }

    public function planFor(Constituent|Household $recipient): DeliveryPlan
    {
        $recipient->loadMissing($recipient instanceof Household
            ? ['members.primaryEmail', 'addresses']
            : ['primaryEmail', 'addresses', 'household.addresses']);

        $contact = $recipient instanceof Household ? $this->contact($recipient) : $recipient;

        if ($contact === null) {
            return new DeliveryPlan(ReceiptChannel::NotPermitted, null, 'The household has no members.');
        }

        $email = $contact->primaryEmail?->email;

        if ($email !== null && ! $contact->do_not_email && $this->offersEmail()) {
            return new DeliveryPlan(ReceiptChannel::Email, $email, 'Has an email address and may be emailed.');
        }

        $whyNotEmail = match (true) {
            $email === null => 'No email address',
            $contact->do_not_email => 'Do Not Email',
            default => 'DonorOS is not set up to send email',
        };

        if ($contact->do_not_mail) {
            return new DeliveryPlan(ReceiptChannel::NotPermitted, null, "{$whyNotEmail}, and Do Not Mail.");
        }

        if (! $this->hasMailingAddress($recipient)) {
            return new DeliveryPlan(ReceiptChannel::MissingAddress, null, "{$whyNotEmail}, and no mailing address.");
        }

        return new DeliveryPlan(ReceiptChannel::Print, null, "{$whyNotEmail}.");
    }

    /**
     * How a receipt already issued can be sent.
     */
    public function planForReceipt(Receipt $receipt): DeliveryPlan
    {
        $recipient = $receipt->household ?? $receipt->constituent;

        return $recipient === null
            ? new DeliveryPlan(ReceiptChannel::NotPermitted, null, 'The receipt has no recipient.')
            : $this->planFor($recipient);
    }

    /**
     * The member a household is written to: its primary member, or its
     * first member when none is marked primary.
     */
    private function contact(Household $household): ?Constituent
    {
        return $household->members->firstWhere('household_role', HouseholdRole::Primary)
            ?? $household->members->sortBy('id')->first();
    }

    /**
     * A constituent is mailed at their own primary address, or their
     * household's. A household is mailed at its own.
     */
    private function hasMailingAddress(Constituent|Household $recipient): bool
    {
        if ($recipient->addresses->contains('is_primary', true)) {
            return true;
        }

        return $recipient instanceof Constituent
            && $recipient->household !== null
            && $recipient->household->addresses->contains('is_primary', true);
    }
}
