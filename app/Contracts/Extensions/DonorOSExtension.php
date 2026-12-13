<?php

declare(strict_types=1);

namespace App\Contracts\Extensions;

use Filament\Contracts\Plugin;

/**
 * What an extension says about itself. Its service provider registers one
 * of these with the `ExtensionRegistry`, enabled or not, so that Settings
 * can list it.
 *
 * Whether an extension is enabled is decided by the registry from
 * configuration alone. `settingsUrl()` and `filamentPlugin()` are asked
 * only while it is.
 */
interface DonorOSExtension
{
    /**
     * The name the extension is enabled by, and the prefix of its tables:
     * `ext_<slug>_*`. Lowercase letters, digits, and underscores, starting
     * with a letter. It never changes.
     */
    public function slug(): string;

    public function name(): string;

    public function version(): string;

    /**
     * One sentence on what the extension adds.
     */
    public function description(): string;

    /**
     * Where the extension is configured, if anywhere.
     */
    public function settingsUrl(): ?string;

    /**
     * What the extension adds to the panel: pages, resources, widgets, and
     * routes. Null when it adds nothing.
     */
    public function filamentPlugin(): ?Plugin;
}
