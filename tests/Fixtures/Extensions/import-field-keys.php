<?php

declare(strict_types=1);

/*
 * The keys of the fields each kind of import reads, as they have been
 * promised to the sources that name their values by them (RFC 002, section
 * 3). tests/Feature/Extensions/ImportSourceDriverTest.php holds the code to
 * it.
 *
 * Add a key when an import reads a new field. Nothing here is renamed or
 * removed within a major version.
 */

return [
    'funds' => [
        'legacy_id',
        'name',
        'code',
        'gl_code',
        'restriction',
        'description',
        'archived',
        'active',
    ],
    'campaigns' => [
        'legacy_id',
        'name',
        'code',
        'parent_legacy_id',
        'parent',
        'starts_on',
        'ends_on',
        'goal',
        'description',
        'archived',
        'active',
    ],
    'constituents' => [
        'legacy_id',
        'type',
        'prefix',
        'first_name',
        'middle_name',
        'last_name',
        'suffix',
        'full_name',
        'organization_name',
        'household_key',
        'household_role',
        'affiliation_legacy_id',
        'affiliation',
        'affiliation_role',
        'affiliation_title',
        'email',
        'phone',
        'other_emails',
        'other_phones',
        'address_line1',
        'address_line2',
        'city',
        'region',
        'postal_code',
        'country',
        'do_not_email',
        'do_not_mail',
        'do_not_call',
        'deceased',
    ],
    'gifts' => [
        'constituent_legacy_id',
        'email',
        'first_name',
        'last_name',
        'legacy_gift_id',
        'amount',
        'currency',
        'gift_date',
        'payment_method',
        'check_number',
        'fund',
        'fund_legacy_id',
        'campaign',
        'campaign_legacy_id',
        'memo',
        'asset_description',
        'fair_market_value',
        'tax_deductible',
        'acknowledged',
        'anonymous',
        'soft_credit_legacy_id',
        'soft_credit_amount',
        'soft_credit_type',
        'refund_of_legacy_gift_id',
    ],
    'notes' => [
        'legacy_id',
        'constituent_legacy_id',
        'email',
        'first_name',
        'last_name',
        'occurred_on',
        'type',
        'subject',
        'body',
    ],
];
