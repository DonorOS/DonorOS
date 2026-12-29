<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\OrganizationSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The profile of the organization that owns this database. There is one row.
 *
 * @property int $id
 * @property string $name
 * @property int $fiscal_year_start_month
 * @property string $currency
 * @property int|null $annual_goal_cents
 * @property string|null $legal_name
 * @property string|null $ein
 * @property string|null $address_line1
 * @property string|null $address_line2
 * @property string|null $city
 * @property string|null $region
 * @property string|null $postal_code
 * @property string $country
 * @property string|null $contact_email
 * @property string|null $contact_phone
 * @property string $receipt_tax_status
 * @property string|null $receipt_disclosure
 * @property string|null $signer_name
 * @property string|null $signer_title
 * @property string|null $receipt_closing
 * @property int|null $default_fund_id
 * @property Carbon|null $setup_completed_at When first-run setup was finished. Null for an installation set up another way.
 * @property Carbon|null $getting_started_dismissed_at When the Getting Started list on the Home page was put away.
 * @property bool $mcp_enabled Whether AI connections may reach the organization's records (RFC 003).
 * @property bool $mcp_read_only Whether AI connections may only read.
 * @property bool $assistant_enabled Whether the assistant inside the workspace is on (RFC 004).
 * @property int|null $assistant_monthly_limit_cents The most it may spend in a month, in cents of a US dollar.
 * @property bool $requires_two_step_sign_in Whether everyone must use two-step sign-in.
 * @property Carbon|null $match_keys_built_at When every constituent on file had its match keys. Null while they are being built.
 * @property int|null $match_keys_cursor The last constituent whose keys the one-time build has done.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Fund|null $defaultFund
 */
#[Fillable(['name', 'fiscal_year_start_month', 'currency', 'annual_goal_cents'])]
class OrganizationSetting extends Model
{
    /** @use HasFactory<OrganizationSettingFactory> */
    use HasFactory;

    /**
     * The key of the one row.
     */
    public const int SINGLETON_ID = 1;

    /**
     * How a receipt states the organization's tax status until the
     * organization writes its own: the wording for a 501(c)(3) public
     * charity in the United States.
     */
    public const string STANDARD_TAX_STATUS = '{legal_name} is exempt from federal income tax under Section 501(c)(3) of the Internal Revenue Code. EIN {ein}.';

    /**
     * What the tax status wording may ask a receipt to fill in.
     */
    public const array TAX_STATUS_PLACEHOLDERS = ['{legal_name}', '{ein}'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'fiscal_year_start_month' => 1,
        'currency' => 'USD',
        'country' => 'US',
        'receipt_tax_status' => self::STANDARD_TAX_STATUS,
        'mcp_enabled' => true,
        'mcp_read_only' => false,
        'assistant_enabled' => false,
        'requires_two_step_sign_in' => false,
    ];

    /**
     * Whether a receipt can name the organization that issues it: its legal
     * name and its employer identification number.
     */
    public function isReadyForReceipts(): bool
    {
        return filled($this->legal_name) && filled($this->ein);
    }

    /**
     * The EIN as it is written, such as `12-3456789`.
     */
    public function formattedEin(): ?string
    {
        return $this->ein === null ? null : substr($this->ein, 0, 2).'-'.substr($this->ein, 2);
    }

    /**
     * The organization's tax status as a receipt states it: its own
     * wording, with the legal name and the EIN filled in.
     */
    public function taxStatusStatement(): string
    {
        return strtr($this->receipt_tax_status, [
            '{legal_name}' => (string) $this->legal_name,
            '{ein}' => (string) $this->formattedEin(),
        ]);
    }

    /**
     * The organization's mailing address, one line to an entry.
     *
     * @return list<string>
     */
    public function addressLines(): array
    {
        $locality = trim(implode(' ', array_filter([
            implode(', ', array_filter([$this->city, $this->region])),
            $this->postal_code,
        ])));

        return array_values(array_filter([$this->address_line1, $this->address_line2, $locality]));
    }

    /**
     * The fund a gift takes when nothing names one: a new batch, or a gift
     * from the payment gateway.
     *
     * @return BelongsTo<Fund, $this>
     */
    public function defaultFund(): BelongsTo
    {
        return $this->belongsTo(Fund::class, 'default_fund_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fiscal_year_start_month' => 'integer',
            'annual_goal_cents' => 'integer',
            'setup_completed_at' => 'datetime',
            'getting_started_dismissed_at' => 'datetime',
            'mcp_enabled' => 'boolean',
            'mcp_read_only' => 'boolean',
            'assistant_enabled' => 'boolean',
            'assistant_monthly_limit_cents' => 'integer',
            'requires_two_step_sign_in' => 'boolean',
            'match_keys_built_at' => 'datetime',
            'match_keys_cursor' => 'integer',
        ];
    }
}
