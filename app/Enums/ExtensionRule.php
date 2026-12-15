<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A rule of RFC 002 that the check can see broken in an extension's files.
 */
enum ExtensionRule: string
{
    case Manifest = 'manifest';
    case StrictTypes = 'strict_types';
    case Seam = 'seam';
    case TablePrefix = 'table_prefix';
    case ForeignKey = 'foreign_key';
    case CoreWrite = 'core_write';
    case Tests = 'tests';
}
