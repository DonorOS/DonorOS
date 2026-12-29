<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The AI provider could not be asked, or would not answer. The message is
 * safe to show: it holds nothing the provider sent, and no key.
 */
final class AssistantUnavailableException extends RuntimeException {}
