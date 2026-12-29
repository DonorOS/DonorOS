<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Actions\Organization\Data\ReceiptSettingsData;
use App\Actions\Setup\Data\SetupData;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Setup\SetupCode;
use App\Services\Setup\SetupService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What first-run setup takes: the first admin's account, the
 * organization's identity, and its starting defaults.
 */
final class CompleteSetupRequest extends FormRequest
{
    /**
     * Setup takes nothing once it is closed, and says no more than that it
     * is not there: not even whether a setup code was right.
     */
    public function authorize(): bool
    {
        return app(SetupService::class)->isNeeded();
    }

    protected function failedAuthorization(): never
    {
        throw new NotFoundHttpException;
    }

    /**
     * @return array<string, list<Closure|Password|string>>
     */
    public function rules(): array
    {
        return [
            'setup_code' => ['required', 'string', 'max:40', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! app(SetupCode::class)->matches($value)) {
                    $fail('That is not this installation\'s setup code. Run php artisan donoros:setup-code on the server to see it.');
                }
            }],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
            'organization_name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'ein' => ['nullable', 'string', 'regex:/^\s*[0-9]{2}[\s-]?[0-9]{7}\s*$/'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'region' => ['nullable', 'string', 'max:64'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'fiscal_year_start_month' => ['required', 'integer', 'between:1,12'],
            'tax_status' => ['nullable', 'string', 'max:1000'],
            'fund_name' => ['required', 'string', 'max:255'],
            'annual_goal' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                $money = app(MoneyService::class);

                if (! is_string($value) || ! $money->isValid($value) || $money->toCents($value) <= 0) {
                    $fail('Enter the goal as an amount, such as 250,000.');
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'setup_code.required' => 'Enter the setup code.',
            'name.required' => 'Enter your name.',
            'email.required' => 'Enter your email address.',
            'email.email' => 'Enter a valid email address.',
            'password.required' => 'Choose a password.',
            'password.confirmed' => 'The two passwords do not match.',
            'organization_name.required' => 'Enter the name of your organization.',
            'ein.regex' => 'An EIN has nine digits, such as 12-3456789.',
            'fiscal_year_start_month.*' => 'Choose the month your fiscal year starts in.',
            'fund_name.required' => 'Name the fund that unrestricted gifts go to.',
        ];
    }

    public function toData(): SetupData
    {
        $text = fn (string $key): ?string => $this->filled($key) ? $this->string($key)->trim()->toString() : null;
        $goal = $text('annual_goal');

        return new SetupData(
            name: $this->string('name')->toString(),
            email: $this->string('email')->toString(),
            password: $this->string('password')->toString(),
            organizationName: $this->string('organization_name')->toString(),
            identity: new ReceiptSettingsData(
                legalName: $text('legal_name'),
                ein: $text('ein'),
                addressLine1: $text('address_line1'),
                addressLine2: $text('address_line2'),
                city: $text('city'),
                region: $text('region'),
                postalCode: $text('postal_code'),
                country: app(OrganizationSettingsService::class)->current()->country,
                taxStatus: $text('tax_status'),
            ),
            fiscalYearStartMonth: $this->integer('fiscal_year_start_month'),
            fundName: $this->string('fund_name')->toString(),
            annualGoalCents: $goal === null ? null : app(MoneyService::class)->toCents($goal),
        );
    }
}
