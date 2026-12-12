<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents\Schemas;

use App\Actions\Constituents\Data\ConstituentData;
use App\Enums\ConstituentType;
use App\Models\Constituent;

/**
 * Translates between `ConstituentForm` and the constituent actions.
 */
final class ConstituentFormState
{
    /**
     * @param  array<string, mixed>  $state
     */
    public static function toData(array $state, ConstituentType $type): ConstituentData
    {
        $text = fn (string $key): ?string => filled($state[$key] ?? null) ? trim((string) $state[$key]) : null;
        $flag = fn (string $key): bool => (bool) ($state[$key] ?? false);

        if ($type === ConstituentType::Organization) {
            return ConstituentData::organization(
                name: (string) $text('organization_name'),
                doNotEmail: $flag('do_not_email'),
                doNotMail: $flag('do_not_mail'),
                doNotCall: $flag('do_not_call'),
                emailReceiptsOnly: $flag('email_receipts_only'),
                anonymousDonor: $flag('anonymous_donor'),
            );
        }

        return ConstituentData::individual(
            firstName: $text('first_name'),
            lastName: $text('last_name'),
            prefix: $text('prefix'),
            middleName: $text('middle_name'),
            suffix: $text('suffix'),
            preferredName: $text('preferred_name'),
            isDeceased: $flag('is_deceased'),
            doNotEmail: $flag('do_not_email'),
            doNotMail: $flag('do_not_mail'),
            doNotCall: $flag('do_not_call'),
            emailReceiptsOnly: $flag('email_receipts_only'),
            anonymousDonor: $flag('anonymous_donor'),
        );
    }

    /**
     * The values that fill the form for an existing constituent.
     *
     * @return array<string, mixed>
     */
    public static function fromConstituent(Constituent $constituent): array
    {
        return [
            ...$constituent->only([
                'type', 'prefix', 'first_name', 'middle_name', 'last_name', 'suffix', 'preferred_name',
                'organization_name', 'do_not_email', 'do_not_mail', 'do_not_call', 'email_receipts_only',
                'anonymous_donor', 'is_deceased',
            ]),
            'email' => $constituent->primaryEmail?->email,
            'phone' => $constituent->primaryPhone?->number,
        ];
    }
}
