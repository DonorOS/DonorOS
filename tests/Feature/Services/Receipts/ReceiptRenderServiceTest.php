<?php

declare(strict_types=1);

use App\Actions\Receipts\IssueReceiptAction;
use App\Enums\DeliveryMethod;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\OrganizationSetting;
use App\Services\Receipts\ReceiptDocumentService;
use App\Services\Receipts\ReceiptRenderService;
use Tests\Fixtures\SampleLedger;

/**
 * How many pages a PDF has.
 */
function pdfPageCount(string $pdf): int
{
    return (int) preg_match_all('~/Type\s*/Page(?!s)~', $pdf);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('previews a receipt before it has a number', function () {
    $organization = organizationReadyForReceipts();
    $donor = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    Address::factory()->primary()->create([
        'household_id' => $donor->household_id,
        'line1' => '12 Analytical Way',
        'line2' => null,
        'city' => 'Dayton',
        'region' => 'OH',
        'postal_code' => '45402',
    ]);
    $renderer = app(ReceiptRenderService::class);

    $snapshot = $renderer->snapshot(app(ReceiptDocumentService::class)->forGift(recordGift($donor, 12_500, checkNumber: '1042')), $organization);
    $html = $renderer->html($snapshot);

    expect($snapshot['receipt_number'])->toBeNull()
        ->and($snapshot['issued_on'])->toBe('2026-12-12')
        ->and($html)->toContain('Preview', 'Not yet issued', 'Ada Lovelace', '12 Analytical Way', 'Dayton, OH 45402')
        ->toContain('Riverbend Community Fund, Inc.', '12-3456789', '$125.00', 'Mar 15, 2026', 'Check')
        ->not->toContain('No. 000001');
    $this->assertDatabaseCount('receipts', 0);
});

it('previews without the tax-status sentence until the organization can issue receipts', function () {
    $organization = OrganizationSetting::factory()->create(['name' => 'Riverbend Community Fund']);
    $renderer = app(ReceiptRenderService::class);

    $snapshot = $renderer->snapshot(app(ReceiptDocumentService::class)->forGift(recordGift(Constituent::factory()->create(), 12_500)), $organization);

    expect($snapshot['statements']['tax_status'])->toBeNull()
        ->and($renderer->html($snapshot))->not->toContain('Section 501(c)(3)');
});

it('lays a joint statement out gift by gift, with each donor and the totals', function () {
    $organization = organizationReadyForReceipts();
    $ledger = SampleLedger::create();
    $renderer = app(ReceiptRenderService::class);

    $html = $renderer->html($renderer->snapshot(
        app(ReceiptDocumentService::class)->forHouseholdYear($ledger->household, 2026),
        $organization,
    ));

    expect(strip_tags($html))->toContain('2026 giving statement', 'Elena and David Morales', 'between Jan 1, 2026 and Dec 31, 2026')
        ->and(preg_replace('/\s+/', ' ', strip_tags($html)))
        ->toMatch('/Mar 1, 2026 Elena Morales .* \$1,000\.00 \$0\.00 \$1,000\.00/')
        ->toMatch('/Apr 10, 2026 David Morales .* \$250\.00 \$80\.00 \$170\.00/')
        ->toMatch('/Jul 4, 2026 David Morales .* \$150\.00 \$0\.00 \$150\.00/')
        ->toMatch('/Total \$1,450\.00 \$80\.00 \$1,370\.00/')
        ->not->toContain('$5,000.00')
        ->not->toContain('Lakeshore');
});

it('turns a stored receipt into a PDF of one page', function () {
    organizationReadyForReceipts();
    $receipt = app(IssueReceiptAction::class)->handle(
        app(ReceiptDocumentService::class)->forGift(recordGift(Constituent::factory()->create(), 12_500)),
        DeliveryMethod::PdfPrint,
    );

    $pdf = app(ReceiptRenderService::class)->pdf($receipt->body_html);

    expect($pdf)->toStartWith('%PDF-')
        ->and(pdfPageCount($pdf))->toBe(1);
});

it('binds several receipts into one PDF, each on a page of its own', function () {
    organizationReadyForReceipts();
    $documents = collect([10_000, 20_000, 30_000])->map(fn (int $cents): string => app(IssueReceiptAction::class)->handle(
        app(ReceiptDocumentService::class)->forGift(recordGift(Constituent::factory()->create(), $cents)),
        DeliveryMethod::PdfPrint,
    )->body_html);

    $packet = app(ReceiptRenderService::class)->packet($documents);

    expect($packet)->toStartWith('%PDF-')
        ->and(pdfPageCount($packet))->toBe(3);
});
