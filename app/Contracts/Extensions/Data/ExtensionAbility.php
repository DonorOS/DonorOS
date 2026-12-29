<?php

declare(strict_types=1);

namespace App\Contracts\Extensions\Data;

use App\Enums\UserRole;

/**
 * An ability an extension declares, and the roles that hold it.
 */
final readonly class ExtensionAbility
{
    /**
     * @param  string  $name  The extension's slug, a dot, and the ability's own name in lowercase letters, digits, and hyphens: `event_tickets.manage`. It never changes.
     * @param  string  $label  What it lets a person do, as a list of a role's abilities would say it: "Track matching gifts".
     * @param  list<UserRole>  $roles  The roles that hold it. Admin always does, named or not.
     */
    public function __construct(
        public string $name,
        public string $label,
        public array $roles = [],
    ) {}
}
