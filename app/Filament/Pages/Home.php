<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Interactions\CompleteTaskAction;
use App\Actions\Interactions\Data\InteractionData;
use App\Actions\Interactions\LogInteractionAction;
use App\Actions\Organization\DismissGettingStartedAction;
use App\Contracts\Extensions\ContributesToHome;
use App\Enums\Ability;
use App\Enums\InteractionType;
use App\Filament\Clusters\CampaignsAndFunds\Resources\GivingPages\GivingPageResource;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\GiftBatches\GiftBatchResource;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\Constituent;
use App\Models\Interaction;
use App\Models\User;
use App\Services\Dashboard\HomeDashboardService;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Money\MoneyService;
use App\Services\Setup\GettingStartedService;
use App\Services\Stewardship\StewardshipQueueService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;

/**
 * The Home page: how the year is going, who needs attention today, and what
 * came in most recently.
 */
final class Home extends Page
{
    use ReportsInvariantViolations;

    protected static ?string $title = 'Home';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.app.home';

    public static function getRoutePath(Panel $panel): string
    {
        return '/';
    }

    public function getHeading(): string
    {
        return 'Today';
    }

    public function getSubheading(): string
    {
        return now()->format('l, F j, Y');
    }

    /**
     * Show a gift recorded from Quick Gift without a reload.
     */
    #[On('gift-recorded')]
    public function refreshDashboard(): void {}

    public function completeTaskAction(): Action
    {
        return Action::make('completeTask')
            ->authorize(Ability::ManageConstituents)
            ->label('Complete')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->link()
            ->size('sm')
            ->action(function (array $arguments, Action $action, CompleteTaskAction $complete): void {
                $task = Interaction::query()->whereKey($arguments['task'] ?? null)->firstOrFail();

                $this->attempt($action, fn () => $complete->handle($task));

                Notification::make()->success()->title('Task completed')->send();
            });
    }

    public function dismissGettingStartedAction(): Action
    {
        return Action::make('dismissGettingStarted')
            ->authorize(Ability::ManageSettings)
            ->label('Dismiss')
            ->link()
            ->size('sm')
            ->color('gray')
            ->action(fn (DismissGettingStartedAction $dismiss) => $dismiss->handle());
    }

    public function logOutreachAction(): Action
    {
        return Action::make('logOutreach')
            ->authorize(Ability::ManageConstituents)
            ->label('Log outreach')
            ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
            ->link()
            ->size('sm')
            ->color('gray')
            ->modalWidth(Width::Large)
            ->modalHeading(fn (array $arguments): string => 'Log outreach to '.$this->constituent($arguments)->display_name)
            ->modalSubmitActionLabel('Save note')
            ->schema([
                ToggleButtons::make('type')
                    ->hiddenLabel()
                    ->options([
                        InteractionType::Call->value => InteractionType::Call->getLabel(),
                        InteractionType::Email->value => InteractionType::Email->getLabel(),
                        InteractionType::Meeting->value => InteractionType::Meeting->getLabel(),
                        InteractionType::Note->value => InteractionType::Note->getLabel(),
                    ])
                    ->default(InteractionType::Call->value)
                    ->inline()
                    ->required(),
                Textarea::make('body')
                    ->label('What happened')
                    ->rows(3)
                    ->maxLength(5000)
                    ->required(),
            ])
            ->action(function (array $data, array $arguments, Action $action, LogInteractionAction $log): void {
                $user = Auth::user();

                $this->attempt($action, fn () => $log->handle(new InteractionData(
                    type: InteractionType::from((string) $data['type']),
                    constituent: $this->constituent($arguments),
                    subject: filled($arguments['subject'] ?? null) ? (string) $arguments['subject'] : null,
                    body: (string) $data['body'],
                    author: $user instanceof User ? $user : null,
                )));

                Notification::make()->success()->title('Outreach logged')->send();
            });
    }

    /**
     * The widgets that enabled extensions add, below the core's figures.
     *
     * @return list<class-string<Widget>>
     */
    protected function getFooterWidgets(): array
    {
        $widgets = [];

        $added = app(ExtensionRegistry::class)->gather(
            ContributesToHome::class,
            fn (ContributesToHome $extension): array => $extension->homeWidgets(),
        );

        foreach ($added as $fromExtension) {
            array_push($widgets, ...$fromExtension);
        }

        return $widgets;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $dashboard = app(HomeDashboardService::class);

        return [
            'kpis' => $dashboard->kpis(),
            'queue' => app(StewardshipQueueService::class)->items(),
            'recentGifts' => $dashboard->recentGifts(),
            'money' => app(MoneyService::class),
            'unacknowledgedUrl' => GiftResource::canAccess()
                ? GiftResource::getUrl('index', ['filters' => ['acknowledgment' => ['value' => 'unacknowledged']]])
                : null,
            'canOpenPeople' => ConstituentResource::canAccess(),
            'canOpenGifts' => GiftResource::canAccess(),
            'gettingStarted' => $this->gettingStarted(),
        ];
    }

    /**
     * The Getting Started list, for an admin of an organization that has
     * just been set up. Null once it is put away or everything is done.
     *
     * @return list<array{label: string, description: string, url: string, done: bool}>|null
     */
    private function gettingStarted(): ?array
    {
        $list = app(GettingStartedService::class);

        if (Gate::denies(Ability::ManageSettings) || ! $list->isOpen()) {
            return null;
        }

        $steps = [
            GettingStartedService::IMPORT => ['Import existing donors', 'Bring constituents and past gifts in from a spreadsheet.', Imports::getUrl()],
            GettingStartedService::BATCH => ['Record your first check batch', 'Key a day\'s checks, then post them together.', GiftBatchResource::getUrl('index')],
            GettingStartedService::GIVING_PAGE => ['Set up a public giving page', 'A page where donors give once or monthly.', GivingPageResource::getUrl()],
            GettingStartedService::GATEWAY => ["Connect {$list->gatewayLabel()}", 'Take gifts online. DonorOS never sees a card number.', Settings::getUrl()],
        ];

        $items = [];

        foreach ($list->steps() as $key => $done) {
            [$label, $description, $url] = $steps[$key];
            $items[] = ['label' => $label, 'description' => $description, 'url' => $url, 'done' => $done];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function constituent(array $arguments): Constituent
    {
        return Constituent::query()->whereKey($arguments['constituent'] ?? null)->firstOrFail();
    }
}
