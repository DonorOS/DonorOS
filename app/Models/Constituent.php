<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ConstituentType;
use App\Enums\HouseholdRole;
use App\Models\Concerns\Archivable;
use Database\Factories\ConstituentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Carbon;

/**
 * A person or an organization. Two spouses are always two constituents.
 *
 * @property int $id
 * @property ConstituentType $type
 * @property int|null $household_id
 * @property HouseholdRole|null $household_role
 * @property string|null $prefix
 * @property string|null $first_name
 * @property string|null $middle_name
 * @property string|null $last_name
 * @property string|null $suffix
 * @property string|null $preferred_name
 * @property string|null $organization_name
 * @property string $display_name
 * @property string $sort_name
 * @property bool $is_deceased
 * @property bool $do_not_email
 * @property bool $do_not_mail
 * @property bool $do_not_call
 * @property bool $email_receipts_only
 * @property bool $anonymous_donor
 * @property array<string, mixed> $custom_fields
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Household|null $household
 * @property-read Collection<int, EmailAddress> $emailAddresses
 * @property-read Collection<int, PhoneNumber> $phoneNumbers
 * @property-read Collection<int, Address> $addresses
 * @property-read Collection<int, Affiliation> $affiliations
 * @property-read Collection<int, Affiliation> $affiliates
 * @property-read Collection<int, Gift> $gifts
 * @property-read Collection<int, SoftCredit> $softCredits
 * @property-read Collection<int, Pledge> $pledges
 * @property-read Collection<int, RecurringPlan> $recurringPlans
 * @property-read Collection<int, Receipt> $receipts
 * @property-read Collection<int, Interaction> $interactions
 * @property-read Collection<int, Tag> $tags
 * @property-read Collection<int, ExternalReference> $externalReferences
 */
#[Fillable([
    'type',
    'household_id',
    'household_role',
    'prefix',
    'first_name',
    'middle_name',
    'last_name',
    'suffix',
    'preferred_name',
    'organization_name',
    'display_name',
    'sort_name',
    'is_deceased',
    'do_not_email',
    'do_not_mail',
    'do_not_call',
    'email_receipts_only',
    'anonymous_donor',
    'custom_fields',
])]
class Constituent extends Model
{
    use Archivable;

    /** @use HasFactory<ConstituentFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_deceased' => false,
        'do_not_email' => false,
        'do_not_mail' => false,
        'do_not_call' => false,
        'email_receipts_only' => false,
        'anonymous_donor' => false,
        'custom_fields' => '{}',
    ];

    public function isIndividual(): bool
    {
        return $this->type === ConstituentType::Individual;
    }

    public function isOrganization(): bool
    {
        return $this->type === ConstituentType::Organization;
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return HasMany<EmailAddress, $this>
     */
    public function emailAddresses(): HasMany
    {
        return $this->hasMany(EmailAddress::class);
    }

    /**
     * @return HasMany<PhoneNumber, $this>
     */
    public function phoneNumbers(): HasMany
    {
        return $this->hasMany(PhoneNumber::class);
    }

    /**
     * @return HasMany<Address, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /**
     * The organizations this individual is affiliated with.
     *
     * @return HasMany<Affiliation, $this>
     */
    public function affiliations(): HasMany
    {
        return $this->hasMany(Affiliation::class);
    }

    /**
     * The individuals affiliated with this organization.
     *
     * @return HasMany<Affiliation, $this>
     */
    public function affiliates(): HasMany
    {
        return $this->hasMany(Affiliation::class, 'organization_id');
    }

    /**
     * The gifts this constituent made as the legal donor: the hard credit.
     *
     * @return HasMany<Gift, $this>
     */
    public function gifts(): HasMany
    {
        return $this->hasMany(Gift::class, 'donor_id');
    }

    /**
     * @return HasMany<SoftCredit, $this>
     */
    public function softCredits(): HasMany
    {
        return $this->hasMany(SoftCredit::class);
    }

    /**
     * @return HasMany<Pledge, $this>
     */
    public function pledges(): HasMany
    {
        return $this->hasMany(Pledge::class);
    }

    /**
     * @return HasMany<RecurringPlan, $this>
     */
    public function recurringPlans(): HasMany
    {
        return $this->hasMany(RecurringPlan::class);
    }

    /**
     * @return HasMany<Receipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    /**
     * @return HasMany<Interaction, $this>
     */
    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class);
    }

    /**
     * @return MorphToMany<Tag, $this>
     */
    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    /**
     * @return MorphMany<ExternalReference, $this>
     */
    public function externalReferences(): MorphMany
    {
        return $this->morphMany(ExternalReference::class, 'referenceable');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ConstituentType::class,
            'household_role' => HouseholdRole::class,
            'is_deceased' => 'boolean',
            'do_not_email' => 'boolean',
            'do_not_mail' => 'boolean',
            'do_not_call' => 'boolean',
            'email_receipts_only' => 'boolean',
            'anonymous_donor' => 'boolean',
            'custom_fields' => 'array',
            'archived_at' => 'datetime',
        ];
    }
}
