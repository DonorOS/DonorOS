<?php

declare(strict_types=1);

namespace App\Actions\Setup\Data;

use App\Actions\Organization\Data\ReceiptSettingsData;
use SensitiveParameter;

/**
 * What first-run setup asks for: the first admin, the organization, and
 * where it starts.
 */
final readonly class SetupData
{
    /**
     * @param  ReceiptSettingsData  $identity  The organization's legal name, EIN, mailing address, and tax status wording.
     * @param  int  $fiscalYearStartMonth  1 for January through 12 for December.
     * @param  string  $fundName  The fund a gift takes when nothing names one.
     * @param  int|null  $annualGoalCents  Null means no goal is set.
     */
    public function __construct(
        public string $name,
        public string $email,
        #[SensitiveParameter]
        public string $password,
        public string $organizationName,
        public ReceiptSettingsData $identity = new ReceiptSettingsData,
        public int $fiscalYearStartMonth = 1,
        public string $fundName = 'General Operating Fund',
        public ?int $annualGoalCents = null,
    ) {}
}
