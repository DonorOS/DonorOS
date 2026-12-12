<?php

declare(strict_types=1);

namespace App\Actions\Organization;

use App\Actions\Organization\Data\ReceiptSettingsData;
use App\Exceptions\InvariantViolationException;
use App\Models\OrganizationSetting;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Sets what receipts and statements say about the organization: its legal
 * name and EIN, its address and contact details, the tax wording, and who
 * signs.
 *
 * The tax status wording is the organization's own. Left blank, it goes
 * back to the standard sentence for a 501(c)(3), so a receipt never goes
 * out without one.
 *
 * Receipts already issued keep what they said. Each one stores its own copy.
 */
final class UpdateReceiptSettingsAction
{
    public function __construct(
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(ReceiptSettingsData $data): OrganizationSetting
    {
        $text = fn (?string $value): ?string => filled($value) ? trim((string) $value) : null;

        $ein = $this->ein($data->ein);
        $taxStatus = $this->taxStatus($data->taxStatus);
        $country = strtoupper(trim($data->country));
        $email = $text($data->contactEmail);

        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new InvariantViolationException('The country must be a two-letter ISO 3166 code.');
        }

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvariantViolationException('The contact email is not a valid email address.');
        }

        $settings = DB::transaction(function () use ($data, $text, $ein, $taxStatus, $country, $email): OrganizationSetting {
            $settings = OrganizationSetting::query()->lockForUpdate()->findOrNew(OrganizationSetting::SINGLETON_ID);

            if (! $settings->exists) {
                // The key is set by hand: there is one row, and its key is fixed.
                $settings->forceFill([
                    'id' => OrganizationSetting::SINGLETON_ID,
                    'name' => (string) config('app.name'),
                ]);
            }

            $settings->forceFill([
                'legal_name' => $text($data->legalName),
                'ein' => $ein,
                'address_line1' => $text($data->addressLine1),
                'address_line2' => $text($data->addressLine2),
                'city' => $text($data->city),
                'region' => $text($data->region),
                'postal_code' => $text($data->postalCode),
                'country' => $country,
                'contact_email' => $email === null ? null : mb_strtolower($email),
                'contact_phone' => $text($data->contactPhone),
                'receipt_tax_status' => $taxStatus,
                'receipt_disclosure' => $text($data->disclosure),
                'signer_name' => $text($data->signerName),
                'signer_title' => $text($data->signerTitle),
                'receipt_closing' => $text($data->closing),
            ])->save();

            return $settings;
        });

        $this->settings->forget();

        return $settings;
    }

    /**
     * The tax status wording, or the standard sentence when none was given.
     * It may ask for the legal name and the EIN and nothing else, so that a
     * mistyped placeholder is caught here and not printed on a receipt.
     *
     * @throws InvariantViolationException
     */
    private function taxStatus(?string $typed): string
    {
        if (blank($typed)) {
            return OrganizationSetting::STANDARD_TAX_STATUS;
        }

        $wording = trim((string) $typed);

        preg_match_all('/\{[^{}]*\}/', $wording, $placeholders);

        $unknown = array_unique(array_diff($placeholders[0], OrganizationSetting::TAX_STATUS_PLACEHOLDERS));

        if ($unknown !== []) {
            throw new InvariantViolationException(
                'The tax status wording can fill in {legal_name} and {ein}. It cannot fill in '.implode(' or ', $unknown).'.',
            );
        }

        return $wording;
    }

    /**
     * The nine digits of an EIN, however it was typed.
     *
     * @throws InvariantViolationException
     */
    private function ein(?string $typed): ?string
    {
        if (blank($typed)) {
            return null;
        }

        $digits = preg_replace('/[\s-]/', '', (string) $typed) ?? '';

        if (preg_match('/^[0-9]{9}$/', $digits) !== 1) {
            throw new InvariantViolationException('An EIN has nine digits, such as 12-3456789.');
        }

        return $digits;
    }
}
