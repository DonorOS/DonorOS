<?php

declare(strict_types=1);

namespace App\Services\Constituents;

/**
 * Builds the two derived names stored on every constituent.
 */
final class ConstituentNameService
{
    /**
     * The name shown in the interface, such as "Elena Morales".
     */
    public function displayName(?string $firstName, ?string $lastName, ?string $suffix = null): string
    {
        return implode(' ', array_filter([$firstName, $lastName, $suffix], filled(...)));
    }

    /**
     * The name lists are ordered by, such as "Morales, Elena".
     */
    public function sortName(?string $firstName, ?string $lastName): string
    {
        return implode(', ', array_filter([$lastName, $firstName], filled(...)));
    }
}
