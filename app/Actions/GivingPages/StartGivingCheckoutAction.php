<?php

declare(strict_types=1);

namespace App\Actions\GivingPages;

use App\Actions\GivingPages\Data\GivingCheckoutData;
use App\Contracts\Payments\Data\CheckoutRequest;
use App\Contracts\Payments\Data\CheckoutSession;
use App\Contracts\Payments\Data\GivingDetails;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\RecurringFrequency;
use App\Enums\TributeType;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Models\GivingPage;
use App\Services\GivingPages\GivingPageService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;

/**
 * Sends a donor from a giving page to the gateway to pay.
 *
 * Nothing is written here. The gateway takes the payment on its own page,
 * and the gift is recorded when its event arrives, with the fund, the
 * campaign, and the donor's details the payment carries. DonorOS never sees
 * a card or bank account number.
 */
final class StartGivingCheckoutAction
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly GivingPageService $pages,
        private readonly OrganizationSettingsService $settings,
        private readonly MoneyService $money,
    ) {}

    /**
     * What a donor who covers the fee adds to a gift, in cents.
     */
    public function feeFor(int $amountCents): int
    {
        return $this->gateway->feeSchedule()->toCover($amountCents);
    }

    /**
     * @throws InvariantViolationException When what was entered cannot be given on this page.
     * @throws GatewayUnavailableException When gifts cannot be taken right now.
     */
    public function handle(GivingPage $page, GivingCheckoutData $data): CheckoutSession
    {
        if (! $page->isOpen()) {
            throw new InvariantViolationException('This giving page is not open.');
        }

        if (! $this->pages->isAcceptingGifts()) {
            throw new GatewayUnavailableException('Online giving is not set up yet.');
        }

        $currency = $this->settings->currency();
        $minimum = ManageGivingPagesAction::MIN_AMOUNT_CENTS;
        $maximum = ManageGivingPagesAction::MAX_AMOUNT_CENTS;

        if ($data->amountCents < $minimum || $data->amountCents > $maximum) {
            throw new InvariantViolationException(
                "Choose an amount between {$this->money->formatCompact($minimum, $currency)} and {$this->money->format($maximum, $currency)}.",
            );
        }

        if ($data->monthly && ! $page->allow_recurring) {
            throw new InvariantViolationException('This page takes one-time gifts only.');
        }

        $offered = $this->pages->fundsOffered($page);
        $fund = $data->fundId === null
            ? $this->pages->suggestedFund($offered)
            : $offered->firstWhere('id', $data->fundId);

        if ($offered->isEmpty()) {
            throw new GatewayUnavailableException('Online giving is not set up yet.');
        }

        if ($fund === null) {
            throw new InvariantViolationException('Choose one of the funds listed.');
        }

        $feeCents = $data->coverFee && $page->allow_fee_coverage ? $this->feeFor($data->amountCents) : 0;
        $organization = $this->settings->current()->name;
        $tributeName = $this->text($data->tributeName);
        $hasAddress = $this->text($data->addressLine1) !== null;

        return $this->gateway->startCheckout(new CheckoutRequest(
            amountCents: $data->amountCents + $feeCents,
            currency: $currency,
            description: ($data->monthly ? 'Monthly gift to ' : 'Gift to ').$organization,
            donorEmail: mb_strtolower(trim($data->email)),
            successUrl: route('giving.thanks', ['slug' => $page->slug]),
            cancelUrl: route('giving.show', ['slug' => $page->slug, 'canceled' => 1]),
            fund: $fund,
            campaign: $page->campaign?->isArchived() === false ? $page->campaign : null,
            frequency: $data->monthly ? RecurringFrequency::Monthly : null,
            details: new GivingDetails(
                givingPageId: $page->id,
                firstName: $this->text($data->firstName),
                lastName: $this->text($data->lastName),
                tributeType: $tributeName === null ? null : ($data->tributeType ?? TributeType::InHonorOf),
                tributeName: $tributeName,
                addressLine1: $hasAddress ? $this->text($data->addressLine1) : null,
                addressLine2: $hasAddress ? $this->text($data->addressLine2) : null,
                addressCity: $hasAddress ? $this->text($data->addressCity) : null,
                addressRegion: $hasAddress ? $this->text($data->addressRegion) : null,
                addressPostalCode: $hasAddress ? $this->text($data->addressPostalCode) : null,
                addressCountry: $hasAddress ? mb_strtoupper($this->text($data->addressCountry) ?? 'US') : null,
                feeCoveredCents: $feeCents,
            ),
        ));
    }

    private function text(?string $value): ?string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', (string) $value));

        return $value === '' ? null : $value;
    }
}
