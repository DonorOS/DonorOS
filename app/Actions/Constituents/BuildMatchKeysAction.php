<?php

declare(strict_types=1);

namespace App\Actions\Constituents;

use App\Jobs\BuildMatchKeys;
use App\Models\Constituent;
use App\Models\OrganizationSetting;
use App\Services\Constituents\MatchKeyService;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Builds the match keys of the constituents an installation already had
 * when it began to keep them (RFC 001, section 1).
 *
 * This is long work, done once and in slices: each call takes the next
 * constituents, and saves where the work stands. A constituent's keys are
 * written in a transaction of their own with the record locked, so a slice
 * never holds more than one constituent and a change made meanwhile is not
 * lost. Doing a slice again changes nothing.
 */
final class BuildMatchKeysAction
{
    /**
     * How many constituents one job takes.
     */
    public const int SLICE = 250;

    public function __construct(
        private readonly MatchKeyService $keys,
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * Queue the work unless it is done. Asking again while it is under way
     * adds nothing: the job is unique while it waits.
     */
    public function start(): void
    {
        if (! $this->keys->isBuilt()) {
            BuildMatchKeys::dispatch();
        }
    }

    /**
     * Build the keys of the next constituents, and answer whether every
     * constituent now has them.
     */
    public function handle(int $limit = self::SLICE): bool
    {
        $this->settings->forget();
        $settings = $this->settings->current();

        if ($settings->match_keys_built_at !== null) {
            return true;
        }

        $ids = Constituent::query()
            ->where('id', '>', (int) $settings->match_keys_cursor)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id): void {
                $constituent = Constituent::query()->whereKey($id)->lockForUpdate()->first();

                if ($constituent !== null) {
                    $this->keys->refresh($constituent);
                }
            });
        }

        $finished = $ids->count() < $limit;

        $this->save($finished ? ['match_keys_built_at' => now(), 'match_keys_cursor' => null] : ['match_keys_cursor' => $ids->last()]);

        return $finished;
    }

    /**
     * Record that there is nothing to build, as for an organization that
     * is only now being set up.
     */
    public function markBuilt(): void
    {
        $this->save(['match_keys_built_at' => now(), 'match_keys_cursor' => null]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function save(array $state): void
    {
        DB::transaction(function () use ($state): void {
            $settings = OrganizationSetting::query()->lockForUpdate()->findOrNew(OrganizationSetting::SINGLETON_ID);

            if ($settings->match_keys_built_at !== null) {
                return;
            }

            // Settings that nobody has saved yet are the defaults the application reads without them.
            $settings->forceFill([
                'id' => OrganizationSetting::SINGLETON_ID,
                'name' => $settings->name ?? (string) config('app.name'),
                ...$state,
            ])->save();
        });

        $this->settings->forget();
    }
}
