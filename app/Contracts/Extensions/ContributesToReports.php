<?php

declare(strict_types=1);

namespace App\Contracts\Extensions;

use App\Contracts\Extensions\Data\ReportCard;

/**
 * An extension that adds a view or a report of its own to Views & Reports.
 * Its card stands after the core's pinned views and opens a page the
 * extension adds through its plugin.
 */
interface ContributesToReports
{
    /**
     * @return list<ReportCard>
     */
    public function reportCards(): array;
}
