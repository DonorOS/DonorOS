<?php

declare(strict_types=1);

namespace App\Actions\Mcp;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;

/**
 * Removes what AI connections no longer use (RFC 003, section 5).
 *
 * A token or code is removed a week after it expired or was revoked, and a
 * refresh token as soon as it is revoked. An access token is kept while its
 * refresh token can still be used, so that revoking a person's connections
 * always finds it. A client
 * that registered itself is removed, with everything of its own, once it
 * has nothing that can still be used and has been given no token for 90
 * days. The personal access client is never removed.
 */
final class PruneMcpConnectionsAction
{
    /**
     * How long an expired or revoked token is kept.
     */
    public const int GRACE_DAYS = 7;

    /**
     * How long a client may go unused before it is removed.
     */
    public const int IDLE_CLIENT_DAYS = 90;

    /**
     * @return array{clients: int, tokens: int}
     */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $lapsed = $now->subDays(self::GRACE_DAYS);

        return DB::transaction(function () use ($now, $lapsed): array {
            $clients = $this->pruneIdleClients($now);

            // A revoked refresh token can never be used again, and one that
            // is missing counts as revoked, so it is removed at once.
            $refreshTokens = Passport::refreshToken()->newQuery()
                ->where(fn (Builder $query) => $query->where('revoked', true)->orWhere('expires_at', '<', $lapsed))
                ->delete();

            $codes = Passport::authCode()->newQuery()
                ->where('expires_at', '<', $lapsed)
                ->delete();

            $tokens = Passport::token()->newQuery()
                ->where(fn (Builder $query) => $query
                    ->where('expires_at', '<', $lapsed)
                    ->orWhere(fn (Builder $query) => $query->where('revoked', true)->where('updated_at', '<', $lapsed)))
                ->whereNotIn('id', Passport::refreshToken()->newQuery()
                    ->select('access_token_id')
                    ->where('revoked', false)
                    ->where('expires_at', '>', $now))
                ->delete();

            return ['clients' => $clients, 'tokens' => (int) $tokens + (int) $refreshTokens + (int) $codes];
        });
    }

    /**
     * Remove each client that registered itself and has gone unused.
     */
    private function pruneIdleClients(CarbonImmutable $now): int
    {
        $idleSince = $now->subDays(self::IDLE_CLIENT_DAYS);
        $removed = 0;

        $candidates = Passport::client()->newQuery()
            ->whereNull('owner_id')
            ->where('created_at', '<', $idleSince)
            ->whereDoesntHave('tokens', fn (Builder $query) => $query->where('created_at', '>=', $idleSince)
                ->orWhere(fn (Builder $query) => $query->where('revoked', false)->where('expires_at', '>', $now)))
            ->whereNotIn('id', Passport::authCode()->newQuery()->select('client_id')->where('revoked', false)->where('expires_at', '>', $now))
            ->get();

        foreach ($candidates as $client) {
            if ($client->hasGrantType('personal_access') || $this->hasLiveRefreshToken($client, $now)) {
                continue;
            }

            $tokenIds = Passport::token()->newQuery()->where('client_id', $client->getKey())->pluck('id');

            Passport::refreshToken()->newQuery()->whereIn('access_token_id', $tokenIds)->delete();
            Passport::token()->newQuery()->whereIn('id', $tokenIds)->delete();
            Passport::authCode()->newQuery()->where('client_id', $client->getKey())->delete();
            $client->delete();

            $removed++;
        }

        return $removed;
    }

    private function hasLiveRefreshToken(Client $client, CarbonImmutable $now): bool
    {
        return Passport::refreshToken()->newQuery()
            ->where('revoked', false)
            ->where('expires_at', '>', $now)
            ->whereIn('access_token_id', Passport::token()->newQuery()->select('id')->where('client_id', $client->getKey()))
            ->exists();
    }
}
