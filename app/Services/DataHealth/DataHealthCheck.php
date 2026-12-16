<?php

declare(strict_types=1);

namespace App\Services\DataHealth;

use App\Models\Constituent;
use Illuminate\Database\Eloquent\Builder;

/**
 * One thing worth a second look in the records on file, such as donors a
 * receipt could not reach. A check reads and never changes a record.
 *
 * It finds and counts in the database, so it costs the same for a list of
 * ten as for one of a hundred thousand.
 */
interface DataHealthCheck
{
    /**
     * The check's name in an address, such as `no-way-to-reach`.
     */
    public function key(): string;

    public function label(): string;

    /**
     * One sentence saying who is listed and why it matters.
     */
    public function description(): string;

    /**
     * How many there are to look at. No record is loaded.
     */
    public function count(): int;

    /**
     * The constituents the check lists.
     *
     * @return Builder<Constituent>
     */
    public function query(): Builder;

    /**
     * The heading of what `detail()` gives, such as "Why", or null when
     * the check says nothing more about one record than about another.
     */
    public function detailLabel(): ?string;

    /**
     * What is particular to one record of `query()`, such as "No email
     * address, and Do Not Mail."
     */
    public function detail(Constituent $constituent): ?string;
}
