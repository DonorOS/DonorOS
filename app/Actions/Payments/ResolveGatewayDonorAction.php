<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Constituents\CreateConstituentAction;
use App\Actions\Constituents\Data\ConstituentData;
use App\Actions\Constituents\SyncPrimaryContactAction;
use App\Actions\Payments\Concerns\KeepsGatewayReferences;
use App\Contracts\Payments\Data\GatewayDonor;
use App\Contracts\Payments\Data\GivingDetails;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\EmailAddress;
use Illuminate\Support\Facades\DB;

/**
 * Finds the constituent a gateway payment came from, or creates them.
 *
 * A donor is known by the gateway's customer record once one of their
 * payments has been recorded, and by email address before that. Someone
 * new is created as an individual with that email address. Only active
 * constituents are matched.
 */
final class ResolveGatewayDonorAction
{
    use KeepsGatewayReferences;

    public function __construct(
        private readonly CreateConstituentAction $create,
        private readonly SyncPrimaryContactAction $syncContact,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(string $provider, GatewayDonor $donor, ?GivingDetails $details = null): Constituent
    {
        return DB::transaction(function () use ($provider, $donor, $details): Constituent {
            $email = filled($donor->email) ? mb_strtolower(trim((string) $donor->email)) : null;

            $constituent = $this->byCustomer($provider, $donor->customerId)
                ?? $this->byEmail($email)
                ?? $this->create($email, $donor->name, $details);

            if ($donor->customerId !== null) {
                $this->keepReferences($provider, $constituent, [$donor->customerId]);
            }

            return $constituent;
        });
    }

    private function byCustomer(string $provider, ?string $customerId): ?Constituent
    {
        if ($customerId === null) {
            return null;
        }

        $key = $this->referencedKey($provider, new Constituent, [$customerId]);

        return $key === null ? null : Constituent::query()->active()->whereKey($key)->first();
    }

    private function byEmail(?string $email): ?Constituent
    {
        if ($email === null) {
            return null;
        }

        return Constituent::query()
            ->active()
            ->whereIn('id', EmailAddress::query()->where('email', $email)->select('constituent_id'))
            ->orderBy('id')
            ->first();
    }

    /**
     * @throws InvariantViolationException
     */
    private function create(?string $email, ?string $name, ?GivingDetails $details): Constituent
    {
        // A donor who gave their name on a giving page is taken at their
        // word. The gateway's single name has to be split, which guesses.
        if ($details?->firstName !== null || $details?->lastName !== null) {
            $constituent = $this->create->handle(ConstituentData::individual($details->firstName, $details->lastName));

            return $email === null ? $constituent : $this->syncContact->handle($constituent, $email);
        }

        $name = filled($name) ? trim((string) preg_replace('/\s+/', ' ', (string) $name)) : null;

        if ($email === null && $name === null) {
            throw new InvariantViolationException(
                'The payment names no donor: it has no email address and no name. Record this gift by hand.',
            );
        }

        $lastSpace = $name === null ? false : mb_strrpos($name, ' ');

        $constituent = $this->create->handle(match (true) {
            $name === null => ConstituentData::individual(lastName: mb_strstr((string) $email, '@', true) ?: (string) $email),
            $lastSpace === false => ConstituentData::individual(firstName: $name),
            default => ConstituentData::individual(
                firstName: mb_substr($name, 0, $lastSpace),
                lastName: mb_substr($name, $lastSpace + 1),
            ),
        });

        return $email === null ? $constituent : $this->syncContact->handle($constituent, $email);
    }
}
