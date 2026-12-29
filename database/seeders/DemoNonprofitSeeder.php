<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Connections\ManageConnectionsAction;
use App\Actions\Constituents\BuildMatchKeysAction;
use App\Actions\Constituents\CreateConstituentAction;
use App\Actions\Constituents\Data\ConstituentData;
use App\Actions\Gifts\AdjustGiftAction;
use App\Actions\Gifts\CloseGiftBatchAction;
use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftBatchData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\Data\TributeData;
use App\Actions\Gifts\ManageGiftBatchAction;
use App\Actions\Gifts\PostGiftBatchAction;
use App\Actions\Gifts\RecordGiftAction;
use App\Actions\Gifts\ReverseGiftAction;
use App\Actions\GivingPages\Data\GivingPageData;
use App\Actions\GivingPages\ManageGivingPagesAction;
use App\Actions\Imports\Data\ImportOptionsData;
use App\Actions\Imports\StartImportAction;
use App\Actions\Mcp\CreateMcpTokenAction;
use App\Actions\Mcp\Data\McpInvocationData;
use App\Actions\Mcp\RecordMcpInvocationAction;
use App\Actions\Organization\Data\ReceiptSettingsData;
use App\Actions\Organization\UpdateOrganizationSettingsAction;
use App\Actions\Organization\UpdateReceiptSettingsAction;
use App\Actions\Receipts\IssueReceiptAction;
use App\Actions\Users\CreateUserAction;
use App\Contracts\Extensions\ProvidesDemoData;
use App\Enums\AddressType;
use App\Enums\AffiliationRole;
use App\Enums\ConnectionRole;
use App\Enums\CustomFieldEntity;
use App\Enums\CustomFieldType;
use App\Enums\DeliveryMethod;
use App\Enums\DemoAccount;
use App\Enums\EmailType;
use App\Enums\FundRestriction;
use App\Enums\GiftBatchStatus;
use App\Enums\GiftEntryType;
use App\Enums\HouseholdRole;
use App\Enums\ImportRowStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Enums\InteractionType;
use App\Enums\McpOutcome;
use App\Enums\McpPrimitiveKind;
use App\Enums\McpTier;
use App\Enums\McpTokenLifetime;
use App\Enums\PaymentMethod;
use App\Enums\PhoneType;
use App\Enums\PledgeFrequency;
use App\Enums\PledgeStatus;
use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Enums\TributeType;
use App\Enums\WebhookEventStatus;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\CustomFieldDefinition;
use App\Models\EmailAddress;
use App\Models\ExternalReference;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\GivingPage;
use App\Models\Household;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\Interaction;
use App\Models\PaymentWebhookEvent;
use App\Models\PhoneNumber;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Models\Tag;
use App\Models\User;
use App\Services\Constituents\MatchKeyService;
use App\Services\Demo\DemoMode;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportMatcher;
use App\Services\Mcp\Data\McpConnection;
use App\Services\Mcp\McpArgumentRedactor;
use App\Services\Money\MoneyService;
use App\Services\Receipts\Data\ReceiptDocument;
use App\Services\Receipts\ReceiptDocumentService;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Seeds a small, realistic nonprofit for local development and demonstrations.
 *
 * It creates 160 constituents and three calendar years of giving, ending
 * today. Everything in the ledger is recorded through the application's own
 * actions, so the data obeys every rule the application enforces.
 *
 * The data is deterministic: seeding on the same date produces the same
 * records. Run it once, on a database that holds no donor data:
 *
 *     php artisan db:seed --class=DemoNonprofitSeeder
 */
class DemoNonprofitSeeder extends Seeder
{
    use WithoutModelEvents;

    private const int SEED = 20_260_101;

    private const string ORGANIZATION = 'Mill Street Community Center';

    /**
     * What the organization means to raise in a year.
     */
    private const int ANNUAL_GOAL_CENTS = 300_000_00;

    private const array FIRST_NAMES = [
        'Karen', 'David', 'Samuel', 'Nancy', 'Mark', 'Hannah', 'Luis', 'Susan', 'Paul', 'Julie',
        'Brian', 'Linda', 'Victor', 'Laura', 'Kevin', 'Amy', 'Scott', 'Maria', 'Eric', 'Angela',
        'Thomas', 'Carol', 'Carlos', 'Diane', 'Jason', 'Emily', 'Daniel', 'Denise', 'Greg', 'Deborah',
        'Peter', 'Cindy', 'Henry', 'Janet', 'Tim', 'Patricia', 'Miguel', 'Ruth', 'Frank', 'Sandra',
        'George', 'Anita', 'Walter', 'Michelle', 'Doug', 'Barbara', 'Kenneth', 'Teresa', 'Keith', 'Joyce',
        'Steven', 'Carmen', 'Ronald', 'Lisa', 'Craig', 'Helen', 'Jeff', 'Rosa', 'Andrew', 'Wendy',
    ];

    private const array LAST_NAMES = [
        'Martinez', 'Johnson', 'Nguyen', 'Miller', 'Olson', 'Garcia', 'Peterson', 'Baker', 'Murphy', 'Lopez',
        'Hansen', 'Walker', 'Sullivan', 'Wagner', 'Sanchez', 'Patel', 'Russo', 'Howard', 'Kim', 'Novak',
        'Fisher', 'Carter', 'Bennett', 'Delgado', 'Rosen', 'Hughes', 'Jackson', 'Schmidt', 'Tanaka', 'Harris',
        'Ramirez', 'Larson', 'Brooks', 'Price', 'Meyer', 'Torres', 'Wong', 'Foster', 'Cooper', 'Ahmed',
        'Anderson', 'Cruz', 'Lee', 'Jensen', 'Reyes', 'Parker', 'Kaplan', 'Thompson', 'Watson', 'Shah',
        'Collins', 'Silva', 'Tran', 'Turner', 'Davis', 'Gray', 'Mendoza', 'Weber', 'Robinson', 'Kelly',
    ];

    private const array NICKNAMES = [
        'Samuel' => 'Sam', 'Thomas' => 'Tom', 'Daniel' => 'Dan', 'Deborah' => 'Deb', 'Patricia' => 'Pat',
        'Walter' => 'Walt', 'Kenneth' => 'Ken', 'Teresa' => 'Terri', 'Steven' => 'Steve', 'Ronald' => 'Ron',
    ];

    private const array BUSINESSES = [
        'Northfield Manufacturing', 'Summit Path Credit Union', 'Main Street Bakery', 'Oak Street Dental',
        'Reed & Carlson Architects', 'Springfield Printing', 'Riverbend Hardware', 'Mill Creek Veterinary Clinic',
        'Second Street Books', 'Carlson Landscaping',
    ];

    private const array FOUNDATIONS = [
        'The Hollis Family Foundation', 'Meridian Community Foundation', 'Wren Hill Foundation', 'Three Rivers Education Trust',
    ];

    private const array DAF_SPONSORS = ['Lakeshore Charitable Fund', 'Pinecrest Donor Advised Funds'];

    private const array STREETS = [
        'Alder', 'Birch', 'Cedar', 'Dogwood', 'Elm', 'Fir', 'Garnet', 'Hawthorne', 'Juniper',
        'Kestrel', 'Laurel', 'Maple', 'Oak', 'Poplar', 'Quince', 'Spruce', 'Tamarack', 'Willow',
    ];

    private const array CITIES = [
        ['Springfield', 'OR', '97477'], ['Eugene', 'OR', '97401'], ['Corvallis', 'OR', '97330'],
        ['Albany', 'OR', '97321'], ['Cottage Grove', 'OR', '97424'], ['Junction City', 'OR', '97448'],
    ];

    private Randomizer $random;

    private CarbonImmutable $now;

    private CarbonImmutable $today;

    /** @var list<int> */
    private array $years = [];

    private User $staff;

    /** @var array<string, Fund> */
    private array $funds = [];

    /** @var array<string, Campaign> */
    private array $campaigns = [];

    /** @var array<string, GivingPage> */
    private array $givingPages = [];

    /** @var array<string, Tag> */
    private array $tags = [];

    /** @var list<Constituent> */
    private array $solos = [];

    /** @var list<array{Constituent, Constituent}> */
    private array $couples = [];

    /** @var list<Constituent> */
    private array $businesses = [];

    /** @var list<Constituent> */
    private array $foundations = [];

    /** @var list<Constituent> */
    private array $dafSponsors = [];

    /** @var array<int, Constituent> Employers that match gifts, keyed by employee id. */
    private array $employers = [];

    /** @var array<string, true> */
    private array $usedNames = [];

    /** @var array<string, true> */
    private array $usedPhones = [];

    /** @var array<int, list<array{CarbonImmutable, GiftData}>> Checks that arrive by mail, keyed by year. */
    private array $mail = [];

    /** @var list<Gift> */
    private array $cardGifts = [];

    /** @var list<Gift> */
    private array $checkGifts = [];

    /** @var list<Gift> */
    private array $majorGifts = [];

    /** @var list<Pledge> */
    private array $openPledges = [];

    /** @var list<array{RecurringPlan, Constituent}> */
    private array $troubledPlans = [];

    /** @var list<Constituent> */
    private array $lapsedDonors = [];

    /** @var array<int, Constituent> */
    private array $galaGuests = [];

    private int $clock = 0;

    /**
     * Requests an AI connection made today so far, spaced a few minutes apart
     * and before the present.
     */
    private int $aiRequestsToday = 0;

    /**
     * The open batch the development account prepared with Claude from the
     * day's mail, for the AI activity to point to.
     */
    private ?GiftBatch $batchPreparedWithAi = null;

    private int $payments = 0;

    private int $webhookEvents = 0;

    public function __construct(
        private readonly CreateConstituentAction $createConstituent,
        private readonly ManageConnectionsAction $manageConnections,
        private readonly BuildMatchKeysAction $buildMatchKeys,
        private readonly MatchKeyService $matchKeys,
        private readonly RecordGiftAction $recordGift,
        private readonly ReverseGiftAction $reverseGift,
        private readonly AdjustGiftAction $adjustGift,
        private readonly CloseGiftBatchAction $closeGiftBatch,
        private readonly PostGiftBatchAction $postGiftBatch,
        private readonly IssueReceiptAction $issueReceipt,
        private readonly ReceiptDocumentService $receiptDocuments,
        private readonly UpdateOrganizationSettingsAction $updateOrganizationSettings,
        private readonly UpdateReceiptSettingsAction $updateReceiptSettings,
        private readonly ManageGiftBatchAction $manageGiftBatch,
        private readonly CreateUserAction $createUser,
        private readonly ManageGivingPagesAction $manageGivingPages,
        private readonly StartImportAction $startImport,
        private readonly MoneyService $money,
        private readonly ExtensionRegistry $extensions,
        private readonly DemoMode $demo,
        private readonly CreateMcpTokenAction $createMcpToken,
        private readonly RecordMcpInvocationAction $recordMcpInvocation,
        private readonly McpArgumentRedactor $redactor,
        private readonly ClientRepository $oauthClients,
    ) {}

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->random = new Randomizer(new Mt19937(self::SEED));
        $this->now = CarbonImmutable::now();
        $this->today = $this->now->startOfDay();
        $this->years = [$this->today->year - 2, $this->today->year - 1, $this->today->year];

        DB::transaction(function (): void {
            $this->seedStaff();
            $this->seedFunds();
            $this->seedOrganization();
            $this->seedCampaigns();
            $this->seedGivingPages();
            $this->seedTagsAndCustomFields();
            $this->seedPeople();
            $this->seedOrganizations();
            $this->seedAffiliations();
            $this->seedMonthlyGiving();
            $this->seedAnnualGiving();
            $this->seedMajorGiving();
            $this->seedPledges();
            $this->seedOccasionalGiving();
            $this->seedOrganizationGiving();
            $this->seedMailBatches();
            $this->seedCorrections();
            $this->seedRecentMail();
            $this->seedReceipts();
            $this->seedInteractions();
            $this->seedAiActivity();
            $this->seedLabels();
            $this->seedWebhookActivity();
            $this->seedImports();
            $this->seedDataHealthExamples();
            $this->seedConnections();
            $this->seedMatchKeys();
        });

        $this->seedExtensions();
    }

    /**
     * The organization's profile: a calendar fiscal year, an annual goal for
     * the Home page to measure revenue against, and what its receipts say
     * about it.
     */
    private function seedOrganization(): void
    {
        $this->updateOrganizationSettings->handle(self::ORGANIZATION, 1, self::ANNUAL_GOAL_CENTS, $this->funds['general']);

        $this->updateReceiptSettings->handle(new ReceiptSettingsData(
            legalName: self::ORGANIZATION.', Inc.',
            ein: '12-3456789',
            addressLine1: '200 Mill Street',
            addressLine2: 'Suite 3',
            city: 'Springfield',
            region: 'OR',
            postalCode: '97477',
            contactEmail: 'giving@example.org',
            contactPhone: '(541) 555-0100',
            signerName: 'Jordan Ellis',
            signerTitle: 'Executive Director',
            closing: 'Your support keeps our programs open to every family in the valley. Thank you.',
        ));
    }

    /**
     * One account for each role, so that every role can be tried at once.
     * Entries are attributed to the first account there is.
     *
     * The password is `password` on a development machine. Anywhere else it
     * is made up, and shown once when the seeder is run from the console. A
     * public demo needs none: its sign-in page signs a visitor in as one of
     * these accounts. There the password is not shown, so that it is not
     * left in a log.
     */
    private function seedStaff(): void
    {
        $password = app()->environment('local', 'testing') ? 'password' : Str::password(20, symbols: false);
        $created = [];

        foreach (DemoAccount::cases() as $account) {
            if (User::query()->where('email', $account->email())->doesntExist()) {
                $created[] = $this->createUser->handle($account->displayName(), $account->email(), $account->role(), $password);
            }
        }

        $this->staff = User::query()->orderBy('id')->firstOrFail();

        if ($created !== []) {
            $this->command?->info($this->demo->isEnabled()
                ? 'Demo accounts, which the sign-in page signs a visitor in to:'
                : "Demo accounts, each with the password {$password}:");
            $this->command?->table(['Role', 'Email'], array_map(
                fn (User $user): array => [(string) $user->role->getLabel(), $user->email],
                $created,
            ));
        }
    }

    /**
     * What each enabled extension adds of its own. It is asked once the
     * core's sample data is committed and its events have been raised, so
     * that an extension which listens to them starts with a short history.
     * One that cannot make its sample data is set aside, and the demo is
     * seeded without it.
     */
    private function seedExtensions(): void
    {
        $this->extensions->gather(ProvidesDemoData::class, function (ProvidesDemoData $extension): bool {
            $extension->seedDemoData();

            return true;
        });
    }

    private function seedFunds(): void
    {
        $this->at($this->startOfHistory()->subYears(3), function (): void {
            $this->funds = [
                'general' => Fund::create(['name' => 'General Fund', 'code' => 'GEN', 'gl_code' => '4000', 'description' => 'Unrestricted operating support.', 'is_public' => true]),
                'building' => Fund::create(['name' => 'Building Fund', 'code' => 'BLDG', 'gl_code' => '4100', 'restriction' => FundRestriction::Restricted, 'description' => 'Renovation and expansion of the community center.']),
                'scholarship' => Fund::create(['name' => 'Scholarship Fund', 'code' => 'SCHOL', 'gl_code' => '4200', 'restriction' => FundRestriction::Restricted, 'description' => 'Program fee assistance for families.', 'is_public' => true]),
                'youth' => Fund::create(['name' => 'Youth Programs', 'code' => 'YOUTH', 'gl_code' => '4300', 'restriction' => FundRestriction::Restricted, 'description' => 'After-school and summer programs.', 'is_public' => true]),
                'relief' => Fund::create(['name' => "Flood Relief {$this->years[0]}", 'code' => 'RELIEF', 'gl_code' => '4900', 'restriction' => FundRestriction::Restricted, 'description' => 'Emergency appeal. Closed to new gifts.']),
            ];
        });

        $this->funds['relief']->forceFill(['archived_at' => CarbonImmutable::parse("{$this->years[1]}-01-31 12:00:00")])->save();
    }

    private function seedCampaigns(): void
    {
        foreach ($this->years as $year) {
            $code = substr((string) $year, -2);

            $this->at(CarbonImmutable::parse("{$year}-01-01")->subDays(30), function () use ($year, $code): void {
                $annual = Campaign::create(['name' => "Annual Fund {$year}", 'code' => "AF{$code}", 'starts_on' => "{$year}-01-01", 'ends_on' => "{$year}-12-31", 'goal_cents' => 25_000_000]);

                $this->campaigns["annual-{$year}"] = $annual;
                $this->campaigns["spring-{$year}"] = Campaign::create(['parent_id' => $annual->id, 'name' => "Spring Appeal {$year}", 'code' => "AF{$code}-SPR", 'starts_on' => "{$year}-04-01", 'ends_on' => "{$year}-05-31", 'goal_cents' => 6_000_000]);
                $this->campaigns["year-end-{$year}"] = Campaign::create(['parent_id' => $annual->id, 'name' => "Year-End Appeal {$year}", 'code' => "AF{$code}-YE", 'starts_on' => "{$year}-11-15", 'ends_on' => "{$year}-12-31", 'goal_cents' => 12_000_000]);
                $this->campaigns["gala-{$year}"] = Campaign::create(['name' => "Harvest Gala {$year}", 'code' => "GALA{$code}", 'starts_on' => "{$year}-09-01", 'ends_on' => "{$year}-10-15", 'goal_cents' => 8_000_000]);
            });
        }

        $this->at(CarbonImmutable::parse("{$this->years[0]}-05-01"), function (): void {
            $this->campaigns['capital'] = Campaign::create([
                'name' => 'Building for Tomorrow',
                'code' => 'CAP',
                'starts_on' => "{$this->years[0]}-06-01",
                'ends_on' => ($this->years[2] + 1).'-12-31',
                'goal_cents' => 75_000_000,
                'description' => 'Capital campaign for the new program wing.',
            ]);
        });

        foreach (['annual', 'spring', 'year-end', 'gala'] as $kind) {
            $this->campaigns["{$kind}-{$this->years[0]}"]
                ->forceFill(['archived_at' => CarbonImmutable::parse("{$this->years[1]}-02-15 12:00:00")])
                ->save();
        }
    }

    /**
     * The public giving pages: the default page, where the donor chooses
     * among the funds offered to the public, a page for each appeal that is
     * running, and a draft that is not yet open.
     */
    private function seedGivingPages(): void
    {
        $year = $this->years[2];

        $this->at($this->moment(CarbonImmutable::parse("{$year}-01-02")), function () use ($year): void {
            $this->givingPages = [
                'give' => $this->manageGivingPages->create(new GivingPageData(
                    title: 'Give to '.self::ORGANIZATION,
                    slug: 'give',
                    intro: "Your gift keeps the doors open for after-school programs, senior lunches, and a place where neighbors meet.\n\nThank you for being part of it.",
                    campaign: $this->campaigns["annual-{$year}"],
                    isPublished: true,
                    isDefault: true,
                )),
                'year-end' => $this->manageGivingPages->create(new GivingPageData(
                    title: "Year-End Appeal {$year}",
                    slug: 'year-end',
                    intro: 'Help us finish the year strong. Every gift made by December 31 goes straight to next year\'s programs.',
                    fund: $this->funds['general'],
                    campaign: $this->campaigns["year-end-{$year}"],
                    isPublished: true,
                )),
                'building' => $this->manageGivingPages->create(new GivingPageData(
                    title: 'Building for Tomorrow',
                    slug: 'building-for-tomorrow',
                    intro: 'The new program wing adds four classrooms and an accessible entrance. Your gift builds it.',
                    fund: $this->funds['building'],
                    campaign: $this->campaigns['capital'],
                    presetAmounts: [10_000, 25_000, 50_000, 100_000, 250_000],
                    allowRecurring: false,
                    isPublished: true,
                )),
                'gala' => $this->manageGivingPages->create(new GivingPageData(
                    title: 'Harvest Gala Sponsorships',
                    slug: 'gala-sponsorships',
                    fund: $this->funds['general'],
                    presetAmounts: [50_000, 100_000, 250_000],
                    allowRecurring: false,
                )),
            ];
        });
    }

    private function seedTagsAndCustomFields(): void
    {
        foreach (['Board member', 'Volunteer', 'Major donor', 'Monthly donor', 'Event attendee'] as $name) {
            $this->tags[$name] = Tag::create(['name' => $name]);
        }

        CustomFieldDefinition::create([
            'entity' => CustomFieldEntity::Constituent,
            'key' => 'volunteer_interests',
            'label' => 'Volunteer interests',
            'type' => CustomFieldType::MultiSelect,
            'options' => ['Events', 'Tutoring', 'Facilities', 'Front desk'],
        ]);
        CustomFieldDefinition::create([
            'entity' => CustomFieldEntity::Constituent,
            'key' => 'newsletter',
            'label' => 'Receives the newsletter',
            'type' => CustomFieldType::Boolean,
            'sort_order' => 1,
        ]);
        CustomFieldDefinition::create([
            'entity' => CustomFieldEntity::Gift,
            'key' => 'appeal_code',
            'label' => 'Appeal code',
            'type' => CustomFieldType::Text,
        ]);
    }

    /**
     * 48 people on their own and 44 couples, eight of them with a child.
     */
    private function seedPeople(): void
    {
        for ($i = 0; $i < 48; $i++) {
            $this->solos[] = $this->person();
        }

        for ($i = 0; $i < 44; $i++) {
            $primary = $this->person();
            $household = $primary->household()->firstOrFail();
            $sharedName = $this->chance(75) ? (string) $primary->last_name : null;

            $this->couples[] = [$primary, $this->person($household, HouseholdRole::Spouse, $sharedName, isDeceased: $i >= 42)];

            if ($i < 8) {
                $this->person($household, HouseholdRole::Child, (string) $primary->last_name, isChild: true);
            }
        }

        foreach (array_slice($this->solos, 46) as $moved) {
            $moved->forceFill(['archived_at' => CarbonImmutable::parse("{$this->years[1]}-03-10 10:00:00")])->save();
        }
    }

    private function person(
        ?Household $household = null,
        ?HouseholdRole $role = null,
        ?string $lastName = null,
        bool $isDeceased = false,
        bool $isChild = false,
    ): Constituent {
        [$firstName, $lastName] = $this->name($lastName);
        $joined = $this->startOfHistory()->subDays($this->int(30, 900));

        return $this->at($joined, function () use ($household, $role, $firstName, $lastName, $isDeceased, $isChild): Constituent {
            $person = $this->createConstituent->handle(ConstituentData::individual(
                firstName: $firstName,
                lastName: $lastName,
                household: $household,
                householdRole: $role,
                prefix: ! $isChild && $this->chance(6) ? 'Dr.' : null,
                preferredName: $this->chance(60) ? (self::NICKNAMES[$firstName] ?? null) : null,
                isDeceased: $isDeceased,
                doNotMail: $this->chance(4),
                doNotCall: $this->chance(8),
                emailReceiptsOnly: $this->chance(10),
                anonymousDonor: $this->chance(3),
            ));

            if (! $isChild && ! $isDeceased) {
                $this->contactPoints($person, Str::lower("{$firstName}.{$lastName}"));
            }

            if ($household === null) {
                $this->address($person->household()->firstOrFail(), null, AddressType::Home);
            }

            return $person;
        });
    }

    /**
     * A first and last name nobody else in the data has.
     *
     * @return array{string, string}
     */
    private function name(?string $lastName): array
    {
        do {
            $first = $this->pick(self::FIRST_NAMES);
            $last = $lastName ?? $this->pick(self::LAST_NAMES);
        } while (isset($this->usedNames["{$first} {$last}"]));

        $this->usedNames["{$first} {$last}"] = true;

        return [$first, $last];
    }

    private function contactPoints(Constituent $person, string $mailbox): void
    {
        if ($this->chance(85)) {
            EmailAddress::create(['constituent_id' => $person->id, 'email' => "{$mailbox}@example.org", 'is_primary' => true]);

            if ($this->chance(20)) {
                EmailAddress::create(['constituent_id' => $person->id, 'email' => "{$mailbox}@work.example", 'type' => EmailType::Work]);
            }
        }

        if ($this->chance(70)) {
            PhoneNumber::create(['constituent_id' => $person->id, 'number' => $this->phoneNumber(), 'is_primary' => true]);
        }
    }

    /**
     * A phone number nobody else in the data has. The numbers set aside for
     * fiction are few, 555-0100 to 555-0199 in each area code, so two
     * people can draw the same one. The second takes the next that is free,
     * and no two records share a number unless they are meant to.
     */
    private function phoneNumber(): string
    {
        $areaCodes = ['503', '541', '971'];
        $area = (int) array_search($this->pick($areaCodes), $areaCodes, true);
        $line = $this->int(0, 99);

        do {
            $number = sprintf('+1%s55501%02d', $areaCodes[$area], $line);
            $line++;

            if ($line === 100) {
                $line = 0;
                $area = ($area + 1) % count($areaCodes);
            }
        } while (isset($this->usedPhones[$number]));

        $this->usedPhones[$number] = true;

        return $number;
    }

    private function address(?Household $household, ?Constituent $owner, AddressType $type): void
    {
        [$city, $region, $postalCode] = $this->pick(self::CITIES);

        Address::create([
            'household_id' => $household?->id,
            'constituent_id' => $owner?->id,
            'type' => $type,
            'line1' => sprintf('%d %s %s', $this->int(100, 9_899), $this->pick(self::STREETS), $this->pick(['Street', 'Avenue', 'Lane', 'Court', 'Road'])),
            'line2' => $this->chance(12) ? 'Unit '.$this->int(1, 40) : null,
            'city' => $city,
            'region' => $region,
            'postal_code' => $postalCode,
            'is_primary' => true,
        ]);
    }

    /**
     * Ten businesses, four foundations, and two sponsors of donor-advised funds.
     */
    private function seedOrganizations(): void
    {
        foreach (self::BUSINESSES as $name) {
            $this->businesses[] = $this->organization($name);
        }

        foreach (self::FOUNDATIONS as $name) {
            $this->foundations[] = $this->organization($name);
        }

        foreach (self::DAF_SPONSORS as $name) {
            $this->dafSponsors[] = $this->organization($name);
        }

        $this->businesses[9]->forceFill(['archived_at' => CarbonImmutable::parse("{$this->years[1]}-06-30 17:00:00")])->save();
    }

    private function organization(string $name): Constituent
    {
        $joined = $this->startOfHistory()->subDays($this->int(30, 900));

        return $this->at($joined, function () use ($name): Constituent {
            $organization = $this->createConstituent->handle(ConstituentData::organization($name));

            EmailAddress::create([
                'constituent_id' => $organization->id,
                'email' => 'giving@'.Str::slug($name).'.example',
                'type' => EmailType::Work,
                'is_primary' => true,
            ]);
            PhoneNumber::create([
                'constituent_id' => $organization->id,
                'number' => $this->phoneNumber(),
                'type' => PhoneType::Work,
                'is_primary' => true,
            ]);
            $this->address(null, $organization, AddressType::Work);

            return $organization;
        });
    }

    private function seedAffiliations(): void
    {
        $employees = [
            [$this->solos[12], $this->businesses[0], 'Production Supervisor'],
            [$this->solos[13], $this->businesses[0], 'Quality Engineer'],
            [$this->solos[14], $this->businesses[0], 'Controller'],
            [$this->couples[9][0], $this->businesses[1], 'Branch Manager'],
            [$this->couples[10][1], $this->businesses[1], 'Loan Officer'],
            [$this->couples[11][0], $this->businesses[1], 'Member Services Lead'],
        ];

        foreach ($employees as [$employee, $employer, $title]) {
            Affiliation::create([
                'constituent_id' => $employee->id,
                'organization_id' => $employer->id,
                'role' => AffiliationRole::Employee,
                'title' => $title,
                'started_on' => ($this->years[0] - $this->int(1, 9)).'-06-01',
            ]);

            $this->employers[$employee->id] = $employer;
        }

        foreach (array_slice($this->couples, 31, 5) as $index => [$advisor]) {
            Affiliation::create([
                'constituent_id' => $advisor->id,
                'organization_id' => $this->dafSponsors[$index % 2]->id,
                'role' => AffiliationRole::DafAdvisor,
            ]);
        }

        $owners = [[$this->solos[37], $this->businesses[3]], [$this->couples[36][0], $this->businesses[4]], [$this->couples[20][0], $this->businesses[2]]];

        foreach ($owners as [$owner, $business]) {
            Affiliation::create([
                'constituent_id' => $owner->id,
                'organization_id' => $business->id,
                'role' => AffiliationRole::Owner,
                'title' => 'Owner',
                'is_primary_contact' => true,
            ]);
        }

        $trustees = [[$this->couples[32][1], $this->foundations[0]], [$this->couples[33][0], $this->foundations[1]], [$this->solos[38], $this->foundations[2]]];

        foreach ($trustees as [$trustee, $foundation]) {
            Affiliation::create([
                'constituent_id' => $trustee->id,
                'organization_id' => $foundation->id,
                'role' => AffiliationRole::BoardMember,
                'title' => 'Trustee',
            ]);
        }
    }

    /**
     * Twenty-one monthly card donors. Most plans are active. A few are past
     * due, failed, canceled, or paused, with the gifts to match. Two of the
     * active plans are paid by a card that needs a word with the donor.
     */
    private function seedMonthlyGiving(): void
    {
        $donors = [...array_slice($this->solos, 0, 12), ...array_map(fn (array $couple): Constituent => $couple[0], array_slice($this->couples, 0, 9))];

        foreach ($donors as $n => $donor) {
            $status = match (true) {
                $n < 14 => RecurringPlanStatus::Active,
                $n < 16 => RecurringPlanStatus::PastDue,
                $n < 18 => RecurringPlanStatus::Failed,
                $n < 20 => RecurringPlanStatus::Canceled,
                default => RecurringPlanStatus::Paused,
            };
            $amountCents = $this->pick([1_000, 1_500, 2_000, 2_500, 2_500, 3_500, 5_000, 10_000]);
            $start = $this->startOfHistory()
                ->addMonths($this->int(0, $status === RecurringPlanStatus::Active ? 26 : 10))
                ->addDays($this->int(0, 27));
            $fund = $this->funds[$n % 5 === 2 ? 'youth' : 'general'];

            $scheduled = [];

            for ($date = $start; $date->lessThanOrEqualTo($this->today); $date = $date->addMonthNoOverflow()) {
                $scheduled[] = $date;
            }

            $paid = match ($status) {
                RecurringPlanStatus::Canceled => array_slice($scheduled, 0, $this->int(6, 14)),
                RecurringPlanStatus::PastDue => array_slice($scheduled, 0, max(1, count($scheduled) - 1)),
                RecurringPlanStatus::Failed => array_slice($scheduled, 0, max(1, count($scheduled) - 3)),
                RecurringPlanStatus::Paused => array_slice($scheduled, 0, max(1, count($scheduled) - 4)),
                RecurringPlanStatus::Active => $scheduled,
            };

            if ($paid === []) {
                continue;
            }

            $plan = $this->at($this->moment($start), function () use ($n, $status, $donor, $fund, $amountCents, $start): RecurringPlan {
                // One donor has promised three years of monthly gifts.
                $pledge = $n === 3 ? Pledge::create([
                    'constituent_id' => $donor->id,
                    'fund_id' => $fund->id,
                    'total_cents' => $amountCents * 36,
                    'frequency' => PledgeFrequency::Monthly,
                    'installment_cents' => $amountCents,
                    'pledged_on' => $start->format('Y-m-d'),
                    'starts_on' => $start->format('Y-m-d'),
                    'ends_on' => $start->addMonths(35)->format('Y-m-d'),
                    'created_by' => $this->staff->id,
                ]) : null;

                return RecurringPlan::create([
                    'constituent_id' => $donor->id,
                    'fund_id' => $fund->id,
                    'pledge_id' => $pledge?->id,
                    'amount_cents' => $amountCents,
                    'frequency' => RecurringFrequency::Monthly,
                    'payment_method' => PaymentMethod::Card,
                    'payment_method_expires_on' => $this->cardExpiry($n, $status),
                    'processor' => 'stripe',
                    'processor_subscription_id' => sprintf('sub_demo_%04d', $n + 1),
                    'started_on' => $start->format('Y-m-d'),
                ]);
            });

            foreach ($paid as $date) {
                $this->record($this->gift(
                    $donor,
                    $date,
                    $amountCents,
                    PaymentMethod::Card,
                    [new DesignationData($fund, campaign: $this->campaigns["annual-{$date->year}"])],
                    recurringPlan: $plan,
                ));
            }

            $lastAttempt = $scheduled[count($scheduled) - 1];
            $lastPaid = $paid[count($paid) - 1];

            $plan->update(match ($status) {
                RecurringPlanStatus::Active => ['next_charge_on' => $lastAttempt->addMonthNoOverflow()->format('Y-m-d')],
                RecurringPlanStatus::PastDue => [
                    'status' => $status,
                    'next_charge_on' => $this->today->addDays(2)->format('Y-m-d'),
                    'failure_count' => 1,
                    'last_failed_at' => $lastAttempt->setTime(6, 0),
                    'last_failure_reason' => 'The card was declined. Next attempt on '.$this->today->addDays(2)->format('M j, Y'),
                ],
                RecurringPlanStatus::Failed => [
                    'status' => $status,
                    'failure_count' => 4,
                    'last_failed_at' => $lastAttempt->setTime(6, 0),
                    'last_failure_reason' => 'The card has expired. No further attempts are scheduled',
                ],
                RecurringPlanStatus::Canceled => ['status' => $status, 'canceled_at' => $lastPaid->addDays(12)->setTime(15, 30)],
                RecurringPlanStatus::Paused => ['status' => $status],
            });

            if ($status === RecurringPlanStatus::PastDue || $status === RecurringPlanStatus::Failed) {
                $this->troubledPlans[] = [$plan, $donor];
            }
        }
    }

    /**
     * The last day of the month a monthly donor's card expires in. Of the
     * active plans, one has a card that expired last month and one a card
     * that expires this month. A failed plan has a card that expired before
     * its charges began to fail. Every other card has a year or more
     * left.
     */
    private function cardExpiry(int $n, RecurringPlanStatus $status): string
    {
        $month = match (true) {
            $status === RecurringPlanStatus::Failed => $this->today->subMonthsNoOverflow(4),
            $n === 2 => $this->today->subMonthNoOverflow(),
            $n === 7 => $this->today,
            default => $this->today->addMonthsNoOverflow(14 + $n * 3),
        };

        return $month->endOfMonth()->format('Y-m-d');
    }

    /**
     * Forty-six donors who answer the year-end appeal by mail. Some also give
     * in the spring or buy a gala ticket. Some have lapsed and some are new.
     */
    private function seedAnnualGiving(): void
    {
        $donors = [
            ...array_map(fn (Constituent $solo): array => [$solo, $solo], array_slice($this->solos, 12, 24)),
            ...array_slice($this->couples, 9, 22),
        ];
        $memorials = [2 => $this->couples[42], 11 => $this->couples[43], 20 => $this->couples[42]];
        $honorees = [5 => $this->solos[0], 14 => $this->solos[1]];

        foreach ($donors as $k => [$yearEndGiver, $springGiver]) {
            $baseCents = $this->pick([2_500, 5_000, 5_000, 7_500, 10_000, 10_000, 15_000, 25_000, 50_000]);
            $activeYears = match (true) {
                $k % 9 === 4 => [$this->years[0]],
                $k % 6 === 0 => [$this->years[0], $this->years[1]],
                $k % 7 === 3 => [$this->years[2]],
                default => $this->years,
            };

            if ($k % 6 === 0 && $k % 9 !== 4) {
                $this->lapsedDonors[] = $yearEndGiver;
            }

            foreach ($activeYears as $year) {
                $mailed = $this->chance(25) ? $this->day($year, 11, 20, 30) : $this->day($year, 12, 1, 28);
                $tribute = match (true) {
                    isset($memorials[$k]) && $year === $this->years[1] => new TributeData(
                        TributeType::InMemoryOf,
                        $memorials[$k][1]->display_name,
                        $memorials[$k][1],
                        notifyeeName: $memorials[$k][0]->display_name,
                    ),
                    isset($honorees[$k]) && $year === $this->years[1] => new TributeData(TributeType::InHonorOf, $honorees[$k]->display_name, $honorees[$k]),
                    default => null,
                };

                if ($this->happened($mailed)) {
                    $this->mail[$year][] = [$mailed, $this->gift(
                        $yearEndGiver,
                        $mailed,
                        $baseCents,
                        PaymentMethod::Check,
                        [new DesignationData($this->funds['general'], campaign: $this->campaigns["year-end-{$year}"])],
                        tribute: $tribute,
                        softCredits: $tribute?->type === TributeType::InHonorOf && $tribute->honoree !== null
                            ? [new SoftCreditData($tribute->honoree, SoftCreditType::Tribute)]
                            : [],
                    )];
                }

                $this->employerMatch($yearEndGiver, $mailed->addDays($this->int(20, 45)), $baseCents, $year);

                if ($this->chance(40)) {
                    $this->springGift($springGiver, $year, intdiv($baseCents, 2));
                }

                if ($this->chance(25)) {
                    $this->galaTicket($springGiver, $year, $yearEndGiver->isNot($springGiver) ? 2 : 1);
                }

                if ($year === $this->years[0] && $k % 5 === 1) {
                    $this->reliefGift($yearEndGiver);
                }
            }
        }
    }

    /**
     * The employer of some donors matches their year-end gift. The employer
     * is the donor, and the employee is soft-credited.
     */
    private function employerMatch(Constituent $employee, CarbonImmutable $date, int $amountCents, int $year): void
    {
        $employer = $this->employers[$employee->id] ?? null;

        if ($employer === null || ! $this->happened($date)) {
            return;
        }

        $this->record($this->gift(
            $employer,
            $date,
            $amountCents,
            PaymentMethod::Check,
            [new DesignationData($this->funds['general'], campaign: $this->campaigns["year-end-{$year}"])],
            softCredits: [new SoftCreditData($employee, SoftCreditType::EmployerMatch)],
            memo: "Matching gift for {$employee->display_name}.",
        ));
    }

    private function springGift(Constituent $donor, int $year, int $amountCents): void
    {
        $date = $this->day($year, $this->int(4, 5), 5, 25);
        $method = $this->chance(60) ? PaymentMethod::Card : PaymentMethod::Check;
        $appeal = $this->campaigns["spring-{$year}"];
        $designations = $this->chance(35)
            ? [DesignationData::share($this->funds['general'], 70, $appeal), DesignationData::share($this->funds['youth'], 30, $appeal)]
            : [new DesignationData($this->funds['general'], campaign: $appeal)];

        if (! $this->happened($date)) {
            return;
        }

        $gift = $this->record($this->gift($donor, $date, $amountCents, $method, $designations, customFields: ['appeal_code' => "SPR{$year}"]));

        if ($method === PaymentMethod::Card) {
            $this->cardGifts[] = $gift;
        } else {
            $this->checkGifts[] = $gift;
        }
    }

    /**
     * A gala ticket is 150.00, of which 60.00 is the value of the dinner.
     */
    private function galaTicket(Constituent $donor, int $year, int $tickets): void
    {
        $date = $this->day($year, 9, 20, 30);

        if (! $this->happened($date)) {
            return;
        }

        $this->cardGifts[] = $this->record($this->gift(
            $donor,
            $date,
            15_000 * $tickets,
            PaymentMethod::Card,
            [new DesignationData($this->funds['general'], campaign: $this->campaigns["gala-{$year}"])],
            fairMarketValueCents: 6_000 * $tickets,
            memo: $tickets === 1 ? 'One gala ticket.' : "{$tickets} gala tickets.",
        ));

        $this->galaGuests[$donor->id] = $donor;
    }

    private function reliefGift(Constituent $donor): void
    {
        $date = $this->day($this->years[0], $this->int(2, 3), 1, 28);

        if (! $this->happened($date)) {
            return;
        }

        $this->record($this->gift(
            $donor,
            $date,
            $this->pick([2_500, 5_000, 10_000, 20_000]),
            $this->chance(50) ? PaymentMethod::Card : PaymentMethod::Check,
            [new DesignationData($this->funds['relief'])],
        ));
    }

    /**
     * Twelve major donors: larger gifts split across funds, gifts of stock,
     * grants from donor-advised funds, and distributions from retirement
     * accounts that are not deductible.
     */
    private function seedMajorGiving(): void
    {
        foreach ($this->majorDonors() as $m => $donor) {
            foreach ($this->years as $year) {
                $date = $this->day($year, $this->int(2, 11), 1, 28);
                $amountCents = $this->pick([250_000, 500_000, 500_000, 750_000, 1_000_000, 1_500_000, 2_500_000]);
                $split = $this->pick([0, 1, 2]);

                if ($this->chance(70) && $this->happened($date)) {
                    $this->majorGifts[] = $this->record($this->gift($donor, $date, $amountCents, PaymentMethod::Check, match ($split) {
                        0 => [
                            DesignationData::share($this->funds['general'], 50, $this->campaigns["annual-{$year}"]),
                            DesignationData::share($this->funds['building'], 30, $this->campaigns['capital']),
                            DesignationData::share($this->funds['scholarship'], 20),
                        ],
                        1 => [
                            DesignationData::share($this->funds['general'], 60, $this->campaigns["annual-{$year}"]),
                            DesignationData::share($this->funds['youth'], 40),
                        ],
                        default => [
                            DesignationData::share($this->funds['scholarship'], 1),
                            DesignationData::share($this->funds['youth'], 1),
                            DesignationData::share($this->funds['building'], 1, $this->campaigns['capital']),
                        ],
                    }));
                }

                if ($m < 5) {
                    $this->dafGrant($donor, $this->dafSponsors[$m % 2], $year);
                }

                if ($m >= 8) {
                    $this->retirementDistribution($donor, $year);
                }
            }
        }

        $stockGifts = [
            [5, $this->years[1], 4, 1_240_033, '120 shares of a broad-market index fund'],
            [6, $this->years[2], 3, 850_000, '75 shares of a technology sector fund'],
            [7, $this->years[2], 8, 2_015_050, '300 shares of a utility company'],
        ];

        foreach ($stockGifts as [$m, $year, $month, $amountCents, $description]) {
            $date = $this->day($year, $month, 3, 24);

            if ($this->happened($date)) {
                $this->majorGifts[] = $this->record($this->gift(
                    $this->majorDonors()[$m],
                    $date,
                    $amountCents,
                    PaymentMethod::Stock,
                    [DesignationData::share($this->funds['general'], 1, $this->campaigns["annual-{$year}"]), DesignationData::share($this->funds['scholarship'], 1)],
                    assetDescription: "{$description}, transferred by the donor's broker.",
                ));
            }
        }
    }

    /**
     * @return list<Constituent>
     */
    private function majorDonors(): array
    {
        return [
            ...array_map(fn (array $couple): Constituent => $couple[0], array_slice($this->couples, 31, 8)),
            ...array_slice($this->solos, 36, 4),
        ];
    }

    /**
     * The sponsor of the donor-advised fund is the donor. The person who
     * recommended the grant is soft-credited and is never receipted for it.
     */
    private function dafGrant(Constituent $advisor, Constituent $sponsor, int $year): void
    {
        $date = $this->day($year, $this->int(1, 12), 1, 28);
        $amountCents = $this->pick([100_000, 250_000, 500_000, 1_000_000]);
        $fund = $this->funds[$this->chance(30) ? 'scholarship' : 'general'];

        if (! $this->chance(80) || ! $this->happened($date)) {
            return;
        }

        $this->record($this->gift(
            $sponsor,
            $date,
            $amountCents,
            PaymentMethod::Daf,
            [new DesignationData($fund, campaign: $this->campaigns["annual-{$year}"])],
            softCredits: [new SoftCreditData($advisor, SoftCreditType::DafAdvisor)],
            memo: "Grant recommended by {$advisor->display_name}.",
        ));
    }

    private function retirementDistribution(Constituent $donor, int $year): void
    {
        $date = $this->day($year, 11, 1, 28);
        $amountCents = $this->pick([200_000, 500_000, 1_000_000]);

        if (! $this->happened($date)) {
            return;
        }

        $this->record($this->gift(
            $donor,
            $date,
            $amountCents,
            PaymentMethod::Check,
            [new DesignationData($this->funds['general'], campaign: $this->campaigns["annual-{$year}"])],
            taxDeductibleCents: 0,
            memo: 'Qualified charitable distribution from a retirement account. Not deductible.',
        ));
    }

    /**
     * Six capital campaign pledges in different states: paid in full, being
     * paid, written off, and canceled.
     */
    private function seedPledges(): void
    {
        [$first, $second, $third] = $this->years;
        $donors = $this->majorDonors();

        $pledges = [
            [$donors[0], "{$first}-06-15", 3_000_000, PledgeFrequency::Annual, 1_000_000, ["{$first}-09-15", "{$second}-09-15", "{$third}-09-15"], null, null],
            [$donors[1], "{$first}-07-01", 1_500_000, PledgeFrequency::Quarterly, 125_000, $this->quarterly("{$first}-09-01"), null, null],
            [$donors[2], "{$first}-10-10", 5_000_000, PledgeFrequency::Annual, 1_250_000, ["{$first}-12-05", "{$second}-12-05", "{$third}-12-05"], null, null],
            [$donors[3], "{$first}-08-20", 2_500_000, PledgeFrequency::Annual, 500_000, ["{$first}-11-10"], PledgeStatus::WrittenOff, "{$third}-02-01"],
            [$donors[4], "{$second}-03-05", 1_000_000, PledgeFrequency::OneTime, null, [], PledgeStatus::Canceled, "{$second}-09-01"],
            [$donors[5], "{$second}-05-20", 2_000_000, PledgeFrequency::Annual, 500_000, ["{$second}-06-30", "{$third}-06-30"], null, null],
        ];

        foreach ($pledges as [$donor, $pledgedOn, $totalCents, $frequency, $installmentCents, $payments, $closedAs, $closedOn]) {
            if (! $this->happened(CarbonImmutable::parse($pledgedOn))) {
                continue;
            }

            $pledge = $this->at($this->moment($pledgedOn), fn (): Pledge => Pledge::create([
                'constituent_id' => $donor->id,
                'fund_id' => $this->funds['building']->id,
                'campaign_id' => $this->campaigns['capital']->id,
                'total_cents' => $totalCents,
                'frequency' => $frequency,
                'installment_cents' => $installmentCents,
                'pledged_on' => $pledgedOn,
                'starts_on' => $payments[0] ?? $pledgedOn,
                'created_by' => $this->staff->id,
            ]));

            foreach ($payments as $paidOn) {
                $date = CarbonImmutable::parse($paidOn);

                if ($this->happened($date) && ($closedOn === null || $paidOn < $closedOn)) {
                    $this->record($this->gift(
                        $donor,
                        $date,
                        (int) $installmentCents,
                        PaymentMethod::Check,
                        [new DesignationData($this->funds['building'], campaign: $this->campaigns['capital'])],
                        pledge: $pledge,
                    ));
                }
            }

            if ($closedAs !== null && $closedOn !== null && $this->happened(CarbonImmutable::parse($closedOn))) {
                $this->at($this->moment($closedOn), fn (): bool => $pledge->update(['status' => $closedAs]));
            }

            if ($pledge->refresh()->status === PledgeStatus::Active) {
                $this->openPledges[] = $pledge;
            }
        }
    }

    /**
     * Twelve quarterly dates from the given date.
     *
     * @return list<string>
     */
    private function quarterly(string $from): array
    {
        $dates = [];

        for ($quarter = 0; $quarter < 12; $quarter++) {
            $dates[] = CarbonImmutable::parse($from)->addMonthsNoOverflow($quarter * 3)->format('Y-m-d');
        }

        return $dates;
    }

    /**
     * Small gifts now and then, by card or in cash, and two donors who gave
     * in the first year and have since moved away.
     */
    private function seedOccasionalGiving(): void
    {
        $donors = [...array_slice($this->solos, 40, 6), ...array_map(fn (array $couple): Constituent => $couple[0], array_slice($this->couples, 39, 5))];

        foreach ($donors as $donor) {
            foreach ($this->years as $year) {
                $count = $this->chance(55) ? $this->int(1, 2) : 0;

                for ($i = 0; $i < $count; $i++) {
                    $date = $this->day($year, $this->int(1, 12), 1, 28);
                    $amountCents = $this->pick([1_000, 2_000, 2_500, 5_000]);
                    $method = $this->pick([PaymentMethod::Card, PaymentMethod::Card, PaymentMethod::Cash, PaymentMethod::Check]);
                    $campaign = match (true) {
                        $date->month === 4 || $date->month === 5 => $this->campaigns["spring-{$year}"],
                        $date->month >= 11 => $this->campaigns["year-end-{$year}"],
                        default => null,
                    };

                    if (! $this->happened($date)) {
                        continue;
                    }

                    $page = match (true) {
                        $method !== PaymentMethod::Card || $year !== $this->years[2] => null,
                        $date->month >= 11 => $this->givingPages['year-end'],
                        default => $this->givingPages['give'],
                    };

                    $gift = $this->record($this->gift($donor, $date, $amountCents, $method, [new DesignationData($this->funds['general'], campaign: $campaign)], givingPage: $page));

                    if ($method === PaymentMethod::Card) {
                        $this->cardGifts[] = $gift;
                    } elseif ($method === PaymentMethod::Check) {
                        $this->checkGifts[] = $gift;
                    }
                }
            }
        }

        foreach (array_slice($this->solos, 46) as $moved) {
            $this->reliefGift($moved);
            $this->record($this->gift(
                $moved,
                $this->day($this->years[0], $this->int(6, 10), 1, 28),
                $this->pick([2_500, 5_000, 10_000]),
                PaymentMethod::Check,
                [new DesignationData($this->funds['general'], campaign: $this->campaigns["annual-{$this->years[0]}"])],
            ));
        }
    }

    /**
     * Gala sponsorships and in-kind gifts from businesses, and program
     * grants from foundations.
     */
    private function seedOrganizationGiving(): void
    {
        foreach ($this->businesses as $b => $business) {
            foreach ($this->years as $year) {
                $date = $this->day($year, $this->int(8, 9), 1, 25);
                $amountCents = $this->pick([100_000, 250_000, 500_000]);
                $sponsors = $b === 9 ? $year === $this->years[0] : $this->chance(65);

                if ($sponsors && $this->happened($date)) {
                    $this->record($this->gift(
                        $business,
                        $date,
                        $amountCents,
                        PaymentMethod::Check,
                        [new DesignationData($this->funds['general'], campaign: $this->campaigns["gala-{$year}"])],
                        fairMarketValueCents: intdiv($amountCents, 10),
                        memo: 'Gala sponsorship, including a table for eight.',
                    ));
                }
            }
        }

        $inKind = [
            [$this->businesses[4], "{$this->years[1]}-03-12", 120_000, 'Twelve folding tables and forty chairs for the community room.'],
            [$this->businesses[5], "{$this->years[2]}-06-04", 85_000, 'Printing of the summer program brochures.'],
        ];

        foreach ($inKind as [$business, $givenOn, $valueCents, $description]) {
            $date = CarbonImmutable::parse($givenOn);

            if ($this->happened($date)) {
                $this->record($this->gift($business, $date, $valueCents, PaymentMethod::InKind, [new DesignationData($this->funds['youth'])], assetDescription: $description));
            }
        }

        foreach ($this->foundations as $f => $foundation) {
            foreach ($this->years as $year) {
                $date = $this->day($year, $this->int(3, 6), 1, 28);
                $amountCents = $this->pick([500_000, 1_000_000, 1_500_000, 2_500_000]);
                $method = $this->chance(50) ? PaymentMethod::Check : PaymentMethod::Ach;

                if (($f < 3 || $year !== $this->years[2]) && $this->happened($date)) {
                    $this->record($this->gift(
                        $foundation,
                        $date,
                        $amountCents,
                        $method,
                        [new DesignationData($this->funds[$f % 2 === 0 ? 'youth' : 'scholarship'])],
                        memo: 'Program grant.',
                    ));
                }
            }
        }
    }

    /**
     * Year-end checks are keyed in batches of ten, checked against a tally
     * of the envelopes, and posted together the day after the last arrives.
     */
    private function seedMailBatches(): void
    {
        foreach ($this->mail as $year => $entries) {
            usort($entries, fn (array $a, array $b): int => $a[0] <=> $b[0]);

            foreach (array_chunk($entries, 10) as $n => $chunk) {
                $batch = $this->batch("Year-end mail {$year}, batch ".($n + 1), $chunk);
                $lastArrived = $chunk[count($chunk) - 1][0];

                $this->at($this->moment($lastArrived->addDay()), function () use ($batch): void {
                    $this->closeGiftBatch->handle($batch, $this->staff);
                    $this->postGiftBatch->handle($batch, $this->staff);
                });
            }
        }
    }

    /**
     * Key a batch of checks as drafts, with the tally its envelopes gave.
     *
     * @param  non-empty-list<array{CarbonImmutable, GiftData}>  $entries
     */
    private function batch(string $name, array $entries, int $missingCount = 0, int $missingCents = 0, ?User $openedBy = null, ?string $createdVia = null): GiftBatch
    {
        $totalCents = array_sum(array_map(fn (array $entry): int => $entry[1]->amountCents, $entries));

        $batch = $this->at($this->moment($entries[0][0]), fn (): GiftBatch => $this->manageGiftBatch->open(new GiftBatchData(
            name: $name,
            depositDate: $entries[count($entries) - 1][0],
            defaultFund: $this->funds['general'],
            expectedCount: count($entries) + $missingCount,
            expectedTotalCents: $totalCents + $missingCents,
        ), $openedBy ?? $this->staff, $createdVia));

        foreach ($entries as [, $data]) {
            $this->record($data->with(batch: $batch));
        }

        return $batch;
    }

    /**
     * A few entries that had to be corrected: a miskeyed amount, a gift
     * booked to the wrong fund, refunds, returned checks, and a chargeback.
     */
    private function seedCorrections(): void
    {
        $miskeyed = $this->checkGifts[2] ?? null;
        $wrongFund = $this->checkGifts[6] ?? null;
        $refunded = $this->cardGifts[3] ?? null;
        $partlyRefunded = $this->cardGifts[8] ?? null;
        $disputed = $this->cardGifts[12] ?? null;

        if ($miskeyed !== null) {
            $this->at($this->moment($miskeyed->gift_date->addDays(2)), fn (): Gift => $this->adjustGift->handle(
                $miskeyed,
                ['amountCents' => intdiv($miskeyed->amount_cents, 2)],
                $this->staff,
                'The keyed amount did not match the check.',
            ));
        }

        if ($wrongFund !== null) {
            $this->at($this->moment($wrongFund->gift_date->addDays(5)), fn (): Gift => $this->adjustGift->handle(
                $wrongFund,
                ['designations' => [new DesignationData($this->funds['youth'])]],
                $this->staff,
                'The donor asked for this gift to support youth programs.',
            ));
        }

        foreach ([$this->checkGifts[10] ?? null, $this->checkGifts[14] ?? null] as $returned) {
            if ($returned !== null) {
                $this->reverse($returned, ReversalReason::ReturnedPayment, 8, 'The check was returned by the bank.');
            }
        }

        if ($refunded !== null) {
            $this->reverse($refunded, ReversalReason::Refund, 6, "Refunded at the donor's request.", processorPaymentId: 're_demo_0001');
        }

        if ($partlyRefunded !== null) {
            $this->reverse($partlyRefunded, ReversalReason::Refund, 4, 'Part of the gift was refunded after a duplicate charge.', intdiv($partlyRefunded->amount_cents * 2, 5), 're_demo_0002');
        }

        if ($disputed !== null) {
            $this->reverse($disputed, ReversalReason::Chargeback, 35, 'The cardholder disputed the charge.', processorPaymentId: 'dp_demo_0001');
        }
    }

    private function reverse(Gift $gift, ReversalReason $reason, int $daysLater, string $memo, ?int $amountCents = null, ?string $processorPaymentId = null): void
    {
        $date = $gift->gift_date->addDays($daysLater)->min($this->today);

        $this->at($this->moment($date), fn (): Gift => $this->reverseGift->handle(
            $gift,
            $reason,
            $amountCents,
            $date,
            $memo,
            $processorPaymentId === null ? null : 'stripe',
            $processorPaymentId,
            $this->staff,
        ));
    }

    /**
     * This week's mail: one batch closed and waiting to be posted, and one
     * still being keyed. Their gifts are drafts and appear in no total.
     */
    private function seedRecentMail(): void
    {
        $year = $this->years[2];
        $givers = array_map(fn (array $couple): Constituent => $couple[1], array_slice($this->couples, 12, 10));
        $checks = [];

        foreach ($givers as $giver) {
            $checks[] = fn (CarbonImmutable $date): array => [$date, $this->gift(
                $giver,
                $date,
                $this->pick([2_500, 5_000, 7_500, 10_000, 25_000]),
                PaymentMethod::Check,
                [new DesignationData($this->funds['general'], campaign: $this->campaigns["annual-{$year}"])],
            )];
        }

        $arrived = $this->today->subDays(2);
        $waiting = array_map(fn (Closure $check): array => $check($arrived), array_slice($checks, 0, 6));
        $beingKeyed = array_map(fn (Closure $check): array => $check($this->today), array_slice($checks, 6, 4));

        if ($waiting !== []) {
            $batch = $this->batch('Mail received '.$arrived->format('F j'), $waiting);

            $this->at($this->moment($this->today->subDay()), fn (): GiftBatch => $this->closeGiftBatch->handle($batch, $this->staff));
        }

        if ($beingKeyed !== []) {
            $this->batchPreparedWithAi = $this->batch(
                'Mail received '.$this->today->format('F j'),
                $beingKeyed,
                missingCount: 2,
                missingCents: 15_000,
                openedBy: $this->demoUser(DemoAccount::Development),
                createdVia: 'Claude',
            );
        }
    }

    /**
     * Receipts for most gifts and annual statements for the two finished
     * years. Gifts from the last three weeks, and a scattering of older
     * ones, are left without a receipt.
     */
    private function seedReceipts(): void
    {
        $reversed = Gift::query()
            ->posted()
            ->whereNotNull('reverses_gift_id')
            ->toBase()
            ->selectRaw('reverses_gift_id, sum(amount_cents) as cents')
            ->groupBy('reverses_gift_id')
            ->pluck('cents', 'reverses_gift_id');

        $gifts = Gift::query()->posted()->where('entry_type', GiftEntryType::Gift)->with('donor')->orderBy('id')->get();

        foreach ($gifts as $n => $gift) {
            $isRecent = $gift->gift_date->greaterThan($this->today->subDays(21));
            $isReversedInFull = $gift->amount_cents + (int) $reversed->get($gift->id, 0) <= 0;

            if ($isRecent || $isReversedInFull || $n % 13 === 7) {
                continue;
            }

            $this->issue($this->receiptDocuments->forGift($gift), CarbonImmutable::parse($gift->posted_at ?? $this->now)->addDay(), ! $gift->donor->do_not_email);
        }

        $households = array_map(
            fn (array $couple): Household => $couple[0]->household()->firstOrFail(),
            [...array_slice($this->couples, 0, 9), ...array_slice($this->couples, 31, 8)],
        );
        $individuals = [...array_slice($this->solos, 0, 12), ...array_slice($this->solos, 36, 4)];

        foreach ([$this->years[0], $this->years[1]] as $year) {
            $issuedAt = CarbonImmutable::parse(($year + 1).'-01-20 10:00:00');

            foreach ($households as $household) {
                $this->issue($this->receiptDocuments->forHouseholdYear($household, $year), $issuedAt, false);
            }

            foreach ($individuals as $individual) {
                $this->issue($this->receiptDocuments->forConstituentYear($individual, $year), $issuedAt, ! $individual->do_not_email);
            }
        }
    }

    private function issue(ReceiptDocument $document, CarbonImmutable $issuedAt, bool $mayEmail): void
    {
        if ($document->giftIds === []) {
            return;
        }

        $delivery = match (true) {
            $document->householdId !== null => DeliveryMethod::PdfPrint,
            $mayEmail && $document->recipientEmail !== null => DeliveryMethod::Email,
            default => DeliveryMethod::Letter,
        };

        $this->at($issuedAt->min($this->now), fn () => $this->issueReceipt->handle($document, $delivery, $this->staff));
    }

    /**
     * Calls, meetings, emails, notes, and tasks for the timeline.
     */
    private function seedInteractions(): void
    {
        $thanks = [
            'Called to thank the donor. They asked to be kept informed about the building project.',
            'Left a voicemail of thanks and followed up with a handwritten card.',
            'Spoke for ten minutes. The donor would like a tour of the new program wing.',
            'Thanked the donor by phone. They prefer to be contacted in the evening.',
        ];

        foreach ($this->majorGifts as $gift) {
            $calledOn = $gift->gift_date->addDays(3);

            if ($this->happened($calledOn)) {
                $this->interaction($calledOn, InteractionType::Call, 'Thank-you call', $this->pick($thanks), gift: $gift);
            }
        }

        foreach ($this->majorDonors() as $m => $donor) {
            $this->interaction(
                $this->day($this->years[1 + $m % 2], $this->int(1, 10), 1, 28),
                InteractionType::Meeting,
                'Stewardship visit',
                'Reviewed the year in programs and discussed plans for the coming year.',
                constituent: $donor,
            );
        }

        foreach (array_slice($this->couples, 31, 8) as [$primary]) {
            $this->interaction(
                $this->day($this->years[0], $this->int(1, 12), 1, 28),
                InteractionType::Note,
                'Acknowledgment preference',
                'Prefers one joint acknowledgment letter addressed to both spouses.',
                household: $primary->household()->firstOrFail(),
            );
        }

        foreach (array_slice($this->couples, 42) as [$survivor, $deceased]) {
            $this->interaction(
                $this->day($this->years[0], $this->int(1, 12), 1, 28),
                InteractionType::Note,
                'Update to the household',
                "{$deceased->display_name} has died. The household is now addressed to {$survivor->display_name} alone.",
                household: $survivor->household()->firstOrFail(),
            );
        }

        foreach (array_slice($this->solos, 46) as $moved) {
            $this->interaction(
                CarbonImmutable::parse("{$this->years[1]}-03-10"),
                InteractionType::Note,
                'Mail returned',
                'Mail was returned as undeliverable. The donor has moved out of the area.',
                constituent: $moved,
            );
        }

        foreach ($this->troubledPlans as $n => [$plan, $donor]) {
            $failedOn = CarbonImmutable::parse($plan->last_failed_at ?? $this->now);

            $this->interaction($failedOn->addDay(), InteractionType::Email, 'Payment reminder sent', 'Sent a request to update the card on file for the monthly gift.', constituent: $donor);
            $this->task($failedOn->addDay(), 'Call about the missed monthly gift', $this->today->addDays($n === 0 ? -4 : $n), constituent: $donor);
        }

        foreach ($this->openPledges as $pledge) {
            $this->interaction($this->today->subDays($this->int(20, 60)), InteractionType::Email, 'Pledge reminder sent', 'Sent the annual reminder with the balance remaining on the pledge.', constituent: $pledge->constituent);
        }

        foreach (array_slice($this->lapsedDonors, 0, 5) as $n => $donor) {
            $this->task($this->today->subDays(6), 'Send a renewal letter', $this->today->addDays(7 + $n), constituent: $donor);
        }

        foreach (array_slice($this->lapsedDonors, 5) as $donor) {
            $this->task(
                CarbonImmutable::parse("{$this->years[1]}-12-10"),
                'Mail the year-end acknowledgment',
                CarbonImmutable::parse("{$this->years[1]}-12-20"),
                CarbonImmutable::parse("{$this->years[1]}-12-18 14:00:00"),
                constituent: $donor,
            );
        }
    }

    /**
     * What staff did through AI connections lately, for AI Connections and
     * the timeline: Claude connected to the development account and Claude
     * Code to the finance account, a meeting and a call logged through
     * Claude, the batch it prepared from today's mail, and the requests
     * behind them in the activity log, a refusal and a denial among them.
     */
    private function seedAiActivity(): void
    {
        $development = $this->demoUser(DemoAccount::Development);
        $finance = $this->demoUser(DemoAccount::Finance);
        [$briefed, $called] = array_slice($this->majorDonors(), 0, 2);
        $connectedOn = $this->moment($this->today->subDays(9));

        $claude = $this->at($connectedOn, fn () => $this->oauthClients->createAuthorizationCodeGrantClient(
            'Claude',
            ['https://claude.ai/api/mcp/auth_callback'],
            confidential: false,
        ));
        $claudeToken = bin2hex(random_bytes(40));

        $this->at($connectedOn, function () use ($claude, $claudeToken, $development): void {
            Passport::token()->newQuery()->forceCreate([
                'id' => $claudeToken,
                'user_id' => $development->id,
                'client_id' => $claude->id,
                'scopes' => ['mcp:read'],
                'revoked' => false,
                'expires_at' => $this->now->subHours(2),
            ]);
            Passport::refreshToken()->newQuery()->forceCreate([
                'id' => bin2hex(random_bytes(40)),
                'access_token_id' => $claudeToken,
                'revoked' => false,
                'expires_at' => $this->now->addDays(25),
            ]);
        });

        $claudeCode = $this->at($this->moment($this->today->subDays(4)), fn () => $this->createMcpToken->handle(
            $finance,
            'Claude Code',
            McpTier::Read,
            McpTokenLifetime::Quarter,
        ))->getToken();

        $viaClaude = new McpConnection('Claude', $claude->id, $claudeToken);
        $viaClaudeCode = new McpConnection('Claude Code', $claudeCode?->client_id, $claudeCode?->id, personal: true);

        $meeting = $this->at($this->moment($this->today->subDays(2)), fn (): Interaction => Interaction::create([
            'type' => InteractionType::Meeting,
            'constituent_id' => $briefed->id,
            'subject' => 'Coffee to talk about the spring appeal',
            'body' => 'Shared how the pantry expansion is going. Interested in a tour this spring, and asked about naming a cold-storage room.',
            'occurred_at' => $this->moment($this->today->subDays(2)),
            'created_by' => $development->id,
            'created_via' => 'Claude',
        ]));
        $call = $this->at($this->moment($this->today->subDay()), fn (): Interaction => Interaction::create([
            'type' => InteractionType::Call,
            'constituent_id' => $called->id,
            'subject' => 'Thank-you call',
            'body' => 'Thanked them for this year\'s gift. They would like the annual report by email.',
            'occurred_at' => $this->moment($this->today->subDay()),
            'created_by' => $development->id,
            'created_via' => 'Claude',
        ]));

        $closedBatch = GiftBatch::query()->where('status', GiftBatchStatus::Closed)->latest('id')->first();
        $preparedBatch = $this->batchPreparedWithAi;
        $this->aiRequest(3, $development, $viaClaude, McpPrimitiveKind::Prompt, 'hello-donoros', [], []);
        $this->aiRequest(3, $development, $viaClaude, McpPrimitiveKind::Tool, 'find_lapsed_donors', ['kind' => 'lybunt', 'min_amount_cents' => 25_000], ['kind', 'min_amount_cents']);
        $this->aiRequest(2, $development, $viaClaude, McpPrimitiveKind::Prompt, 'donor-meeting-brief', ['donor_query' => $briefed->display_name], []);
        $this->aiRequest(2, $development, $viaClaude, McpPrimitiveKind::Tool, 'get_donor_profile', ['donor_id' => $briefed->id], ['donor_id'], subject: $briefed);
        $this->aiRequest(2, $development, $viaClaude, McpPrimitiveKind::Tool, 'list_donor_notes', ['donor_id' => $briefed->id], ['donor_id'], subject: $briefed);
        $this->aiRequest(2, $development, $viaClaude, McpPrimitiveKind::Tool, 'log_donor_note', ['donor_id' => $briefed->id, 'type' => 'meeting', 'body' => (string) $meeting->body], ['donor_id', 'type'], McpTier::Draft, subject: $meeting);
        $this->aiRequest(1, $development, $viaClaude, McpPrimitiveKind::Tool, 'log_donor_note', ['donor_id' => $called->id, 'type' => 'call', 'body' => (string) $call->body], ['donor_id', 'type'], McpTier::Draft, subject: $call);
        $this->aiRequest(1, $development, $viaClaude, McpPrimitiveKind::Tool, 'create_donor', ['first_name' => 'Dana', 'email' => 'dana@example.org'], [], McpTier::Draft, McpOutcome::Refused, "That email address is already on file for constituent {$called->id}. Use that record, or ask a person to merge the two in DonorOS.");

        if ($preparedBatch !== null) {
            $this->aiRequest(0, $development, $viaClaude, McpPrimitiveKind::Prompt, 'prep-check-batch-from-notes', ['raw_text' => str_repeat('x', 412)], [], McpTier::Draft);
            $this->aiRequest(0, $development, $viaClaude, McpPrimitiveKind::Tool, 'stage_draft_batch', ['expected_count' => 6, 'expected_total_cents' => (int) $preparedBatch->expected_total_cents], ['expected_count', 'expected_total_cents'], McpTier::Draft, subject: $preparedBatch);

            foreach ($preparedBatch->gifts()->orderBy('id')->get() as $gift) {
                $this->aiRequest(0, $development, $viaClaude, McpPrimitiveKind::Tool, 'add_gift_to_draft_batch', ['batch_id' => $preparedBatch->id, 'donor_id' => $gift->donor_id, 'amount_cents' => $gift->amount_cents], ['batch_id', 'donor_id', 'amount_cents'], McpTier::Draft, subject: $preparedBatch);
            }
        }

        $this->aiRequest(1, $finance, $viaClaudeCode, McpPrimitiveKind::Tool, 'list_batches', ['status' => 'closed'], ['status']);

        if ($closedBatch !== null) {
            $this->aiRequest(1, $finance, $viaClaudeCode, McpPrimitiveKind::Tool, 'get_batch_detail', ['batch_id' => $closedBatch->id], ['batch_id'], subject: $closedBatch);
        }

        $this->aiRequest(0, $finance, $viaClaudeCode, McpPrimitiveKind::Tool, 'list_gifts', ['unacknowledged' => true], ['unacknowledged']);
        $this->aiRequest(0, $finance, $viaClaudeCode, McpPrimitiveKind::Tool, 'create_donor', ['first_name' => 'Avery'], [], McpTier::Draft, McpOutcome::Denied, 'This connection was given read-only access.');
    }

    /**
     * One request an AI connection made, as the activity log keeps it.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $kept  The arguments the log keeps as they were given.
     */
    private function aiRequest(
        int $daysAgo,
        User $user,
        McpConnection $connection,
        McpPrimitiveKind $kind,
        string $name,
        array $arguments,
        array $kept,
        McpTier $tier = McpTier::Read,
        McpOutcome $outcome = McpOutcome::Succeeded,
        ?string $message = null,
        ?Model $subject = null,
    ): void {
        $at = $daysAgo === 0
            ? $this->now->subMinutes(max(1, 60 - 4 * ++$this->aiRequestsToday))
            : $this->moment($this->today->subDays($daysAgo));

        $this->at($at, fn () => $this->recordMcpInvocation->handle(new McpInvocationData(
            user: $user,
            connection: $connection,
            kind: $kind,
            name: $name,
            tier: $tier,
            outcome: $outcome,
            arguments: $this->redactor->redact($arguments, $kept),
            durationMs: $this->int(40, 900),
            message: $message,
            subject: $subject,
        )));
    }

    private function demoUser(DemoAccount $account): User
    {
        return User::query()->where('email', $account->email())->firstOrFail();
    }

    private function interaction(
        CarbonImmutable $occurredOn,
        InteractionType $type,
        string $subject,
        string $body,
        ?Constituent $constituent = null,
        ?Household $household = null,
        ?Gift $gift = null,
    ): void {
        $occurredAt = $this->moment($occurredOn);

        $this->at($occurredAt, fn (): Interaction => Interaction::create([
            'type' => $type,
            'constituent_id' => $constituent?->id,
            'household_id' => $household?->id,
            'gift_id' => $gift?->id,
            'subject' => $subject,
            'body' => $body,
            'occurred_at' => $occurredAt,
            'created_by' => $this->staff->id,
        ]));
    }

    private function task(CarbonImmutable $createdOn, string $subject, CarbonImmutable $dueOn, ?CarbonImmutable $completedAt = null, ?Constituent $constituent = null): void
    {
        $this->at($this->moment($createdOn), fn (): Interaction => Interaction::create([
            'type' => InteractionType::Task,
            'constituent_id' => $constituent?->id,
            'subject' => $subject,
            'due_on' => $dueOn->format('Y-m-d'),
            'assigned_to' => $this->staff->id,
            'completed_at' => $completedAt,
            'created_by' => $this->staff->id,
        ]));
    }

    /**
     * What the payment gateway reported lately, for the activity log in
     * Settings: the latest monthly gifts, the payments that failed, an event
     * with nothing to record, and one that is waiting for a person.
     */
    private function seedWebhookActivity(): void
    {
        $latest = Gift::query()
            ->posted()
            ->whereNotNull('recurring_plan_id')
            ->where('amount_cents', '>', 0)
            ->with(['donor', 'recurringPlan.fund'])
            ->orderByDesc('gift_date')
            ->orderByDesc('id')
            ->limit(4)
            ->get();

        foreach ($latest as $gift) {
            $this->webhookEvent(
                'invoice.paid',
                CarbonImmutable::parse($gift->created_at),
                WebhookEventStatus::Processed,
                "Recorded a {$this->money->format($gift->amount_cents, $gift->currency)} monthly gift from {$gift->donor->display_name} to {$gift->recurringPlan?->fund?->name}.",
            );
        }

        foreach ($this->troubledPlans as [$plan, $donor]) {
            $this->webhookEvent(
                'invoice.payment_failed',
                CarbonImmutable::parse($plan->last_failed_at),
                WebhookEventStatus::Processed,
                $plan->status === RecurringPlanStatus::Failed
                    ? "A payment from {$donor->display_name} failed, and no further attempt is scheduled for that payment."
                    : "A payment from {$donor->display_name} failed. The plan is past due.",
            );
        }

        $this->webhookEvent('customer.updated', $this->now->subDays(3), WebhookEventStatus::Skipped, 'DonorOS does not act on this event.');
        $this->webhookEvent(
            'payment_intent.succeeded',
            $this->now->subDay(),
            WebhookEventStatus::Failed,
            'The payment names no donor: it has no email address and no name. Record this gift by hand.',
        );
    }

    /**
     * One event in the gateway's activity log, with what it came to.
     */
    private function webhookEvent(string $type, CarbonImmutable $receivedAt, WebhookEventStatus $status, string $outcome): void
    {
        $id = sprintf('evt_demo_%04d', ++$this->webhookEvents);

        (new PaymentWebhookEvent)->forceFill([
            'provider' => 'stripe',
            'external_event_id' => $id,
            'type' => $type,
            'status' => $status,
            'payload_hash' => hash('sha256', $id),
            'summary' => $status === WebhookEventStatus::Failed ? null : $outcome,
            'error' => $status === WebhookEventStatus::Failed ? $outcome : null,
            'attempts' => 1,
            'received_at' => $receivedAt,
            'processed_at' => $status->isSettled() ? $receivedAt : null,
        ])->save();
    }

    /**
     * Tags, custom field values, and identifiers from a previous system.
     */
    private function seedLabels(): void
    {
        $monthly = [...array_slice($this->solos, 0, 12), ...array_map(fn (array $couple): Constituent => $couple[0], array_slice($this->couples, 0, 9))];

        foreach ($monthly as $donor) {
            $donor->tags()->attach($this->tags['Monthly donor']);
        }

        foreach ($this->majorDonors() as $m => $donor) {
            $donor->tags()->attach($this->tags['Major donor']);

            if ($m < 5) {
                $donor->tags()->attach($this->tags['Board member']);
            }
        }

        foreach ($this->galaGuests as $guest) {
            $guest->tags()->attach($this->tags['Event attendee']);
        }

        foreach (array_slice($this->solos, 20, 14) as $n => $volunteer) {
            $volunteer->tags()->attach($this->tags['Volunteer']);
            $volunteer->update(['custom_fields' => [
                'volunteer_interests' => [['Events'], ['Tutoring', 'Events'], ['Facilities'], ['Front desk', 'Tutoring']][$n % 4],
                'newsletter' => $n % 3 !== 0,
            ]]);
        }

        foreach (array_slice($this->couples, 0, 12) as $n => [$primary]) {
            ExternalReference::create([
                'referenceable_type' => $primary->getMorphClass(),
                'referenceable_id' => $primary->id,
                'source' => 'legacy_import',
                'external_id' => sprintf('C-%04d', 1_001 + $n),
            ]);
        }
    }

    /**
     * The import history under Settings: the file that brought in the
     * donors who carry a legacy ID, and a file of their earlier gifts that
     * was uploaded and is waiting for its columns to be matched.
     */
    private function seedImports(): void
    {
        $imported = Constituent::query()
            ->whereHas('externalReferences', fn (Builder $query) => $query->where('source', ImportMatcher::SOURCE))
            ->with(['externalReferences', 'primaryEmail'])
            ->orderBy('id')
            ->get();

        $rows = $imported->map(fn (Constituent $donor): array => [
            'cells' => [(string) $donor->externalReferences->firstWhere('source', ImportMatcher::SOURCE)?->external_id, (string) $donor->first_name, (string) $donor->last_name, (string) $donor->primaryEmail?->email],
            'status' => ImportRowStatus::Created,
            'message' => "Imported as {$donor->display_name}.",
            'constituent_id' => $donor->id,
        ])->all();
        $rows[] = ['cells' => ['C-1013', '', '', 'office@example.org'], 'status' => ImportRowStatus::Issue, 'message' => 'This row has no name.', 'constituent_id' => null];
        $rows[] = ['cells' => ['C-1014', 'Marisol', 'Quintero', 'marisol at example'], 'status' => ImportRowStatus::Issue, 'message' => '"marisol at example" is not an email address.', 'constituent_id' => null];

        $this->at($this->moment($this->startOfHistory()->addDays(6)), function () use ($rows, $imported): void {
            $run = ImportRun::create([
                'type' => ImportType::Constituents,
                'original_filename' => 'donor-list.csv',
                'headers' => ['Donor ID', 'First Name', 'Last Name', 'Email'],
                'mapping' => [0 => 'legacy_id', 1 => 'first_name', 2 => 'last_name', 3 => 'email'],
                'options' => (new ImportOptionsData)->toArray(),
                'created_by' => $this->staff->id,
            ]);

            $run->forceFill([
                'status' => ImportRunStatus::Finished,
                'row_count' => count($rows),
                'new_count' => $imported->count(),
                'issue_count' => 2,
                'processed_count' => $imported->count(),
                'created_count' => $imported->count(),
                'checked_at' => now(),
                'started_at' => now(),
                'finished_at' => now(),
            ])->save();

            foreach ($rows as $n => $row) {
                (new ImportRunRow)->forceFill(['import_run_id' => $run->id, 'row_number' => $n + 2, ...$row])->save();
            }
        });

        $year = $this->years[0] - 1;
        $gifts = ['Donor ID,Gift ID,Gift Date,Gift Amt,Payment Method,Check Number,Fund,Acknowledged'];

        foreach ($imported->take(8) as $n => $donor) {
            $gifts[] = implode(',', [
                $donor->externalReferences->firstWhere('source', ImportMatcher::SOURCE)?->external_id,
                sprintf('G-%04d', 501 + $n),
                sprintf('%d/%d/%d', 3 + $n, 4 + 3 * $n, $year),
                sprintf('"$%s.00"', number_format([250, 100, 1_500, 50, 500, 75, 2_500, 150][$n])),
                $n % 3 === 0 ? 'Credit Card' : 'Check',
                $n % 3 === 0 ? '' : (string) (2_040 + $n),
                ['General Fund', '4000', 'Scholarship Fund', 'GEN'][$n % 4],
                'Yes',
            ]);
        }

        $gifts[] = 'C-1001,G-0509,11/30/'.$year.',one hundred,Check,2051,General Fund,Yes';
        $gifts[] = 'C-1002,G-0510,12/15/'.$year.',$300.00,Check,2052,Capital Campaign,Yes';

        $this->at($this->moment($this->today->subDays(2)), fn (): ImportRun => $this->startImport->handle(
            ImportType::Gifts,
            "gifts-{$year}.csv",
            implode("\n", $gifts)."\n",
            $this->staff,
        ));
    }

    /**
     * Build a gift, with the details its payment method calls for.
     *
     * @param  list<DesignationData>  $designations
     */
    private function gift(
        Constituent $donor,
        CarbonImmutable $date,
        int $amountCents,
        PaymentMethod $method,
        array $designations,
        mixed ...$details,
    ): GiftData {
        $payment = match ($method) {
            PaymentMethod::Check => ['checkNumber' => (string) $this->int(1_001, 9_899), 'checkDate' => $date->subDays($this->int(1, 6))],
            PaymentMethod::Card => ['processor' => 'stripe', 'processorPaymentId' => sprintf('pi_demo_%06d', ++$this->payments)],
            default => [],
        };

        return new GiftData(...[
            'donor' => $donor,
            'giftDate' => $date,
            'amountCents' => $amountCents,
            'paymentMethod' => $method,
            'designations' => $designations,
            'recordedBy' => $this->staff,
            ...$payment,
            ...$details,
        ]);
    }

    /**
     * Record a gift as though it were entered on the day it was given.
     */
    private function record(GiftData $data): Gift
    {
        return $this->at($this->moment($data->giftDate), fn (): Gift => $this->recordGift->handle($data));
    }

    /**
     * Run work with the clock set to a moment in the past, so that the
     * timestamps it writes read as history. A posted gift cannot be backdated
     * afterwards, so the clock is moved instead.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    private function at(CarbonImmutable $moment, Closure $work): mixed
    {
        $previous = Carbon::getTestNow();

        Carbon::setTestNow($moment);

        try {
            return $work();
        } finally {
            Carbon::setTestNow($previous);
        }
    }

    /**
     * A time during office hours on the given day, never later than now.
     */
    private function moment(DateTimeInterface|string $date): CarbonImmutable
    {
        $this->clock++;

        return CarbonImmutable::parse($date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date)
            ->setTime(9 + $this->clock % 8, ($this->clock * 7) % 60)
            ->min($this->now);
    }

    /**
     * One example of each thing Data Health finds that the history above
     * does not already hold: two pairs of likely duplicates, a couple who
     * share an email address and are not a pair, a person with half a name,
     * a person with no way to be reached, and a monthly donor marked
     * deceased whose gift still runs.
     *
     * Nothing here draws from the random sequence, so the history above is
     * the same with it as without it.
     */
    private function seedDataHealthExamples(): void
    {
        // A donor keyed a second time from a reply card, with the email address already on file.
        foreach (array_slice($this->solos, 12, 30) as $donor) {
            $email = $donor->primaryEmail()->first();

            if ($email === null) {
                continue;
            }

            $this->at($this->today->subDays(9)->setTime(14, 20), function () use ($donor, $email): void {
                $again = $this->createConstituent->handle(ConstituentData::individual(firstName: $donor->first_name, lastName: $donor->last_name));

                EmailAddress::create(['constituent_id' => $again->id, 'email' => $email->email, 'is_primary' => true]);
            });

            break;
        }

        // One person entered twice at one address, written out two ways.
        foreach (['418 Alder Street', '418 Alder St.'] as $n => $street) {
            $this->at($this->today->subDays(60 - 35 * $n)->setTime(10, 5), function () use ($street): void {
                $person = $this->createConstituent->handle(ConstituentData::individual(firstName: 'Josephine', lastName: 'Arkwright'));

                $this->addressAt($person, $street, self::CITIES[0]);
            });
        }

        // A couple who share one email address. They are two people, and are not offered as a pair.
        $this->at($this->today->subDays(200)->setTime(15, 40), function (): void {
            $harold = $this->createConstituent->handle(ConstituentData::individual(firstName: 'Harold', lastName: 'Castellanos'));
            $june = $this->createConstituent->handle(ConstituentData::individual(
                firstName: 'June',
                lastName: 'Castellanos',
                household: $harold->household()->firstOrFail(),
                householdRole: HouseholdRole::Spouse,
            ));

            foreach ([$harold, $june] as $spouse) {
                EmailAddress::create(['constituent_id' => $spouse->id, 'email' => 'castellanos.family@example.org', 'is_primary' => true]);
            }

            $this->addressAt($harold, '77 Tamarack Lane', self::CITIES[1]);
        });

        // A name taken from a check, with no first name.
        $this->at($this->today->subDays(75)->setTime(9, 30), function (): void {
            $this->addressAt($this->createConstituent->handle(ConstituentData::individual(lastName: 'Brightwater')), '2260 Juniper Road', self::CITIES[2]);
        });

        // A name from a sign-in sheet, and nothing to reach her by.
        $this->at($this->today->subDays(130)->setTime(18, 15), function (): void {
            $this->createConstituent->handle(ConstituentData::individual(firstName: 'Dolores', lastName: 'Beaumont'));
        });

        // A monthly donor who has died. The gift still runs, which is what the check is for.
        $this->solos[4]->forceFill(['is_deceased' => true])->save();
    }

    /**
     * People who know one another across households: a parent and grown
     * children, a brother, cousins, friends, and a donor who brings others
     * along.
     */
    private function seedConnections(): void
    {
        $connections = [
            [$this->couples[25][0], $this->couples[26][1], ConnectionRole::Child, null],
            [$this->couples[17][0], $this->solos[38], ConnectionRole::Child, null],
            [$this->couples[21][0], $this->couples[22][0], ConnectionRole::Sibling, 'Twins'],
            [$this->solos[19], $this->solos[21], ConnectionRole::Family, 'Cousins'],
            [$this->solos[1], $this->solos[3], ConnectionRole::Friend, 'Volunteer in the pantry together'],
            [$this->couples[20][0], $this->solos[0], ConnectionRole::Introduced, 'Brought along to the spring open house'],
            [$this->couples[20][0], $this->solos[5], ConnectionRole::Introduced, null],
        ];

        foreach ($connections as [$person, $other, $role, $description]) {
            $this->manageConnections->add($person, $other, $role, $description);
        }
    }

    /**
     * @param  array{string, string, string}  $place  A city, its region, and its postal code.
     */
    private function addressAt(Constituent $person, string $line1, array $place): void
    {
        Address::create([
            'household_id' => $person->household_id,
            'type' => AddressType::Home,
            'line1' => $line1,
            'city' => $place[0],
            'region' => $place[1],
            'postal_code' => $place[2],
            'is_primary' => true,
        ]);
    }

    /**
     * The match keys of everyone above. Contact details are written here
     * without the actions that keep the keys, so the keys are built once
     * at the end, as the queue builds them for an installation that had
     * constituents before keys were kept.
     */
    private function seedMatchKeys(): void
    {
        Constituent::query()->orderBy('id')->each(function (Constituent $constituent): void {
            $this->matchKeys->refresh($constituent);
        });

        $this->buildMatchKeys->markBuilt();
    }

    private function startOfHistory(): CarbonImmutable
    {
        return CarbonImmutable::parse("{$this->years[0]}-01-01");
    }

    private function day(int $year, int $month, int $fromDay, int $toDay): CarbonImmutable
    {
        return CarbonImmutable::parse(sprintf('%04d-%02d-%02d', $year, $month, $this->int($fromDay, $toDay)));
    }

    private function happened(CarbonImmutable $date): bool
    {
        return $date->lessThanOrEqualTo($this->today);
    }

    private function int(int $min, int $max): int
    {
        return $this->random->getInt($min, $max);
    }

    private function chance(int $percent): bool
    {
        return $this->random->getInt(1, 100) <= $percent;
    }

    /**
     * @template TValue
     *
     * @param  non-empty-list<TValue>  $items
     * @return TValue
     */
    private function pick(array $items): mixed
    {
        return $items[$this->random->getInt(0, count($items) - 1)];
    }
}
