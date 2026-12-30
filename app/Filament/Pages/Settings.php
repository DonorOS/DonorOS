<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Organization\Data\ReceiptSettingsData;
use App\Actions\Organization\UpdateOrganizationSettingsAction;
use App\Actions\Organization\UpdateReceiptSettingsAction;
use App\Actions\Payments\RetryWebhookEventAction;
use App\Contracts\Payments\Data\GivingLinkRequest;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\Ability;
use App\Enums\DuotoneIcon;
use App\Enums\RecurringFrequency;
use App\Enums\WebhookEventStatus;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Forms\MoneyInput;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\OrganizationSetting;
use App\Models\PaymentWebhookEvent;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Payments\PaymentActivityService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Receipts\ReceiptRenderService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * The organization's settings: its profile, which the Home page measures
 * revenue against, what its receipts say about it, and how the payment
 * gateway is connected.
 */
final class Settings extends Page
{
    use HasSettingsSubNavigation;
    use RequiresAbility;

    protected static ?string $title = 'Settings';

    protected static ?string $slug = 'settings';

    protected static string|BackedEnum|null $navigationIcon = DuotoneIcon::GearSix;

    protected static ?int $navigationSort = 7;

    protected string $view = 'filament.app.settings';

    protected static function ability(): Ability
    {
        return Ability::ManageSettings;
    }

    /**
     * Stay highlighted in the sidebar on every page under Settings.
     */
    public static function getNavigationItemActiveRoutePattern(): string
    {
        return self::getRouteName().'*';
    }

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * The giving link that was just created, shown until the page is left.
     */
    public ?string $givingLinkUrl = null;

    public function mount(OrganizationSettingsService $settings): void
    {
        $current = $settings->current();

        $this->getSchema('form')?->fill([
            'name' => $current->name,
            'fiscal_year_start_month' => $current->fiscal_year_start_month,
            'annual_goal' => $current->annual_goal_cents,
            'default_fund_id' => $current->default_fund_id,
            'legal_name' => $current->legal_name,
            'ein' => $current->formattedEin(),
            'address_line1' => $current->address_line1,
            'address_line2' => $current->address_line2,
            'city' => $current->city,
            'region' => $current->region,
            'postal_code' => $current->postal_code,
            'contact_email' => $current->contact_email,
            'contact_phone' => $current->contact_phone,
            'signer_name' => $current->signer_name,
            'signer_title' => $current->signer_title,
            'receipt_tax_status' => $current->receipt_tax_status,
            'receipt_disclosure' => $current->receipt_disclosure,
            'receipt_closing' => $current->receipt_closing,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Organization profile')
                    ->description('Shown across the workspace and used to measure the year.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Organization name')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Select::make('fiscal_year_start_month')
                            ->label('Fiscal year starts in')
                            ->options(self::months())
                            ->selectablePlaceholder(false)
                            ->required(),
                        MoneyInput::make('annual_goal')
                            ->label('Annual fundraising goal')
                            ->helperText('Leave blank to track revenue without a goal.'),
                        Select::make('default_fund_id')
                            ->label('Default fund')
                            ->helperText('A new batch starts with this fund, and a gift from the payment gateway takes it when it names none.')
                            ->options(fn (): array => Fund::query()->active()->orderBy('name')->pluck('name', 'id')->all())
                            ->getOptionLabelUsing(fn (mixed $value): ?string => Fund::query()->whereKey($value)->value('name'))
                            ->searchable()
                            ->preload()
                            ->columnSpanFull(),
                    ]),
                Section::make('Tax receipts')
                    ->description('What receipts and year-end statements say about the organization. A receipt already issued keeps what it said.')
                    ->columns(2)
                    ->schema([
                        ViewComponent::make('filament.app.receipts.readiness')
                            ->visible(fn (OrganizationSettingsService $settings): bool => ! $settings->current()->isReadyForReceipts())
                            ->columnSpanFull(),
                        TextInput::make('legal_name')
                            ->label('Legal name')
                            ->helperText('As registered with the IRS.')
                            ->maxLength(255),
                        TextInput::make('ein')
                            ->label('EIN')
                            ->placeholder('12-3456789')
                            ->helperText('The nine-digit employer identification number.')
                            ->regex('/^\d{2}-?\d{7}$/')
                            ->validationMessages(['regex' => 'An EIN has nine digits, such as 12-3456789.'])
                            ->extraInputAttributes(['class' => 'font-mono']),
                        TextInput::make('address_line1')
                            ->label('Mailing address')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('address_line2')
                            ->label('Address line 2')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Grid::make(3)
                            ->columnSpanFull()
                            ->schema([
                                TextInput::make('city')->maxLength(120),
                                TextInput::make('region')->label('State')->maxLength(64),
                                TextInput::make('postal_code')->label('ZIP code')->maxLength(20),
                            ]),
                        TextInput::make('contact_email')
                            ->label('Contact email')
                            ->helperText('Replies to an emailed receipt go here.')
                            ->email()
                            ->maxLength(255),
                        TextInput::make('contact_phone')
                            ->label('Contact phone')
                            ->tel()
                            ->maxLength(32),
                        TextInput::make('signer_name')
                            ->label('Signed by')
                            ->maxLength(255),
                        TextInput::make('signer_title')
                            ->label('Title')
                            ->maxLength(255),
                        Textarea::make('receipt_tax_status')
                            ->label('Tax status')
                            ->helperText('Printed on every receipt. {legal_name} and {ein} are filled in from the fields above. Leave blank to go back to the standard sentence for a 501(c)(3).')
                            ->rows(3)
                            ->maxLength(1000)
                            ->columnSpanFull(),
                        Textarea::make('receipt_disclosure')
                            ->label('Statement when nothing was received in return')
                            ->placeholder(ReceiptRenderService::NO_BENEFITS_SINGLE)
                            ->helperText('Leave blank for the standard sentence. When a gift had benefits, the receipt states their value and the deductible amount instead.')
                            ->rows(2)
                            ->maxLength(1000)
                            ->columnSpanFull(),
                        Textarea::make('receipt_closing')
                            ->label('Closing note')
                            ->helperText('A sentence or two of thanks above the signature.')
                            ->rows(2)
                            ->maxLength(1000)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Ask a gateway whether its credentials work, and say what it answered:
     * the one named, or the one the giving pages use.
     */
    public function testConnectionAction(): Action
    {
        return Action::make('testConnection')
            ->label('Test connection')
            ->color('gray')
            ->action(function (array $arguments, PaymentGatewayManager $gateways): void {
                $provider = $arguments['provider'] ?? null;
                $gateway = is_string($provider) ? $gateways->find($provider) : $gateways->default();

                abort_if($gateway === null, 404);

                $check = $gateway->testConnection();

                Notification::make()
                    ->title(e($check->ok ? 'The connection works' : 'Not connected'))
                    ->body(e($check->message))
                    ->color($check->ok ? 'success' : 'warning')
                    ->icon($check->ok ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedExclamationTriangle)
                    ->send();
            });
    }

    /**
     * Work a failed event again. It is read back from the gateway, and an
     * event that has since been dealt with is left alone.
     */
    public function retryEventAction(): Action
    {
        return Action::make('retryEvent')
            ->label('Retry')
            ->link()
            ->size('sm')
            ->action(function (array $arguments, RetryWebhookEventAction $retry): void {
                $event = PaymentWebhookEvent::query()->whereKey($arguments['event'] ?? null)->firstOrFail();

                try {
                    $event = $retry->handle($event)->event;
                } catch (InvariantViolationException $exception) {
                    Notification::make()->warning()->title('The event could not be retried')->body(e($exception->getMessage()))->send();

                    return;
                }

                match ($event->status) {
                    WebhookEventStatus::Processed => Notification::make()->success()->title('Event processed')->body(e($event->summary))->send(),
                    WebhookEventStatus::Skipped => Notification::make()->info()->title('Nothing to record')->body(e($event->summary))->send(),
                    default => Notification::make()->warning()->title('The event failed again')->body(e($event->error))->send(),
                };
            });
    }

    /**
     * Create a page at the gateway where a donor can give to a fund. Its
     * gifts arrive as events and are recorded on their own.
     */
    public function createGivingLinkAction(): Action
    {
        return Action::make('createGivingLink')
            ->label('Create a giving link')
            ->color('gray')
            ->visible(fn (PaymentGateway $gateway): bool => $gateway->mode()->isConfigured())
            ->modalWidth(Width::Large)
            ->modalHeading('Create a giving link')
            ->modalDescription('The gateway hosts the page and takes the payment. A gift made there is recorded here on its own, to the fund you choose.')
            ->modalSubmitActionLabel('Create link')
            ->schema([
                MoneyInput::make('amount')
                    ->required(),
                Select::make('frequency')
                    ->options(RecurringFrequency::class)
                    ->placeholder('One time'),
                Select::make('fund_id')
                    ->label('Fund')
                    ->options(fn (): array => Fund::query()->active()->orderBy('name')->pluck('name', 'id')->all())
                    ->default(fn (OrganizationSettingsService $settings): ?int => $settings->current()->default_fund_id)
                    ->required(),
                Select::make('campaign_id')
                    ->label('Campaign')
                    ->options(fn (): array => Campaign::query()->active()->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->action(function (array $data, Action $action, PaymentGateway $gateway, OrganizationSettingsService $settings): void {
                $frequency = $data['frequency'] ?? null;

                try {
                    $link = $gateway->createGivingLink(new GivingLinkRequest(
                        amountCents: (int) $data['amount'],
                        currency: $settings->currency(),
                        fund: Fund::query()->active()->whereKey($data['fund_id'])->firstOrFail(),
                        campaign: blank($data['campaign_id'] ?? null) ? null : Campaign::query()->active()->whereKey($data['campaign_id'])->firstOrFail(),
                        frequency: match (true) {
                            $frequency instanceof RecurringFrequency => $frequency,
                            blank($frequency) => null,
                            default => RecurringFrequency::from((string) $frequency),
                        },
                    ));
                } catch (GatewayUnavailableException $exception) {
                    Notification::make()->warning()->title('The link could not be created')->body(e($exception->getMessage()))->send();

                    $action->halt();

                    return;
                }

                $this->givingLinkUrl = $link->url;

                Notification::make()->success()->title('Giving link created')->body('Copy it from Payments and integrations.')->send();
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $payments = app(PaymentActivityService::class);

        $gateways = $payments->gateways();
        $events = $payments->recent();

        return [
            'gateways' => $gateways,
            'events' => $events,
            'failedEvents' => $payments->failedCount(),
            'gatewayLabels' => $payments->labels(),
            'namesGateways' => $payments->spansGateways($gateways, $events),
        ];
    }

    public function save(UpdateOrganizationSettingsAction $update, UpdateReceiptSettingsAction $updateReceipts): void
    {
        $data = $this->getSchema('form')?->getState() ?? [];
        $text = fn (string $key): ?string => filled($data[$key] ?? null) ? (string) $data[$key] : null;

        try {
            $saved = DB::transaction(function () use ($data, $text, $update, $updateReceipts): OrganizationSetting {
                $update->handle(
                    (string) ($data['name'] ?? ''),
                    (int) ($data['fiscal_year_start_month'] ?? 1),
                    isset($data['annual_goal']) ? (int) $data['annual_goal'] : null,
                    blank($data['default_fund_id'] ?? null) ? null : Fund::query()->whereKey($data['default_fund_id'])->firstOrFail(),
                );

                return $updateReceipts->handle(new ReceiptSettingsData(
                    legalName: $text('legal_name'),
                    ein: $text('ein'),
                    addressLine1: $text('address_line1'),
                    addressLine2: $text('address_line2'),
                    city: $text('city'),
                    region: $text('region'),
                    postalCode: $text('postal_code'),
                    contactEmail: $text('contact_email'),
                    contactPhone: $text('contact_phone'),
                    taxStatus: $text('receipt_tax_status'),
                    disclosure: $text('receipt_disclosure'),
                    signerName: $text('signer_name'),
                    signerTitle: $text('signer_title'),
                    closing: $text('receipt_closing'),
                ));
            });
        } catch (InvariantViolationException $exception) {
            Notification::make()->danger()->title(e($exception->getMessage()))->send();

            return;
        }

        // Wording left blank went back to the standard sentence, so show it.
        $this->data['receipt_tax_status'] = $saved->receipt_tax_status;

        Notification::make()->success()->title('Settings saved')->send();
    }

    /**
     * @return array<int, string>
     */
    private static function months(): array
    {
        $months = [];

        foreach (range(1, 12) as $month) {
            $months[$month] = CarbonImmutable::parse(sprintf('2000-%02d-01', $month))->format('F');
        }

        return $months;
    }
}
