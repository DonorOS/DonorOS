<?php

declare(strict_types=1);

namespace App\Actions\Constituents;

use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Services\Constituents\MatchKeyService;
use Illuminate\Support\Facades\DB;

/**
 * Sets the email address and phone number a constituent is reached at first.
 *
 * A value that is new to the constituent is added. One they already have is
 * promoted. The address or number that was primary is kept, no longer as the
 * primary one. A blank value changes nothing.
 */
final class SyncPrimaryContactAction
{
    public function __construct(
        private readonly MatchKeyService $matchKeys,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(Constituent $constituent, ?string $email = null, ?string $phone = null): Constituent
    {
        $email = filled($email) ? mb_strtolower(trim((string) $email)) : null;
        $phone = filled($phone) ? trim((string) $phone) : null;

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvariantViolationException('Enter a valid email address.');
        }

        if ($email === null && $phone === null) {
            return $constituent->unsetRelation('primaryEmail')->unsetRelation('primaryPhone');
        }

        return DB::transaction(function () use ($constituent, $email, $phone): Constituent {
            // Locked as every change to a constituent is, so that its match keys are worked out from one state of it.
            Constituent::query()->whereKey($constituent->getKey())->lockForUpdate()->firstOrFail();

            if ($email !== null) {
                $constituent->emailAddresses()->where('is_primary', true)->where('email', '<>', $email)->update(['is_primary' => false]);
                $constituent->emailAddresses()->updateOrCreate(['email' => $email], ['is_primary' => true]);
            }

            if ($phone !== null) {
                $constituent->phoneNumbers()->where('is_primary', true)->where('number', '<>', $phone)->update(['is_primary' => false]);
                $constituent->phoneNumbers()->updateOrCreate(['number' => $phone], ['is_primary' => true]);
            }

            $this->matchKeys->refresh($constituent);

            return $constituent->unsetRelation('primaryEmail')->unsetRelation('primaryPhone');
        });
    }
}
