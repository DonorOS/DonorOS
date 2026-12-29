<?php

declare(strict_types=1);

namespace App\Services\Extensions;

use App\Contracts\Extensions\Data\ExtensionAbility;
use App\Contracts\Extensions\DeclaresAbilities;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Container\Attributes\Singleton;
use InvalidArgumentException;
use Throwable;

/**
 * The abilities enabled extensions declare, and who holds each (RFC 002,
 * section 3).
 *
 * An ability of the core is a case of `App\Enums\Ability`, held by a fixed
 * list of roles. An extension's is named `<slug>.<name>` and is held by
 * the roles the extension names, and by Admin. Nothing is stored: the
 * answer is the extension's own, for as long as it is enabled.
 */
#[Singleton]
final class ExtensionAbilities
{
    /**
     * What follows the slug and the dot: lowercase letters, digits, and
     * hyphens, starting with a letter.
     */
    private const string NAME = '[a-z][a-z0-9-]*';

    public function __construct(
        private readonly ExtensionRegistry $registry,
        private readonly ExtensionProblems $problems,
    ) {}

    /**
     * Whether the name is an extension's to answer for: it begins with the
     * slug of something installed, and a dot. An ability of the core has
     * no dot in it.
     */
    public function names(string $ability): bool
    {
        $slug = strstr($ability, '.', true);

        return $slug !== false && $this->registry->find($slug) !== null;
    }

    /**
     * Whether the user holds an ability an enabled extension declares.
     * Someone deactivated holds nothing, and neither does anyone while the
     * extension is turned off.
     */
    public function allows(User $user, string $ability): bool
    {
        if (! $user->isActive()) {
            return false;
        }

        $declared = $this->declared()[$ability] ?? null;

        return $declared !== null && self::holds($user->role, $declared);
    }

    /**
     * Every ability the enabled extensions declare, by name, in the order
     * of the extensions' names.
     *
     * @return array<string, ExtensionAbility>
     */
    public function declared(): array
    {
        $declared = [];

        foreach ($this->byExtension() as $abilities) {
            foreach ($abilities as $ability) {
                $declared[$ability->name] = $ability;
            }
        }

        return $declared;
    }

    /**
     * The abilities each enabled extension declares, by its slug. One that
     * declares an ability under another's name is reported and set aside.
     *
     * @return array<string, list<ExtensionAbility>>
     */
    public function byExtension(): array
    {
        $answers = $this->registry->gather(
            DeclaresAbilities::class,
            fn (DeclaresAbilities $extension): array => $extension->abilities(),
        );

        $checked = [];

        foreach ($answers as $slug => $abilities) {
            try {
                $checked[$slug] = array_map(fn (ExtensionAbility $ability): ExtensionAbility => self::checked($slug, $ability), $abilities);
            } catch (Throwable $exception) {
                $this->problems->failed($slug, $exception);
            }
        }

        return $checked;
    }

    /**
     * What is wrong with the abilities an installed extension declares,
     * turned on or not. For the check.
     *
     * @return list<string>
     */
    public function problemsWith(DonorOSExtension $extension): array
    {
        if (! $extension instanceof DeclaresAbilities) {
            return [];
        }

        try {
            foreach ($extension->abilities() as $ability) {
                self::checked($extension->slug(), $ability);
            }
        } catch (Throwable $exception) {
            return [$exception instanceof InvalidArgumentException ? $exception->getMessage() : $this->problems->reason($exception)];
        }

        return [];
    }

    /**
     * The roles that hold an ability, Admin first, in the order of the
     * roles.
     *
     * @return list<UserRole>
     */
    public static function rolesHolding(ExtensionAbility $ability): array
    {
        return array_values(array_filter(
            UserRole::cases(),
            fn (UserRole $role): bool => self::holds($role, $ability),
        ));
    }

    private static function holds(UserRole $role, ExtensionAbility $ability): bool
    {
        return $role === UserRole::Admin || in_array($role, $ability->roles, true);
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function checked(string $slug, ExtensionAbility $ability): ExtensionAbility
    {
        if (preg_match('/^'.preg_quote($slug, '/').'\.'.self::NAME.'$/', $ability->name) !== 1) {
            throw new InvalidArgumentException(
                "An extension's ability is named by its slug, a dot, and lowercase letters, digits, and hyphens, such as [{$slug}.manage]. [{$ability->name}] is not.",
            );
        }

        return $ability;
    }
}
