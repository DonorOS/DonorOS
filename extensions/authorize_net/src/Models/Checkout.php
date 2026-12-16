<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Models;

use App\Contracts\Payments\Data\GivingDetails;
use App\Enums\RecurringFrequency;
use Carbon\CarbonImmutable;
use DonorOS\AuthorizeNet\Database\Factories\CheckoutFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A gift a donor chose on a giving page and was sent to Authorize.net to
 * pay. Its reference is the payment's invoice number, which is how a
 * payment is known to be one DonorOS started. Written only through the
 * actions in `DonorOS\AuthorizeNet\Actions`.
 *
 * What the donor said is held encrypted until the payment is reported, and
 * cleared then. No card detail is ever here.
 *
 * @property int $id
 * @property string $reference
 * @property int $amount_cents
 * @property string $currency
 * @property RecurringFrequency|null $frequency
 * @property int|null $fund_id
 * @property int|null $campaign_id
 * @property string $description
 * @property string $cancel_url
 * @property array<string, string>|null $donor
 * @property string|null $form_token
 * @property CarbonImmutable|null $token_expires_at
 * @property string|null $transaction_id
 * @property string|null $customer_profile_id
 * @property string|null $payment_profile_id
 * @property string|null $subscription_id
 * @property CarbonImmutable|null $subscription_starts_on
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Table('ext_authorize_net_checkouts')]
#[Fillable([
    'reference',
    'amount_cents',
    'currency',
    'frequency',
    'fund_id',
    'campaign_id',
    'description',
    'cancel_url',
    'donor',
    'form_token',
    'token_expires_at',
])]
#[Hidden(['donor', 'form_token'])]
#[UseFactory(CheckoutFactory::class)]
final class Checkout extends Model
{
    /** @use HasFactory<CheckoutFactory> */
    use HasFactory;

    /**
     * What a reference looks like: twenty lowercase letters and digits,
     * which is as long as Authorize.net lets an invoice number be.
     */
    public const string REFERENCE_PATTERN = '[a-z0-9]{20}';

    /**
     * The key the donor's email address is held under, beside the details
     * of the gift.
     */
    public const string EMAIL = 'email';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'frequency' => RecurringFrequency::class,
            'donor' => 'encrypted:array',
            'form_token' => 'encrypted',
            'token_expires_at' => 'immutable_datetime',
            'subscription_starts_on' => 'immutable_date',
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Whether the gift is one that repeats: a first payment, and then a
     * subscription at Authorize.net.
     */
    public function isRecurring(): bool
    {
        return $this->frequency !== null;
    }

    /**
     * Whether Authorize.net has reported the payment.
     */
    public function isCompleted(): bool
    {
        return $this->completed_at !== null;
    }

    /**
     * Whether the donor can still be sent to pay: the payment has not been
     * reported, and Authorize.net still honors the form token.
     */
    public function canBePaid(): bool
    {
        return ! $this->isCompleted()
            && $this->form_token !== null
            && $this->token_expires_at?->isFuture() === true;
    }

    /**
     * The email address the donor gave, while it is still held.
     */
    public function donorEmail(): ?string
    {
        $email = $this->donor[self::EMAIL] ?? null;

        return is_string($email) && $email !== '' ? $email : null;
    }

    /**
     * What the donor said on the giving page, while it is still held.
     */
    public function details(): ?GivingDetails
    {
        return $this->donor === null ? null : GivingDetails::fromMetadata($this->donor);
    }
}
