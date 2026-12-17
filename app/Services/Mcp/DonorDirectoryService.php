<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\GiftStatus;
use App\Enums\InteractionType;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\GiftDesignation;
use App\Models\Interaction;
use App\Services\Giving\Data\Period;
use App\Services\Mcp\Data\Page;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Search\LiteralSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Finds constituents and reads what an AI connection is told about one
 * (RFC 003, section 2). Giving is hard credit in the organization's
 * currency, as everywhere in DonorOS.
 */
final class DonorDirectoryService
{
    /**
     * What a search can ask for a constituent to be missing.
     */
    public const array MISSING = ['email', 'phone', 'mailing_address'];

    public function __construct(
        private readonly OrganizationSettingsService $organization,
        private readonly LiteralSearchService $literal,
    ) {}

    /**
     * Constituents that match every word of `$query` in their name, an email
     * address, or their household's name, and every other condition given.
     * Each carries `lifetime_cents` and `last_gift_on`.
     *
     * @param  string|null  $missing  One of `MISSING`.
     * @return Page<Constituent>
     */
    public function search(?string $query, ?string $missing, ?int $minLifetimeCents, bool $includeArchived, int $page): Page
    {
        $currency = $this->organization->currency();

        $constituents = Constituent::query()
            ->when(! $includeArchived, fn (Builder $query) => $query->active())
            ->withGiving('lifetime_cents', Period::allTime(), $currency)
            ->withLastGiftOn();

        foreach (preg_split('/\s+/', trim((string) $query), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $constituents->where(function (Builder $match) use ($word): void {
                $this->literal->whereContains($match, 'constituents.display_name', $word);
                $this->literal->whereContains($match, 'constituents.sort_name', $word, 'or');
                $match->orWhereHas('emailAddresses', fn (Builder $emails) => $this->literal->whereContains($emails, 'email', $word));
                $match->orWhereHas('household', fn (Builder $household) => $this->literal->whereContains($household, 'name', $word));
            });
        }

        match ($missing) {
            'email' => $constituents->whereDoesntHave('emailAddresses'),
            'phone' => $constituents->whereDoesntHave('phoneNumbers'),
            'mailing_address' => $constituents
                ->whereDoesntHave('addresses')
                ->where(fn (Builder $query) => $query
                    ->whereNull('constituents.household_id')
                    ->orWhereNotIn('constituents.household_id', Address::query()->whereNotNull('household_id')->select('household_id'))),
            default => null,
        };

        if ($minLifetimeCents !== null) {
            $constituents->whereGave(Period::allTime(), $currency, max(1, $minLifetimeCents));
        }

        $total = (clone $constituents)->count();

        $items = $constituents
            ->with(['household', 'primaryEmail', 'primaryPhone'])
            ->when(
                $minLifetimeCents !== null,
                fn (Builder $query) => $query->orderByDesc('lifetime_cents'),
            )
            ->orderBy('constituents.sort_name')
            ->orderBy('constituents.id')
            ->offset(Page::offset($page))
            ->limit(Page::PER_PAGE)
            ->get();

        return new Page($items->toBase(), $total, max(1, $page));
    }

    /**
     * Where mail to the constituent goes: their own primary address, or
     * their household's.
     */
    public function mailingAddress(Constituent $constituent): ?Address
    {
        return $constituent->addresses()->orderByDesc('is_primary')->orderBy('id')->first()
            ?? $constituent->household?->addresses()->orderByDesc('is_primary')->orderBy('id')->first();
    }

    /**
     * The funds the constituent's posted gifts were designated to, largest
     * first, net of reversals, in the organization's currency.
     *
     * @return Collection<int, array{fund_id: int, fund_name: string, cents: int}>
     */
    public function fundAffinity(Constituent $constituent, int $limit = 5): Collection
    {
        return GiftDesignation::query()
            ->join('gifts', 'gifts.id', '=', 'gift_designations.gift_id')
            ->join('funds', 'funds.id', '=', 'gift_designations.fund_id')
            ->where('gifts.donor_id', $constituent->id)
            ->where('gifts.status', GiftStatus::Posted)
            ->where('gifts.currency', $this->organization->currency())
            ->toBase()
            ->selectRaw('funds.id as fund_id, funds.name as fund_name, sum(gift_designations.amount_cents) as cents')
            ->groupBy('funds.id', 'funds.name')
            ->havingRaw('sum(gift_designations.amount_cents) > 0')
            ->orderByDesc('cents')
            ->orderBy('funds.name')
            ->limit($limit)
            ->get()
            ->map(fn (stdClass $row): array => [
                'fund_id' => (int) $row->fund_id,
                'fund_name' => (string) $row->fund_name,
                'cents' => (int) $row->cents,
            ]);
    }

    /**
     * The constituent's latest posted gifts and reversals, newest first.
     *
     * @return Collection<int, Gift>
     */
    public function recentGifts(Constituent $constituent, int $limit = 10): Collection
    {
        return Gift::query()
            ->posted()
            ->where('donor_id', $constituent->id)
            ->with(['designations.fund', 'designations.campaign'])
            ->orderByDesc('gift_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->toBase();
    }

    /**
     * Calls, emails, meetings, notes, and tasks about the constituent, the
     * latest first. A task without a date sorts by when it is due.
     *
     * @return Page<Interaction>
     */
    public function notes(Constituent $constituent, ?InteractionType $type, int $page): Page
    {
        $notes = Interaction::query()
            ->where('constituent_id', $constituent->id)
            ->when($type !== null, fn (Builder $query) => $query->where('type', $type));

        $total = (clone $notes)->count();

        $items = $notes
            ->with('author')
            ->orderByRaw('coalesce(occurred_at, due_on, created_at) desc')
            ->orderByDesc('id')
            ->offset(Page::offset($page))
            ->limit(Page::PER_PAGE)
            ->get();

        return new Page($items->toBase(), $total, max(1, $page));
    }
}
