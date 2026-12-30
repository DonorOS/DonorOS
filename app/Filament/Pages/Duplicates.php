<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Constituents\BuildMatchKeysAction;
use App\Actions\Constituents\DismissDuplicateAction;
use App\Actions\Constituents\MergeConstituentsAction;
use App\Enums\Ability;
use App\Enums\DuplicateConfidence;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Models\Constituent;
use App\Models\DuplicateDismissal;
use App\Models\User;
use App\Services\Constituents\DuplicateConstituentService;
use App\Services\Constituents\MatchKeyService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Url;

/**
 * Records that may be one person or organization entered twice, two at a
 * time and side by side. A person merges a pair or sets it aside as two
 * different records. Nothing here merges on its own.
 *
 * Anyone who sees constituents sees the pairs. Merging and setting aside
 * change records, and need the ability to manage them.
 */
final class Duplicates extends Page
{
    use ReportsInvariantViolations;
    use RequiresAbility;

    /**
     * The tab that lists the pairs set aside as different.
     */
    public const string SET_ASIDE = 'set-aside';

    protected static ?string $title = 'Duplicates';

    protected static ?string $slug = 'data-health/duplicates';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.app.data-health.duplicates';

    #[Url]
    public string $tab = DuplicateConfidence::Likely->value;

    #[Url(as: 'page')]
    public int $pageNumber = 1;

    protected static function ability(): Ability
    {
        return Ability::ViewConstituents;
    }

    public function mount(BuildMatchKeysAction $build): void
    {
        if (! in_array($this->tab, $this->tabKeys(), true)) {
            $this->tab = DuplicateConfidence::Likely->value;
        }

        // An installation that had constituents before keys were kept compares them once, on the queue.
        $build->start();
    }

    public function getSubheading(): string
    {
        return 'Records that may be the same person or organization. Merge the ones that are, and set aside the ones that are not.';
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            ConstituentResource::getUrl() => 'People & Households',
            DataHealth::getUrl() => 'Data Health',
            '#' => 'Duplicates',
        ];
    }

    public function showTab(string $tab): void
    {
        $this->tab = in_array($tab, $this->tabKeys(), true) ? $tab : DuplicateConfidence::Likely->value;
        $this->pageNumber = 1;
    }

    public function showPage(int $page): void
    {
        $this->pageNumber = max(1, $page);
    }

    public function mergeAction(): Action
    {
        return Action::make('merge')
            ->authorize(Ability::ManageConstituents)
            ->label('Merge')
            ->size('sm')
            ->modalWidth(Width::Large)
            ->modalHeading('Merge these two records')
            ->modalDescription('Contact details, notes, pledges, and soft credits move to the record you keep. The other record\'s posted gifts are reversed and recorded again for that donor, so totals do not change. This cannot be undone.')
            ->modalSubmitActionLabel('Merge')
            ->schema(fn (array $arguments): array => [
                Radio::make('keep')
                    ->label('Record to keep')
                    ->options($this->pairOf($arguments)->mapWithKeys(fn (Constituent $constituent): array => [
                        $constituent->id => "{$constituent->display_name} (record {$constituent->id})",
                    ])->all())
                    ->required(),
            ])
            ->action(function (array $arguments, array $data, Action $action, MergeConstituentsAction $merge): void {
                $pair = $this->pairOf($arguments);
                $kept = $pair->firstWhere('id', (int) $data['keep']);
                $duplicate = $pair->firstWhere('id', '!=', (int) $data['keep']);

                if ($kept === null || $duplicate === null) {
                    return;
                }

                $this->attempt($action, fn () => $merge->handle($kept, $duplicate, $this->user()));

                Notification::make()->success()->title('Records merged')->body(e("Everything is now with {$kept->display_name}."))->send();
            });
    }

    public function dismissAction(): Action
    {
        return Action::make('dismiss')
            ->authorize(Ability::ManageConstituents)
            ->label('Not a duplicate')
            ->color('gray')
            ->size('sm')
            ->action(function (array $arguments, Action $action, DismissDuplicateAction $dismiss): void {
                $pair = $this->pairOf($arguments);

                if ($pair->count() !== 2) {
                    return;
                }

                $this->attempt($action, fn () => $dismiss->handle($pair[0], $pair[1], $this->user()));

                Notification::make()->success()->title('Set aside')->body('The two stay as they are, and will not be offered as a pair again.')->send();
            });
    }

    public function reviewAgainAction(): Action
    {
        return Action::make('reviewAgain')
            ->authorize(Ability::ManageConstituents)
            ->label('Review again')
            ->color('gray')
            ->size('sm')
            ->action(function (array $arguments, DismissDuplicateAction $dismiss): void {
                $dismissal = DuplicateDismissal::query()->find((int) ($arguments['dismissal'] ?? 0));

                if ($dismissal !== null) {
                    $dismiss->undo($dismissal);
                }
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $duplicates = app(DuplicateConstituentService::class);
        $confidence = DuplicateConfidence::tryFrom($this->tab);

        // A merge or a dismissal can empty the last page: the service then gives the page that is now last.
        if ($confidence !== null) {
            $review = $duplicates->review($confidence, $this->pageNumber);
            $shown = $review->pairs;
            $counts = $review->counts;
        } else {
            $shown = $duplicates->dismissed($this->pageNumber);
            $counts = $duplicates->counts();

            if ($shown->isEmpty() && $shown->total() > 0 && $this->pageNumber > $shown->lastPage()) {
                $shown = $duplicates->dismissed($shown->lastPage());
            }
        }

        $this->pageNumber = $shown->currentPage();

        return [
            'tabs' => [
                DuplicateConfidence::Likely->value => ['label' => 'Likely', 'count' => $counts[DuplicateConfidence::Likely->value]],
                DuplicateConfidence::Possible->value => ['label' => 'Possible', 'count' => $counts[DuplicateConfidence::Possible->value]],
                self::SET_ASIDE => ['label' => 'Set aside', 'count' => $duplicates->dismissedCount()],
            ],
            'confidence' => $confidence,
            'shown' => $shown,
            'isBuilt' => app(MatchKeyService::class)->isBuilt(),
            'canManage' => self::userAllows(Ability::ManageConstituents),
            'currency' => app(OrganizationSettingsService::class)->currency(),
            'money' => app(MoneyService::class),
        ];
    }

    /**
     * The two records an action was asked about, the lower id first. What
     * the browser sends is read again from the database, and a record that
     * is gone or archived is not acted on.
     *
     * @param  array<string, mixed>  $arguments
     * @return Collection<int, Constituent>
     */
    private function pairOf(array $arguments): Collection
    {
        $ids = array_unique([(int) ($arguments['first'] ?? 0), (int) ($arguments['second'] ?? 0)]);

        $pair = Constituent::query()->active()->whereKey($ids)->orderBy('id')->get();

        return $pair->count() === 2 ? $pair : $pair->take(0);
    }

    /**
     * @return list<string>
     */
    private function tabKeys(): array
    {
        return [DuplicateConfidence::Likely->value, DuplicateConfidence::Possible->value, self::SET_ASIDE];
    }

    private function user(): User
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            throw new AuthorizationException;
        }

        return $user;
    }
}
