<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Carbon;

/**
 * Removes expired entries from the database cache.
 *
 * The framework removes an entry only when it is read again after it
 * expires. An entry kept for a visitor who does not come back, such as a
 * rate limit, would otherwise stay for good.
 */
#[Signature('donoros:prune-cache')]
#[Description('Remove expired entries from the database cache')]
final class PruneCacheCommand extends Command
{
    public function handle(CacheManager $cache, Repository $config): int
    {
        $store = $cache->store()->getStore();

        if (! $store instanceof DatabaseStore) {
            $this->components->info('The cache is not kept in the database, so nothing was removed.');

            return self::SUCCESS;
        }

        $table = (string) $config->get('cache.stores.'.$cache->getDefaultDriver().'.table', 'cache');

        $removed = $store->getConnection()
            ->table($table)
            ->where('expiration', '<=', Carbon::now()->getTimestamp())
            ->delete();

        $this->components->info($removed === 1 ? '1 expired entry was removed.' : "{$removed} expired entries were removed.");

        return self::SUCCESS;
    }
}
