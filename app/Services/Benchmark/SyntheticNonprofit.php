<?php

declare(strict_types=1);

namespace App\Services\Benchmark;

use App\Enums\AddressType;
use App\Enums\AffiliationRole;
use App\Enums\ConnectionType;
use App\Enums\ConstituentType;
use App\Enums\DeliveryMethod;
use App\Enums\EmailType;
use App\Enums\GiftEntryType;
use App\Enums\GiftStatus;
use App\Enums\HouseholdRole;
use App\Enums\InteractionType;
use App\Enums\PaymentMethod;
use App\Enums\PhoneType;
use App\Enums\PledgeFrequency;
use App\Enums\PledgeStatus;
use App\Enums\ReceiptType;
use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Household;
use App\Models\PhoneNumber;
use App\Services\Benchmark\Data\SeedContext;
use App\Services\Benchmark\Data\SeedPlan;
use App\Services\Constituents\ConstituentNameService;
use App\Services\Constituents\MatchKeyService;
use App\Services\Households\HouseholdNamingService;
use Generator;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A nonprofit made up at random, for measuring DonorOS at a size no test
 * reaches: households of one to four, organizations, years of giving with
 * a December peak and a long tail of large donors, monthly gifts, refunds,
 * receipts, notes and tasks, people with a role at an organization or a
 * connection to one another, and a few of the gaps the data health checks
 * look for.
 *
 * It gives rows, a few thousand constituents at a time, and writes nothing.
 * The same plan gives the same rows. Its gifts are drafts: they are posted
 * where they are written, so that PostgreSQL checks every one.
 *
 * @phpstan-type Row array<int, int|string|bool|null>
 *
 * @phpstan-import-type Shape from SyntheticPopulation
 * @phpstan-import-type Unit from SyntheticPopulation
 *
 * @phpstan-type Person array{id: int, first: string|null, last: string, email: string|null, phone: string|null, place: int, line1: string|null, postal: string|null}
 * @phpstan-type Entry array{id: int, day: int, amount: int, deductible: int, value: int, method: PaymentMethod, processed: bool, asset: string|null, designations: list<array{fund: int, campaign: int|null, amount: int}>}
 */
final class SyntheticNonprofit
{
    /**
     * The columns of each table, in the order the rows give them. Tables
     * are listed in the order they are written, so that every row a row
     * refers to is written before it.
     */
    public const array COLUMNS = [
        'households' => ['id', 'name', 'formal_salutation', 'informal_salutation', 'created_at', 'updated_at'],
        'constituents' => ['id', 'type', 'household_id', 'household_role', 'first_name', 'last_name', 'organization_name', 'display_name', 'sort_name', 'is_deceased', 'do_not_email', 'do_not_mail', 'do_not_call', 'email_receipts_only', 'anonymous_donor', 'archived_at', 'created_at', 'updated_at'],
        'affiliations' => ['id', 'constituent_id', 'organization_id', 'role', 'title', 'started_on', 'ended_on', 'is_primary_contact', 'created_at', 'updated_at'],
        'constituent_connections' => ['id', 'from_constituent_id', 'to_constituent_id', 'type', 'description', 'created_at', 'updated_at'],
        'email_addresses' => ['id', 'constituent_id', 'email', 'type', 'is_primary', 'created_at', 'updated_at'],
        'phone_numbers' => ['id', 'constituent_id', 'number', 'type', 'is_primary', 'created_at', 'updated_at'],
        'addresses' => ['id', 'household_id', 'constituent_id', 'type', 'line1', 'line2', 'city', 'region', 'postal_code', 'country', 'is_primary', 'created_at', 'updated_at'],
        'constituent_match_keys' => ['id', 'constituent_id', 'kind', 'key'],
        'recurring_plans' => ['id', 'constituent_id', 'fund_id', 'amount_cents', 'currency', 'frequency', 'status', 'payment_method', 'processor', 'processor_subscription_id', 'started_on', 'next_charge_on', 'failure_count', 'last_failed_at', 'last_failure_reason', 'canceled_at', 'payment_method_expires_on', 'created_at', 'updated_at'],
        'pledges' => ['id', 'constituent_id', 'fund_id', 'total_cents', 'currency', 'frequency', 'pledged_on', 'starts_on', 'ends_on', 'status', 'created_by', 'created_at', 'updated_at'],
        'gifts' => ['id', 'entry_type', 'status', 'donor_id', 'gift_date', 'amount_cents', 'currency', 'fair_market_value_cents', 'tax_deductible_cents', 'payment_method', 'check_number', 'check_date', 'processor', 'processor_payment_id', 'asset_description', 'is_anonymous', 'recurring_plan_id', 'reverses_gift_id', 'reversal_reason', 'created_by', 'created_at', 'updated_at'],
        'gift_designations' => ['id', 'gift_id', 'fund_id', 'campaign_id', 'amount_cents', 'created_at', 'updated_at'],
        'soft_credits' => ['id', 'gift_id', 'constituent_id', 'type', 'amount_cents', 'created_by', 'created_at', 'updated_at'],
        'receipts' => ['id', 'receipt_number', 'type', 'constituent_id', 'delivery_method', 'period_start', 'period_end', 'currency', 'total_amount_cents', 'total_tax_deductible_cents', 'recipient_name', 'snapshot', 'body_html', 'issued_at', 'issued_by', 'voided_at', 'void_reason', 'created_at', 'updated_at'],
        'gift_receipt' => ['receipt_id', 'gift_id'],
        'interactions' => ['id', 'type', 'constituent_id', 'subject', 'body', 'occurred_at', 'due_on', 'assigned_to', 'completed_at', 'created_by', 'created_at', 'updated_at'],
    ];

    /**
     * The tables whose rows carry an id of their own.
     */
    public const array TABLES_WITH_IDS = [
        'households', 'constituents', 'affiliations', 'constituent_connections', 'email_addresses', 'phone_numbers', 'addresses', 'constituent_match_keys',
        'recurring_plans', 'pledges', 'gifts', 'gift_designations', 'soft_credits', 'receipts', 'interactions',
    ];

    /**
     * How many people are kept at hand to be entered again as duplicates.
     */
    private const int KEPT_FOR_DUPLICATES = 2_000;

    /**
     * How many organizations, the first that are met, have people.
     */
    private const int ORGANIZATIONS_WITH_PEOPLE = 2_000;

    private const string PROCESSOR = 'stripe';

    private Randomizer $random;

    /**
     * What decides who belongs where and who knows whom. It is apart from
     * the rest, so that a plan gives the gifts it always gave.
     */
    private Randomizer $ties;

    /**
     * @var list<int>
     */
    private array $organizations = [];

    private int $firstPerson = 0;

    /**
     * The organizations that have a primary contact.
     *
     * @var array<int, true>
     */
    private array $reached = [];

    /**
     * @var array<string, int>
     */
    private array $next = [];

    /**
     * How many gifts each donor who gives once at a time gives, in the
     * order they are met.
     *
     * @var list<int>
     */
    private array $giftCounts = [];

    private int $giver = 0;

    private int $receiptNumber = 0;

    private int $today;

    private int $firstDay;

    private int $thisYear;

    /**
     * @var array<int, string>
     */
    private array $dates = [];

    /**
     * @var list<Person>
     */
    private array $kept = [];

    private int $keptAt = 0;

    /**
     * @var array<string, list<Row>>
     */
    private array $rows = [];

    public function __construct(
        private readonly SeedPlan $plan,
        private readonly SyntheticPopulation $population,
        private readonly SeedContext $context,
        private readonly MatchKeyService $keys,
        private readonly ConstituentNameService $names,
        private readonly HouseholdNamingService $households,
    ) {
        $this->today = intdiv($plan->asOf->startOfDay()->getTimestamp(), 86_400);
        $this->firstDay = intdiv($plan->asOf->startOfDay()->subYears($plan->years)->getTimestamp(), 86_400);
        $this->thisYear = $plan->asOf->year;
        $this->random = new Randomizer(new Mt19937($plan->seed));
        $this->ties = new Randomizer(new Mt19937($plan->seed + 2));
    }

    /**
     * The rows, a chunk of constituents at a time, each chunk by table.
     *
     * @return Generator<int, array<string, list<Row>>>
     *
     * @throws InvalidArgumentException When the plan asks for fewer gifts than its donors give at the least.
     */
    public function chunks(): Generator
    {
        $this->giftCounts = $this->population->giftCounts();
        $this->random = new Randomizer(new Mt19937($this->plan->seed + 1));
        $this->ties = new Randomizer(new Mt19937($this->plan->seed + 2));
        $this->organizations = [];
        $this->reached = [];
        $this->firstPerson = 0;
        $this->next = $this->context->firstIds;
        $this->receiptNumber = $this->context->firstReceiptNumber;
        $this->giver = 0;
        $this->kept = [];
        $this->keptAt = 0;
        $this->rows = $this->empty();
        $made = 0;

        foreach ($this->population->units() as $unit) {
            $made += match ($unit['kind']) {
                'organization' => $this->organization($unit['members'][0]),
                default => $this->household($unit),
            };

            if ($made >= $this->plan->chunk) {
                yield $this->rows;

                $this->rows = $this->empty();
                $made = 0;
            }
        }

        if ($made > 0) {
            yield $this->rows;
        }
    }

    /**
     * A household and its members, with what each gave.
     *
     * @param  Unit  $unit
     */
    private function household(array $unit): int
    {
        $original = $unit['kind'] === 'duplicate' && $this->kept !== [] ? $this->pick($this->kept) : null;
        $shares = $original === null ? null : $this->pick(['email', 'email', 'email', 'phone', 'phone', 'address']);
        $place = $original['place'] ?? $this->random->getInt(0, count(SyntheticVocabulary::PLACES) - 1);
        $unreachable = $this->chance() < 0.02;
        $joined = $this->day($this->firstDay, $this->today);
        $householdId = $this->id('households');
        $family = $original['last'] ?? $this->pick(SyntheticVocabulary::LAST_NAMES);

        $household = (new Household)->forceFill(['id' => $householdId]);
        $addresses = new Collection;
        $home = ['line1' => null, 'postal' => null];

        if (! $unreachable && ($shares === 'address' || $this->chance() < 0.93)) {
            [$line1, $postal] = $shares === 'address' && $original['line1'] !== null && $original['postal'] !== null
                ? [$original['line1'], $original['postal']]
                : [$this->street(), $this->postalCode($place)];

            $addresses->push($this->address($line1, $postal, $place, householdId: $householdId, joined: $joined));
            $home = ['line1' => $line1, 'postal' => $postal];
        }

        $household->setRelation('addresses', $addresses);

        /** @var Collection<int, Constituent> $members */
        $members = new Collection;
        $ids = [];

        foreach ($unit['members'] as $i => $shape) {
            $id = $this->id('constituents');
            $ids[] = $id;
            $first = $original === null ? $this->pick(SyntheticVocabulary::FIRST_NAMES) : $original['first'];
            $last = $shape['role'] === HouseholdRole::Spouse && $this->chance() < 0.2 ? $this->pick(SyntheticVocabulary::LAST_NAMES) : $family;

            if ($original === null && $this->chance() < 0.005) {
                $first = null;
            }

            $email = null;
            $phone = null;

            if (! $unreachable) {
                $email = match (true) {
                    $shares === 'email' && $original['email'] !== null => $original['email'],
                    $shape['role'] === HouseholdRole::Child || $this->chance() >= 0.78 => null,
                    default => $this->emailFor($first, $last, $id),
                };
                $phone = match (true) {
                    $shares === 'phone' && $original['phone'] !== null => $original['phone'],
                    $this->chance() >= 0.55 => null,
                    default => $this->phoneFor($place),
                };
            }

            $member = $this->individual($id, $householdId, $shape['role'] ?? HouseholdRole::Other, $first, $last, $email, $phone, $joined);
            $member->setRelation('household', $household);
            $members->push($member);

            if ($shape['role'] !== HouseholdRole::Child) {
                $this->affiliate($member, $joined);
            }

            if ($i === 0) {
                $this->connect($id, $joined);
            }

            if ($i === 0 && $original === null) {
                $this->keep([
                    'id' => $id, 'first' => $first, 'last' => $last, 'email' => $email, 'phone' => $phone, 'place' => $place,
                    'line1' => $home['line1'], 'postal' => $home['postal'],
                ]);
            }
        }

        $naming = $this->households->generate($members);
        $this->rows['households'][] = [$householdId, $naming['name'], $naming['formal_salutation'], $naming['informal_salutation'], $this->stamp($joined), $this->stamp($joined)];

        $spouse = array_search(HouseholdRole::Spouse, array_column($unit['members'], 'role'), true);

        foreach ($members as $i => $member) {
            $this->keysOf($member);
            $this->give($member, $unit['members'][$i], match (true) {
                $spouse === false => null,
                $i === 0 => $ids[$spouse],
                $i === $spouse => $ids[0],
                default => null,
            });
        }

        return count($unit['members']);
    }

    /**
     * An organization, with what it gave.
     *
     * @param  Shape  $shape
     */
    private function organization(array $shape): int
    {
        $id = $this->id('constituents');
        $place = $this->random->getInt(0, count(SyntheticVocabulary::PLACES) - 1);
        $word = $this->chance() < 0.6 ? $this->pick(SyntheticVocabulary::LAST_NAMES) : $this->pick(SyntheticVocabulary::STREETS);
        $name = sprintf($this->pick(SyntheticVocabulary::ORGANIZATION_PATTERNS), $word);
        $joined = $this->day($this->firstDay, $this->today);

        $noEmail = $this->chance() < 0.03;

        $organization = (new Constituent)->forceFill([
            'id' => $id,
            'type' => ConstituentType::Organization,
            'organization_name' => $name,
            'is_deceased' => false,
            'do_not_email' => $noEmail,
            'archived_at' => null,
        ]);

        $this->rows['constituents'][] = [
            $id, ConstituentType::Organization->value, null, null, null, null, $name, $name, $name,
            false, $noEmail, $this->chance() < 0.02, $this->chance() < 0.04, false, false,
            $this->chance() < 0.008 ? $this->stamp($this->today) : null, $this->stamp($joined), $this->stamp($joined),
        ];

        $emails = new Collection;

        if ($this->chance() < 0.7) {
            $slug = preg_replace('/[^a-z]/', '', mb_strtolower($word)) ?? 'giving';
            $emails->push($this->email($id, "giving@{$slug}{$id}.example.org", EmailType::Work, $joined));
        }

        $phones = new Collection;

        if ($this->chance() < 0.7) {
            $phones->push($this->phone($id, $this->phoneFor($place), PhoneType::Work, $joined));
        }

        $addresses = new Collection;

        if ($this->chance() < 0.95) {
            $addresses->push($this->address($this->street(), $this->postalCode($place), $place, constituentId: $id, joined: $joined, type: AddressType::Work));
        }

        $organization->setRelation('emailAddresses', $emails)
            ->setRelation('phoneNumbers', $phones)
            ->setRelation('addresses', $addresses)
            ->setRelation('household', null);

        if (count($this->organizations) < self::ORGANIZATIONS_WITH_PEOPLE) {
            $this->organizations[] = $id;
        }

        $this->keysOf($organization);
        $this->give($organization, $shape, null);

        return 1;
    }

    /**
     * Give about one adult in seven a role at an organization met before
     * them. One in five of those is at the first, which comes to have the
     * most people by far.
     */
    private function affiliate(Constituent $person, int $joined): void
    {
        if ($this->organizations === [] || $this->ties->getInt(1, 100) > 15) {
            return;
        }

        $organization = $this->ties->getInt(1, 5) === 1 ? $this->organizations[0] : $this->organizations[$this->ties->getInt(0, count($this->organizations) - 1)];
        $role = match (true) {
            $this->ties->getInt(1, 10) <= 7 => AffiliationRole::Employee,
            $this->ties->getInt(1, 2) === 1 => AffiliationRole::BoardMember,
            default => AffiliationRole::DafAdvisor,
        };
        $ended = $this->ties->getInt(1, 6) === 1 ? $this->date($joined) : null;
        $isPrimaryContact = $ended === null && ! $person->is_deceased && ! isset($this->reached[$organization]);

        if ($isPrimaryContact) {
            $this->reached[$organization] = true;
        }

        $this->rows['affiliations'][] = [
            $this->id('affiliations'), $person->id, $organization, $role->value, $role === AffiliationRole::Employee ? 'Program Manager' : null,
            $this->date($joined), $ended, $isPrimaryContact, $this->stamp($joined), $this->stamp($joined),
        ];
    }

    /**
     * Connect about one household in ten to someone met before it. One in
     * ten of those was introduced by the first person, who comes to have
     * the most connections by far.
     */
    private function connect(int $id, int $joined): void
    {
        if ($this->firstPerson === 0) {
            $this->firstPerson = $id;

            return;
        }

        if ($this->kept === [] || $this->ties->getInt(1, 10) !== 1) {
            return;
        }

        $isIntroduced = $this->ties->getInt(1, 10) === 1;
        $other = $isIntroduced ? $this->firstPerson : $this->kept[$this->ties->getInt(0, count($this->kept) - 1)]['id'];
        $type = $isIntroduced ? ConnectionType::Introduction : ConnectionType::cases()[$this->ties->getInt(0, 3)];

        $this->rows['constituent_connections'][] = [$this->id('constituent_connections'), $other, $id, $type->value, null, $this->stamp($joined), $this->stamp($joined)];
    }

    /**
     * A person, their row, and their email address and phone number.
     */
    private function individual(int $id, int $householdId, HouseholdRole $role, ?string $first, string $last, ?string $email, ?string $phone, int $joined): Constituent
    {
        $deceased = $this->chance() < 0.004;
        $noEmail = $this->chance() < 0.03;
        $archived = $this->chance() < 0.008 ? $this->stamp($this->today) : null;

        $person = (new Constituent)->forceFill([
            'id' => $id,
            'type' => ConstituentType::Individual,
            'household_id' => $householdId,
            'household_role' => $role,
            'first_name' => $first,
            'last_name' => $last,
            'is_deceased' => $deceased,
            'do_not_email' => $noEmail,
            'archived_at' => $archived,
        ]);

        $this->rows['constituents'][] = [
            $id, ConstituentType::Individual->value, $householdId, $role->value, $first, $last, null,
            $this->names->displayName($first, $last), $this->names->sortName($first, $last),
            $deceased, $noEmail, $this->chance() < 0.02, $this->chance() < 0.04, $this->chance() < 0.05,
            $this->chance() < 0.005, $archived, $this->stamp($joined), $this->stamp($joined),
        ];

        $emails = new Collection;

        if ($email !== null) {
            $emails->push($this->email($id, $email, EmailType::Personal, $joined));
        }

        $phones = new Collection;

        if ($phone !== null) {
            $phones->push($this->phone($id, $phone, $this->chance() < 0.7 ? PhoneType::Mobile : PhoneType::Home, $joined));
        }

        return $person->setRelation('emailAddresses', $emails)
            ->setRelation('phoneNumbers', $phones)
            ->setRelation('addresses', new Collection);
    }

    private function email(int $constituentId, string $address, EmailType $type, int $joined): EmailAddress
    {
        $this->rows['email_addresses'][] = [$this->id('email_addresses'), $constituentId, $address, $type->value, true, $this->stamp($joined), $this->stamp($joined)];

        return (new EmailAddress)->forceFill(['constituent_id' => $constituentId, 'email' => $address]);
    }

    private function phone(int $constituentId, string $number, PhoneType $type, int $joined): PhoneNumber
    {
        $this->rows['phone_numbers'][] = [$this->id('phone_numbers'), $constituentId, $number, $type->value, true, $this->stamp($joined), $this->stamp($joined)];

        return (new PhoneNumber)->forceFill(['constituent_id' => $constituentId, 'number' => $number]);
    }

    private function address(string $line1, string $postal, int $place, int $joined, ?int $householdId = null, ?int $constituentId = null, AddressType $type = AddressType::Home): Address
    {
        [$city, $region] = SyntheticVocabulary::PLACES[$place];
        $line2 = $this->chance() < 0.05 ? 'Apt '.$this->random->getInt(1, 40) : null;

        $this->rows['addresses'][] = [
            $this->id('addresses'), $householdId, $constituentId, $type->value, $line1, $line2, $city, $region, $postal, 'US', true,
            $this->stamp($joined), $this->stamp($joined),
        ];

        return (new Address)->forceFill(['line1' => $line1, 'postal_code' => $postal]);
    }

    /**
     * The constituent's match keys, as `MatchKeyService` works them out
     * for a record on file.
     */
    private function keysOf(Constituent $constituent): void
    {
        foreach ($this->keys->keysFor($constituent) as $key) {
            $this->rows['constituent_match_keys'][] = [$this->id('constituent_match_keys'), $constituent->id, $key['kind']->value, $key['key']];
        }
    }

    /**
     * What a constituent gave, and the receipts, notes, and tasks that
     * followed.
     *
     * @param  Shape  $shape
     */
    private function give(Constituent $donor, array $shape, ?int $spouseId): void
    {
        $entries = [];

        if ($shape['plan'] !== null) {
            $entries = $this->monthly($donor, $shape['plan']);
        } elseif ($shape['giver']) {
            $entries = $this->gifts($donor, $this->giftCounts[$this->giver++], $spouseId);
        }

        $this->receipts($donor, $entries);
        $this->notes($donor, $shape['giver']);
    }

    /**
     * A donor's one-time gifts, from their first to the last before they
     * lapsed or to today.
     *
     * @return list<Entry>
     */
    private function gifts(Constituent $donor, int $count, ?int $spouseId): array
    {
        $first = $this->day($this->firstDay, $this->today - 1);
        $last = $this->chance() < 0.45 ? $this->day($first, $this->today) : $this->today;
        $base = $this->baseAmount();
        $anonymous = $this->chance() < 0.02;
        $days = [$first];

        for ($i = 1; $i < $count; $i++) {
            $days[] = $this->givingDay($first, $last);
        }

        sort($days);

        if ($base >= 1_000 && $this->chance() < 0.1) {
            $this->pledge($donor, $first, $base);
        }

        $entries = [];

        foreach ($days as $day) {
            $dollars = max(5, (int) round($base * (0.5 + $this->chance() * 1.5) / 5) * 5);
            $amount = $dollars * 100 + ($this->chance() < 0.08 ? $this->random->getInt(1, 99) : 0);
            $method = $this->method($base);
            $campaigns = $this->context->campaignsByYear[(int) substr($this->date($day), 0, 4)] ?? [];
            $campaign = $campaigns !== [] && $this->chance() < 0.4 ? $this->pick($campaigns) : null;
            $fund = $this->context->otherFundIds !== [] && $this->chance() >= 0.7 ? $this->pick($this->context->otherFundIds) : $this->context->defaultFundId;

            $entry = $this->gift($donor->id, $day, $amount, $method, $anonymous || $this->chance() < 0.01, null, $fund, $campaign, $this->chance() < 0.03);
            $entries[] = $entry;

            if ($spouseId !== null && $this->chance() < 0.06) {
                $this->softCredit($entry, $spouseId, SoftCreditType::HouseholdMember);
            } elseif ($donor->isOrganization() && $this->kept !== [] && $this->chance() < 0.15) {
                // A person kept for duplicates is a person on file: a contact at the organization.
                $this->softCredit($entry, $this->contactAt($donor->id), SoftCreditType::Solicitor);
            }

            if ($day <= $this->today - 5 && $this->chance() < 0.015) {
                $this->reverse($entry, $donor->id);
            }
        }

        return $entries;
    }

    /**
     * A monthly gift and its payments.
     *
     * @param  array{months: int, ago: int, status: RecurringPlanStatus}  $shape
     * @return list<Entry>
     */
    private function monthly(Constituent $donor, array $shape): array
    {
        $planId = $this->id('recurring_plans');
        $amount = $this->pick([10, 15, 20, 25, 25, 30, 50, 50, 75, 100]) * 100;
        $fund = $this->context->otherFundIds !== [] && $this->chance() < 0.2 ? $this->pick($this->context->otherFundIds) : $this->context->defaultFundId;
        $dayOfMonth = $this->random->getInt(1, 28);
        $start = $this->plan->asOf->startOfMonth()->subMonths($shape['ago'])->day($dayOfMonth);
        $installment = fn (int $k): int => intdiv($start->addMonths($k)->getTimestamp(), 86_400);

        $entries = [];

        for ($k = 0; $k < $shape['months']; $k++) {
            $entries[] = $this->gift($donor->id, min($this->today, $installment($k)), $amount, PaymentMethod::Card, false, $planId, $fund, null, false);
        }

        $status = $shape['status'];
        $lastPaid = $installment($shape['months'] - 1);
        $expires = $this->plan->asOf->startOfMonth()->addMonths(match ($status) {
            RecurringPlanStatus::Failed => -$this->random->getInt(1, 3),
            default => $this->chance() < 0.08 ? $this->random->getInt(-1, 2) : $this->random->getInt(3, 48),
        })->endOfMonth();
        $failedAt = match ($status) {
            RecurringPlanStatus::PastDue => $this->stamp($this->today - $this->random->getInt(1, 10)),
            RecurringPlanStatus::Failed => $this->stamp($this->today - $this->random->getInt(5, 40)),
            default => null,
        };

        $this->rows['recurring_plans'][] = [
            $planId, $donor->id, $fund, $amount, $this->context->currency, RecurringFrequency::Monthly->value, $status->value,
            PaymentMethod::Card->value, self::PROCESSOR, "bench_sub_{$planId}", $this->date($installment(0)),
            in_array($status, [RecurringPlanStatus::Active, RecurringPlanStatus::PastDue], true) ? $this->date(max($this->today + 1, $installment($shape['months']))) : null,
            match ($status) {
                RecurringPlanStatus::PastDue => $this->random->getInt(1, 2),
                RecurringPlanStatus::Failed => 4,
                default => 0,
            },
            $failedAt,
            match ($status) {
                RecurringPlanStatus::PastDue => 'Insufficient funds. Next attempt on '.gmdate('M j, Y', ($this->today + 3) * 86_400),
                RecurringPlanStatus::Failed => 'Expired card. No further attempts are scheduled',
                default => null,
            },
            $status === RecurringPlanStatus::Canceled ? $this->stamp(min($this->today, $lastPaid + $this->random->getInt(1, 25))) : null,
            $expires->toDateString(),
            $this->stamp($installment(0)),
            $this->stamp(min($this->today, $lastPaid)),
        ];

        return $entries;
    }

    /**
     * One gift, a draft until it is written, and its designations.
     *
     * @return Entry
     */
    private function gift(int $donorId, int $day, int $amount, PaymentMethod $method, bool $anonymous, ?int $planId, int $fundId, ?int $campaignId, bool $split): array
    {
        $id = $this->id('gifts');
        $value = $planId === null && $method !== PaymentMethod::Daf && $this->chance() < 0.03 ? intdiv($amount, 5) : 0;
        $deductible = $method === PaymentMethod::Daf ? 0 : $amount - $value;
        $processed = $method === PaymentMethod::Ach || ($method === PaymentMethod::Card && ($planId !== null || $this->chance() < 0.7));
        $asset = match ($method) {
            PaymentMethod::Stock => '100 shares of a publicly traded fund',
            PaymentMethod::InKind => 'Donated goods',
            default => null,
        };
        $date = $this->date($day);
        $at = $this->stamp($day, $this->random->getInt(540, 1_020));

        $this->rows['gifts'][] = [
            $id, GiftEntryType::Gift->value, GiftStatus::Draft->value, $donorId, $date, $amount, $this->context->currency,
            $value, $deductible, $method->value,
            $method === PaymentMethod::Check ? (string) $this->random->getInt(1_001, 9_999) : null,
            $method === PaymentMethod::Check ? $date : null,
            $processed ? self::PROCESSOR : null,
            $processed ? "bench_py_{$id}" : null,
            $asset, $anonymous, $planId, null, null, $this->pick($this->context->userIds), $at, $at,
        ];

        $designations = [['fund' => $fundId, 'campaign' => $campaignId, 'amount' => $amount]];

        if ($split && $amount >= 200 && $this->context->otherFundIds !== []) {
            $first = max(1, min($amount - 1, (int) round($amount * (0.3 + $this->chance() * 0.4))));
            $others = array_values(array_diff([...$this->context->otherFundIds, $this->context->defaultFundId], [$fundId]));
            $other = $others === [] ? $fundId : $this->pick($others);
            $designations = [
                ['fund' => $fundId, 'campaign' => $campaignId, 'amount' => $first],
                ['fund' => $other, 'campaign' => null, 'amount' => $amount - $first],
            ];
        }

        $this->designate($id, $designations, $at);

        return [
            'id' => $id, 'day' => $day, 'amount' => $amount, 'deductible' => $deductible, 'value' => $value, 'method' => $method,
            'processed' => $processed, 'asset' => $asset, 'designations' => $designations,
        ];
    }

    /**
     * A refund or a correction of a gift: in full, or half of a gift to one
     * fund.
     *
     * @param  Entry  $gift
     */
    private function reverse(array $gift, int $donorId): void
    {
        $id = $this->id('gifts');
        $day = min($this->today, $gift['day'] + $this->random->getInt(1, 30));
        $partial = $gift['value'] === 0 && count($gift['designations']) === 1 && $gift['amount'] >= 200 && $this->chance() < 0.2;
        $amount = $partial ? -intdiv($gift['amount'], 2) : -$gift['amount'];
        $reason = $this->pick([ReversalReason::Refund, ReversalReason::Refund, ReversalReason::Refund, ReversalReason::EntryError, ReversalReason::EntryError, ReversalReason::ReturnedPayment, ReversalReason::Chargeback]);
        $at = $this->stamp($day, 600);

        $this->rows['gifts'][] = [
            $id, GiftEntryType::Reversal->value, GiftStatus::Draft->value, $donorId, $this->date($day), $amount, $this->context->currency,
            $partial ? 0 : -$gift['value'],
            $partial ? -min($gift['deductible'], -$amount) : -$gift['deductible'],
            $gift['method']->value, null, null,
            $gift['processed'] ? self::PROCESSOR : null,
            $gift['processed'] ? "bench_re_{$id}" : null,
            $gift['asset'], false, null, $gift['id'], $reason->value, $this->pick($this->context->userIds), $at, $at,
        ];

        $this->designate($id, $partial
            ? [['fund' => $gift['designations'][0]['fund'], 'campaign' => $gift['designations'][0]['campaign'], 'amount' => $amount]]
            : array_map(fn (array $line): array => [...$line, 'amount' => -$line['amount']], $gift['designations']), $at);
    }

    /**
     * @param  list<array{fund: int, campaign: int|null, amount: int}>  $designations
     */
    private function designate(int $giftId, array $designations, string $at): void
    {
        foreach ($designations as $line) {
            $this->rows['gift_designations'][] = [$this->id('gift_designations'), $giftId, $line['fund'], $line['campaign'], $line['amount'], $at, $at];
        }
    }

    /**
     * @param  Entry  $gift
     */
    private function softCredit(array $gift, int $constituentId, SoftCreditType $type): void
    {
        $at = $this->stamp($gift['day'], 660);

        $this->rows['soft_credits'][] = [$this->id('soft_credits'), $gift['id'], $constituentId, $type->value, $gift['amount'], $this->pick($this->context->userIds), $at, $at];
    }

    private function pledge(Constituent $donor, int $day, int $base): void
    {
        $ends = $day + $this->random->getInt(365, 3 * 365);
        $status = match (true) {
            $ends > $this->today => PledgeStatus::Active,
            $this->chance() < 0.75 => PledgeStatus::Fulfilled,
            default => PledgeStatus::WrittenOff,
        };
        $at = $this->stamp($day);

        $this->rows['pledges'][] = [
            $this->id('pledges'), $donor->id, $this->context->otherFundIds === [] ? $this->context->defaultFundId : $this->pick($this->context->otherFundIds),
            $base * 300, $this->context->currency, PledgeFrequency::Annual->value, $this->date($day), $this->date($day), $this->date($ends),
            $status->value, $this->pick($this->context->userIds), $at, $at,
        ];
    }

    /**
     * The donor's receipts: a statement for each past year in which they
     * gave, and a receipt for each gift of this year that is a month old.
     * A few are missed, and a few voided, so some gifts stay unacknowledged.
     *
     * @param  list<Entry>  $entries
     */
    private function receipts(Constituent $donor, array $entries): void
    {
        $byYear = [];

        foreach ($entries as $entry) {
            $byYear[(int) substr($this->date($entry['day']), 0, 4)][] = $entry;
        }

        $method = $donor->emailAddresses->isNotEmpty() && ! $donor->do_not_email ? DeliveryMethod::Email : DeliveryMethod::Letter;
        $name = $donor->isOrganization() ? (string) $donor->organization_name : $this->names->displayName($donor->first_name, $donor->last_name);

        foreach ($byYear as $year => $gifts) {
            if ($year < $this->thisYear) {
                if ($this->chance() < 0.97) {
                    $this->receipt($donor->id, $name, $method, ReceiptType::AnnualStatement, $gifts, intdiv(gmmktime(15, 0, 0, 1, 20, $year + 1) ?: 0, 86_400), $year);
                }

                continue;
            }

            foreach ($gifts as $gift) {
                if ($gift['day'] <= $this->today - 30 && $this->chance() < 0.85) {
                    $this->receipt($donor->id, $name, $method, ReceiptType::SingleGift, [$gift], $gift['day'] + 2, null);
                }
            }
        }
    }

    /**
     * @param  non-empty-list<Entry>  $gifts
     */
    private function receipt(int $constituentId, string $name, DeliveryMethod $method, ReceiptType $type, array $gifts, int $issued, ?int $year): void
    {
        $id = $this->id('receipts');
        $number = $this->receiptNumber++;
        $at = $this->stamp(min($this->today, $issued), 900);
        $voided = $this->chance() < 0.003;

        $this->rows['receipts'][] = [
            $id, $number, $type->value, $constituentId, $method->value,
            $year === null ? null : "{$year}-01-01", $year === null ? null : "{$year}-12-31",
            $this->context->currency,
            array_sum(array_column($gifts, 'amount')), array_sum(array_column($gifts, 'deductible')),
            $name, '{"benchmark":true}', "<p>Receipt {$number}</p>",
            $at, $this->context->userIds[0],
            $voided ? $this->stamp(min($this->today, $issued + 10), 900) : null,
            $voided ? 'Issued in error.' : null,
            $at, $at,
        ];

        foreach ($gifts as $gift) {
            $this->rows['gift_receipt'][] = [$id, $gift['id']];
        }
    }

    /**
     * Calls, emails, meetings, and notes about a constituent, and now and
     * then a task, some still open.
     */
    private function notes(Constituent $constituent, bool $gives): void
    {
        for ($odds = $gives ? 0.4 : 0.08, $made = 0; $made < 12 && $this->chance() < $odds; $made++) {
            $day = $this->day($this->firstDay, $this->today);
            $at = $this->stamp($day, $this->random->getInt(540, 1_020));
            $type = $this->pick([InteractionType::Call, InteractionType::Email, InteractionType::Meeting, InteractionType::Note, InteractionType::Note]);

            $this->rows['interactions'][] = [
                $this->id('interactions'), $type->value, $constituent->id, $this->pick(SyntheticVocabulary::NOTE_SUBJECTS),
                $this->pick(SyntheticVocabulary::NOTE_BODIES), $at, null, null, null, $this->pick($this->context->userIds), $at, $at,
            ];
        }

        if ($gives && $this->chance() < 0.04) {
            $open = $this->chance() < 0.35;
            $due = $open ? $this->today + $this->random->getInt(-20, 30) : $this->day($this->firstDay, $this->today - 1);
            $at = $this->stamp(min($this->today, $due - 7), 600);

            $this->rows['interactions'][] = [
                $this->id('interactions'), InteractionType::Task->value, $constituent->id, $this->pick(SyntheticVocabulary::TASK_SUBJECTS),
                null, null, $this->date($due), $this->pick($this->context->userIds),
                $open ? null : $this->stamp(min($this->today, $due + $this->random->getInt(0, 5)), 840),
                $this->pick($this->context->userIds), $at, $at,
            ];
        }
    }

    /**
     * The size of gift a donor usually gives, in dollars.
     */
    private function baseAmount(): int
    {
        $roll = $this->chance();

        return match (true) {
            $roll < 0.45 => $this->random->getInt(2, 10) * 5,
            $roll < 0.80 => $this->random->getInt(2, 10) * 25,
            $roll < 0.95 => $this->random->getInt(3, 10) * 100,
            $roll < 0.993 => $this->random->getInt(1, 10) * 1_000,
            default => $this->random->getInt(1, 10) * 10_000,
        };
    }

    private function method(int $base): PaymentMethod
    {
        $roll = $this->chance();

        if ($base >= 10_000) {
            return match (true) {
                $roll < 0.4 => PaymentMethod::Check,
                $roll < 0.6 => PaymentMethod::Ach,
                $roll < 0.85 => PaymentMethod::Daf,
                default => PaymentMethod::Stock,
            };
        }

        return match (true) {
            $roll < 0.5 => PaymentMethod::Card,
            $roll < 0.77 => PaymentMethod::Check,
            $roll < 0.85 => PaymentMethod::Ach,
            $roll < 0.91 => PaymentMethod::Cash,
            $roll < 0.96 => PaymentMethod::Daf,
            $roll < 0.98 => PaymentMethod::Other,
            $roll < 0.99 => PaymentMethod::Stock,
            default => PaymentMethod::InKind,
        };
    }

    /**
     * A day between two, more likely in December and November, as giving is.
     */
    private function givingDay(int $from, int $to): int
    {
        for ($try = 0; $try < 4; $try++) {
            $day = $this->day($from, $to);
            $month = (int) substr($this->date($day), 5, 2);

            if ($this->chance() < match ($month) {
                12 => 1.0,
                11 => 0.6,
                default => 0.35,
            }) {
                return $day;
            }
        }

        return $this->day($from, $to);
    }

    private function emailFor(?string $first, string $last, int $id): string
    {
        $local = preg_replace('/[^a-z.]/', '', mb_strtolower(($first === null ? '' : "{$first}.").$last)) ?? 'donor';

        return "{$local}{$id}@".$this->pick(['example.com', 'example.org', 'example.net']);
    }

    private function phoneFor(int $place): string
    {
        return sprintf('(%03d) %03d-%04d', SyntheticVocabulary::PLACES[$place][3], $this->random->getInt(200, 999), $this->random->getInt(0, 9_999));
    }

    private function street(): string
    {
        return $this->random->getInt(1, 9_999).' '.$this->pick(SyntheticVocabulary::STREETS).' '.$this->pick(SyntheticVocabulary::STREET_SUFFIXES);
    }

    private function postalCode(int $place): string
    {
        return sprintf('%05d', SyntheticVocabulary::PLACES[$place][2] + $this->random->getInt(0, 299));
    }

    /**
     * Someone on file other than the organization, to credit as its contact.
     */
    private function contactAt(int $organizationId): int
    {
        // Only individuals are kept, and each was written before the organization.
        $contact = $this->kept === [] ? null : $this->pick($this->kept);

        return $contact['id'] ?? $organizationId;
    }

    /**
     * @param  Person  $person
     */
    private function keep(array $person): void
    {
        if (count($this->kept) < self::KEPT_FOR_DUPLICATES) {
            $this->kept[] = $person;

            return;
        }

        $this->kept[$this->keptAt] = $person;
        $this->keptAt = ($this->keptAt + 1) % self::KEPT_FOR_DUPLICATES;
    }

    /**
     * @phpstan-impure
     */
    private function id(string $table): int
    {
        return $this->next[$table]++;
    }

    /**
     * @phpstan-impure
     */
    private function day(int $from, int $to): int
    {
        return $from >= $to ? $from : $this->random->getInt($from, $to);
    }

    private function date(int $day): string
    {
        return $this->dates[$day] ??= gmdate('Y-m-d', $day * 86_400);
    }

    private function stamp(int $day, int $minute = 720): string
    {
        return gmdate('Y-m-d H:i:s', $day * 86_400 + $minute * 60);
    }

    /**
     * @phpstan-impure
     */
    private function chance(): float
    {
        return $this->random->getFloat(0.0, 1.0);
    }

    /**
     * @template T
     *
     * @param  non-empty-list<T>  $items
     * @return T
     *
     * @phpstan-impure
     */
    private function pick(array $items): mixed
    {
        return $items[$this->random->getInt(0, count($items) - 1)];
    }

    /**
     * @return array<string, list<Row>>
     */
    private function empty(): array
    {
        return array_fill_keys(array_keys(self::COLUMNS), []);
    }
}
