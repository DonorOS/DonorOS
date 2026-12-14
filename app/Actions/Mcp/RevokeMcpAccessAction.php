<?php

declare(strict_types=1);

namespace App\Actions\Mcp;

use App\Exceptions\InvariantViolationException;
use App\Models\User;
use App\Services\Demo\DemoMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * Disconnects AI connections (RFC 003, section 7). Revoking a connection
 * revokes its access tokens, the refresh tokens that would renew them, and
 * any authorization code not yet exchanged, so it reaches nothing from its
 * next request. Rows are kept until pruning removes them.
 */
final class RevokeMcpAccessAction
{
    public function __construct(
        private readonly DemoMode $demo,
    ) {}

    /**
     * One of the person's connections: a personal access token, or one
     * token of an app.
     *
     * @throws InvariantViolationException
     */
    public function token(User $owner, string $tokenId): void
    {
        DB::transaction(function () use ($owner, $tokenId): void {
            $owned = Passport::token()->newQuery()->whereKey($tokenId)->where('user_id', $owner->getKey());

            if (! $owned->exists()) {
                throw new InvariantViolationException('That connection is not one of yours.');
            }

            $this->revoke($owned);
        });
    }

    /**
     * Every token the person gave one app.
     *
     * @return int How many tokens were revoked.
     */
    public function client(User $owner, string $clientId): int
    {
        return DB::transaction(fn (): int => $this->revoke(
            Passport::token()->newQuery()->where('user_id', $owner->getKey())->where('client_id', $clientId),
            Passport::authCode()->newQuery()->where('user_id', $owner->getKey())->where('client_id', $clientId),
        ));
    }

    /**
     * Every connection the person has.
     *
     * @return int How many tokens were revoked.
     */
    public function everythingFor(User $user): int
    {
        return DB::transaction(fn (): int => $this->revoke(
            Passport::token()->newQuery()->where('user_id', $user->getKey()),
            Passport::authCode()->newQuery()->where('user_id', $user->getKey()),
        ));
    }

    /**
     * Every connection of every person, which an admin asks for when a
     * device is lost or a key may have leaked.
     *
     * @return int How many tokens were revoked.
     *
     * @throws InvariantViolationException
     */
    public function everyone(): int
    {
        if ($this->demo->isEnabled()) {
            throw new InvariantViolationException('On the public demo, visitors\' connections are kept until the demo resets.');
        }

        return DB::transaction(fn (): int => $this->revoke(
            Passport::token()->newQuery(),
            Passport::authCode()->newQuery(),
        ));
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $tokens
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>|null  $codes
     */
    private function revoke(Builder $tokens, ?Builder $codes = null): int
    {
        $live = (clone $tokens)->where('revoked', false);
        $ids = (clone $live)->pluck('id')->all();

        Passport::refreshToken()->newQuery()
            ->whereIn('access_token_id', (clone $tokens)->select('id'))
            ->where('revoked', false)
            ->update(['revoked' => true]);

        $codes?->where('revoked', false)->update(['revoked' => true]);

        return $ids === [] ? 0 : $live->update(['revoked' => true, 'updated_at' => now()]);
    }
}
