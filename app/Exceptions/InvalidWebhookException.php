<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A webhook that did not come from the gateway it claims to: its signature
 * does not verify, or its body is not an event. It is refused unread.
 */
final class InvalidWebhookException extends RuntimeException {}
