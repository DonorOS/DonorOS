<?php

declare(strict_types=1);

namespace App\Actions\Campaigns;

use App\Actions\Campaigns\Data\CampaignData;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Creates and changes campaigns, for the workspace and for an import
 * alike.
 *
 * An appeal is a campaign that is part of another. A campaign is never
 * part of itself, directly or through the campaigns between. No two share
 * a code, whatever the case of its letters.
 */
final class ManageCampaignsAction
{
    public const int NAME_LIMIT = 255;

    public const int CODE_LIMIT = 32;

    public function __construct(
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function create(CampaignData $data): Campaign
    {
        return $this->saving(fn (): Campaign => $this->save(new Campaign, $data));
    }

    /**
     * @throws InvariantViolationException
     */
    public function update(Campaign $campaign, CampaignData $data): Campaign
    {
        return $this->saving(fn (): Campaign => $this->save(
            Campaign::query()->whereKey($campaign->getKey())->lockForUpdate()->firstOrFail(),
            $data,
        ));
    }

    /**
     * @throws InvariantViolationException
     */
    private function save(Campaign $campaign, CampaignData $data): Campaign
    {
        $name = trim((string) preg_replace('/\s+/', ' ', $data->name));
        $code = $this->optional($data->code);
        $startsOn = $this->date($data->startsOn, 'start');
        $endsOn = $this->date($data->endsOn, 'end');

        if ($name === '') {
            throw new InvariantViolationException('Give the campaign a name.');
        }

        if (mb_strlen($name) > self::NAME_LIMIT) {
            throw new InvariantViolationException('A campaign\'s name can be at most '.self::NAME_LIMIT.' characters.');
        }

        if ($code !== null && mb_strlen($code) > self::CODE_LIMIT) {
            throw new InvariantViolationException('A campaign\'s code can be at most '.self::CODE_LIMIT.' characters.');
        }

        if ($code !== null && $this->codeIsTaken($campaign, $code)) {
            throw new InvariantViolationException("Another campaign already has the code {$code}.");
        }

        if ($startsOn !== null && $endsOn !== null && $endsOn < $startsOn) {
            throw new InvariantViolationException('A campaign cannot end before it starts.');
        }

        if ($data->goalCents !== null && $data->goalCents <= 0) {
            throw new InvariantViolationException('A goal is more than zero. Leave it blank for a campaign with no goal.');
        }

        $this->refuseCycle($campaign, $data->parent);

        $campaign->fill([
            'parent_id' => $data->parent?->id,
            'name' => $name,
            'code' => $code,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'goal_cents' => $data->goalCents,
            'description' => $this->optional($data->description),
            'currency' => $data->currency ?? ($campaign->exists ? $campaign->currency : $this->settings->currency()),
        ])->save();

        return $campaign;
    }

    /**
     * A campaign that is part of one beneath it would be part of itself.
     *
     * @throws InvariantViolationException
     */
    private function refuseCycle(Campaign $campaign, ?Campaign $parent): void
    {
        if ($parent === null || ! $campaign->exists) {
            return;
        }

        $seen = [];

        for ($above = $parent; $above !== null; $above = $above->parent()->first()) {
            if ($above->is($campaign)) {
                throw new InvariantViolationException($parent->is($campaign)
                    ? 'A campaign cannot be part of itself.'
                    : "{$parent->name} is part of {$campaign->name}, so {$campaign->name} cannot be part of it.");
            }

            // A cycle already on file among the campaigns above is not this campaign's to walk forever.
            if (isset($seen[$above->id])) {
                return;
            }

            $seen[$above->id] = true;
        }
    }

    private function codeIsTaken(Campaign $campaign, string $code): bool
    {
        return Campaign::query()
            ->whereRaw('lower(code) = ?', [mb_strtolower($code)])
            ->when($campaign->exists, fn (Builder $query) => $query->whereKeyNot($campaign->getKey()))
            ->exists();
    }

    /**
     * @throws InvariantViolationException
     */
    private function date(DateTimeInterface|string|null $value, string $which): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (Throwable) {
            throw new InvariantViolationException("The {$which} date is not a date DonorOS can read.");
        }
    }

    private function optional(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  Closure(): Campaign  $work
     *
     * @throws InvariantViolationException
     */
    private function saving(Closure $work): Campaign
    {
        try {
            return DB::transaction($work);
        } catch (UniqueConstraintViolationException) {
            throw new InvariantViolationException('Another campaign already has that code.');
        }
    }
}
