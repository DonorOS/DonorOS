<?php

declare(strict_types=1);

namespace App\Contracts\Extensions;

use App\Contracts\Extensions\Data\GiftSection;
use App\Models\Gift;
use Filament\Actions\Action;

/**
 * An extension that adds to a gift's page: sections below what the ledger
 * holds of the gift, and actions in the More menu.
 *
 * Neither changes the gift. What an extension keeps about a gift is in a
 * table of its own, and a change to the ledger goes through the action in
 * `App\Actions` that the workspace calls.
 */
interface ContributesToGift
{
    /**
     * @return list<GiftSection>
     */
    public function giftSections(): array;

    /**
     * Actions for the page of this gift. Name each one
     * `ext_<slug>_<action>`, and say who may use it with `authorize()`.
     *
     * @return list<Action>
     */
    public function giftActions(Gift $gift): array;
}
