<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Actions\GivingPages\Data\GivingCheckoutData;
use App\Enums\TributeType;
use App\Services\Money\MoneyService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\In;

/**
 * What a donor submits from a giving page. The amount is one of the
 * buttons, sent in cents, or "other" with an amount typed beside it.
 */
final class StartGivingCheckoutRequest extends FormRequest
{
    public const string OTHER_AMOUNT = 'other';

    /**
     * A field the page hides, which a donor therefore leaves empty. A
     * program that fills in every field of a form it finds gives itself
     * away here, and no checkout is started for it. It stops the careless,
     * not the determined: the gateway's own protections meet those.
     */
    public const string LEFT_EMPTY = 'fax_number';

    /**
     * No name or address holds an angle bracket. What a donor types here is
     * later read by staff, in a receipt, and by an AI app a member of staff
     * has connected, so markup is turned away at the door as well as
     * escaped wherever it is shown.
     */
    private const string NO_MARKUP = 'not_regex:/[<>]/';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Every field of the form is one value. One sent as a list is dropped
     * here, so that it is refused as missing and is never handed back to
     * the page, which shows each field as text.
     */
    protected function prepareForValidation(): void
    {
        $this->replace(array_map(fn (mixed $value): mixed => is_array($value) ? null : $value, $this->all()));
    }

    /**
     * @return array<string, list<Closure|Enum|In|string>>
     */
    public function rules(): array
    {
        $money = app(MoneyService::class);

        return [
            self::LEFT_EMPTY => ['prohibited'],
            'frequency' => ['required', Rule::in(['once', 'monthly'])],
            'amount' => ['required', 'string', 'regex:/^(other|[1-9][0-9]{0,8})$/'],
            'custom_amount' => [
                'nullable', 'string', 'max:20', 'required_if:amount,'.self::OTHER_AMOUNT,
                function (string $attribute, mixed $value, Closure $fail) use ($money): void {
                    if ($this->input('amount') === self::OTHER_AMOUNT && ! $money->isValid(is_string($value) ? $value : null)) {
                        $fail('Enter an amount such as 50 or 50.00.');
                    }
                },
            ],
            'fund_id' => ['nullable', 'integer', 'min:1'],
            'cover_fees' => ['nullable', 'boolean'],
            'first_name' => ['required', 'string', 'max:100', self::NO_MARKUP],
            'last_name' => ['required', 'string', 'max:100', self::NO_MARKUP],
            'email' => ['required', 'string', 'email', 'max:255'],
            'tribute_type' => ['nullable', Rule::enum(TributeType::class)],
            'tribute_name' => ['nullable', 'string', 'max:150', self::NO_MARKUP],
            'address_line1' => ['nullable', 'string', 'max:255', self::NO_MARKUP, 'required_with:address_city,address_region,address_postal_code'],
            'address_line2' => ['nullable', 'string', 'max:255', self::NO_MARKUP],
            'address_city' => ['nullable', 'string', 'max:120', self::NO_MARKUP, 'required_with:address_line1'],
            'address_region' => ['nullable', 'string', 'max:120', self::NO_MARKUP, 'required_with:address_line1'],
            'address_postal_code' => ['nullable', 'string', 'max:20', self::NO_MARKUP, 'required_with:address_line1'],
            'address_country' => ['nullable', 'string', 'alpha', 'size:2'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            self::LEFT_EMPTY.'.prohibited' => 'That could not be sent. Please try once more.',
            'amount.required' => 'Choose an amount.',
            'amount.regex' => 'Choose an amount.',
            'custom_amount.required_if' => 'Enter an amount.',
            'not_regex' => 'Leave out the characters < and >.',
            'first_name.required' => 'Enter your first name.',
            'last_name.required' => 'Enter your last name.',
            'email.required' => 'Enter your email address.',
            'email.email' => 'Enter a valid email address.',
            'address_line1.required_with' => 'Enter the street address.',
            'address_city.required_with' => 'Enter the city.',
            'address_region.required_with' => 'Enter the state or province.',
            'address_postal_code.required_with' => 'Enter the postal code.',
            'address_country.size' => 'Enter the country as a two-letter code, such as US.',
            'address_country.alpha' => 'Enter the country as a two-letter code, such as US.',
        ];
    }

    public function toData(): GivingCheckoutData
    {
        $amount = $this->string('amount')->toString();

        return new GivingCheckoutData(
            amountCents: $amount === self::OTHER_AMOUNT
                ? app(MoneyService::class)->toCents($this->string('custom_amount')->toString())
                : (int) $amount,
            firstName: $this->string('first_name')->toString(),
            lastName: $this->string('last_name')->toString(),
            email: $this->string('email')->toString(),
            monthly: $this->input('frequency') === 'monthly',
            coverFee: $this->boolean('cover_fees'),
            fundId: $this->filled('fund_id') ? $this->integer('fund_id') : null,
            tributeType: TributeType::tryFrom($this->string('tribute_type')->toString()),
            tributeName: $this->input('tribute_name'),
            addressLine1: $this->input('address_line1'),
            addressLine2: $this->input('address_line2'),
            addressCity: $this->input('address_city'),
            addressRegion: $this->input('address_region'),
            addressPostalCode: $this->input('address_postal_code'),
            addressCountry: $this->input('address_country'),
        );
    }
}
