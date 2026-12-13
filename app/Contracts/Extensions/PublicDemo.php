<?php

declare(strict_types=1);

namespace App\Contracts\Extensions;

/**
 * Whether this installation is a public demo: sample data that anyone may
 * sign in to, set by `DONOROS_DEMO_MODE`.
 *
 * An extension that sends anything out asks this first, and on a demo
 * records what it would have sent without sending it. A demo is open to
 * strangers, so whatever one types there must reach no other server.
 */
interface PublicDemo
{
    public function isEnabled(): bool;
}
