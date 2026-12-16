<?php

declare(strict_types=1);

namespace App\Actions\Funds\Data;

use App\Enums\FundRestriction;
use App\Models\Fund;

/**
 * A fund as staff set it up.
 */
final readonly class FundData
{
    /**
     * @param  string|null  $code  A short code for data entry, which no other fund has.
     * @param  string|null  $glCode  The account in the accounting system.
     * @param  bool  $isPublic  Whether donors may choose the fund on a giving page.
     */
    public function __construct(
        public string $name,
        public ?string $code = null,
        public ?string $glCode = null,
        public FundRestriction $restriction = FundRestriction::Unrestricted,
        public ?string $description = null,
        public bool $isPublic = false,
    ) {}

    /**
     * A fund as it stands, to change one thing about it.
     */
    public static function from(Fund $fund, ?bool $isPublic = null): self
    {
        return new self(
            name: $fund->name,
            code: $fund->code,
            glCode: $fund->gl_code,
            restriction: $fund->restriction,
            description: $fund->description,
            isPublic: $isPublic ?? $fund->is_public,
        );
    }
}
