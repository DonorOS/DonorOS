<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The payment gateway could not be used just now: it is not configured, or
 * it could not be reached. Trying again later may succeed.
 */
final class GatewayUnavailableException extends RuntimeException {}
