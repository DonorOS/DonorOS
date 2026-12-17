<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents;

use App\Filament\Pages\DataHealth;
use App\Filament\Resources\Constituents\Pages\ListConstituents;
use App\Filament\Resources\Constituents\Pages\ViewConstituent;
use App\Filament\Resources\Constituents\Tables\ConstituentsTable;
use App\Models\Constituent;
use App\Services\Giving\Data\Period;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Search\WorkspaceSearchService;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * People, organizations, and the households people belong to.
 *
 * Records are created and edited in modals that call the constituent
 * actions, so the resource has a list and a profile and no form pages.
 */
final class ConstituentResource extends Resource
{
    protected static ?string $model = Constituent::class;

    protected static ?string $slug = 'people';

    protected static ?string $navigationLabel = 'People & Households';

    protected static ?string $modelLabel = 'constituent';

    protected static ?string $pluralModelLabel = 'People & Households';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 2;

    protected static ?int $globalSearchSort = 1;

    protected static ?string $recordTitleAttribute = 'display_name';

    public static function table(Table $table): Table
    {
        return ConstituentsTable::configure($table);
    }

    /**
     * @return Builder<Constituent>
     */
    public static function getEloquentQuery(): Builder
    {
        return Constituent::query()
            ->withGiving('lifetime_cents', Period::allTime(), app(OrganizationSettingsService::class)->currency())
            ->withLastGiftOn()
            ->with([
                'primaryEmail',
                'household' => fn ($household) => $household->withCount('members'),
            ]);
    }

    /**
     * Stay highlighted in the sidebar while the checks of the records on
     * file are open: they are reached from here, and are not a destination
     * of their own.
     *
     * @return list<string>
     */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteBaseName().'.*', DataHealth::getRouteName().'*'];
    }

    /**
     * The address of a profile, for someone who may open it.
     */
    public static function profileUrl(Constituent|int $constituent): ?string
    {
        return self::canAccess() ? self::getUrl('view', ['record' => $constituent]) : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListConstituents::route('/'),
            'view' => ViewConstituent::route('/{record}'),
        ];
    }

    /**
     * @return list<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['display_name', 'sort_name', 'emailAddresses.email'];
    }

    /**
     * Each word must name the constituent by name or email address, found
     * through an index for each: see WorkspaceSearchService.
     *
     * @param  Builder<Constituent>  $query
     */
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        app(WorkspaceSearchService::class)->constituents($query, $search);
    }

    /**
     * @return Builder<Constituent>
     */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return Constituent::query()->with('primaryEmail')->orderBy('sort_name');
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Constituent) {
            return [];
        }

        return array_filter([
            'Type' => $record->type->getLabel(),
            'Email' => $record->primaryEmail?->email,
            'Status' => $record->isArchived() ? 'Archived' : null,
        ]);
    }
}
