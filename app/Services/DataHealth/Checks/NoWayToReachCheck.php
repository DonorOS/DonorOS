<?php

declare(strict_types=1);

namespace App\Services\DataHealth\Checks;

use App\Models\Constituent;
use App\Services\DataHealth\DataHealthCheck;
use Illuminate\Database\Eloquent\Builder;

/**
 * Constituents in use, and living, with no email address, phone number, or
 * postal address of their own or their household's.
 */
final class NoWayToReachCheck implements DataHealthCheck
{
    public const string KEY = 'no-way-to-reach';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'No way to reach';
    }

    public function description(): string
    {
        return 'Constituents with no email address, phone number, or mailing address, of their own or their household\'s.';
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    public function query(): Builder
    {
        return Constituent::query()
            ->active()
            ->where('constituents.is_deceased', false)
            ->whereDoesntHave('emailAddresses')
            ->whereDoesntHave('phoneNumbers')
            ->whereDoesntHave('addresses')
            ->whereDoesntHave('household.addresses');
    }

    public function detailLabel(): ?string
    {
        return null;
    }

    public function detail(Constituent $constituent): ?string
    {
        return null;
    }
}
