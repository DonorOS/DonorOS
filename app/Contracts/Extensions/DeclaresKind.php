<?php

declare(strict_types=1);

namespace App\Contracts\Extensions;

use App\Enums\ExtensionKind;

/**
 * An extension that is a payment gateway or a source for a migration.
 *
 * Settings asks it whether or not the extension is enabled: a gateway or a
 * source is registered only while it is, and Settings → Imports lists a
 * migration source that is turned off with how to turn it on. An extension
 * of any other kind does not implement this.
 */
interface DeclaresKind
{
    /**
     * What the extension is. It never changes.
     */
    public function kind(): ExtensionKind;
}
