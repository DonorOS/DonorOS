<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Database\Factories;

use App\Contracts\Payments\Data\GivingDetails;
use DonorOS\AuthorizeNet\Models\Checkout;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Checkout>
 */
final class CheckoutFactory extends Factory
{
    protected $model = Checkout::class;

    /**
     * A one-time gift of $50.00 from Ada Lovelace, waiting to be paid.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reference' => Str::lower(Str::random(20)),
            'amount_cents' => 5_000,
            'currency' => 'USD',
            'frequency' => null,
            'fund_id' => null,
            'campaign_id' => null,
            'description' => 'Gift to the General Fund',
            'cancel_url' => 'https://donoros.test/give/general?canceled=1',
            'donor' => [
                Checkout::EMAIL => 'ada@example.org',
                ...(new GivingDetails(firstName: 'Ada', lastName: 'Lovelace'))->toMetadata(),
            ],
            'form_token' => 'form-token-'.Str::random(24),
            'token_expires_at' => now()->addMinutes(15),
        ];
    }

    /**
     * Paid: Authorize.net has reported the payment, and what was held for
     * it has been let go.
     */
    public function paid(string $transactionId = '60123456789'): static
    {
        return $this->state(fn (): array => [
            'donor' => null,
            'form_token' => null,
            'token_expires_at' => null,
            'transaction_id' => $transactionId,
            'completed_at' => now(),
        ]);
    }
}
