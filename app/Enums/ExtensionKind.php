<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an extension is, when it is more than something it adds to the
 * workspace. An extension says so through `DeclaresKind`, and Settings lists
 * each kind apart.
 */
enum ExtensionKind: string
{
    /**
     * Takes gifts through a payment provider, as a driver registered with
     * `PaymentGatewayManager::extend()`.
     */
    case PaymentGateway = 'payment_gateway';

    /**
     * Reads another system's records so that a migration can bring them
     * into DonorOS, as a source registered with `ImportSourceManager::extend()`.
     */
    case MigrationSource = 'migration_source';
}
