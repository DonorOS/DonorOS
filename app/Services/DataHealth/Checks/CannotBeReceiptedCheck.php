<?php

declare(strict_types=1);

namespace App\Services\DataHealth\Checks;

use App\Models\Constituent;
use App\Services\DataHealth\DataHealthCheck;
use App\Services\Giving\Data\Period;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\ReceiptDeliveryService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Donors who gave this calendar year and whom a receipt could reach
 * neither by email nor by mail. It is the rule `ReceiptDeliveryService`
 * applies to one donor, written for the database, and a test holds the two
 * to the same answer.
 */
final class CannotBeReceiptedCheck implements DataHealthCheck
{
    public const string KEY = 'cannot-be-receipted';

    public function __construct(
        private readonly OrganizationSettingsService $organization,
        private readonly ReceiptDeliveryService $delivery,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Cannot be sent a receipt';
    }

    public function description(): string
    {
        return 'Donors who gave this year and can be reached neither by email nor by mail, so a receipt or a year-end statement would be held back.';
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    public function query(): Builder
    {
        $primary = fn (Builder $address): Builder => $address->where('is_primary', true);

        return Constituent::query()
            ->active()
            ->whereGave(Period::year((int) today()->year), $this->organization->currency())
            // Not by email: no primary address, or asked not to be emailed. Nobody is, until the installation sends email.
            ->when($this->delivery->offersEmail(), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('constituents.do_not_email', true)
                ->orWhereDoesntHave('primaryEmail')))
            // Not by mail: asked not to be mailed, or no primary address of their own or their household's.
            ->where(fn (Builder $query) => $query
                ->where('constituents.do_not_mail', true)
                ->orWhere(fn (Builder $query) => $query
                    ->whereDoesntHave('addresses', $primary)
                    ->whereDoesntHave('household.addresses', $primary)))
            ->with(['primaryEmail', 'addresses', 'household.addresses']);
    }

    public function detailLabel(): string
    {
        return 'Why';
    }

    public function detail(Constituent $constituent): string
    {
        return $this->delivery->planFor($constituent)->reason;
    }
}
