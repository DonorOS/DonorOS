<?php

declare(strict_types=1);

namespace App\Services\Extensions;

use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\Constituent;
use App\Models\Gift;

/**
 * Where a record of the core is opened, for an extension that lists one
 * beside what it keeps (RFC 002, section 3).
 */
final class RecordLinks
{
    /**
     * A gift's page, for the person signed in to the workspace. Null when
     * their role may not open it, so that no link is drawn.
     */
    public static function gift(Gift|int $gift): ?string
    {
        return GiftResource::giftUrl($gift);
    }

    /**
     * A constituent's profile, for the person signed in to the workspace.
     * Null when their role may not open it.
     */
    public static function constituent(Constituent|int $constituent): ?string
    {
        return ConstituentResource::profileUrl($constituent);
    }

    /**
     * The full address of a gift's page, whoever asks: for an answer over
     * an AI connection, where the workspace checks again on arrival.
     */
    public static function giftAddress(int $id): string
    {
        return GiftResource::getUrl('view', ['record' => $id]);
    }

    /**
     * The full address of a constituent's profile, whoever asks.
     */
    public static function constituentAddress(int $id): string
    {
        return ConstituentResource::getUrl('view', ['record' => $id]);
    }
}
