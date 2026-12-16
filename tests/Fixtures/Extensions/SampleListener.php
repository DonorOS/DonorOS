<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Contracts\Events\DomainEvent;
use Closure;

/**
 * A listener of the sample extension's: its class is in the namespace of
 * `SampleExtension`, as an extension's own listeners are.
 */
final class SampleListener
{
    public function handle(DomainEvent $event): void {}

    /**
     * A listener written as a closure inside the extension.
     *
     * @return Closure(DomainEvent): void
     */
    public static function closure(): Closure
    {
        return function (DomainEvent $event): void {};
    }
}
