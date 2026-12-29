<?php

declare(strict_types=1);

/*
 * What the public seams offer an extension (RFC 002, section 3), as it has
 * been promised. tests/Feature/Extensions/PublicSeamsTest.php holds the code
 * to it.
 *
 * A seam changes only by addition within a major version. Add a line for a
 * new class, case, constant, or method. Change a line only for an optional
 * parameter added at the end of a method. A contract that extensions
 * implement gains no method: add a new contract beside it. Nothing here is
 * renamed or removed.
 */

return [
    'App\Casts\DateOnly' => [
        'get(Illuminate\Database\Eloquent\Model $model, string $key, mixed $value, array $attributes): ?Carbon\CarbonImmutable',
        'set(Illuminate\Database\Eloquent\Model $model, string $key, mixed $value, array $attributes): ?string',
    ],
    'App\Contracts\Events\DomainEvent' => [
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Contracts\Extensions\ContributesToAi' => [
        'aiTools(): array',
    ],
    'App\Contracts\Extensions\ContributesToConstituentProfile' => [
        'profileSections(): array',
        'profileActions(App\Models\Constituent $constituent): array',
    ],
    'App\Contracts\Extensions\ContributesToGift' => [
        'giftSections(): array',
        'giftActions(App\Models\Gift $gift): array',
    ],
    'App\Contracts\Extensions\ContributesToHome' => [
        'homeWidgets(): array',
    ],
    'App\Contracts\Extensions\ContributesToReports' => [
        'reportCards(): array',
    ],
    'App\Contracts\Extensions\DeclaresAbilities' => [
        'abilities(): array',
    ],
    'App\Contracts\Extensions\DeclaresKind' => [
        'kind(): App\Enums\ExtensionKind',
    ],
    'App\Contracts\Extensions\Data\ExtensionAbility' => [
        '__construct(string $name, string $label, array $roles = default)',
    ],
    'App\Contracts\Extensions\Data\GiftSection' => [
        '__construct(string $key, string $heading, string $component, ?App\Enums\Ability $ability = default, ?string $extensionAbility = default)',
    ],
    'App\Contracts\Extensions\Data\ProfileSection' => [
        '__construct(string $key, string $heading, string $component, ?App\Enums\Ability $ability = default, ?string $extensionAbility = default)',
    ],
    'App\Contracts\Extensions\Data\ReportCard' => [
        '__construct(string $key, string $title, string $description, string $url, BackedEnum|string|null $icon = default, ?App\Enums\Ability $ability = default, ?string $extensionAbility = default)',
    ],
    'App\Contracts\Extensions\DonorOSExtension' => [
        'slug(): string',
        'name(): string',
        'version(): string',
        'description(): string',
        'settingsUrl(): ?string',
        'filamentPlugin(): ?Filament\Contracts\Plugin',
    ],
    'App\Contracts\Extensions\ProvidesDemoData' => [
        'seedDemoData(): void',
    ],
    'App\Contracts\Extensions\PublicDemo' => [
        'isEnabled(): bool',
    ],
    'App\Contracts\Imports\Data\SourcePage' => [
        '__construct(array $rows, ?array $next = default, ?int $total = default, array $leftOut = default)',
    ],
    'App\Contracts\Imports\ImportSource' => [
        'key(): string',
        'label(): string',
        'recordTypes(): array',
        'fields(App\Enums\ImportType $type): array',
        'isConnected(): bool',
        'testConnection(): App\Contracts\Payments\Data\ConnectionCheck',
        'connectionSettings(): App\Contracts\Payments\Data\ConnectionSettings',
        'page(App\Enums\ImportType $type, ?array $cursor): App\Contracts\Imports\Data\SourcePage',
    ],
    'App\Contracts\Imports\ProvidesHeaderPresets' => [
        'headerPresets(App\Enums\ImportType $type): array',
    ],
    'App\Contracts\Payments\Data\CheckoutRequest' => [
        '__construct(int $amountCents, string $currency, string $description, string $donorEmail, string $successUrl, string $cancelUrl, App\Models\Fund $fund, ?App\Models\Campaign $campaign = default, ?App\Enums\RecurringFrequency $frequency = default, App\Contracts\Payments\Data\GivingDetails $details = default)',
    ],
    'App\Contracts\Payments\Data\CheckoutSession' => [
        '__construct(string $id, string $url)',
    ],
    'App\Contracts\Payments\Data\ConnectionCheck' => [
        '__construct(bool $ok, string $message)',
    ],
    'App\Contracts\Payments\Data\ConnectionSettings' => [
        '__construct(array $variables = default, ?string $webhookSecret = default)',
    ],
    'App\Contracts\Payments\Data\FeeSchedule' => [
        '__construct(int $basisPoints, int $fixedCents)',
        'toCover(int $amountCents): int',
        'percentLabel(): string',
    ],
    'App\Contracts\Payments\Data\GatewayDonor' => [
        '__construct(?string $customerId = default, ?string $email = default, ?string $name = default)',
    ],
    'App\Contracts\Payments\Data\GatewayNotification' => [
    ],
    'App\Contracts\Payments\Data\GivingDetails' => [
        '__construct(?int $givingPageId = default, ?string $firstName = default, ?string $lastName = default, ?App\Enums\TributeType $tributeType = default, ?string $tributeName = default, ?string $addressLine1 = default, ?string $addressLine2 = default, ?string $addressCity = default, ?string $addressRegion = default, ?string $addressPostalCode = default, ?string $addressCountry = default, int $feeCoveredCents = default)',
        'toMetadata(): array',
        'static fromMetadata(array $metadata): ?self',
        'hasAddress(): bool',
    ],
    'App\Contracts\Payments\Data\GivingLink' => [
        '__construct(string $id, string $url)',
    ],
    'App\Contracts\Payments\Data\GivingLinkRequest' => [
        '__construct(int $amountCents, string $currency, App\Models\Fund $fund, ?App\Models\Campaign $campaign = default, ?App\Enums\RecurringFrequency $frequency = default)',
    ],
    'App\Contracts\Payments\Data\InstallmentFailed' => [
        '__construct(string $paymentId, string $subscriptionId, int $attemptCount, Carbon\CarbonImmutable $failedAt, ?Carbon\CarbonImmutable $nextAttemptAt = default, ?string $reason = default)',
    ],
    'App\Contracts\Payments\Data\InstallmentPaid' => [
        '__construct(string $paymentId, string $subscriptionId, int $amountCents, string $currency, Carbon\CarbonImmutable $paidAt, App\Contracts\Payments\Data\GatewayDonor $donor, App\Enums\RecurringFrequency $frequency, ?App\Enums\PaymentMethod $paymentMethod = default, ?Carbon\CarbonImmutable $nextChargeOn = default, ?int $fundId = default, ?int $campaignId = default, array $references = default, ?App\Contracts\Payments\Data\GivingDetails $details = default, ?Carbon\CarbonImmutable $paymentMethodExpiresOn = default)',
    ],
    'App\Contracts\Payments\Data\NothingToRecord' => [
        '__construct(string $reason)',
    ],
    'App\Contracts\Payments\Data\PaymentReturned' => [
        '__construct(array $paymentIds, int $amountCents, bool $isRunningTotal, string $currency, Carbon\CarbonImmutable $returnedAt, App\Enums\ReversalReason $reason, string $reference)',
    ],
    'App\Contracts\Payments\Data\PaymentSucceeded' => [
        '__construct(string $paymentId, int $amountCents, string $currency, Carbon\CarbonImmutable $paidAt, App\Enums\PaymentMethod $paymentMethod, App\Contracts\Payments\Data\GatewayDonor $donor, ?int $fundId = default, ?int $campaignId = default, array $references = default, ?App\Contracts\Payments\Data\GivingDetails $details = default)',
    ],
    'App\Contracts\Payments\Data\SubscriptionChanged' => [
        '__construct(string $subscriptionId, ?App\Enums\RecurringPlanStatus $status = default, ?int $amountCents = default, ?App\Enums\RecurringFrequency $frequency = default, ?Carbon\CarbonImmutable $nextChargeOn = default, ?Carbon\CarbonImmutable $canceledAt = default, ?Carbon\CarbonImmutable $paymentMethodExpiresOn = default)',
    ],
    'App\Contracts\Payments\Data\WebhookEvent' => [
        '__construct(string $provider, string $id, string $type, bool $livemode, Carbon\CarbonImmutable $occurredAt, array $object, string $payloadHash)',
    ],
    'App\Contracts\Payments\PaymentGateway' => [
        'provider(): string',
        'label(): string',
        'mode(): App\Enums\GatewayMode',
        'signatureHeader(): string',
        'handledEvents(): array',
        'canVerifyWebhooks(): bool',
        'verifyWebhook(string $payload, ?string $signature): App\Contracts\Payments\Data\WebhookEvent',
        'retrieveEvent(string $eventId): App\Contracts\Payments\Data\WebhookEvent',
        'interpret(App\Contracts\Payments\Data\WebhookEvent $event): App\Contracts\Payments\Data\GatewayNotification',
        'testConnection(): App\Contracts\Payments\Data\ConnectionCheck',
        'connectionSettings(): App\Contracts\Payments\Data\ConnectionSettings',
        'createGivingLink(App\Contracts\Payments\Data\GivingLinkRequest $request): App\Contracts\Payments\Data\GivingLink',
        'startCheckout(App\Contracts\Payments\Data\CheckoutRequest $request): App\Contracts\Payments\Data\CheckoutSession',
        'feeSchedule(): App\Contracts\Payments\Data\FeeSchedule',
    ],
    'App\Enums\Ability' => [
        'case ViewConstituents = \'view-constituents\'',
        'case ManageConstituents = \'manage-constituents\'',
        'case ManageGifts = \'manage-gifts\'',
        'case ViewCampaignsAndFunds = \'view-campaigns-and-funds\'',
        'case ManageCampaignsAndFunds = \'manage-campaigns-and-funds\'',
        'case ViewReports = \'view-reports\'',
        'case ManageSettings = \'manage-settings\'',
        'case ManageTeam = \'manage-team\'',
        'case ManageImports = \'manage-imports\'',
        'case ManageExtensions = \'manage-extensions\'',
    ],
    'App\Enums\DomainEventType' => [
        'case GiftPosted = \'gift.posted\'',
        'case GiftReversed = \'gift.reversed\'',
        'case GiftAdjusted = \'gift.adjusted\'',
        'case BatchClosed = \'batch.closed\'',
        'case BatchPosted = \'batch.posted\'',
        'case ReceiptIssued = \'receipt.issued\'',
        'case ReceiptVoided = \'receipt.voided\'',
        'case ConstituentCreated = \'constituent.created\'',
        'case ConstituentUpdated = \'constituent.updated\'',
        'case ConstituentMerged = \'constituent.merged\'',
        'case RecurringPlanCreated = \'recurring_plan.created\'',
        'case RecurringPlanPaymentFailed = \'recurring_plan.payment_failed\'',
        'case RecurringPlanCanceled = \'recurring_plan.canceled\'',
        'case McpInvocationRecorded = \'mcp.invocation_recorded\'',
        'getLabel(): string',
        'getDescription(): string',
        'eventClass(): string',
    ],
    'App\Enums\ExtensionKind' => [
        'case PaymentGateway = \'payment_gateway\'',
        'case MigrationSource = \'migration_source\'',
    ],
    'App\Enums\ImportType' => [
        'case Funds = \'funds\'',
        'case Campaigns = \'campaigns\'',
        'case Constituents = \'constituents\'',
        'case Gifts = \'gifts\'',
        'case Notes = \'notes\'',
        'getLabel(): string',
        'getDescription(): string',
        'noun(int $count = default): string',
    ],
    'App\Events\BatchClosed' => [
        '__construct(int $batchId, int $giftCount, int $totalCents, string $currency, ?string $depositDate)',
        'static from(App\Models\GiftBatch $batch, int $giftCount, int $totalCents): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\BatchPosted' => [
        '__construct(int $batchId, int $giftCount, int $totalCents, string $currency, ?string $depositDate)',
        'static from(App\Models\GiftBatch $batch, int $giftCount, int $totalCents): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\ConstituentCreated' => [
        '__construct(int $constituentId, string $constituentType, ?int $householdId)',
        'static from(App\Models\Constituent $constituent): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\ConstituentMerged' => [
        '__construct(int $constituentId, int $mergedConstituentId)',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\ConstituentUpdated' => [
        '__construct(int $constituentId, string $constituentType, ?int $householdId)',
        'static from(App\Models\Constituent $constituent): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\GiftAdjusted' => [
        '__construct(int $originalGiftId, int $reversalGiftId, int $replacementGiftId, int $constituentId)',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\GiftPosted' => [
        '__construct(int $giftId, int $constituentId, int $amountCents, string $currency, string $giftDate, string $paymentMethod, bool $isAnonymous, ?int $batchId, ?int $pledgeId, ?int $recurringPlanId, ?int $givingPageId, ?int $replacesGiftId, ?string $processor)',
        'static from(App\Models\Gift $gift): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\GiftReversed' => [
        '__construct(int $giftId, int $reversesGiftId, int $constituentId, int $amountCents, string $currency, string $giftDate, ?string $reason, ?string $processor)',
        'static from(App\Models\Gift $reversal): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\McpInvocationRecorded' => [
        '__construct(int $invocationId, int $userId, string $kind, string $name, string $tier, string $outcome, ?string $subjectType, ?int $subjectId)',
        'static from(App\Models\McpAuditLog $entry): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\ReceiptIssued' => [
        '__construct(int $receiptId, int $receiptNumber, string $receiptType, ?int $constituentId, ?int $householdId, int $totalAmountCents, int $totalTaxDeductibleCents, string $currency, array $giftIds, ?int $replacesReceiptId, ?int $receiptRunId)',
        'static from(App\Models\Receipt $receipt, array $giftIds): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\ReceiptVoided' => [
        '__construct(int $receiptId, int $receiptNumber, string $receiptType, ?int $constituentId, ?int $householdId)',
        'static from(App\Models\Receipt $receipt): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\RecurringPlanCanceled' => [
        '__construct(int $recurringPlanId, int $constituentId, int $amountCents, string $currency, string $frequency, string $status, ?string $canceledOn)',
        'static from(App\Models\RecurringPlan $plan): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\RecurringPlanCreated' => [
        '__construct(int $recurringPlanId, int $constituentId, int $amountCents, string $currency, string $frequency, string $status)',
        'static from(App\Models\RecurringPlan $plan): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Events\RecurringPlanPaymentFailed' => [
        '__construct(int $recurringPlanId, int $constituentId, int $amountCents, string $currency, string $frequency, string $status, int $failureCount, bool $willRetry)',
        'static from(App\Models\RecurringPlan $plan, bool $willRetry): self',
        'type(): App\Enums\DomainEventType',
        'payload(): array',
    ],
    'App\Exceptions\GatewayUnavailableException' => [
    ],
    'App\Exceptions\ImportSourceChangedException' => [
        '__construct(string $message, ?Throwable $previous = default)',
    ],
    'App\Exceptions\ImportSourceUnavailableException' => [
        '__construct(string $message, ?int $retryAfterSeconds = default, ?Throwable $previous = default)',
    ],
    'App\Exceptions\InvalidWebhookException' => [
    ],
    'App\Exceptions\InvariantViolationException' => [
        'static unbalancedDesignations(int $giftId, int $designatedCents, int $amountCents, string $currency): self',
        'static reversalExceedsRemaining(int $giftId, int $requestedCents, int $remainingCents, string $currency): self',
        'static batchCountMismatch(int $batchId, int $expected, int $actual): self',
        'static batchTotalMismatch(int $batchId, int $expectedCents, int $actualCents, string $currency): self',
    ],
    'App\Filament\Concerns\BelongsToViewsAndReports' => [
        'static shouldRegisterNavigation(): bool',
        'getBreadcrumbs(): array',
    ],
    'App\Filament\Concerns\HasSettingsSubNavigation' => [
        'getSubNavigation(): array',
        'static getSubNavigationPosition(): Filament\Pages\Enums\SubNavigationPosition',
    ],
    'App\Filament\Concerns\ReportsInvariantViolations' => [
        'protected attempt(Filament\Actions\Action $action, Closure $work): mixed',
        'protected refuse(App\Exceptions\InvariantViolationException $exception): void',
    ],
    'App\Filament\Concerns\RequiresAbility' => [
        'abstract protected static ability(): App\Enums\Ability',
        'static canAccess(): bool',
        'protected static userAllows(App\Enums\Ability $ability): bool',
    ],
    'App\Filament\Concerns\RequiresExtensionAbility' => [
        'abstract protected static extensionAbility(): string',
        'static canAccess(): bool',
    ],
    'App\Filament\Forms\ConstituentSelect' => [
        'only(App\Enums\ConstituentType $type): static',
        'excluding(int ...$constituentIds): static',
    ],
    'App\Filament\Forms\MoneyInput' => [
        'static cents(mixed $state): ?int',
    ],
    'App\Filament\Infolists\MoneyEntry' => [
    ],
    'App\Filament\Pages\Extensions' => [
        'const NAVIGATION_GROUP',
        'getSubheading(): string',
        'getBreadcrumbs(): array',
        'static breadcrumbsTo(array $trail): array',
        'getSubNavigation(): array',
        'static getSubNavigationPosition(): Filament\Pages\Enums\SubNavigationPosition',
        'static canAccess(): bool',
    ],
    'App\Filament\Tables\MoneyColumn' => [
    ],
    'App\Mcp\Tools\ExtensionTool' => [
        'tier(): App\Enums\McpTier',
        'abilities(): array',
        'keptArguments(): array',
        'protected answer(Laravel\Mcp\Request $request): Laravel\Mcp\Response|Laravel\Mcp\ResponseFactory',
        'abstract protected read(Laravel\Mcp\Request $request): Laravel\Mcp\Response|Laravel\Mcp\ResponseFactory',
        'protected money(string $name, int $cents, string $currency): array',
        'protected totals(iterable $totals): array',
        'protected link(string $path): string',
        'protected untrusted(?string $text): ?string',
        'protected date(?DateTimeInterface $date): ?string',
    ],
    'App\Providers\ExtensionServiceProvider' => [
        'abstract protected makeExtension(): App\Contracts\Extensions\DonorOSExtension',
        'protected migrations(): ?string',
        'protected registerExtension(): void',
        'protected bootExtension(): void',
        'register(): void',
        'boot(): void',
        'protected extension(): App\Contracts\Extensions\DonorOSExtension',
        'protected isEnabled(): bool',
    ],
    'App\Services\Extensions\ExtensionRegistry' => [
        'const SLUG',
        'register(App\Contracts\Extensions\DonorOSExtension $extension): void',
        'all(): array',
        'ofKind(App\Enums\ExtensionKind $kind): array',
        'find(string $slug): ?App\Contracts\Extensions\DonorOSExtension',
        'isEnabled(string $slug): bool',
        'enabled(): array',
        'implementing(string $contract): array',
        'gather(string $contract, Closure $ask): array',
        'missing(): array',
    ],
    'App\Services\Extensions\RecordLinks' => [
        'static gift(App\Models\Gift|int $gift): ?string',
        'static constituent(App\Models\Constituent|int $constituent): ?string',
        'static giftAddress(int $id): string',
        'static constituentAddress(int $id): string',
    ],
    'App\Services\Giving\Data\DonorRetention' => [
        '$lapsedDonors: int',
        '$reactivatedDonors: int',
        '$rate: ?float',
    ],
    'App\Services\Giving\Data\FundRevenue' => [
        '__construct(int $fundId, string $currency, int $revenueCents)',
    ],
    'App\Services\Giving\Data\GivingSummary' => [
        '$recognitionCents: int',
    ],
    'App\Services\Giving\Data\LapsedDonor' => [
        '__construct(int $constituentId, string $currency, int $previousCents, Carbon\CarbonImmutable $lastGiftOn)',
        'static fromRow(object $row): self',
    ],
    'App\Services\Giving\Data\Period' => [
        'static allTime(): self',
        'static year(int $year): self',
        'static between(DateTimeInterface|string $from, DateTimeInterface|string $to): self',
        'static before(DateTimeInterface|string $date): self',
        'constrain(Illuminate\Database\Eloquent\Builder|Illuminate\Database\Query\Builder $query, string $column): Illuminate\Database\Eloquent\Builder|Illuminate\Database\Query\Builder',
    ],
    'App\Services\Giving\Data\PledgeBalance' => [
        '$remainingCents: int',
        '$outstandingCents: int',
        '$isFulfilled: bool',
    ],
    'App\Services\Giving\Data\RetainedDonors' => [
        '__construct(int $previousDonors, int $retainedDonors)',
    ],
    'App\Services\Giving\Data\SustainerSummary' => [
        '__construct(string $currency, int $count, int $monthlyCents)',
    ],
    'App\Services\Giving\DonorRetentionService' => [
        'forYear(int $year): App\Services\Giving\Data\DonorRetention',
        'between(App\Services\Giving\Data\Period $previous, App\Services\Giving\Data\Period $current): App\Services\Giving\Data\DonorRetention',
        'retained(App\Services\Giving\Data\Period $previous, App\Services\Giving\Data\Period $current): App\Services\Giving\Data\RetainedDonors',
    ],
    'App\Services\Giving\GivingSummaryService' => [
        'forConstituent(App\Models\Constituent $constituent, ?App\Services\Giving\Data\Period $period = default): Illuminate\Support\Collection',
        'forHousehold(App\Models\Household $household, ?App\Services\Giving\Data\Period $period = default): Illuminate\Support\Collection',
    ],
    'App\Services\Giving\LybuntService' => [
        'forYear(int $year): Illuminate\Support\Collection',
        'between(App\Services\Giving\Data\Period $previous, App\Services\Giving\Data\Period $current): Illuminate\Support\Collection',
        'lapsedQuery(App\Services\Giving\Data\Period $previous, App\Services\Giving\Data\Period $current): Illuminate\Database\Query\Builder',
        'count(App\Services\Giving\Data\Period $previous, App\Services\Giving\Data\Period $current, ?string $currency = default): int',
    ],
    'App\Services\Giving\PledgeBalanceService' => [
        'for(App\Models\Pledge $pledge): App\Services\Giving\Data\PledgeBalance',
        'forPledges(iterable $pledges): array',
    ],
    'App\Services\Giving\RecurringGivingService' => [
        'monthlySustainers(string $currency): App\Services\Giving\Data\SustainerSummary',
    ],
    'App\Services\Giving\RevenueService' => [
        'total(App\Services\Giving\Data\Period $period): Illuminate\Support\Collection',
        'byFund(App\Services\Giving\Data\Period $period): Illuminate\Support\Collection',
        'forCampaign(App\Models\Campaign $campaign, ?App\Services\Giving\Data\Period $period = default): Illuminate\Support\Collection',
        'byCampaign(App\Services\Giving\Data\Period $period): Illuminate\Support\Collection',
        'giftCount(App\Services\Giving\Data\Period $period): int',
    ],
    'App\Services\Imports\ImportSourceManager' => [
        'extend(string $key, Closure $driver): void',
        'keys(): array',
        'find(string $key): ?App\Contracts\Imports\ImportSource',
        'available(): array',
        'referenceSource(App\Contracts\Imports\ImportSource $source): string',
        'forReferenceSource(string $referenceSource): ?App\Contracts\Imports\ImportSource',
    ],
    'App\Services\Json\ExactJsonReader' => [
        'read(string $json): mixed',
    ],
    'App\Services\Money\MoneyService' => [
        'isValid(?string $amount): bool',
        'toCents(?string $amount): int',
        'toDecimal(int $cents): string',
        'format(int $cents, string $currency = default): string',
        'formatCompact(int $cents, string $currency = default): string',
        'percentOf(int $partCents, int $wholeCents): int',
    ],
    'App\Services\Organization\OrganizationSettingsService' => [
        'current(): App\Models\OrganizationSetting',
        'forget(): void',
        'currency(): string',
        'fiscalYear(DateTimeInterface|string|null $date = default): App\Services\Giving\Data\Period',
        'previousFiscalYear(DateTimeInterface|string|null $date = default): App\Services\Giving\Data\Period',
        'fiscalYearToDate(DateTimeInterface|string|null $date = default): App\Services\Giving\Data\Period',
        'fiscalYearLabel(DateTimeInterface|string|null $date = default): string',
    ],
    'App\Services\Payments\PaymentGatewayManager' => [
        'extend(string $provider, Closure $driver): void',
        'providers(): array',
        'find(string $provider): ?App\Contracts\Payments\PaymentGateway',
        'default(): App\Contracts\Payments\PaymentGateway',
        'webhookUrl(App\Contracts\Payments\PaymentGateway $gateway): string',
    ],
    'App\Services\Search\LiteralSearchService' => [
        'escape(string $text): string',
        'containing(string $text): string',
        'whereContains(Illuminate\Database\Eloquent\Builder $query, string $column, string $text, string $boolean = default): Illuminate\Database\Eloquent\Builder',
    ],
];
