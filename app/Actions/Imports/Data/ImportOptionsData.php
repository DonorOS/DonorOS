<?php

declare(strict_types=1);

namespace App\Actions\Imports\Data;

use App\Enums\ImportDateOrder;
use App\Enums\PaymentMethod;
use App\Models\Fund;

/**
 * What an import does where the file leaves a choice open.
 */
final readonly class ImportOptionsData
{
    /**
     * @param  Fund|null  $defaultFund  The fund for a gift whose row names none. Null means the organization's default fund.
     * @param  PaymentMethod  $defaultPaymentMethod  The method for a gift whose row names none.
     * @param  bool  $markAcknowledged  Whether a gift whose row does not say is taken as acknowledged before it was imported.
     */
    public function __construct(
        public ImportDateOrder $dateOrder = ImportDateOrder::MonthFirst,
        public ?Fund $defaultFund = null,
        public PaymentMethod $defaultPaymentMethod = PaymentMethod::Other,
        public bool $markAcknowledged = true,
    ) {}

    /**
     * The choices a run was saved with.
     *
     * @param  array<string, mixed>  $options
     */
    public static function fromArray(array $options): self
    {
        return new self(
            dateOrder: ImportDateOrder::tryFrom((string) ($options['date_order'] ?? '')) ?? ImportDateOrder::MonthFirst,
            defaultFund: isset($options['default_fund_id']) ? Fund::query()->whereKey($options['default_fund_id'])->first() : null,
            defaultPaymentMethod: PaymentMethod::tryFrom((string) ($options['default_payment_method'] ?? '')) ?? PaymentMethod::Other,
            markAcknowledged: (bool) ($options['mark_acknowledged'] ?? true),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'date_order' => $this->dateOrder->value,
            'default_fund_id' => $this->defaultFund?->id,
            'default_payment_method' => $this->defaultPaymentMethod->value,
            'mark_acknowledged' => $this->markAcknowledged,
        ];
    }
}
