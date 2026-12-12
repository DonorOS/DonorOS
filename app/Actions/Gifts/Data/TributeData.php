<?php

declare(strict_types=1);

namespace App\Actions\Gifts\Data;

use App\Enums\TributeType;
use App\Models\Constituent;
use App\Models\GiftTribute;

/**
 * A gift made in honor or in memory of someone, and who to tell about it.
 */
final readonly class TributeData
{
    public function __construct(
        public TributeType $type,
        public string $honoreeName,
        public ?Constituent $honoree = null,
        public ?string $notifyeeName = null,
        public ?string $notifyeeEmail = null,
        public ?string $notifyeeLine1 = null,
        public ?string $notifyeeLine2 = null,
        public ?string $notifyeeCity = null,
        public ?string $notifyeeRegion = null,
        public ?string $notifyeePostalCode = null,
        public ?string $notifyeeCountry = null,
    ) {}

    public static function fromTribute(GiftTribute $tribute): self
    {
        return new self(
            type: $tribute->type,
            honoreeName: $tribute->honoree_name,
            honoree: $tribute->honoree,
            notifyeeName: $tribute->notifyee_name,
            notifyeeEmail: $tribute->notifyee_email,
            notifyeeLine1: $tribute->notifyee_line1,
            notifyeeLine2: $tribute->notifyee_line2,
            notifyeeCity: $tribute->notifyee_city,
            notifyeeRegion: $tribute->notifyee_region,
            notifyeePostalCode: $tribute->notifyee_postal_code,
            notifyeeCountry: $tribute->notifyee_country,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        return [
            'type' => $this->type,
            'honoree_name' => $this->honoreeName,
            'honoree_constituent_id' => $this->honoree?->id,
            'notifyee_name' => $this->notifyeeName,
            'notifyee_email' => $this->notifyeeEmail,
            'notifyee_line1' => $this->notifyeeLine1,
            'notifyee_line2' => $this->notifyeeLine2,
            'notifyee_city' => $this->notifyeeCity,
            'notifyee_region' => $this->notifyeeRegion,
            'notifyee_postal_code' => $this->notifyeePostalCode,
            'notifyee_country' => $this->notifyeeCountry,
        ];
    }
}
