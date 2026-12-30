<?php

declare(strict_types=1);

namespace App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\Pages;

use App\Actions\Funds\Data\FundData;
use App\Actions\Funds\ManageFundsAction;
use App\Enums\Ability;
use App\Enums\FundRestriction;
use App\Filament\Clusters\CampaignsAndFunds\CampaignsAndFundsCluster;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\FundResource;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Models\Fund;
use App\Services\Giving\Data\FundRevenue;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;
use App\Services\Organization\OrganizationSettingsService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

final class ManageFunds extends ManageRecords
{
    use ReportsInvariantViolations;

    private const string FIGURES_WANTED = 'fund-figures-wanted';

    protected static string $resource = FundResource::class;

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            CampaignsAndFundsCluster::getUrl() => 'Campaigns & Funds',
            '#' => 'Funds',
        ];
    }

    /**
     * What each fund has raised in the base currency, this fiscal year and
     * in all, by fund id, or null until it has been added up. The sums read
     * the whole ledger, so the page opens without them and asks for them
     * once it is shown. They are kept for as long as the page is open.
     *
     * @var array{year: array<int, int>, lifetime: array<int, int>}|null
     */
    #[Locked]
    public ?array $raised = null;

    public function mount(): void
    {
        parent::mount();

        $this->dispatch(self::FIGURES_WANTED)->self();
    }

    #[On(self::FIGURES_WANTED)]
    public function loadFigures(): void
    {
        $this->raised = [
            'year' => $this->raisedIn(app(OrganizationSettingsService::class)->fiscalYearToDate()),
            'lifetime' => $this->raisedIn(Period::allTime()),
        ];
    }

    /**
     * What the fund has raised this fiscal year, or null while that is
     * still being added up.
     */
    public function raisedThisYear(Fund $fund): ?int
    {
        return $this->raised === null ? null : ($this->raised['year'][$fund->id] ?? 0);
    }

    public function raisedLifetime(Fund $fund): ?int
    {
        return $this->raised === null ? null : ($this->raised['lifetime'][$fund->id] ?? 0);
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('New fund')
                ->icon(Heroicon::Plus)
                ->createAnother(false)
                ->using(fn (array $data, CreateAction $action): Fund => $this->save($action, $data)),
        ];
    }

    /**
     * Save what the form holds through the action, for a new fund or for
     * one on file. A rule that refuses it is shown, and the form stays open.
     *
     * The ability is checked here as well as on the buttons, because a
     * browser can call a page's public method without pressing one.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Action $action, array $data, ?Fund $fund = null): Fund
    {
        Gate::authorize(Ability::ManageCampaignsAndFunds);

        $funds = app(ManageFundsAction::class);
        $restriction = $data['restriction'] ?? null;

        $fundData = new FundData(
            name: (string) ($data['name'] ?? ''),
            code: filled($data['code'] ?? null) ? (string) $data['code'] : null,
            glCode: filled($data['gl_code'] ?? null) ? (string) $data['gl_code'] : null,
            restriction: $restriction instanceof FundRestriction ? $restriction : FundRestriction::from((string) ($restriction ?? FundRestriction::Unrestricted->value)),
            description: filled($data['description'] ?? null) ? (string) $data['description'] : null,
            isPublic: (bool) ($data['is_public'] ?? false),
        );

        return $this->attempt($action, fn (): Fund => $fund === null ? $funds->create($fundData) : $funds->update($fund, $fundData));
    }

    /**
     * @return array<int, int>
     */
    private function raisedIn(Period $period): array
    {
        $currency = app(OrganizationSettingsService::class)->currency();

        return app(RevenueService::class)
            ->byFund($period)
            ->filter(fn (FundRevenue $row): bool => $row->currency === $currency)
            ->mapWithKeys(fn (FundRevenue $row): array => [$row->fundId => $row->revenueCents])
            ->all();
    }
}
