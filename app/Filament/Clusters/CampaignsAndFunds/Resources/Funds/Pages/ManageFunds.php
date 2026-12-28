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

final class ManageFunds extends ManageRecords
{
    use ReportsInvariantViolations;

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
     * Revenue by fund id in the base currency, read once for each period.
     *
     * @var array<string, array<int, int>>
     */
    private array $raised = [];

    public function raisedThisYear(Fund $fund): int
    {
        return $this->raised('year', app(OrganizationSettingsService::class)->fiscalYearToDate())[$fund->id] ?? 0;
    }

    public function raisedLifetime(Fund $fund): int
    {
        return $this->raised('lifetime', Period::allTime())[$fund->id] ?? 0;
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
    private function raised(string $key, Period $period): array
    {
        $currency = app(OrganizationSettingsService::class)->currency();

        return $this->raised[$key] ??= app(RevenueService::class)
            ->byFund($period)
            ->filter(fn (FundRevenue $row): bool => $row->currency === $currency)
            ->mapWithKeys(fn (FundRevenue $row): array => [$row->fundId => $row->revenueCents])
            ->all();
    }
}
