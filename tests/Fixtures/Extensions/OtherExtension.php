<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Contracts\Extensions\DonorOSExtension;
use Filament\Contracts\Plugin;

/**
 * An extension that adds nothing to the workspace and has no settings.
 */
final class OtherExtension implements DonorOSExtension
{
    public function __construct(
        private readonly string $slug = 'other',
        private readonly string $name = 'Accounting Export',
    ) {}

    public function slug(): string
    {
        return $this->slug;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function version(): string
    {
        return '0.3.0';
    }

    public function description(): string
    {
        return 'Sends posted gifts to the general ledger.';
    }

    public function settingsUrl(): ?string
    {
        return null;
    }

    public function filamentPlugin(): ?Plugin
    {
        return null;
    }
}
