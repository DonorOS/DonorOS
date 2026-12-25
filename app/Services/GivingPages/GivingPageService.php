<?php

declare(strict_types=1);

namespace App\Services\GivingPages;

use App\Contracts\Payments\PaymentGateway;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GivingPage;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the public and staff need to know about giving pages: which page
 * answers an address, which funds a donor may choose, whether gifts can be
 * taken, and what each page has raised.
 */
final class GivingPageService
{
    public function __construct(
        private readonly OrganizationSettingsService $settings,
        private readonly PaymentGateway $gateway,
    ) {}

    /**
     * The page at an address, or the default page for none. Archived pages
     * answer nowhere.
     */
    public function find(?string $slug): ?GivingPage
    {
        $pages = GivingPage::query()->active()->with(['fund', 'campaign']);

        return $slug === null
            ? $pages->where('is_default', true)->first()
            : $pages->where('slug', $slug)->first();
    }

    /**
     * Whether a gift can be taken and recorded: the gateway has its key,
     * and its events can be verified when they arrive.
     */
    public function isAcceptingGifts(): bool
    {
        return $this->gateway->mode()->isConfigured() && $this->gateway->canVerifyWebhooks();
    }

    /**
     * The funds a donor may give to on a page: the page's own fund, or the
     * funds offered to the public, or else the organization's default fund.
     *
     * @return Collection<int, Fund>
     */
    public function fundsOffered(GivingPage $page): Collection
    {
        if ($page->fund_id !== null) {
            return Fund::query()->active()->whereKey($page->fund_id)->get();
        }

        $public = Fund::query()->active()->where('is_public', true)->orderBy('name')->get();

        return $public->isNotEmpty()
            ? $public
            : $this->settings->current()->defaultFund()->active()->get();
    }

    /**
     * The fund chosen first for a donor: the organization's default when it
     * is offered, and the first offered otherwise.
     *
     * @param  Collection<int, Fund>  $offered
     */
    public function suggestedFund(Collection $offered): ?Fund
    {
        return $offered->firstWhere('id', $this->settings->current()->default_fund_id) ?? $offered->first();
    }

    /**
     * The page's public address.
     */
    public function url(GivingPage $page): string
    {
        return route('giving.show', ['slug' => $page->slug]);
    }

    /**
     * A link to the page, styled as a button, to paste into a website.
     */
    public function embedSnippet(GivingPage $page): string
    {
        return sprintf(
            '<a href="%s" style="display:inline-block;padding:12px 22px;border-radius:10px;background:#1b4d3e;color:#ffffff;font-family:system-ui,sans-serif;font-weight:600;text-decoration:none;">Give now</a>',
            e($this->url($page)),
        );
    }

    /**
     * What each page has raised, by page id: posted gifts in the base
     * currency, with reversals netted out, and how many gifts stand.
     *
     * @return array<int, array{cents: int, gifts: int}>
     */
    public function raisedByPage(): array
    {
        $raised = [];

        $rows = Gift::query()
            ->posted()
            ->whereNotNull('giving_page_id')
            ->where('currency', $this->settings->currency())
            ->groupBy('giving_page_id')
            ->toBase()
            ->selectRaw('giving_page_id, sum(amount_cents) as cents')
            ->get();

        foreach ($rows as $row) {
            $raised[(int) $row->giving_page_id] = ['cents' => (int) $row->cents, 'gifts' => 0];
        }

        $standing = Gift::query()
            ->standing()
            ->whereNotNull('giving_page_id')
            ->groupBy('giving_page_id')
            ->toBase()
            ->selectRaw('giving_page_id, count(*) as gifts')
            ->get();

        foreach ($standing as $row) {
            $raised[(int) $row->giving_page_id] ??= ['cents' => 0, 'gifts' => 0];
            $raised[(int) $row->giving_page_id]['gifts'] = (int) $row->gifts;
        }

        return $raised;
    }
}
