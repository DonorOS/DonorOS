<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

/**
 * What a gateway event means for the ledger, in terms no gateway owns: a
 * payment that succeeded, an installment that was paid or failed, a
 * subscription that changed, a payment that was returned, or nothing to
 * record.
 */
interface GatewayNotification {}
