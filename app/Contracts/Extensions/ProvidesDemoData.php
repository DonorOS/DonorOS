<?php

declare(strict_types=1);

namespace App\Contracts\Extensions;

/**
 * An extension that adds sample records of its own to the demo nonprofit.
 *
 * `DemoNonprofitSeeder` asks each enabled extension that implements this,
 * once the core's sample data is in place. The extension writes only to its
 * own tables, through its own actions, as it does anywhere else.
 */
interface ProvidesDemoData
{
    public function seedDemoData(): void;
}
