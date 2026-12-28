<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\Enums\ReceiptType;
use App\Models\OrganizationSetting;
use App\Services\Money\MoneyService;
use App\Services\Receipts\Data\ReceiptDocument;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;

/**
 * Turns a receipt into the document that is sent.
 *
 * A receipt is rendered once, when it is issued, from a snapshot that holds
 * everything on the page: the recipient and their address, the organization
 * and its EIN, each line, the totals, and the tax wording. The HTML is stored
 * with the receipt, and every later download or resend is made from that
 * stored HTML. Nothing here reads live data for a receipt already issued.
 */
final class ReceiptRenderService
{
    /**
     * The marks around the body of a stored document, so that several can be
     * bound into one packet.
     */
    private const string BODY_START = '<!--receipt-->';

    private const string BODY_END = '<!--/receipt-->';

    public const string NO_BENEFITS_SINGLE = 'No goods or services were provided in exchange for this contribution.';

    public const string NO_BENEFITS_STATEMENT = 'No goods or services were provided in exchange for these contributions.';

    public function __construct(
        private readonly MoneyService $money,
    ) {}

    /**
     * Everything the document shows, as it stands now.
     *
     * @param  int|null  $receiptNumber  Null for a preview of a receipt that is not issued yet.
     * @return array<string, mixed>
     */
    public function snapshot(
        ReceiptDocument $document,
        OrganizationSetting $organization,
        ?int $receiptNumber = null,
        ?CarbonImmutable $issuedOn = null,
        ?int $replacesReceiptNumber = null,
    ): array {
        return [
            ...$document->toSnapshot(),
            'version' => 2,
            'receipt_number' => $receiptNumber,
            'issued_on' => ($issuedOn ?? CarbonImmutable::today())->toDateString(),
            'replaces_receipt_number' => $replacesReceiptNumber,
            'organization' => [
                'name' => $organization->name,
                'legal_name' => $organization->legal_name,
                'ein' => $organization->formattedEin(),
                'address' => $organization->addressLines(),
                'email' => $organization->contact_email,
                'phone' => $organization->contact_phone,
            ],
            'statements' => $this->statements($document, $organization),
            'signer' => [
                'name' => $organization->signer_name,
                'title' => $organization->signer_title,
            ],
            'closing' => $organization->receipt_closing,
        ];
    }

    /**
     * The document as a page of HTML that needs nothing from outside itself.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function html(array $snapshot): string
    {
        return view('receipts.document', ['receipt' => $snapshot, 'money' => $this->money])->render();
    }

    /**
     * A document as a PDF on US Letter paper.
     */
    public function pdf(string $html): string
    {
        return Pdf::setOption([
            'defaultMediaType' => 'print',
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            // A receipt names no file. Were one ever named, only the
            // receipts' own views could be read, and nothing else on disk.
            'chroot' => resource_path('views/receipts'),
            // Embed only the characters a document uses, which keeps a
            // one-page receipt small enough to attach to an email.
            'isFontSubsettingEnabled' => true,
        ])
            ->loadHTML($html, 'UTF-8')
            ->setPaper('letter')
            ->output();
    }

    /**
     * Several stored documents bound into one PDF for printing, each
     * starting on a new page.
     *
     * @param  iterable<string>  $documents  The stored HTML of each receipt.
     */
    public function packet(iterable $documents): string
    {
        $bodies = [];

        foreach ($documents as $html) {
            $bodies[] = $this->body($html);
        }

        return $this->pdf(view('receipts.packet', ['bodies' => $bodies])->render());
    }

    /**
     * The part of a stored document between its body marks. A document
     * stored before the marks were written is used whole.
     */
    private function body(string $html): string
    {
        $start = strpos($html, self::BODY_START);
        $end = strrpos($html, self::BODY_END);

        if ($start === false || $end === false || $end < $start) {
            return $html;
        }

        return substr($html, $start + strlen(self::BODY_START), $end - $start - strlen(self::BODY_START));
    }

    /**
     * The tax wording: the organization's tax status in its own words, what
     * the donor received in return, and how a non-cash gift is described.
     * The snapshot keeps each sentence as it read on the day of issue.
     *
     * @return array{tax_status: string|null, goods_and_services: string, non_cash: string|null}
     */
    private function statements(ReceiptDocument $document, OrganizationSetting $organization): array
    {
        return [
            'tax_status' => $organization->isReadyForReceipts() ? $organization->taxStatusStatement() : null,
            'goods_and_services' => $this->goodsAndServices($document, $organization),
            'non_cash' => $document->hasNonCash
                ? 'A non-cash contribution is described without a stated value. The donor is responsible for determining the value of donated property.'
                : null,
        ];
    }

    /**
     * The quid pro quo disclosure. When nothing was received in return it is
     * the organization's own wording, or the standard sentence. When
     * something was, it states the value and the deductible amount.
     */
    private function goodsAndServices(ReceiptDocument $document, OrganizationSetting $organization): string
    {
        $isStatement = $document->type === ReceiptType::AnnualStatement;

        if (! $document->hasBenefits) {
            return filled($organization->receipt_disclosure)
                ? trim((string) $organization->receipt_disclosure)
                : ($isStatement ? self::NO_BENEFITS_STATEMENT : self::NO_BENEFITS_SINGLE);
        }

        $amount = $this->money->format($document->totalAmountCents, $document->currency);
        $value = $this->money->format($document->totalFairMarketValueCents, $document->currency);
        $deductible = $this->money->format($document->totalTaxDeductibleCents, $document->currency);

        if ($document->totalFairMarketValueCents === 0) {
            return $isStatement
                ? "Of the {$amount} contributed, {$deductible} is tax-deductible."
                : "Of this contribution of {$amount}, {$deductible} is tax-deductible.";
        }

        return $isStatement
            ? "In exchange for some of these contributions you received goods or services with an estimated fair market value of {$value}, shown beside each gift. Of the {$amount} contributed, {$deductible} is tax-deductible."
            : "In exchange for this contribution of {$amount} you received goods or services with an estimated fair market value of {$value}. The tax-deductible amount is {$deductible}.";
    }
}
