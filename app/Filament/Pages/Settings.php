<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Organization\UpdateOrganizationSettingsAction;
use App\Exceptions\InvariantViolationException;
use App\Filament\Forms\MoneyInput;
use App\Services\Organization\OrganizationSettingsService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * The organization's profile: its name, its fiscal year, and its annual
 * goal, which the Home page measures revenue against.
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
                    ]),
            ]);
    }

    public function save(UpdateOrganizationSettingsAction $update): void
    {
        $data = $this->getSchema('form')?->getState() ?? [];

        try {
            $update->handle(
                (string) ($data['name'] ?? ''),
                (int) ($data['fiscal_year_start_month'] ?? 1),
                isset($data['annual_goal']) ? (int) $data['annual_goal'] : null,
            );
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
