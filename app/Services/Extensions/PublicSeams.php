<?php

declare(strict_types=1);

namespace App\Services\Extensions;

use App\Casts\DateOnly;
use App\Enums\Ability;
use App\Enums\DomainEventType;
use App\Enums\ExtensionKind;
use App\Enums\ImportType;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use App\Exceptions\InvalidWebhookException;
use App\Exceptions\InvariantViolationException;
use App\Filament\Concerns\BelongsToViewsAndReports;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Concerns\RequiresExtensionAbility;
use App\Filament\Forms\ConstituentSelect;
use App\Filament\Forms\MoneyInput;
use App\Filament\Infolists\MoneyEntry;
use App\Filament\Pages\Extensions;
use App\Filament\Tables\MoneyColumn;
use App\Mcp\Tools\ExtensionTool;
use App\Providers\ExtensionServiceProvider;
use App\Services\Imports\ImportSourceManager;
use App\Services\Json\ExactJsonReader;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Search\LiteralSearchService;

/**
 * What an extension may build on (RFC 002, section 3).
 *
 * This is the RFC's list of seams, held in one place. The check compares
 * what an extension uses with it, and a test pins what each promised class
 * offers. Everything else under `App\` is internal and may change.
 */
final class PublicSeams
{
    /**
     * Namespaces that are seams in full. Every class in one is promised:
     * within a major version it gains, and is never renamed or removed.
     *
     * @var list<string>
     */
    public const array NAMESPACES = [
        'App\Contracts',
        'App\Events',
        'App\Services\Giving',
    ];

    /**
     * Single classes that are seams, promised in the same way.
     *
     * @var list<class-string>
     */
    public const array CLASSES = [
        DateOnly::class,
        Ability::class,
        DomainEventType::class,
        ExtensionKind::class,
        GatewayUnavailableException::class,
        ImportSourceChangedException::class,
        ImportSourceUnavailableException::class,
        ImportType::class,
        InvalidWebhookException::class,
        InvariantViolationException::class,
        BelongsToViewsAndReports::class,
        HasSettingsSubNavigation::class,
        ReportsInvariantViolations::class,
        RequiresAbility::class,
        RequiresExtensionAbility::class,
        ConstituentSelect::class,
        MoneyInput::class,
        MoneyEntry::class,
        Extensions::class,
        MoneyColumn::class,
        ExtensionTool::class,
        ExtensionServiceProvider::class,
        ExtensionRegistry::class,
        RecordLinks::class,
        ImportSourceManager::class,
        ExactJsonReader::class,
        MoneyService::class,
        OrganizationSettingsService::class,
        PaymentGatewayManager::class,
        LiteralSearchService::class,
    ];

    /**
     * Namespaces an extension may use that follow the workspace and carry
     * no promise of their own: the models and enums of the schema, which
     * RFC 001 governs, and the actions that are the one way to change a
     * core record.
     *
     * @var list<string>
     */
    public const array OPEN_NAMESPACES = [
        'App\Actions',
        'App\Enums',
        'App\Models',
    ];

    /**
     * Whether an extension may use the class, or import the namespace.
     */
    public static function allows(string $name): bool
    {
        $name = ltrim($name, '\\');

        if (in_array($name, self::CLASSES, true)) {
            return true;
        }

        foreach ([...self::NAMESPACES, ...self::OPEN_NAMESPACES] as $namespace) {
            if ($name === $namespace || str_starts_with($name, $namespace.'\\')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the class is promised to hold within a major version.
     */
    public static function promises(string $class): bool
    {
        $class = ltrim($class, '\\');

        if (in_array($class, self::CLASSES, true)) {
            return true;
        }

        foreach (self::NAMESPACES as $namespace) {
            if (str_starts_with($class, $namespace.'\\')) {
                return true;
            }
        }

        return false;
    }
}
