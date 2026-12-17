<?php

declare(strict_types=1);

namespace App\Services\Stewardship\Data;

use App\Enums\StewardshipItemType;
use App\Models\Constituent;
use App\Models\Interaction;
use App\Models\RecurringPlan;
use Carbon\CarbonImmutable;

/**
 * One thing in the stewardship queue that needs someone's attention: a
 * recurring gift whose payment failed or is past due, or an open task.
 */
final readonly class StewardshipItem
{
    /**
     * @param  Constituent|null  $constituent  Who to contact, when the item is about a person or an organization.
     * @param  CarbonImmutable|null  $dueOn  When a task is due, or when a plan last failed.
     */
    public function __construct(
        public StewardshipItemType $type,
        public string $key,
        public ?Constituent $constituent,
        public string $heading,
        public ?string $detail,
        public ?CarbonImmutable $dueOn,
        public bool $isOverdue,
        public ?RecurringPlan $plan = null,
        public ?Interaction $task = null,
    ) {}
}
