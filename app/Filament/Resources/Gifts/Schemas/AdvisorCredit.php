<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gifts\Schemas;

use App\Enums\AffiliationRole;
use App\Enums\SoftCreditType;
use App\Models\Affiliation;
use App\Models\Constituent;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A word on the gift form when the donor is the sponsor of a donor-advised
 * fund: who advises a fund there, and a button that credits each. Nothing
 * is credited until it is pressed, and the credit it adds is one like any
 * other, to be changed or removed.
 */
final class AdvisorCredit
{
    /**
     * The most advisors to offer by name. A sponsor may have hundreds.
     */
    public const int OFFERED = 3;

    public static function make(): Group
    {
        return Group::make([
            TextEntry::make('advisors')
                ->hiddenLabel()
                ->state(fn (Get $get): string => self::words($get)),
            Actions::make(fn (Get $get): array => self::count($get) > self::OFFERED
                ? []
                : self::advisors($get)->map(fn (Constituent $advisor): Action => self::creditAction($advisor))->all())
                ->key('advisorCredit'),
        ])->visible(fn (Get $get): bool => self::count($get) > 0);
    }

    private static function creditAction(Constituent $advisor): Action
    {
        return Action::make("creditAdvisor{$advisor->id}")
            ->label("Credit {$advisor->display_name}")
            ->link()
            ->action(function (Get $get, Set $set) use ($advisor): void {
                $set('soft_credits', [
                    ...self::credits($get),
                    ['constituent_id' => $advisor->id, 'type' => SoftCreditType::DafAdvisor, 'amount' => null],
                ]);
                $set('has_soft_credits', true);
            });
    }

    private static function words(Get $get): string
    {
        $sponsor = (string) Constituent::query()->whereKey($get('donor_id'))->value('display_name');
        $count = self::count($get);

        return match (true) {
            $count > self::OFFERED => number_format($count)." people advise a fund at {$sponsor}. To recognize the one who recommended this gift, add them under Soft credits.",
            $count > 1 => "These people advise a fund at {$sponsor}. Did one of them recommend this gift?",
            default => self::advisors($get)->first()?->display_name." advises a fund at {$sponsor}. Did they recommend this gift?",
        };
    }

    /**
     * @return Collection<int, Constituent>
     */
    private static function advisors(Get $get): Collection
    {
        return self::query($get)->orderBy('sort_name')->orderBy('id')->limit(self::OFFERED)->get()->toBase();
    }

    /**
     * How many there are to offer: none once the form credits an advisor.
     */
    private static function count(Get $get): int
    {
        return is_numeric($get('donor_id')) && ! self::creditsAnAdvisor($get) ? self::query($get)->count() : 0;
    }

    private static function creditsAnAdvisor(Get $get): bool
    {
        return array_any(self::credits($get), fn (array $credit): bool => in_array($credit['type'] ?? null, [SoftCreditType::DafAdvisor, SoftCreditType::DafAdvisor->value], true));
    }

    /**
     * Those who advise a fund at the donor now and have no credit on the form.
     *
     * @return Builder<Constituent>
     */
    private static function query(Get $get): Builder
    {
        return Constituent::query()
            ->active()
            ->where('is_deceased', false)
            ->whereIn('id', Affiliation::query()
                ->current()
                ->select('constituent_id')
                ->where('organization_id', $get('donor_id'))
                ->where('role', AffiliationRole::DafAdvisor))
            ->whereKeyNot(array_column(self::credits($get), 'constituent_id'));
    }

    /**
     * The soft credits the form holds that name someone.
     *
     * @return list<array<string, mixed>>
     */
    private static function credits(Get $get): array
    {
        $credits = $get('has_soft_credits') ? $get('soft_credits') : [];

        return array_values(array_filter(is_array($credits) ? $credits : [], fn (mixed $credit): bool => is_array($credit) && filled($credit['constituent_id'] ?? null)));
    }
}
