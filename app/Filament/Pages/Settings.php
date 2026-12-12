<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Organization\Data\ReceiptSettingsData;
use App\Actions\Organization\UpdateOrganizationSettingsAction;
use App\Actions\Organization\UpdateReceiptSettingsAction;
use App\Exceptions\InvariantViolationException;
use App\Filament\Forms\MoneyInput;
use App\Models\Fund;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\ReceiptRenderService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * The organization's settings: its profile, which the Home page measures
 * revenue against, and what its receipts say about it.
 */
final class Settings extends Page
{
    protected static ?string $title = 'Settings';

    protected static ?string $slug = 'settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.app.settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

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

    public function save(UpdateOrganizationSettingsAction $update, UpdateReceiptSettingsAction $updateReceipts): void
    {
        $data = $this->getSchema('form')?->getState() ?? [];
        $text = fn (string $key): ?string => filled($data[$key] ?? null) ? (string) $data[$key] : null;

        try {
            DB::transaction(function () use ($data, $text, $update, $updateReceipts): void {
                $update->handle(
                    (string) ($data['name'] ?? ''),
                    (int) ($data['fiscal_year_start_month'] ?? 1),
                    isset($data['annual_goal']) ? (int) $data['annual_goal'] : null,
                    blank($data['default_fund_id'] ?? null) ? null : Fund::query()->whereKey($data['default_fund_id'])->firstOrFail(),
                );

                $updateReceipts->handle(new ReceiptSettingsData(
                    legalName: $text('legal_name'),
                    ein: $text('ein'),
                    addressLine1: $text('address_line1'),
                    addressLine2: $text('address_line2'),
                    city: $text('city'),
                    region: $text('region'),
                    postalCode: $text('postal_code'),
                    contactEmail: $text('contact_email'),
                    contactPhone: $text('contact_phone'),
                    disclosure: $text('receipt_disclosure'),
                    signerName: $text('signer_name'),
                    signerTitle: $text('signer_title'),
                    closing: $text('receipt_closing'),
                ));
            });
        } catch (InvariantViolationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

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
