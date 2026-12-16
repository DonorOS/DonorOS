<?php

declare(strict_types=1);

namespace App\Services\DataHealth\Checks;

use App\Enums\ConstituentType;
use App\Models\Constituent;
use App\Services\DataHealth\DataHealthCheck;
use Illuminate\Database\Eloquent\Builder;

/**
 * People in use whose first name or last name is missing.
 */
final class IncompleteNameCheck implements DataHealthCheck
{
    public const string KEY = 'incomplete-name';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Incomplete name';
    }

    public function description(): string
    {
        return 'People with no first name or no last name, whose letters and receipts would be addressed to half a name.';
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    public function query(): Builder
    {
        return Constituent::query()
            ->active()
            ->where('constituents.type', ConstituentType::Individual)
            ->where(fn (Builder $query) => $query
                ->whereNull('constituents.first_name')
                ->orWhere('constituents.first_name', '')
                ->orWhereNull('constituents.last_name')
                ->orWhere('constituents.last_name', ''));
    }

    public function detailLabel(): string
    {
        return 'Missing';
    }

    public function detail(Constituent $constituent): string
    {
        return blank($constituent->first_name) ? 'No first name' : 'No last name';
    }
}
