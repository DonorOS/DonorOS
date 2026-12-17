<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Contracts\Extensions\DeclaresKind;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\ExtensionKind;
use Filament\Contracts\Plugin;

/**
 * An extension that says what kind it is, and adds nothing else.
 */
final class KindedExtension implements DeclaresKind, DonorOSExtension
{
    public function __construct(
        private readonly string $slug,
        private readonly string $name,
        private readonly ExtensionKind $kind,
        private readonly string $description = 'Reads another system.',
    ) {}

    public function kind(): ExtensionKind
    {
        return $this->kind;
    }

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
        return '0.1.0';
    }

    public function description(): string
    {
        return $this->description;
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
