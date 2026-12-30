<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Constituents\BuildMatchKeysAction;
use App\Actions\Interactions\Data\InteractionData;
use App\Actions\Interactions\LogInteractionAction;
use App\Actions\Organization\DismissGettingStartedAction;
use App\Enums\Ability;
use App\Enums\DuotoneIcon;
use App\Enums\InteractionType;
use App\Filament\Clusters\CampaignsAndFunds\Resources\GivingPages\GivingPageResource;
use App\Filament\Concerns\CompletesTasks;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Extensions\ExtensionParts;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\GiftBatches\GiftBatchResource;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\Constituent;
use App\Models\User;
use App\Services\Dashboard\HomeDashboardService;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * The Home page: how the year is going, who needs attention today, and what
 * came in most recently.
 */
final class Home extends Page
{
    use CompletesTasks;
    use ReportsInvariantViolations;

    protected static ?string $title = 'Home';

    protected static string|BackedEnum|null $navigationIcon = DuotoneIcon::House;

    protected static ?int $navigationSort = 1;

    /**
     * The rows of the stewardship queue drawn at a time. A long queue is
     * drawn a page at a time, so that Home does not wait for the rows below
     * the first.
     */
    public const int QUEUE_PAGE = 25;

    protected string $view = 'filament.app.home';

    /**
     * How many of the queue's rows are drawn.
     */
    #[Locked]
    public int $queueShown = self::QUEUE_PAGE;

    /**
     * Whether a task left the stewardship queue or came back to it during
     * this request.
     */
    private bool $queueChanged = false;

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

    public function mount(BuildMatchKeysAction $build): void
    {
        // An installation that had constituents before match keys were kept compares them once, on the queue.
        if (DataHealth::canAccess()) {
            $build->start();
        }
    }

    public function showMoreOfQueue(): void
    {
        $this->queueShown += self::QUEUE_PAGE;
    }

    /**
     * Show a gift recorded from Quick Gift without a reload.
     */
    #[On('gift-recorded')]
    public function refreshDashboard(): void {}

    /**
     * The queue's rows fade in and out, and the rest move into place, only
     * when a task is completed or reopened. Every other update of the page,
     * such as opening a modal, is shown at once.
     */
    public function rendering(): void
    {
        if (! $this->queueChanged) {
            $this->skipTransition();
        }
    }

    protected function taskChanged(): void
    {
        $this->queueChanged = true;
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
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $dashboard = app(HomeDashboardService::class);
        $queue = app(StewardshipQueueService::class)->items();

        return [
            'kpis' => $dashboard->kpis(),
            'queue' => $queue->take($this->queueShown),
            'queueCount' => $queue->count(),
            'queueMore' => min(self::QUEUE_PAGE, max(0, $queue->count() - $this->queueShown)),
            'recentGifts' => $dashboard->recentGifts(),
            'money' => app(MoneyService::class),
            'extensionWidgets' => app(ExtensionParts::class)->homeWidgets(),
            'unacknowledgedUrl' => GiftResource::canAccess()
                ? GiftResource::getUrl('index', ['filters' => ['acknowledgment' => ['value' => 'unacknowledged']]])
                : null,
            'canOpenPeople' => ConstituentResource::canAccess(),
            'canOpenGifts' => GiftResource::canAccess(),
            'gettingStarted' => $this->gettingStarted(),
            'canSeeCues' => ViewsAndReports::canAccess(),
            'canSeeDataHealth' => DataHealth::canAccess(),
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
