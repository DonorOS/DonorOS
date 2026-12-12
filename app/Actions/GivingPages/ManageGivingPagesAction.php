<?php

declare(strict_types=1);

namespace App\Actions\GivingPages;

use App\Actions\GivingPages\Data\GivingPageData;
use App\Exceptions\InvariantViolationException;
use App\Models\GivingPage;
use Illuminate\Support\Facades\DB;

/**
 * Creates and changes giving pages.
 *
 * A page's address is its slug, which no other page shares. One page at
 * most is the default, the one that answers at /give, and it is always a
 * published page.
 */
final class ManageGivingPagesAction
{
    /**
     * The smallest and largest gift a page offers or accepts, in cents.
     */
    public const int MIN_AMOUNT_CENTS = 100;

    public const int MAX_AMOUNT_CENTS = 99_999_999;

    private const int MAX_PRESETS = 6;

    /**
     * @throws InvariantViolationException
     */
    public function create(GivingPageData $data): GivingPage
    {
        return DB::transaction(fn (): GivingPage => $this->save(new GivingPage, $data));
    }

    /**
     * @throws InvariantViolationException
     */
    public function update(GivingPage $page, GivingPageData $data): GivingPage
    {
        return DB::transaction(function () use ($page, $data): GivingPage {
            $page = GivingPage::query()->whereKey($page->getKey())->lockForUpdate()->firstOrFail();

            if ($page->isArchived()) {
                throw new InvariantViolationException('This giving page is archived. Restore it before changing it.');
            }

            return $this->save($page, $data);
        });
    }

    /**
     * @throws InvariantViolationException
     */
    private function save(GivingPage $page, GivingPageData $data): GivingPage
    {
        $title = trim((string) preg_replace('/\s+/', ' ', $data->title));
        $slug = mb_strtolower(trim($data->slug));
        $intro = trim((string) $data->intro);

        if ($title === '') {
            throw new InvariantViolationException('Give the page a title.');
        }

        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) !== 1 || mb_strlen($slug) > 80) {
            throw new InvariantViolationException('The address may use lower-case letters, digits, and hyphens, such as spring-appeal.');
        }

        if (GivingPage::query()->where('slug', $slug)->whereKeyNot($page->getKey())->exists()) {
            throw new InvariantViolationException("Another giving page already uses the address {$slug}.");
        }

        if ($data->fund?->isArchived() === true) {
            throw new InvariantViolationException("{$data->fund->name} is archived. Choose a fund that is in use.");
        }

        if ($data->campaign?->isArchived() === true) {
            throw new InvariantViolationException("{$data->campaign->name} is archived. Choose a campaign that is in use.");
        }

        if ($data->isDefault && ! $data->isPublished) {
            throw new InvariantViolationException('Publish the page before making it the default.');
        }

        if ($data->isDefault) {
            GivingPage::query()->where('is_default', true)->whereKeyNot($page->getKey())->lockForUpdate()->get()
                ->each(fn (GivingPage $other) => $other->forceFill(['is_default' => false])->save());
        }

        $page->fill([
            'title' => $title,
            'slug' => $slug,
            'intro' => $intro === '' ? null : $intro,
            'fund_id' => $data->fund?->id,
            'campaign_id' => $data->campaign?->id,
            'preset_amounts' => $this->presets($data->presetAmounts),
            'allow_recurring' => $data->allowRecurring,
            'allow_fee_coverage' => $data->allowFeeCoverage,
            'is_published' => $data->isPublished,
            'is_default' => $data->isDefault,
        ])->save();

        return $page;
    }

    /**
     * The amounts in order, each once.
     *
     * @param  array<array-key, mixed>  $amounts
     * @return list<int>
     *
     * @throws InvariantViolationException
     */
    private function presets(array $amounts): array
    {
        $presets = [];

        foreach ($amounts as $amount) {
            if (! is_int($amount) || $amount < self::MIN_AMOUNT_CENTS || $amount > self::MAX_AMOUNT_CENTS) {
                throw new InvariantViolationException('Each suggested amount must be between $1 and $999,999.99.');
            }

            $presets[$amount] = $amount;
        }

        if ($presets === [] || count($presets) > self::MAX_PRESETS) {
            throw new InvariantViolationException('Suggest between one and six amounts.');
        }

        sort($presets);

        return $presets;
    }
}
