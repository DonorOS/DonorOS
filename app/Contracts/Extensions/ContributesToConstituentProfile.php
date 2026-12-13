<?php

declare(strict_types=1);

namespace App\Contracts\Extensions;

use App\Contracts\Extensions\Data\ProfileSection;
use App\Models\Constituent;
use Filament\Actions\Action;

/**
 * An extension that adds to a constituent's profile: sections in the side
 * column, and actions in the More menu.
 */
interface ContributesToConstituentProfile
{
    /**
     * @return list<ProfileSection>
     */
    public function profileSections(): array;

    /**
     * Actions for the profile of this constituent. Name each one
     * `ext_<slug>_<action>`, and say who may use it with `authorize()`.
     *
     * @return list<Action>
     */
    public function profileActions(Constituent $constituent): array;
}
